-- "The file is the source of truth": active enrolments it does not mention are suspended.
-- Suspension is reversible; nothing is deleted. A rejected row still counts as a mention,
-- and a file without a single valid row suspends nothing.
INSERT INTO removals
SELECT e.id, u.email, e.course_code, e.role
FROM enrolments e JOIN users u ON u.id = e.user_id
WHERE e.status = 'active'
    AND EXISTS (SELECT 1 FROM staging WHERE reason IS NULL)
    AND NOT EXISTS (SELECT 1 FROM staging s WHERE s.email = u.email AND s.course_code = e.course_code)
    AND NOT EXISTS (SELECT 1 FROM staging s WHERE s.email = u.email AND s.course_code IS NULL);
