-- Classifies every staged row. Precedence, as the brief orders it:
--   1. validation failures (already recorded on the staged row);
--   2. checks within the file: role conflict, then stale or duplicate repeat;
--   3. checks against the database.
CREATE TEMP TABLE plan AS
WITH conflicts AS (
    SELECT email, course_code FROM staging WHERE reason IS NULL
    GROUP BY email, course_code HAVING min(role) <> max(role)
), ranked AS (
    SELECT s.*,
        row_number() OVER w AS occurrence,
        first_value(line) OVER w AS first_line,
        first_value(source_updated_at) OVER w AS first_source_updated_at
    FROM staging s WHERE reason IS NULL
    WINDOW w AS (PARTITION BY email, course_code, role ORDER BY line)
), joined AS (
    SELECT r.*, c.email IS NOT NULL AS conflicted,
        e.id AS enrolment_id, e.role AS old_role, e.starts_at AS old_starts_at, e.ends_at AS old_ends_at,
        e.status AS old_status, e.source_updated_at AS old_source_updated_at
    FROM ranked r
    LEFT JOIN conflicts c ON c.email = r.email AND c.course_code = r.course_code
    LEFT JOIN users u ON u.email = r.email
    LEFT JOIN enrolments e ON e.user_id = u.id AND e.course_code = r.course_code
), classified AS (
    SELECT j.*,
        CASE
            WHEN conflicted THEN 'role_conflict_in_file'
            WHEN occurrence > 1 AND source_updated_at < first_source_updated_at THEN 'stale_source'
            WHEN occurrence > 1 THEN 'duplicate_in_file'
            WHEN source_updated_at < old_source_updated_at THEN 'stale_source'
            ELSE 'ok'
        END AS verdict
    FROM joined j
)
SELECT line,
    CASE
        WHEN verdict = 'role_conflict_in_file' THEN 'conflict'
        WHEN verdict <> 'ok' THEN 'skip'
        WHEN enrolment_id IS NULL THEN 'create'
        WHEN (role, starts_at, ends_at, status, source_updated_at)
            IS DISTINCT FROM (old_role, old_starts_at, old_ends_at, old_status, old_source_updated_at) THEN 'update'
        ELSE 'unchanged'
    END AS action,
    verdict AS reason,
    CASE
        WHEN verdict = 'role_conflict_in_file' THEN 'the file gives this person different roles in this course'
        WHEN occurrence > 1 THEN format('repeats row %s, which is used instead', first_line)
        WHEN verdict = 'stale_source' THEN 'the stored record is newer than this row, so it is kept'
        ELSE ''
    END AS detail,
    CASE WHEN verdict = 'ok' AND enrolment_id IS NOT NULL THEN jsonb_strip_nulls(jsonb_build_object(
        'role', CASE WHEN role <> old_role THEN jsonb_build_array(old_role, role) END,
        'status', CASE WHEN status <> old_status THEN jsonb_build_array(old_status, status) END,
        'starts_at', CASE WHEN starts_at <> old_starts_at THEN jsonb_build_array(
            to_char(old_starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
            to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')) END,
        'ends_at', CASE WHEN ends_at <> old_ends_at THEN jsonb_build_array(
            to_char(old_ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
            to_char(ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')) END,
        'source_updated_at', CASE WHEN source_updated_at <> old_source_updated_at THEN jsonb_build_array(
            to_char(old_source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
            to_char(source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')) END
    )) ELSE '{}'::jsonb END AS changes
FROM classified
UNION ALL
SELECT line, 'skip', reason, detail, '{}'::jsonb FROM staging WHERE reason IS NOT NULL;

CREATE UNIQUE INDEX ON plan (line);

-- A name belongs to a person, not to an enrolment. Among the rows that will be used,
-- the most recently updated one supplies it.
CREATE TEMP TABLE person AS
SELECT DISTINCT ON (s.email) s.email, s.line, s.first_name, s.last_name, s.source_updated_at
FROM staging s JOIN plan p USING (line)
WHERE p.action IN ('create', 'update', 'unchanged')
ORDER BY s.email, s.source_updated_at DESC, s.line;

CREATE UNIQUE INDEX ON person (email);
ANALYZE plan;
ANALYZE person;

UPDATE plan p SET
    action = CASE WHEN p.action = 'unchanged' THEN 'update' ELSE p.action END,
    changes = p.changes || jsonb_strip_nulls(jsonb_build_object(
        'first_name', CASE WHEN n.first_name <> u.first_name THEN jsonb_build_array(u.first_name, n.first_name) END,
        'last_name', CASE WHEN n.last_name <> u.last_name THEN jsonb_build_array(u.last_name, n.last_name) END))
FROM person n JOIN users u ON u.email = n.email
WHERE p.line = n.line
    AND n.source_updated_at >= u.name_source_updated_at
    AND (n.first_name, n.last_name) IS DISTINCT FROM (u.first_name, u.last_name);

-- Say so when a row's spelling of a name is not the one that will be stored.
UPDATE plan p SET detail = format('rows disagree on this person''s name; row %s is used as the source', n.line)
FROM staging s JOIN person n ON n.email = s.email
WHERE p.line = s.line AND p.detail = '' AND p.action IN ('create', 'update', 'unchanged')
    AND (s.first_name, s.last_name) IS DISTINCT FROM (n.first_name, n.last_name);
