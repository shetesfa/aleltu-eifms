-- ============================================================================
-- Aleltu EIFMS — Comprehensive Audit Fix Migration (2026-12-15)
-- 1. Backfills missing employee records for existing active non-super_admin
--    users so workers appear in HR Directory, Attendance & Self-Service.
-- 2a. Repairs legacy attendance rows with empty/NULL status during approved leave.
-- 2b. Backfills missing attendance rows (status = 'on_leave') for every day of
--     every approved leave_request using a MySQL 8 recursive CTE.
-- 3. Syncs employees.status = 'on_leave' for currently active approved leaves.
-- 4. Resets employees.status = 'active' when an approved leave has ended.
-- Safe to run multiple times (idempotent). Target: MySQL 8.
-- ============================================================================

-- 1) Auto-create missing employee profiles for active non-super_admin users
INSERT INTO employees (user_id, department_id, employee_number, full_name, job_title, employment_type, hire_date, status)
SELECT
    u.id,
    u.department_id,
    CONCAT('EMP-U', LPAD(u.id, 4, '0')),
    u.name,
    REPLACE(r.name, '_', ' '),
    'permanent',
    DATE(u.created_at),
    'active'
FROM users u
JOIN roles r ON r.id = u.role_id
LEFT JOIN employees e ON e.user_id = u.id
WHERE e.id IS NULL
  AND u.is_active = 1
  AND r.name <> 'super_admin'
  AND NOT EXISTS (
      SELECT 1 FROM employees e2 WHERE e2.employee_number = CONCAT('EMP-U', LPAD(u.id, 4, '0'))
  );

-- 2a) Fix any corrupted empty attendance status rows caused by legacy 'leave' ENUM bug
UPDATE attendance a
JOIN leave_requests lr
  ON lr.employee_id = a.employee_id
 AND lr.status = 'approved'
 AND a.attendance_date BETWEEN lr.start_date AND lr.end_date
SET a.status = 'on_leave'
WHERE a.status = '' OR a.status IS NULL;

-- 2b) Backfill missing attendance rows for every day of every approved leave_request.
-- Uses a digit-series day generator (0..999) instead of a recursive CTE so the
-- statement parses identically on MySQL 8 and MariaDB 10.11.
INSERT INTO attendance (employee_id, attendance_date, status, notes, recorded_by)
SELECT
    ld.employee_id,
    ld.att_date,
    'on_leave',
    LEFT(CONCAT('Approved leave: ', COALESCE(ld.reason, '')), 255),
    1
FROM (
    SELECT
        lr.employee_id,
        DATE_ADD(lr.start_date, INTERVAL n.n DAY) AS att_date,
        MIN(lr.reason) AS reason
    FROM leave_requests lr
    JOIN (
        SELECT a.a + b.a * 10 + c.a * 100 AS n
        FROM (SELECT 0 AS a UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
              UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) a
        CROSS JOIN (SELECT 0 AS a UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
              UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) b
        CROSS JOIN (SELECT 0 AS a UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
              UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) c
    ) n ON DATE_ADD(lr.start_date, INTERVAL n.n DAY) <= lr.end_date
    WHERE lr.status = 'approved'
      AND lr.start_date IS NOT NULL
      AND lr.end_date IS NOT NULL
      AND lr.start_date <= lr.end_date
    GROUP BY lr.employee_id, DATE_ADD(lr.start_date, INTERVAL n.n DAY)
) ld
WHERE NOT EXISTS (
    SELECT 1
    FROM attendance a
    WHERE a.employee_id = ld.employee_id
      AND a.attendance_date = ld.att_date
);

-- 3) Sync employees.status = 'on_leave' for employees currently on approved leave today
UPDATE employees e
JOIN leave_requests lr
  ON lr.employee_id = e.id
 AND lr.status = 'approved'
 AND CURDATE() BETWEEN lr.start_date AND lr.end_date
SET e.status = 'on_leave'
WHERE e.status = 'active';

-- 4) Reset employees.status back to 'active' when no approved leave covers today
UPDATE employees e
SET e.status = 'active'
WHERE e.status = 'on_leave'
  AND NOT EXISTS (
      SELECT 1
      FROM leave_requests lr
      WHERE lr.employee_id = e.id
        AND lr.status = 'approved'
        AND CURDATE() BETWEEN lr.start_date AND lr.end_date
  );
