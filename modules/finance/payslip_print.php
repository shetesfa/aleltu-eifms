<?php
/**
 * Payslip Print View — clean printable layout
 * Accessible to: the employee themselves OR HR/Finance/GM
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_login();

if (empty($_GET['id']) || (int)$_GET['id'] <= 0) {
    http_response_code(400);
    die('<h2>400 Bad Request</h2><p>Payslip ID is required.</p>');
}

$slipId = (int)$_GET['id'];
$stmt = db()->prepare(
    // p.base_salary is the snapshot taken for this run; e.base_salary is
    // the employee's CURRENT salary and must not overwrite it (PDO keeps
    // the later duplicate column), so alias the snapshot explicitly.
    "SELECT p.*, p.base_salary AS slip_base_salary, e.user_id AS employee_user_id, e.full_name, e.employee_number, e.department_id, d.name AS department_name, e.job_title,
            r.period_start, r.period_end, r.status AS run_status,
            u.name AS approved_by_name
     FROM fin_payslips p
     JOIN employees e ON e.id = p.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     JOIN fin_payroll_runs r ON r.id = p.payroll_run_id
     LEFT JOIN users u ON u.id = r.processed_by
     WHERE p.id = ?"
);
$stmt->execute([$slipId]);
$slip = $stmt->fetch();

if (!$slip) {
    http_response_code(404);
    die('<h2>404 Not Found</h2><p>Payslip not found.</p>');
}

// Access control: super_admin / general_manager / finance_officer / hr_officer OR the payslip owner
$me = current_user();
$isOwner = !empty($slip['employee_user_id']) && (int)$slip['employee_user_id'] === (int)($me['id'] ?? 0);
$isFinanceOrMgmt = has_role(['super_admin', 'general_manager', 'finance_officer', 'hr_officer']);

if (!$isOwner && !$isFinanceOrMgmt) {
    http_response_code(403);
    die('<h2>403 Forbidden</h2><p>' . (current_locale() === 'am' ? 'ይህን የደመወዝ ወረቀት ለማየት ፈቃድ የለዎትም።' : 'You do not have permission to view this payslip.') . '</p>');
}

// The owner may only print a FINALIZED slip; draft figures are previews
// that can still change. SA/GM/finance/hr may print any status.
if ($isOwner && !$isFinanceOrMgmt && ($slip['run_status'] ?? '') !== 'finalized') {
    http_response_code(403);
    die('<h2>403 Forbidden</h2><p>' . (current_locale() === 'am' ? 'ይህ የደመወዝ ወረቀት ገና አልጸደቀም (Draft)፤ ከጸደቀ በኋላ ማተም ይችላሉ።' : 'This payslip is not finalized yet; you can print it once payroll is finalized.') . '</p>');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Payslip — <?= h($slip['full_name']) ?></title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Arial', sans-serif; font-size: 13px; color: #111; background: #fff; padding: 40px; }
.header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #2e7d32; padding-bottom: 16px; margin-bottom: 24px; }
.company-name { font-size: 20px; font-weight: bold; color: #2e7d32; }
.company-sub { font-size: 12px; color: #666; }
.payslip-title { font-size: 16px; font-weight: bold; text-align: right; }
.period-badge { background: #2e7d32; color: #fff; padding: 4px 10px; border-radius: 4px; font-size: 12px; display: inline-block; margin-top: 4px; }
.section { margin-bottom: 20px; }
.section h3 { font-size: 12px; text-transform: uppercase; color: #666; letter-spacing: 1px; margin-bottom: 8px; border-bottom: 1px solid #eee; padding-bottom: 4px; }
.grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
table { width: 100%; border-collapse: collapse; }
td, th { padding: 7px 10px; border-bottom: 1px solid #eee; text-align: left; }
th { background: #f5f5f5; font-weight: 600; font-size: 12px; }
.total-row td { font-weight: bold; background: #e8f5e9; }
.paid-row td { color: #1565c0; }
.remaining-row td { color: #b3261e; font-weight: bold; }
.footer { margin-top: 40px; display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; }
.sig-line { border-top: 1px solid #999; padding-top: 6px; text-align: center; font-size: 11px; color: #666; }
@media print {
    body { padding: 20px; }
    .no-print { display: none; }
    @page { margin: 1cm; }
}
</style>
</head>
<body>

<div class="no-print" style="margin-bottom:20px">
    <button onclick="window.print()" style="padding:8px 18px;background:#2e7d32;color:#fff;border:none;border-radius:4px;cursor:pointer;font-size:14px">🖨 <?= current_locale() === 'am' ? 'የደመወዝ ወረቀት አትም (Print)' : 'Print Payslip' ?></button>
    <a href="javascript:history.back()" style="margin-left:12px;color:#666">← <?= h(t('common.back', 'Back')) ?></a>
</div>

<div class="header">
    <div>
        <div class="company-name">🐄 <?= h(t('company.name')) ?></div>
        <div class="company-sub"><?= h(t('company.tagline')) ?></div>
        <div class="company-sub"><?= current_locale() === 'am' ? 'አለልቱ፣ ኢትዮጵያ' : 'Aleltu, Ethiopia' ?></div>
    </div>
    <div>
        <div class="payslip-title"><?= current_locale() === 'am' ? 'የደመወዝ ክፍያ ማረጋገጫ ወረቀት' : 'PAYSLIP' ?></div>
        <div class="period-badge"><?= h("{$slip['period_start']} → {$slip['period_end']}") ?></div>
        <div style="font-size:11px;color:#666;margin-top:4px"><?= current_locale() === 'am' ? 'ሰነድ ቁጥር #' : 'Slip #' ?><?= h($slipId) ?></div>
    </div>
</div>

<div class="grid-2">
    <div class="section">
        <h3><?= current_locale() === 'am' ? 'የሰራተኛው መረጃ' : 'Employee Details' ?></h3>
        <table>
            <tr><td><strong><?= h(t('emp.full_name', 'Name')) ?></strong></td><td><?= h($slip['full_name']) ?></td></tr>
            <tr><td><strong><?= current_locale() === 'am' ? 'የሰራተኛ መለያ #' : 'Employee No.' ?></strong></td><td><?= h($slip['employee_number']) ?></td></tr>
            <tr><td><strong><?= h(t('emp.dept', 'Department')) ?></strong></td><td><?= h($slip['department_name'] ?: ($slip['department_id'] ? 'Dept #'.$slip['department_id'] : '—')) ?></td></tr>
            <tr><td><strong><?= h(t('emp.position', 'Position')) ?></strong></td><td><?= h($slip['job_title'] ?: '—') ?></td></tr>
        </table>
    </div>
    <div class="section">
        <h3><?= current_locale() === 'am' ? 'የክፍያው ጊዜ' : 'Pay Period' ?></h3>
        <table>
            <tr><td><strong><?= h(t('common.from', 'From')) ?></strong></td><td><?= h($slip['period_start']) ?></td></tr>
            <tr><td><strong><?= h(t('common.to', 'To')) ?></strong></td><td><?= h($slip['period_end']) ?></td></tr>
            <tr><td><strong><?= current_locale() === 'am' ? 'የክፍያው ሁኔታ' : 'Payroll Status' ?></strong></td><td><?= h($slip['run_status'] === 'finalized' ? (current_locale() === 'am' ? 'የጸደቀ' : 'Finalized') : ucfirst($slip['run_status'])) ?></td></tr>
            <tr><td><strong><?= current_locale() === 'am' ? 'ያጸደቀው ኃላፊ' : 'Approved By' ?></strong></td><td><?= h($slip['approved_by_name'] ?: '—') ?></td></tr>
        </table>
    </div>
</div>

<div class="section">
    <h3><?= current_locale() === 'am' ? 'ገቢ እና ተቀናሽ ዝርዝር' : 'Earnings & Deductions' ?></h3>
    <table>
        <thead><tr><th><?= current_locale() === 'am' ? 'ዝርዝር መግለጫ' : 'Description' ?></th><th style="text-align:right"><?= current_locale() === 'am' ? 'መጠን (ብር)' : 'Amount (ETB)' ?></th></tr></thead>
        <tbody>
            <tr><td><?= h(t('payroll.base_salary', 'Base Monthly Salary')) ?></td><td style="text-align:right"><?= number_format($slip['slip_base_salary'] ?? 0, 2) ?></td></tr>
            <?php $earnedBasic = (float)($slip['gross_pay'] ?? 0) - (float)($slip['allowances'] ?? 0); if (abs($earnedBasic - (float)($slip['slip_base_salary'] ?? 0)) > 0.01): ?>
            <tr><td><?= current_locale() === 'am' ? 'በተቀጠሩበት ቀን/መገኘት የተሰላ መሰረታዊ ደመወዝ' : 'Earned Basic (prorated by hire date / attendance)' ?></td><td style="text-align:right"><?= number_format($earnedBasic, 2) ?></td></tr>
            <?php endif; ?>
            <tr><td><?= h(t('payroll.daily_rate', 'Daily Rate')) ?></td><td style="text-align:right"><?= number_format($slip['daily_rate'] ?? 0, 2) ?></td></tr>
            <tr><td><?= current_locale() === 'am' ? 'የተሰላበት የስራ/የፈቃድ ቀናት' : 'Days Present / Worked' ?></td><td style="text-align:right"><?= (float)$slip['days_present'] ?> <?= current_locale() === 'am' ? 'ቀናት' : 'day(s)' ?></td></tr>
            <?php if (!empty($slip['allowances']) && (float)$slip['allowances'] > 0): ?>
            <tr><td><?= current_locale() === 'am' ? 'ተጨማሪ ቦነስ / አበል' : 'Bonuses / Allowances' ?></td><td style="text-align:right">+<?= number_format($slip['allowances'] ?? 0, 2) ?></td></tr>
            <?php endif; ?>
            <tr><td><strong><?= current_locale() === 'am' ? 'ጠቅላላ ገቢ (Gross Pay)' : 'Gross Pay' ?></strong></td><td style="text-align:right"><strong><?= number_format($slip['gross_pay'] ?? 0, 2) ?></strong></td></tr>
            
            <!-- Deductions breakdown -->
            <tr><td style="color:#b3261e;padding-left:14px">• <?= current_locale() === 'am' ? 'የሰራተኛ የጡረታ መዋጮ (7% - አዋጅ 715/2003)' : 'Employee Pension (7%)' ?></td><td style="text-align:right;color:#b3261e">-<?= number_format($slip['pension_employee'] ?? 0, 2) ?></td></tr>
            <tr><td style="color:#b3261e;padding-left:14px">• <?= current_locale() === 'am' ? 'የስራ ግብር (Income Tax - አዋጅ 979/2008)' : 'Employment Income Tax (Proc. 979/2016)' ?></td><td style="text-align:right;color:#b3261e">-<?= number_format($slip['tax_amount'] ?? 0, 2) ?></td></tr>
            <?php $loanDed = (float)($slip['loan_deduction'] ?? 0); if ($loanDed > 0.01): ?>
            <tr><td style="color:#b3261e;padding-left:14px">• <?= current_locale() === 'am' ? 'የሰራተኛ ብድር / ቅድመ ክፍያ ተቀናሽ' : 'Staff Loan / Advance Deduction' ?></td><td style="text-align:right;color:#b3261e">-<?= number_format($loanDed, 2) ?></td></tr>
            <?php endif; ?>
            <?php
            $otherDed = (float)($slip['deductions'] ?? 0) - ((float)($slip['pension_employee'] ?? 0) + (float)($slip['tax_amount'] ?? 0) + $loanDed);
            if ($otherDed > 0.01):
            ?>
            <tr><td style="color:#b3261e;padding-left:14px">• <?= current_locale() === 'am' ? 'ሌሎች ተቀናሾች' : 'Other Deductions' ?></td><td style="text-align:right;color:#b3261e">-<?= number_format($otherDed, 2) ?></td></tr>
            <?php endif; ?>
            
            <tr class="total-row"><td><?= h(t('payroll.net_pay', 'NET PAY')) ?></td><td style="text-align:right"><?= number_format($slip['net_pay'], 2) ?> <?= h(t('common.etb', 'ETB')) ?></td></tr>
            <tr class="paid-row"><td><?= h(t('payroll.total_paid', 'Total Paid')) ?></td><td style="text-align:right"><?= number_format($slip['total_paid'], 2) ?> <?= h(t('common.etb', 'ETB')) ?></td></tr>
            <?php $rem = (float)$slip['net_pay'] - (float)$slip['total_paid']; ?>
            <?php if ($rem > 0): ?>
            <tr class="remaining-row"><td><?= h(t('payroll.remaining', 'Remaining Balance')) ?></td><td style="text-align:right"><?= number_format($rem, 2) ?> <?= h(t('common.etb', 'ETB')) ?></td></tr>
            <?php else: ?>
            <tr><td style="color:#2e7d32;font-weight:bold">✅ <?= current_locale() === 'am' ? 'ሙሉ በሙሉ ተከፍሏል' : 'Fully Paid' ?></td><td></td></tr>
            <?php endif; ?>
            
            <!-- Employer Pension Note -->
            <?php if (!empty($slip['pension_employer']) && (float)$slip['pension_employer'] > 0): ?>
            <tr style="background:#f9f9f9;font-size:11px;color:#555">
                <td>ℹ️ <?= current_locale() === 'am' ? 'የአሰሪው የጡረታ መዋጮ (11% - በድርጅቱ የሚሸፈን)' : 'Employer Pension Contribution (11%)' ?></td>
                <td style="text-align:right"><?= number_format($slip['pension_employer'], 2) ?> ETB</td>
            </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<div class="footer">
    <div class="sig-line"><?= current_locale() === 'am' ? 'የሰራተኛው ፊርማ' : 'Employee Signature' ?></div>
    <div class="sig-line"><?= current_locale() === 'am' ? 'የሰው ኃይል አስተዳደር (HR)' : 'HR Officer' ?></div>
    <div class="sig-line"><?= current_locale() === 'am' ? 'የፋይናንስ ኃላፊ / ፈቃጅ' : 'Finance Officer / Authorised' ?></div>
</div>

<div style="margin-top:30px;font-size:10px;color:#999;text-align:center">
    <?= current_locale() === 'am' ? 'በተክሉ ጌታቸው የከብት እርባታ እና የወተት ተዋጽኦ ማቀነባበሪያ ድርጅት ስርዓት የተዘጋጀ' : 'Generated by Teklu Getachew Dairy Farm System' ?> &bull; <?= date('d M Y, H:i') ?> &bull; <?= current_locale() === 'am' ? 'ይህ ሰነድ በኮምፒውተር የወጣ ህጋዊ የደመወዝ ሰነድ ነው።' : 'This is a system-generated document.' ?>
</div>

</body>
</html>
