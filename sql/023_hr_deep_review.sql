-- ============================================================================
-- 023_hr_deep_review.sql  (2026-12-28 HR deep-review fixes, slice 1)
-- Idempotent: safe to run twice. Take a DB backup first.
-- Run BEFORE/with deploying the matching PHP:
--   * employees.status gains 'inactive' (auth/login already check for it,
--     but the enum never allowed storing it).
--   * employees.termination_date lets payroll pay a terminated employee
--     for the part of the period they worked (payroll code adapts if this
--     column is missing, so order is not fatal).
--   * employees.verify_token backs ID-card verification links.
--   * UNIQUE(user_id) / UNIQUE(national_id) are added only when no
--     duplicates exist; if duplicates are present the step is skipped
--     with a note instead of failing the whole migration — clean the
--     duplicates and re-run this file.
--   * Permission revokes/seeds run only when the RBAC tables exist.
-- ============================================================================

-- 1. Employee status: allow 'inactive' alongside active/on_leave/terminated.
ALTER TABLE employees MODIFY COLUMN status
  ENUM('active','on_leave','inactive','terminated') NOT NULL DEFAULT 'active';

-- 2. Termination date for final-pay proration (NULL = not terminated, or
--    legacy terminated row whose date was never recorded).
ALTER TABLE employees ADD COLUMN IF NOT EXISTS termination_date DATE NULL;

-- 3. ID-card verification token.
ALTER TABLE employees ADD COLUMN IF NOT EXISTS verify_token VARCHAR(64) NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uniq_employees_verify_token ON employees (verify_token);

-- 4. One employee record per user account (guarded: index absent + no dups).
SET @has_idx = (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employees'
    AND INDEX_NAME = 'uniq_employees_user_id'
);
SET @dup_count = (
  SELECT COUNT(*) FROM (
    SELECT user_id FROM employees
    WHERE user_id IS NOT NULL
    GROUP BY user_id HAVING COUNT(*) > 1
  ) d
);
SET @sql = IF(@has_idx = 0 AND @dup_count = 0,
  'ALTER TABLE employees ADD UNIQUE KEY uniq_employees_user_id (user_id)',
  'SELECT ''SKIP uniq_employees_user_id: index exists or duplicate user_id rows present - clean duplicates and re-run 023'' AS note');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. One employee record per national ID (guarded the same way; multiple
--    NULLs stay allowed, as a unique index permits).
SET @has_idx = (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employees'
    AND INDEX_NAME = 'uniq_employees_national_id'
);
SET @dup_count = (
  SELECT COUNT(*) FROM (
    SELECT national_id FROM employees
    WHERE national_id IS NOT NULL AND national_id <> ''
    GROUP BY national_id HAVING COUNT(*) > 1
  ) d
);
SET @sql = IF(@has_idx = 0 AND @dup_count = 0,
  'ALTER TABLE employees ADD UNIQUE KEY uniq_employees_national_id (national_id)',
  'SELECT ''SKIP uniq_employees_national_id: index exists or duplicate national_id rows present - clean duplicates and re-run 023'' AS note');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6. RBAC fixes (only when roles/permissions/role_permissions all exist).
SET @has_rbac = (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME IN ('roles', 'permissions', 'role_permissions')
);

-- 6a. field_worker must not mark attendance (HR-only action).
SET @sql = IF(@has_rbac = 3,
  'DELETE rp FROM role_permissions rp
     JOIN roles r ON r.id = rp.role_id
     JOIN permissions p ON p.id = rp.permission_id
    WHERE r.name = ''field_worker''
      AND p.module = ''attendance'' AND p.action_code = ''create''',
  'SELECT ''SKIP attendance.create revoke: RBAC tables missing'' AS note');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6b. Employee directory is HR-only: revoke employees.view from every role
--     except super_admin / general_manager / hr_officer (finance, dairy,
--     poultry, fish, feed, vet, warehouse, distribution, field_worker...).
SET @sql = IF(@has_rbac = 3,
  'DELETE rp FROM role_permissions rp
     JOIN roles r ON r.id = rp.role_id
     JOIN permissions p ON p.id = rp.permission_id
    WHERE p.module = ''employees'' AND p.action_code = ''view''
      AND r.name NOT IN (''super_admin'', ''general_manager'', ''hr_officer'')',
  'SELECT ''SKIP employees.view revoke: RBAC tables missing'' AS note');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6c. Seed employees.approve (leave approval checks it) ...
SET @sql = IF(@has_rbac = 3,
  'INSERT INTO permissions (module, action_code, description)
   SELECT ''employees'', ''approve'', ''Approve leave requests''
   WHERE NOT EXISTS (
     SELECT 1 FROM permissions WHERE module = ''employees'' AND action_code = ''approve''
   )',
  'SELECT ''SKIP employees.approve seed: RBAC tables missing'' AS note');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6d. ... and grant it to hr_officer (super_admin/general_manager already
--     bypass permission checks in has_permission()).
SET @sql = IF(@has_rbac = 3,
  'INSERT IGNORE INTO role_permissions (role_id, permission_id)
   SELECT r.id, p.id
   FROM roles r
   JOIN permissions p ON p.module = ''employees'' AND p.action_code = ''approve''
   WHERE r.name = ''hr_officer''',
  'SELECT ''SKIP employees.approve grant: RBAC tables missing'' AS note');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'Migration 023 (HR deep review) complete.' AS result;
