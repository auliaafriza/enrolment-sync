INSERT INTO users (email, first_name, last_name, name_source_updated_at)
SELECT n.email, n.first_name, n.last_name, n.source_updated_at
FROM person n WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.email = n.email);

UPDATE users u SET first_name = n.first_name, last_name = n.last_name,
    name_source_updated_at = n.source_updated_at
FROM person n
WHERE u.email = n.email AND n.source_updated_at >= u.name_source_updated_at
    AND (n.first_name, n.last_name, n.source_updated_at)
        IS DISTINCT FROM (u.first_name, u.last_name, u.name_source_updated_at);

INSERT INTO enrolments (user_id, course_code, role, starts_at, ends_at, status, source_updated_at)
SELECT u.id, s.course_code, s.role, s.starts_at, s.ends_at, s.status, s.source_updated_at
FROM plan p JOIN staging s USING (line) JOIN users u ON u.email = s.email
WHERE p.action = 'create';

UPDATE enrolments e SET role = s.role, starts_at = s.starts_at, ends_at = s.ends_at,
    status = s.status, source_updated_at = s.source_updated_at
FROM plan p JOIN staging s USING (line) JOIN users u ON u.email = s.email
WHERE p.action = 'update' AND e.user_id = u.id AND e.course_code = s.course_code
    -- A name-only change must not move an enrolment backwards.
    AND s.source_updated_at >= e.source_updated_at;

UPDATE enrolments e SET status = 'suspended' FROM removals r WHERE e.id = r.id;
