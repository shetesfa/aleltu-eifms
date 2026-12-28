-- sql/024_hr_retest_fixes.sql
-- Dec 28 HR real-test fixes. Idempotent: safe to run twice.
-- ORDER: backup first, run this BEFORE/WITH the PHP deploy (writers guard
-- the loan column, so either order is safe; attendance enum must land for
-- half_day/late to save).

-- 1) Attendance status enum: live DB was never migrated (legacy 'leave',
--    no 'half_day'/'late'), so half-day marks failed / stored ''.
--    Expand first (keep legacy), normalize, then shrink to final set.
ALTER TABLE `attendance`
  MODIFY `status` ENUM('present','absent','leave','on_leave','half_day','late','')
  NOT NULL DEFAULT 'present';
UPDATE `attendance` SET `status` = 'on_leave' WHERE `status` = 'leave';
-- Repair corrupted '' rows that fall inside approved leave (sql/019 logic).
UPDATE `attendance` a
  JOIN `leave_requests` lr
    ON lr.employee_id = a.employee_id AND lr.status = 'approved'
   AND a.attendance_date BETWEEN lr.start_date AND lr.end_date
  SET a.`status` = 'on_leave'
  WHERE a.`status` = '';
-- Any remaining '' is unknown: treat as absent rather than dropping the row.
UPDATE `attendance` SET `status` = 'absent' WHERE `status` = '';
ALTER TABLE `attendance`
  MODIFY `status` ENUM('present','absent','on_leave','half_day','late')
  NOT NULL DEFAULT 'present';

-- 2) Payroll loan deduction: column display code always expected.
ALTER TABLE `fin_payslips`
  ADD COLUMN IF NOT EXISTS `loan_deduction` DECIMAL(12,2) NOT NULL DEFAULT 0.00
  AFTER `pension_employer`;
-- Backfill finalized slips from authoritative salary-deduction repayments
-- (notes carry the run id: 'Salary deduction, payroll run #N').
UPDATE `fin_payslips` p
  JOIN (
    SELECT employee_id,
           CAST(SUBSTRING_INDEX(notes, '#', -1) AS UNSIGNED) AS run_id,
           SUM(amount) AS total
    FROM `fin_staff_loan_repayments`
    WHERE repayment_source = 'salary_deduction' AND notes LIKE '%payroll run #%'
    GROUP BY employee_id, run_id
  ) r ON r.employee_id = p.employee_id AND r.run_id = p.payroll_run_id
  SET p.loan_deduction = r.total
  WHERE p.loan_deduction = 0;

-- 3) Leave balance: entitlement per employee (default 16, HR-editable on
--    the employee profile) + leave type (only 'annual' deducts balance).
ALTER TABLE `employees`
  ADD COLUMN IF NOT EXISTS `annual_leave_days` DECIMAL(5,1) NOT NULL DEFAULT 16.0;
ALTER TABLE `leave_requests`
  ADD COLUMN IF NOT EXISTS `leave_type` ENUM('annual','medical','other')
  NOT NULL DEFAULT 'annual';

-- 4) HR/dairy 500 safety: columns/tables pages assume (sql/014+015 era).
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `national_id` VARCHAR(50) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `blood_group` VARCHAR(10) DEFAULT 'O+';
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `amharic_name` VARCHAR(150) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `employment_type` ENUM('permanent','contract','daily','temporary') NOT NULL DEFAULT 'permanent';
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `emergency_contact` VARCHAR(150) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `emergency_contact_phone` VARCHAR(50) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `photo_path` VARCHAR(255) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `phone_alt` VARCHAR(20) DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `target_user_id` INT DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `target_role_id` INT DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `target_department_id` INT DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `link_url` VARCHAR(255) DEFAULT NULL;
CREATE TABLE IF NOT EXISTS `notification_reads` (
  `notification_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `read_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`notification_id`, `user_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `dept_material_requests` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `department_id` INT NOT NULL,
  `stock_item_id` INT NOT NULL,
  `custom_item_name` VARCHAR(150) DEFAULT NULL,
  `requested_quantity` DECIMAL(12,2) NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `issued_quantity` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `shortage_quantity` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `unit_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  `total_cost` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('pending','partially_issued','fulfilled','shortage_purchase_raised','sent_to_department','completed','rejected') NOT NULL DEFAULT 'pending',
  `purchase_request_id` INT DEFAULT NULL,
  `requested_by` INT NOT NULL,
  `fulfilled_by` INT DEFAULT NULL,
  `received_confirmed_at` DATETIME DEFAULT NULL,
  `received_confirmed_by` INT DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `department_id` (`department_id`),
  KEY `stock_item_id` (`stock_item_id`),
  KEY `requested_by` (`requested_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE `dept_material_requests`
  ADD COLUMN IF NOT EXISTS `unit_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000;
ALTER TABLE `dept_material_requests`
  ADD COLUMN IF NOT EXISTS `total_cost` DECIMAL(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `dept_material_requests`
  ADD COLUMN IF NOT EXISTS `custom_item_name` VARCHAR(150) DEFAULT NULL;
ALTER TABLE `dept_material_requests`
  ADD COLUMN IF NOT EXISTS `received_confirmed_at` DATETIME DEFAULT NULL;
ALTER TABLE `dept_material_requests`
  ADD COLUMN IF NOT EXISTS `received_confirmed_by` INT DEFAULT NULL;
