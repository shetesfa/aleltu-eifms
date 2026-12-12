-- Aleltu eIFMS 017: finance controls tables (bank debts, employee contracts,
-- staff loans). These tables are used by modules/finance/bank_debts.php,
-- contracts.php, staff_loans.php, modules/employees/clearance.php and the
-- overdue-debt badge in includes/header.php, but no earlier migration
-- created them, so those pages (and, via header.php, every page for
-- super_admin/general_manager/finance_officer) failed on a fresh install.
-- Run after 016. Idempotent: safe to re-run.

CREATE TABLE IF NOT EXISTS fin_bank_debts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    bank_name VARCHAR(150) NOT NULL,
    debt_number VARCHAR(100) NOT NULL,
    principal_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    remaining_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    interest_rate DECIMAL(8,4) NOT NULL DEFAULT 0,
    due_date DATE NULL,
    status ENUM('active','paid') NOT NULL DEFAULT 'active',
    notes TEXT NULL,
    bank_account_id INT NULL,
    paid_at DATETIME NULL,
    paid_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fin_bank_debts_status_due (status, due_date),
    FOREIGN KEY (bank_account_id) REFERENCES fin_bank_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY (paid_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fin_bank_debt_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    debt_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    payment_date DATE NULL,
    bank_account_id INT NULL,
    reference_no VARCHAR(100) NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fin_bank_debt_payments_debt (debt_id),
    FOREIGN KEY (debt_id) REFERENCES fin_bank_debts(id),
    FOREIGN KEY (bank_account_id) REFERENCES fin_bank_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fin_employee_contracts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    contract_title VARCHAR(200) NOT NULL,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    start_date DATE NULL,
    end_date DATE NULL,
    description TEXT NULL,
    status ENUM('active','completed','cancelled') NOT NULL DEFAULT 'active',
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fin_employee_contracts_employee (employee_id),
    FOREIGN KEY (employee_id) REFERENCES employees(id),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fin_contract_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    contract_id INT NOT NULL,
    employee_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    payment_date DATE NULL,
    bank_account_id INT NULL,
    payment_method VARCHAR(50) NULL,
    notes TEXT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'approved',
    approved_by INT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fin_contract_payments_contract (contract_id),
    FOREIGN KEY (contract_id) REFERENCES fin_employee_contracts(id),
    FOREIGN KEY (employee_id) REFERENCES employees(id),
    FOREIGN KEY (bank_account_id) REFERENCES fin_bank_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fin_staff_loans (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    loan_type VARCHAR(50) NOT NULL DEFAULT 'salary_advance',
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    remaining_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    issue_date DATE NULL,
    monthly_deduction DECIMAL(14,2) NOT NULL DEFAULT 0,
    reason TEXT NULL,
    status ENUM('active','fully_paid') NOT NULL DEFAULT 'active',
    bank_account_id INT NULL,
    approved_by INT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fin_staff_loans_employee_status (employee_id, status),
    FOREIGN KEY (employee_id) REFERENCES employees(id),
    FOREIGN KEY (bank_account_id) REFERENCES fin_bank_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fin_staff_loan_repayments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    loan_id INT NOT NULL,
    employee_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    payment_date DATE NULL,
    repayment_source VARCHAR(50) NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fin_staff_loan_repayments_loan (loan_id),
    FOREIGN KEY (loan_id) REFERENCES fin_staff_loans(id),
    FOREIGN KEY (employee_id) REFERENCES employees(id),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;
