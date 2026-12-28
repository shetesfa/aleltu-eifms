<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['general_manager', 'hr_officer', 'finance_officer', 'super_admin']);

$empId = (int)($_GET['id'] ?? 0);
if ($empId <= 0) {
    flash('ትክክለኛ የሰራተኛ መለያ አልተመረጠም።', 'error');
    header('Location: ' . BASE_URL . '/modules/employees/list.php');
    exit;
}

$emp = db()->query("
    SELECT e.*, d.name AS department_name 
    FROM employees e 
    LEFT JOIN departments d ON d.id = e.department_id 
    WHERE e.id = {$empId}
")->fetch();

if (!$emp) {
    flash('የሰራተኛው መረጃ አልተገኘም።', 'error');
    header('Location: ' . BASE_URL . '/modules/employees/list.php');
    exit;
}

// Fetch all payslip and salary records
$payslips = db()->query("
    SELECT p.*, r.period_start, r.period_end, r.status AS run_status
    FROM fin_payslips p
    JOIN fin_payroll_runs r ON r.id = p.payroll_run_id
    WHERE p.employee_id = {$empId}
    ORDER BY r.period_end DESC
")->fetchAll();

// Totals count FINALIZED slips only — draft runs are previews whose
// figures can still change and must never become a clearance debt.
$finalizedPayslips = array_values(array_filter($payslips, fn($ps) => ($ps['run_status'] ?? '') === 'finalized'));

$totalBaseSalaryPaid = 0;
$totalAllowancesPaid = 0;
$totalDeductionsPaid = 0;
$totalNetSalaryEarned = 0;
$totalDirectPaid     = 0;
$unpaidSalaryOwed    = 0;

foreach ($finalizedPayslips as $ps) {
    $totalBaseSalaryPaid += (float)$ps['base_salary'];
    $totalAllowancesPaid += (float)$ps['allowances'];
    $totalDeductionsPaid += (float)$ps['deductions'];
    $totalNetSalaryEarned += (float)$ps['net_pay'];
    $totalDirectPaid     += (float)$ps['total_paid'];
    // Per-slip clamp: an overpaid slip must not hide another slip's debt.
    $unpaidSalaryOwed    += max(0.0, round((float)$ps['net_pay'] - (float)$ps['total_paid'], 2));
}
$unpaidSalaryOwed = round($unpaidSalaryOwed, 2);

// Handle Settlement Payments directly from Clearance page
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (isset($_POST['pay_all_pending_salary'])) {
            require_role(['super_admin', 'general_manager', 'finance_officer']);
            $bankAccId = (int)($_POST['bank_account_id'] ?? 0);
            $accName = 'Cash';
            if ($bankAccId > 0) {
                $accStmt = db()->prepare("SELECT bank_name FROM fin_bank_accounts WHERE id = ?");
                $accStmt->execute([$bankAccId]);
                $acc = $accStmt->fetch();
                if ($acc) $accName = $acc['bank_name'];
            }

            // Net settlement: outstanding staff-loan debt is offset against
            // the salary owed first; only the rest leaves as cash. Draft
            // slips are never paid. Everything in one transaction —
            // payroll_record_payment() joins an open transaction.
            db()->beginTransaction();
            try {
                $slipStmt = db()->prepare(
                    "SELECT p.id, p.net_pay, p.total_paid
                     FROM fin_payslips p
                     JOIN fin_payroll_runs r ON r.id = p.payroll_run_id
                     WHERE p.employee_id = ? AND r.status = 'finalized'
                     ORDER BY r.period_end ASC, p.id ASC
                     FOR UPDATE"
                );
                $slipStmt->execute([$empId]);
                $dueSlips = [];
                $owed = 0.0;
                foreach ($slipStmt->fetchAll() as $ps) {
                    $rem = max(0.0, round((float)$ps['net_pay'] - (float)$ps['total_paid'], 2));
                    if ($rem > 0.01) {
                        $dueSlips[] = ['id' => (int)$ps['id'], 'rem' => $rem];
                        $owed = round($owed + $rem, 2);
                    }
                }

                $loanStmt = db()->prepare(
                    "SELECT id, remaining_amount FROM fin_staff_loans
                     WHERE employee_id = ? AND status = 'active' AND remaining_amount > 0
                     ORDER BY issue_date ASC, id ASC
                     FOR UPDATE"
                );
                $loanStmt->execute([$empId]);
                $activeLoans = $loanStmt->fetchAll();
                $debt = 0.0;
                foreach ($activeLoans as $al) {
                    $debt = round($debt + max(0.0, (float)$al['remaining_amount']), 2);
                }

                if ($owed <= 0.01) {
                    db()->rollBack();
                    flash(current_locale() === 'am' ? 'የጸደቀ (Finalized) ያልተከፈለ ቀሪ ደመወዝ አልተገኘም።' : 'No unpaid finalized payslips to settle.', 'error');
                    header("Location: " . BASE_URL . "/modules/employees/clearance.php?id={$empId}");
                    exit;
                }

                $offset = round(min($owed, $debt), 2);
                $cash   = round($owed - $offset, 2);

                // 1) Record the offset as loan repayment(s), oldest loan first.
                $offsetLeft = $offset;
                foreach ($activeLoans as $al) {
                    if ($offsetLeft <= 0) break;
                    $take = round(min($offsetLeft, max(0.0, (float)$al['remaining_amount'])), 2);
                    if ($take <= 0) continue;
                    db()->prepare(
                        "INSERT INTO fin_staff_loan_repayments (loan_id, employee_id, amount, payment_date, repayment_source, notes, created_by, created_at)
                         VALUES (?, ?, ?, CURDATE(), 'clearance_settlement', ?, ?, NOW())"
                    )->execute([(int)$al['id'], $empId, $take, 'የስራ መልቀቂያ ክሊራንስ ማወራረጃ (ከደመወዝ ተቆርጧል)', current_user()['id']]);
                    $newRem = round(max(0.0, (float)$al['remaining_amount'] - $take), 2);
                    db()->prepare("UPDATE fin_staff_loans SET remaining_amount = ?, status = ? WHERE id = ?")
                        ->execute([$newRem, $newRem <= 0.01 ? 'fully_paid' : 'active', (int)$al['id']]);
                    $offsetLeft = round($offsetLeft - $take, 2);
                }

                // 2) Settle each slip: offset part marked paid as a loan
                //    offset (no cash leaves), cash part via the normal
                //    payroll payment (books the bank/cash outflow).
                $offsetLeft = $offset;
                foreach ($dueSlips as $ds) {
                    $offsetPart = round(max(0.0, min($ds['rem'], $offsetLeft)), 2);
                    $cashPart   = round($ds['rem'] - $offsetPart, 2);
                    // payroll_record_payment() refuses a remaining balance
                    // of 0.01 as "already fully paid" — fold cash dust
                    // into the offset so the slip still settles fully.
                    if ($cashPart <= 0.01) {
                        $offsetPart = $ds['rem'];
                        $cashPart   = 0.0;
                    }
                    if ($offsetPart > 0) {
                        db()->prepare(
                            "INSERT INTO fin_payroll_payments (payslip_id, amount_paid, payment_date, payment_method, notes, recorded_by)
                             VALUES (?, ?, CURDATE(), 'loan_offset', ?, ?)"
                        )->execute([$ds['id'], $offsetPart, 'የብድር ዕዳ ማወራረጃ (Loan offset at clearance)', current_user()['id']]);
                        db()->prepare(
                            "UPDATE fin_payslips
                             SET total_paid = ROUND(total_paid + ?, 2),
                                 remaining_balance = ?
                             WHERE id = ?"
                        )->execute([$offsetPart, round($ds['rem'] - $offsetPart, 2), $ds['id']]);
                        $offsetLeft = round($offsetLeft - $offsetPart, 2);
                    }
                    if ($cashPart > 0.01) {
                        payroll_record_payment($ds['id'], $cashPart, $accName, "የስራ መልቀቂያ ሙሉ ቀሪ ደመወዝ ማወራረጃ", current_user()['id'], $bankAccId);
                    }
                }

                db()->commit();
            } catch (Throwable $txErr) {
                if (db()->inTransaction()) db()->rollBack();
                throw $txErr;
            }

            log_activity('finance', 'pay', 'employees', $empId, "Clearance settlement: owed {$owed} ETB = cash {$cash} + loan offset {$offset}");
            flash(current_locale() === 'am'
                ? "✓ ክሊራንሱ ተጠናቋል፦ ጠቅላላ ቀሪ ደመወዝ " . number_format($owed, 2) . " ETB — በጥሬ ገንዘብ/ባንክ " . number_format($cash, 2) . " ETB ተከፍሏል፣ የብድር ዕዳ ማወራረጃ " . number_format($offset, 2) . " ETB ተቆርጧል።"
                : "Clearance settled: owed " . number_format($owed, 2) . " ETB = cash " . number_format($cash, 2) . " ETB paid + loan offset " . number_format($offset, 2) . " ETB.");
            header("Location: " . BASE_URL . "/modules/employees/clearance.php?id={$empId}");
            exit;
        }
    } catch (Throwable $e) {
        flash('ስህተት፦ ' . $e->getMessage(), 'error');
    }
}

