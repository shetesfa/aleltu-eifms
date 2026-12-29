-- Pension/tax remittance tracking: statutory money withheld at finalize
-- must be payable until actually sent to pension agency / tax authority.
CREATE TABLE IF NOT EXISTS fin_payroll_remittances (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id INT NOT NULL,
    remittance_type ENUM('pension','tax') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    bank_account_id INT NULL,
    payment_date DATE NOT NULL,
    notes VARCHAR(255) NULL,
    recorded_by INT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_remit_run_type (payroll_run_id, remittance_type),
    FOREIGN KEY (payroll_run_id) REFERENCES fin_payroll_runs(id) ON DELETE CASCADE,
    FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;
