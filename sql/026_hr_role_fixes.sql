-- 026: HR role fixes (2026-12-29). Idempotent; safe to run twice.
-- Backfill employees.department_id where NULL:
--  1) from a legacy free-text department column if the live DB has one
--     (employees.department), matching departments.name or code;
--  2) from the linked user account's department_id;
--  3) from job_title exactly matching a department name/code.
-- Rows that match nothing stay NULL for HR to fix in the UI (add/edit now
-- require a department, so no new NULL rows are created).

SET @has_dept_text := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employees'
    AND COLUMN_NAME = 'department'
);
SET @sql := IF(@has_dept_text > 0,
  'UPDATE employees e JOIN departments d
     ON LOWER(TRIM(e.department)) IN (LOWER(d.name), LOWER(d.code))
   SET e.department_id = d.id
   WHERE e.department_id IS NULL AND e.department IS NOT NULL AND TRIM(e.department) <> ''''',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE employees e
JOIN users u ON u.id = e.user_id
SET e.department_id = u.department_id
WHERE e.department_id IS NULL AND u.department_id IS NOT NULL;

UPDATE employees e
JOIN departments d
  ON LOWER(TRIM(e.job_title)) IN (LOWER(d.name), LOWER(d.code))
SET e.department_id = d.id
WHERE e.department_id IS NULL AND e.job_title IS NOT NULL AND TRIM(e.job_title) <> '';