// Fetch all contract records for this employee
$contracts = db()->query("
    SELECT c.*, 
           COALESCE(SUM(p.amount), 0) AS total_paid
    FROM fin_employee_contracts c
    LEFT JOIN fin_contract_payments p ON p.contract_id = c.id
    WHERE c.employee_id = {$empId}
    GROUP BY c.id
    ORDER BY c.id DESC
")->fetchAll();

// Only live contracts can still owe money; completed/cancelled ones are
// closed even if their paid total never reached the contract value.
$unpaidContractOwed = 0;
foreach ($contracts as $c) {
    if (in_array($c['status'] ?? '', ['completed', 'cancelled'], true)) {
        continue;
    }
    $unpaidContractOwed += max(0.0, round((float)$c['total_amount'] - (float)$c['total_paid'], 2));
}
$unpaidContractOwed = round($unpaidContractOwed, 2);

// Check official staff loans & advances from fin_staff_loans
$officialLoansStmt = db()->prepare("
    SELECT * FROM fin_staff_loans 
    WHERE employee_id = ? AND status = 'active'
    ORDER BY issue_date DESC
");
$officialLoansStmt->execute([$empId]);
$officialLoans = $officialLoansStmt->fetchAll();

$totalOfficialDebt = 0;
foreach ($officialLoans as $ol) {
    $totalOfficialDebt += (float)$ol['remaining_amount'];
}

// Debt is the official loan ledger ONLY. The fin_expenses mirror rows
// written when a loan is issued are an audit copy of the same money —
// summing them here (by name LIKE) double-counted every loan and could
// pin another employee's expense on this one.
$totalEmployeeDebt = round($totalOfficialDebt, 2);

// Fetch operational expenses where this employee was recipient for company work (e.g., fuel, supplies, feed)
$workExpensesStmt = db()->prepare("
    SELECT * FROM fin_expenses 
    WHERE (recipient_name LIKE ? OR description LIKE ?) 
      AND NOT (category LIKE '%ብድር%' OR category LIKE '%ቅድመ%' OR category LIKE '%loan%' OR category LIKE '%advance%')
      AND status = 'approved'
    ORDER BY expense_date DESC LIMIT 10
");
$workExpensesStmt->execute(['%' . $emp['full_name'] . '%', '%' . $emp['full_name'] . '%']);
$workExpenses = $workExpensesStmt->fetchAll();

$totalWorkExpenses = 0;
foreach ($workExpenses as $we) {
    $totalWorkExpenses += (float)$we['amount'];
}

// Net settlement preview: debt offsets salary owed, rest is cash.
$settlementOffset = round(min($unpaidSalaryOwed, $totalEmployeeDebt), 2);
$settlementCash   = round($unpaidSalaryOwed - $settlementOffset, 2);

// Clearance calculations
$employeeIsDebtFree = ($totalEmployeeDebt == 0);
$companyIsSettled   = ($unpaidSalaryOwed <= 0.01 && $unpaidContractOwed <= 0.01);
$is100PercentClear  = ($employeeIsDebtFree && $companyIsSettled);

// Available bank accounts for paying remaining settlement
$bankAccounts = db()->query("SELECT id, bank_name, account_type, account_number FROM fin_bank_accounts ORDER BY id ASC")->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
?>

<style>
@media print {
    .no-print, nav, header, footer, .sidebar, .btn, details, form {
        display: none !important;
    }
    body {
        background: #fff !important;
        color: #000 !important;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif !important;
        margin: 0 !important;
        padding: 0 !important;
    }
    .clearance-sheet {
        border: 2px solid #000 !important;
        box-shadow: none !important;
        margin: 0 !important;
        padding: 20px !important;
        width: 100% !important;
    }
}
.clearance-sheet {
    background: #fff;
    max-width: 920px;
    margin: 0 auto 40px auto;
    padding: 35px 40px;
    border-radius: 8px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.08);
    border: 1px solid var(--border);
    color: #212529;
}
.official-header {
    text-align: center;
    border-bottom: 2px solid #1976d2;
    padding-bottom: 16px;
    margin-bottom: 24px;
}
.stat-pill {
    background: #f8f9fa;
    border: 1px solid #e0e0e0;
    border-radius: 6px;
    padding: 10px 14px;
}
.status-stamp {
    display: inline-block;
    padding: 6px 14px;
    border-radius: 4px;
    font-weight: 800;
    font-size: 13px;
    text-transform: uppercase;
}
</style>

<!-- Top Action Toolbar -->
<div class="no-print" style="max-width:920px;margin:0 auto 16px auto;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
    <a href="<?= BASE_URL ?>/modules/employees/view.php?id=<?= $empId ?>" class="btn secondary">
        &larr; ወደ ሰራተኛው መረጃ ተመለስ (Back)
    </a>
    <div style="display:flex;gap:10px;align-items:center">
        <?php if ($unpaidSalaryOwed > 0.01 && has_role(['super_admin', 'general_manager', 'finance_officer'])): ?>
            <!-- Quick Settlement Disburse Dialog -->
            <details class="no-print">
                <summary class="btn success" style="padding:8px 16px;font-size:13px;font-weight:700;cursor:pointer;background:#2e7d32;border-color:#2e7d32;color:#fff">
                    💳 ያልተከፈለውን ቀሪ ደመወዝ አሁኑኑ ክፈል (ጥሬ <?= number_format($settlementCash, 2) ?> ETB<?= $settlementOffset > 0 ? ' + የዕዳ ማወራረጃ ' . number_format($settlementOffset, 2) . ' ETB' : '' ?>)
                </summary>
                <div style="position:absolute;z-index:99;right:20px;background:#fff;border:1px solid #ccc;padding:16px;border-radius:8px;box-shadow:0 6px 20px rgba(0,0,0,0.2);width:320px;margin-top:6px">
                    <h4 style="margin:0 0 10px 0;font-size:14px;color:#1b5e20">የስራ መልቀቂያ ደመወዝ ክፍያ ማስተላለፊያ</h4>
                    <form method="post"><?= csrf_field() ?>
                        <div style="margin-bottom:10px">
                            <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">የሚከፈለው ቀሪ መጠን፦</label>
                            <input type="text" readonly value="<?= number_format($unpaidSalaryOwed, 2) ?> ETB" style="width:100%;padding:6px;font-weight:800;background:#f5f5f5;border:1px solid #ddd">
                            <?php if ($settlementOffset > 0): ?>
                            <div style="font-size:12px;margin-top:6px;color:#475569">
                                የብድር ዕዳ ማወራረጃ፦ <strong><?= number_format($settlementOffset, 2) ?> ETB</strong> (ከደመወዙ ይቆረጣል)<br>
                                በእጅ የሚከፈል ጥሬ ገንዘብ፦ <strong style="color:#1b5e20"><?= number_format($settlementCash, 2) ?> ETB</strong>
                            </div>
                            <?php endif; ?>
                        </div>
                        <div style="margin-bottom:12px">
                            <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">ክፍያው የሚወጣበት ባንክ / ካዝና፦</label>
                            <select name="bank_account_id" required style="width:100%;padding:6px;font-size:12px">
                                <option value="">— ጥሬ ገንዘብ / ዋና ካዝና (Cash) —</option>
                                <?php foreach ($bankAccounts as $ba): ?>
                                    <option value="<?= (int)$ba['id'] ?>"><?= h($ba['bank_name']) ?> (<?= h($ba['account_type']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" name="pay_all_pending_salary" class="btn primary" style="width:100%;padding:8px;font-weight:700;background:#2e7d32;border-color:#2e7d32" onclick="return confirm('እርግጠኛ ነዎት? ያልተከፈለው ሙሉ ቀሪ ደመወዝ ተከፍሎ ክሊራንሱ ሙሉ በሙሉ ይወራረዳል!');">
                            ✓ ክፍያውን ፈጽም እና ክሊራንሱን አጠናቅቅ
                        </button>
                    </form>
                </div>
            </details>
        <?php endif; ?>

        <button onclick="window.print()" class="btn primary" style="background:#1b5e20;border-color:#1b5e20;font-weight:700">
            🖨️ ይህንን ሰነድ አትም (Print / Save PDF)
        </button>
    </div>
</div>

<div class="clearance-sheet">
    <!-- Official Header -->
    <div class="official-header">
        <div style="font-size:12px;letter-spacing:2px;font-weight:700;color:#555;text-transform:uppercase">ALELTU AGRICULTURAL & LIVESTOCK FARM ENTERPRISE</div>
        <h2 style="margin:6px 0;font-size:24px;color:#0d47a1">አለልቱ የእርሻ እና እንስሳት እርባታ ድርጅት</h2>
        <div style="font-size:14px;font-weight:700;color:#2e7d32">የሰራተኛ ስራ መልቀቂያ፣ የደመወዝ ማጠቃለያ እና ከዕዳ ነፃ መሆን ሰርተፍኬት</div>
        <div style="font-size:12px;color:#666;margin-top:4px">
            Employee Exit Clearance, Complete Salary Statement & Two-Way Financial Settlement
        </div>
        <div style="font-size:12px;color:#888;margin-top:6px">
            የሰነድ ቁጥር፦ <strong>CLR-<?= date('Y') ?>-<?= str_pad($emp['id'], 4, '0', STR_PAD_LEFT) ?></strong> &bull; የተዘጋጀበት ቀን፦ <strong><?= eth_date(date('Y-m-d')) ?> (<?= date('d/m/Y') ?>)</strong>
        </div>
    </div>

    <!-- Section 1: Employee Basic Profile -->
    <div style="margin-bottom:24px">
        <h4 style="margin:0 0 10px 0;font-size:14px;color:#0d47a1;border-bottom:1px solid #e0e0e0;padding-bottom:4px">
            ፩. የሰራተኛው ግላዊ እና የቅጥር መረጃ (Employee Profile)
        </h4>
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:12px;font-size:13.5px">
            <div class="stat-pill">
                <div style="font-size:11px;color:#666">ሙሉ ስም (Full Name)</div>
                <strong><?= h($emp['full_name']) ?></strong>
            </div>
            <div class="stat-pill">
                <div style="font-size:11px;color:#666">የመታወቂያ ቁጥር (Employee ID)</div>
                <strong style="color:#0d47a1"><?= h($emp['employee_number']) ?></strong>
            </div>
            <div class="stat-pill">
                <div style="font-size:11px;color:#666">የስራ ክፍል (Department)</div>
                <strong><?= h($emp['department_name'] ?: 'ያልተጠቀሰ') ?></strong>
            </div>
            <div class="stat-pill">
                <div style="font-size:11px;color:#666">የስራ መደብ (Job Title)</div>
                <strong><?= h($emp['job_title'] ?: 'መደበኛ ሰራተኛ') ?></strong>
            </div>
            <div class="stat-pill">
                <div style="font-size:11px;color:#666">የቅጥር ቀን (Hire Date)</div>
                <strong><?= eth_date($emp['hire_date']) ?></strong>
            </div>
            <div class="stat-pill">
                <div style="font-size:11px;color:#666">የአሁን የስራ ሁኔታ (Status)</div>
                <strong style="color:<?= $emp['status'] === 'terminated' ? '#c62828' : '#2e7d32' ?>">
                    <?= h(ucfirst(str_replace('_', ' ', $emp['status']))) ?>
                </strong>
            </div>
        </div>
    </div>

    <!-- Section 2: Comprehensive Two-Way Financial Settlement -->
    <div style="margin-bottom:24px;border:1px solid #dce775;border-radius:8px;overflow:hidden">
        <div style="background:#f9fbe7;padding:14px 18px;border-bottom:1px solid #dce775;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong style="font-size:15px;color:#33691e">፪. የፋይናንስና ዕዳ ማጣሪያ ሁኔታ (Financial Settlement & Clearance)</strong>
            <?php if ($is100PercentClear): ?>
                <span class="status-stamp" style="background:#e8f5e9;color:#1b5e20;border:1px solid #81c784">
                    ✓ ሙሉ በሙሉ የተወራረደ (100% FULLY SETTLED)
                </span>
            <?php elseif ($unpaidSalaryOwed > 0.01): ?>
                <span class="status-stamp" style="background:#fff3e0;color:#e65100;border:1px solid #ffb74d">
                    ⏳ ያልተከፈለ ቀሪ ደመወዝ አለበት (PENDING FINAL PAYOUT)
                </span>
            <?php else: ?>
                <span class="status-stamp" style="background:#ffebee;color:#c62828;border:1px solid #ef5350">
                    ⚠️ ያልተወራረደ ዕዳ አለበት (PENDING DEBT)
                </span>
            <?php endif; ?>
        </div>

        <div style="padding:16px 18px;display:grid;grid-template-columns:1fr 1fr;gap:16px;background:#fff">
            <!-- Left Side: Employee Owed to Company -->
            <div style="background:#f8fafc;padding:14px;border-radius:6px;border-left:4px solid <?= $employeeIsDebtFree ? '#2e7d32' : '#c62828' ?>">
                <div style="font-size:11.5px;font-weight:700;color:#64748b;text-transform:uppercase">ሀ. ሰራተኛዋ ለድርጅቱ ያለባት የግል ዕዳ / ብድር</div>
                <div style="font-size:18px;font-weight:800;color:<?= $employeeIsDebtFree ? '#1b5e20' : '#c62828' ?>;margin:4px 0">
                    <?= number_format($totalEmployeeDebt, 2) ?> ETB
                </div>
                <p style="margin:0;font-size:12.5px;color:#475569">
                    <?php if ($employeeIsDebtFree): ?>
                        ✅ ሰራተኛዋ ከማንኛውም የፋይናንስ ብድር ወይም ያልተወራረደ የቅድመ ክፍያ (Salary Advance) ዕዳ <strong>ሙሉ በሙሉ ነፃ ናት</strong>።
                    <?php else: ?>
                        ⚠️ ሰራተኛዋ በስሟ ያልተወራረደ የ <strong><?= number_format($totalEmployeeDebt, 2) ?> ETB</strong> ብድር/ቅድመ ክፍያ አለባት።
                    <?php endif; ?>
                </p>
            </div>

            <!-- Right Side: Company Owed to Employee -->
            <div style="background:#f8fafc;padding:14px;border-radius:6px;border-left:4px solid <?= $unpaidSalaryOwed <= 0.01 ? '#2e7d32' : '#e65100' ?>">
                <div style="font-size:11.5px;font-weight:700;color:#64748b;text-transform:uppercase">ለ. ድርጅቱ ለሰራተኛዋ ያልከፈለው ቀሪ ደመወዝ</div>
                <div style="font-size:18px;font-weight:800;color:<?= $unpaidSalaryOwed <= 0.01 ? '#1b5e20' : '#bf360c' ?>;margin:4px 0">
                    <?= number_format($unpaidSalaryOwed, 2) ?> ETB
                </div>
                <p style="margin:0;font-size:12.5px;color:#475569">
                    <?php if ($unpaidSalaryOwed <= 0.01): ?>
                        ✅ ሰራተኛዋ ያገኘችው የተጣራ ደመወዝ <strong>ሙሉ በሙሉ በእጇ ተከፍሎ ተጠናቋል</strong>።
                    <?php else: ?>
                        ⚠️ ሰራተኛዋ የሰራችው ግን ገና በእጇ ያልተከፈላት <strong><?= number_format($unpaidSalaryOwed, 2) ?> ETB</strong> የመጨረሻ የስራ መልቀቂያ ደመወዝ አለ።
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <?php if (!empty($workExpenses)): ?>
            <div style="background:#f8fafc;padding:12px 18px;border-top:1px solid #e2e8f0;font-size:12.5px">
                <strong style="color:#0f172a;display:block;margin-bottom:4px">
                    💼 ለድርጅቱ ስራ በሰራተኛዋ ስም ወጪ ተደርገው የተከፈሉ ገንዘቦች (Company Expenses Handled by Staff)፦
                </strong>
                <p style="margin:0 0 8px 0;font-size:12px;color:#475569">
                    እነዚህ ወጪዎች ሰራተኛዋ በስሟ ገንዘብ ተቀብላ ለድርጅቱ ስራ (ለምሳሌ ዕቃ ግዢ፣ ነዳጅ፣ ስራ ማስኬጃ) ያዋለቻቸው በመሆኑ በድርጅቱ ወጪነት ተመዝግበዋል፤ <strong>በሰራተኛዋ ላይ እንደ ዕዳ አይቆጠሩም</strong>።
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:8px">
                    <?php foreach ($workExpenses as $we): ?>
                        <div style="background:#fff;border:1px solid #cbd5e1;padding:4px 8px;border-radius:4px">
                            📅 <?= eth_date($we['expense_date']) ?> — <strong><?= h($we['category']) ?></strong>: <?= number_format($we['amount'], 2) ?> ETB
                            <?php if (!empty($we['description'])): ?>
                                <small class="text-muted">(<?= h($we['description']) ?>)</small>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($unpaidSalaryOwed > 0.01): ?>
            <div style="background:#fffde7;padding:12px 18px;border-top:1px solid #fff59d;font-size:13px;color:#827717;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
                <div>
                    💡 <strong>የመጨረሻ የስራ መልቀቂያ ሂሳብ (Final Settlement)፦</strong> ቀሪ ደመወዝ <strong><?= number_format($unpaidSalaryOwed, 2) ?> ETB</strong><?php if ($settlementOffset > 0): ?> — የብድር ዕዳ <strong><?= number_format($settlementOffset, 2) ?> ETB</strong> ተቆርጦ በእጅ የሚከፈለው <strong><?= number_format($settlementCash, 2) ?> ETB</strong> ነው<?php endif; ?>።
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Section 3: Summary of Lifetime Compensation & Salary -->
    <div style="margin-bottom:24px">
        <h4 style="margin:0 0 10px 0;font-size:14px;color:#0d47a1;border-bottom:1px solid #e0e0e0;padding-bottom:4px">
            ፫. የደመወዝ ክፍያዎች አጠቃላይ ድምር (Lifetime Salary Summary)
        </h4>
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:12px">
            <div class="stat-pill" style="border-left:4px solid #1976d2">
                <div style="font-size:11px;color:#666">የተዘጋጁ የደመወዝ ወራት</div>
                <strong style="font-size:18px;color:#0d47a1"><?= count($finalizedPayslips) ?> ወራት</strong>
            </div>
            <div class="stat-pill" style="border-left:4px solid #00838f">
                <div style="font-size:11px;color:#666">ጠቅላላ የተሰራ የተጣራ ደመወዝ</div>
                <strong style="font-size:18px;color:#00838f"><?= number_format($totalNetSalaryEarned, 2) ?> ETB</strong>
            </div>
            <div class="stat-pill" style="border-left:4px solid #2e7d32">
                <div style="font-size:11px;color:#666">እስካሁን በእጅ የተከፈለ ደመወዝ</div>
                <strong style="font-size:18px;color:#1b5e20"><?= number_format($totalDirectPaid, 2) ?> ETB</strong>
            </div>
            <div class="stat-pill" style="border-left:4px solid <?= $unpaidSalaryOwed > 0.01 ? '#c62828' : '#2e7d32' ?>">
                <div style="font-size:11px;color:#666">ያልተከፈለ ቀሪ ደመወዝ (Remaining)</div>
                <strong style="font-size:18px;color:<?= $unpaidSalaryOwed > 0.01 ? '#c62828' : '#1b5e20' ?>">
                    <?= number_format($unpaidSalaryOwed, 2) ?> ETB
                </strong>
            </div>
        </div>
    </div>

    <!-- Section 4: Detailed Salary History Table -->
    <div style="margin-bottom:24px">
        <h4 style="margin:0 0 10px 0;font-size:14px;color:#0d47a1;border-bottom:1px solid #e0e0e0;padding-bottom:4px">
            ፬. የሁሉም ወራት የደመወዝ ክፍያዎች ዝርዝር ማህደር (Detailed Payslip History)
        </h4>
        <?php if (!empty($payslips)): ?>
            <table style="width:100%;border-collapse:collapse;font-size:12.5px;margin-top:8px">
                <thead>
                    <tr style="background:#f1f5f9;border-bottom:2px solid #cbd5e1;text-align:left">
                        <th style="padding:8px">የክፍያ ዙር (Period)</th>
                        <th style="padding:8px">መሰረታዊ ደመወዝ</th>
                        <th style="padding:8px">ጥቅማጥቅም</th>
                        <th style="padding:8px">ተቀናሽ (Deductions)</th>
                        <th style="padding:8px">የተጣራ ደመወዝ (Net Pay)</th>
                        <th style="padding:8px">የተከፈለበት መጠን</th>
                        <th style="padding:8px">የክፍያ ሁኔታ (Status)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($payslips as $ps):
                        $isDraft = (($ps['run_status'] ?? '') !== 'finalized');
                        $rem = max(0, (float)$ps['net_pay'] - (float)$ps['total_paid']);
                        $isFullyPaid = (!$isDraft && $rem <= 0.01);
                    ?>
                        <tr style="border-bottom:1px solid #e2e8f0;background:<?= !$isFullyPaid ? 'rgba(230,81,0,0.03)' : '' ?>">
                            <td style="padding:7px 8px;font-weight:600">
                                <?= eth_date($ps['period_start']) ?> — <?= eth_date($ps['period_end']) ?>
                            </td>
                            <td style="padding:7px 8px"><?= number_format($ps['base_salary'], 2) ?></td>
                            <td style="padding:7px 8px"><?= number_format($ps['allowances'], 2) ?></td>
                            <td style="padding:7px 8px;color:#c62828">-<?= number_format($ps['deductions'], 2) ?></td>
                            <td style="padding:7px 8px"><strong><?= number_format($ps['net_pay'], 2) ?></strong></td>
                            <td style="padding:7px 8px;color:#1b5e20;font-weight:700"><?= number_format($ps['total_paid'], 2) ?> ETB</td>
                            <td style="padding:7px 8px">
                                <?php if ($isDraft): ?>
                                    <span style="color:#64748b;font-weight:700">ረቂቅ (Draft — በድምሩ አልተቆጠረም)</span>
                                <?php elseif ($isFullyPaid): ?>
                                    <span style="color:#2e7d32;font-weight:700">✓ ሙሉ የተከፈለ</span>
                                <?php else: ?>
                                    <span style="color:#e65100;font-weight:800">⏳ ቀሪ <?= number_format($rem, 2) ?> ETB</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr style="background:#f8fafc;font-weight:700;border-top:2px solid #94a3b8">
                        <td style="padding:8px">አጠቃላይ ድምር</td>
                        <td style="padding:8px"><?= number_format($totalBaseSalaryPaid, 2) ?></td>
                        <td style="padding:8px"><?= number_format($totalAllowancesPaid, 2) ?></td>
                        <td style="padding:8px;color:#c62828">-<?= number_format($totalDeductionsPaid, 2) ?></td>
                        <td style="padding:8px"><?= number_format($totalNetSalaryEarned, 2) ?></td>
                        <td style="padding:8px;color:#1b5e20"><?= number_format($totalDirectPaid, 2) ?> ETB</td>
                        <td style="padding:8px;color:<?= $unpaidSalaryOwed > 0.01 ? '#e65100' : '#1b5e20' ?>">
                            <?= $unpaidSalaryOwed > 0.01 ? 'ቀሪ ' . number_format($unpaidSalaryOwed, 2) . ' ETB' : '✓ ሙሉ የተከፈለ' ?>
                        </td>
                    </tr>
                </tfoot>
            </table>
        <?php else: ?>
            <p class="text-muted" style="font-size:13px">በሲስተሙ የተመዘገበ የደመወዝ ክፍያ ታሪክ የለም።</p>
        <?php endif; ?>
    </div>

    <!-- Section 5: Contract Work History (if any) -->
    <?php if (!empty($contracts)): ?>
        <div style="margin-bottom:24px">
            <h4 style="margin:0 0 10px 0;font-size:14px;color:#4a148c;border-bottom:1px solid #e0e0e0;padding-bottom:4px">
                ፭. የኮንትራት ስራዎች እና የተከፈሉ ክፍያዎች (Contract Records - Not Salary)
            </h4>
            <table style="width:100%;border-collapse:collapse;font-size:12.5px">
                <thead>
                    <tr style="background:#f3e5f5;border-bottom:2px solid #ba68c8;text-align:left">
                        <th style="padding:8px">የኮንትራት ርዕስ</th>
                        <th style="padding:8px">ጠቅላላ የኮንትራት ዋጋ</th>
                        <th style="padding:8px">የተከፈለ መጠን</th>
                        <th style="padding:8px">ቀሪ ሂሳብ</th>
                        <th style="padding:8px">ሁኔታ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($contracts as $c): ?>
                        <tr style="border-bottom:1px solid #e2e8f0">
                            <td style="padding:7px 8px"><strong><?= h($c['contract_title']) ?></strong></td>
                            <td style="padding:7px 8px"><?= number_format($c['total_amount'], 2) ?> ETB</td>
                            <td style="padding:7px 8px;color:#1b5e20;font-weight:700"><?= number_format($c['total_paid'], 2) ?> ETB</td>
                            <td style="padding:7px 8px"><?= number_format(max(0, $c['total_amount'] - $c['total_paid']), 2) ?> ETB</td>
                            <td style="padding:7px 8px"><span class="badge"><?= h(ucfirst($c['status'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <!-- Section 6: Departmental Clearance Check & Sign-off -->
    <div style="margin-top:30px;border-top:2px solid #000;padding-top:16px">
        <h4 style="margin:0 0 14px 0;font-size:14px;color:#000">
            ፮. የኃላፊዎች ማረጋገጫ እና ፊርማ (Departmental Signatures & Approval)
        </h4>
        <div style="display:grid;grid-template-columns:repeat(4, 1fr);gap:16px;text-align:center;font-size:12px">
            <div style="border:1px solid #ccc;padding:12px;border-radius:4px">
                <strong>የሰው ሀብት ክፍል (HR)</strong>
                <p style="margin:20px 0 0 0;font-size:11px;color:#666">ስም፦ __________________</p>
                <p style="margin:8px 0 0 0;font-size:11px;color:#666">ፊርማ፦ ________________</p>
                <p style="margin:4px 0 0 0;font-size:10px;color:#888">ቀን፦ _____/_____/20__</p>
            </div>
            <div style="border:1px solid #ccc;padding:12px;border-radius:4px">
                <strong>የፋይናንስ ክፍል (Finance)</strong>
                <p style="margin:20px 0 0 0;font-size:11px;color:#666">ስም፦ __________________</p>
                <p style="margin:8px 0 0 0;font-size:11px;color:#666">ፊርማ፦ ________________</p>
                <p style="margin:4px 0 0 0;font-size:10px;color:#888">ቀን፦ _____/_____/20__</p>
            </div>
            <div style="border:1px solid #ccc;padding:12px;border-radius:4px">
                <strong>የንብረትና መጋዘን ክፍል</strong>
                <p style="margin:20px 0 0 0;font-size:11px;color:#666">ስም፦ __________________</p>
                <p style="margin:8px 0 0 0;font-size:11px;color:#666">ፊርማ፦ ________________</p>
                <p style="margin:4px 0 0 0;font-size:10px;color:#888">ቀን፦ _____/_____/20__</p>
            </div>
            <div style="border:1px solid #ccc;padding:12px;border-radius:4px">
                <strong>ጠቅላላ ስራ አስኪያጅ (GM)</strong>
                <p style="margin:20px 0 0 0;font-size:11px;color:#666">ስም፦ __________________</p>
                <p style="margin:8px 0 0 0;font-size:11px;color:#666">ፊርማ፦ ________________</p>
                <p style="margin:4px 0 0 0;font-size:10px;color:#888">ማህተም (Official Stamp)</p>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
