<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['general_manager', 'finance_officer', 'super_admin', 'hr_officer']);
// HR views loans for payroll preparation; issuing/repaying moves cash and
// stays finance/GM/admin.
$canExecuteLoans = has_role(['general_manager', 'finance_officer', 'super_admin']);

$currentUser = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (isset($_POST['issue_loan']) && $canExecuteLoans) {
            $empId       = (int)$_POST['employee_id'];
            $loanType    = trim($_POST['loan_type'] ?? 'salary_advance');
            $amount      = (float)$_POST['amount'];
            $issueDate   = trim($_POST['issue_date'] ?? date('Y-m-d'));
            $monthlyDed  = (float)($_POST['monthly_deduction'] ?? 0);
            $bankAccId   = !empty($_POST['bank_account_id']) ? (int)$_POST['bank_account_id'] : null;
            $reason      = trim($_POST['reason'] ?? '');

            if ($empId <= 0 || $amount <= 0) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'እባክዎ ትክክለኛ ሰራተኛ እና የገንዘብ መጠን ያስገቡ።' : 'Please select employee and valid amount.');
            }
            if (!in_array($loanType, ['salary_advance', 'staff_loan'], true)) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'ትክክለኛ የብድር ዓይነት ይምረጡ።' : 'Invalid loan type.');
            }
            if ($monthlyDed <= 0 || $monthlyDed > $amount) {
                throw new InvalidArgumentException(current_locale() === 'am'
                    ? 'በየወሩ ከደመወዝ የሚቆረጠው መጠን ከ 0 በላይ እና ከብድሩ ጠቅላላ መጠን ያልበለጠ መሆን አለበት።'
                    : 'Monthly deduction must be greater than 0 and no more than the loan amount.');
            }
            if ($issueDate > date('Y-m-d')) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'ብድሩ የተሰጠበት ቀን ወደፊት (ወደሚመጣ ቀን) ሊሆን አይችልም።' : 'Issue date cannot be in the future.');
            }

            // Fetch employee and verify active/on_leave status
            $empStmt = db()->prepare("SELECT full_name, employee_number, status FROM employees WHERE id = ?");
            $empStmt->execute([$empId]);
            $emp = $empStmt->fetch();
            if (!$emp) throw new RuntimeException('Employee not found.');
            if (!in_array($emp['status'], ['active', 'on_leave'], true)) {
                throw new RuntimeException(current_locale() === 'am' ? 'ለተሰናበተ ወይም ንቁ ላልሆነ ሰራተኛ ብድር መስጠት አይቻልም።' : 'Cannot issue a loan to an inactive or terminated employee.');
            }

            // Self-approval: cannot issue a loan to your own employee record
            // (super_admin override with reason, audit-logged).
            $empUser = db()->prepare("SELECT user_id FROM employees WHERE id = ?");
            $empUser->execute([$empId]);
            if ((int)$empUser->fetchColumn() === (int)$currentUser['id']) {
                finance_assert_not_self_approve((int)$currentUser['id'], 'staff loan to self', trim($_POST['override_reason'] ?? '') ?: null);
            }
            $payMethod = 'cash';
            if ($bankAccId) {
                $bStmt = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id = ?");
                $bStmt->execute([$bankAccId]);
                $bType = $bStmt->fetchColumn();
                $payMethod = ($bType === 'cash') ? 'cash' : (($bType === 'mobile') ? 'telebirr' : 'bank');
            }

            db()->beginTransaction();

            // Insert into fin_staff_loans
            $stmt = db()->prepare("
                INSERT INTO fin_staff_loans (employee_id, loan_type, amount, remaining_amount, issue_date, monthly_deduction, reason, status, bank_account_id, approved_by, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, NOW())
            ");
            $stmt->execute([$empId, $loanType, $amount, $amount, $issueDate, $monthlyDed, $reason ?: null, $bankAccId, $currentUser['id'], $currentUser['id']]);
            $loanId = (int)db()->lastInsertId();

            $loanTypeLabel = ($loanType === 'salary_advance') ? 'የደመወዝ ቅድመ ክፍያ (Salary Advance)' : 'የሰራተኛ ብድር (Staff Loan)';

            // Book as Outflow in finance
            finance_record_transaction(
                'outflow',
                $amount,
                'general_overhead',
                $loanTypeLabel,
                $issueDate,
                "{$loanTypeLabel} ለ{$emp['full_name']} (#{$loanId})",
                'fin_staff_loans',
                $loanId,
                null,
                $payMethod,
                $bankAccId
            );

            // Also record in expenses for auditing
            db()->prepare("
                INSERT INTO fin_expenses (unit_tag, category, amount, bank_account_id, withdrawal_type, expense_date, description, recipient_name, requested_by, approved_by, status, created_at)
                VALUES ('general_overhead', ?, ?, ?, 'operating_expense', ?, ?, ?, ?, ?, 'approved', NOW())
            ")->execute([$loanTypeLabel, $amount, $bankAccId, $issueDate, "{$loanTypeLabel} ለ{$emp['full_name']}: " . ($reason ?: 'የግል ብድር'), $emp['full_name'], $currentUser['id'], $currentUser['id']]);

            db()->commit();

            log_activity('finance', 'create', 'fin_staff_loans', $loanId, "Issued {$amount} ETB {$loanType} to {$emp['full_name']}");
            flash(current_locale() === 'am' ? "✓ የ {$amount} ETB {$loanTypeLabel} በሰራተኛዋ ስም በይፋ ተመዝግቧል!" : 'Staff loan recorded successfully.');
        } elseif (isset($_POST['record_repayment']) && $canExecuteLoans) {
            $loanId    = (int)$_POST['loan_id'];
            $repayAmt  = (float)$_POST['repay_amount'];
            $repayDate = trim($_POST['repayment_date'] ?? date('Y-m-d'));
            $source    = trim($_POST['repayment_source'] ?? 'direct_cash');
            $notes     = trim($_POST['notes'] ?? '');

            if ($source !== 'direct_cash') { throw new InvalidArgumentException('Manual repayment must be direct cash; clearance offset only via clearance.'); }
            if ($repayDate > date('Y-m-d')) { throw new InvalidArgumentException('Repayment date cannot be future.'); }
            if ($loanId <= 0 || $repayAmt <= 0) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'ትክክለኛ የብድር መለያ እና የመመለሻ መጠን ያስገቡ።' : 'Valid loan and positive amount required.');
            }

            db()->beginTransaction();

            $lStmt = db()->prepare("SELECT l.*, e.full_name FROM fin_staff_loans l JOIN employees e ON e.id = l.employee_id WHERE l.id = ? FOR UPDATE");
            $lStmt->execute([$loanId]);
            $loan = $lStmt->fetch();

            if (!$loan || $loan['status'] !== 'active') {
                throw new RuntimeException(current_locale() === 'am' ? 'ንቁ የብድር መዝገብ አልተገኘም።' : 'Active loan record not found.');
            }

            $rem = (float)$loan['remaining_amount'];
            if ($repayAmt > ($rem + 0.01)) {
                throw new InvalidArgumentException(current_locale() === 'am' ? "የመመለሻው መጠን ({$repayAmt} ETB) ከቀሪው ዕዳ ({$rem} ETB) ሊበልጥ አይችልም።" : 'Amount exceeds remaining debt.');
            }

            $pStmt = db()->prepare("
                INSERT INTO fin_staff_loan_repayments (loan_id, employee_id, amount, payment_date, repayment_source, notes, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $pStmt->execute([$loanId, $loan['employee_id'], $repayAmt, $repayDate, $source, $notes ?: null, $currentUser['id']]);

            // Update remaining amount
            $newRem = max(0, $rem - $repayAmt);
            $newStatus = ($newRem <= 0.01) ? 'fully_paid' : 'active';

            db()->prepare("UPDATE fin_staff_loans SET remaining_amount = ?, status = ? WHERE id = ?")
                ->execute([$newRem, $newStatus, $loanId]);

            // Book transaction inflow if paid in cash
            if ($source === 'direct_cash') {
                finance_record_transaction(
                    'inflow',
                    $repayAmt,
                    'general_overhead',
                    'የሰራተኛ ብድር / ቅድመ ክፍያ መመለሻ',
                    $repayDate,
                    "የብድር ክፍያ መመለሻ ከ{$loan['full_name']} (ብድር #{$loanId})",
                    'fin_staff_loan_repayments',
                    (int)db()->lastInsertId(),
                    null,
                    'cash',
                    null
                );
            }

            db()->commit();

            log_activity('finance', 'repay', 'fin_staff_loans', $loanId, "Recorded {$repayAmt} ETB repayment for loan #{$loanId}");
            flash(current_locale() === 'am' ? '✓ የብድር መመለሻው በተሳካ ሁኔታ ተመዝግቧል!' : 'Loan repayment recorded.');
        }

        header('Location: ' . BASE_URL . '/modules/finance/staff_loans.php');
        exit;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash(current_locale() === 'am' ? 'ስህተት፦ ' . $e->getMessage() : 'Error: ' . $e->getMessage(), 'error');
    }
}

require_once __DIR__ . '/../../includes/header.php';

$employees = db()->query("SELECT id, full_name, employee_number, job_title FROM employees WHERE status IN ('active', 'on_leave') ORDER BY full_name ASC")->fetchAll();
$bankAccounts = db()->query("SELECT id, bank_name, account_type, account_number FROM fin_bank_accounts ORDER BY id ASC")->fetchAll();

$filterStatus = $_GET['status'] ?? 'active';

$where = "1=1";
if ($filterStatus === 'active') {
    $where .= " AND l.status = 'active'";
} elseif ($filterStatus === 'fully_paid') {
    $where .= " AND l.status = 'fully_paid'";
}

$loansStmt = db()->query("
    SELECT l.*, e.full_name AS employee_name, e.employee_number,
           d.name AS department_name,
           u.name AS approver_name,
           (l.amount - l.remaining_amount) AS total_repaid
    FROM fin_staff_loans l
    JOIN employees e ON e.id = l.employee_id
    LEFT JOIN departments d ON d.id = e.department_id
    LEFT JOIN users u ON u.id = l.approved_by
    WHERE {$where}
    ORDER BY l.status ASC, l.id DESC
");
$loans = $loansStmt->fetchAll();

// Overall metrics
$allLoans = db()->query("SELECT * FROM fin_staff_loans")->fetchAll();
$totalIssued = 0;
$totalOutstanding = 0;
$totalRepaid = 0;
$activeCount = 0;

foreach ($allLoans as $al) {
    $totalIssued += (float)$al['amount'];
    if ($al['status'] === 'active') {
        $totalOutstanding += (float)$al['remaining_amount'];
        $activeCount++;
    }
    $totalRepaid += ((float)$al['amount'] - (float)$al['remaining_amount']);
}
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px">
    <div>
        <h2 class="mt-0" style="margin-bottom:6px;display:flex;align-items:center;gap:10px">
            <span>💳</span> <?= current_locale() === 'am' ? 'የሰራተኞች ብድር እና የደመወዝ ቅድመ-ክፍያ ማዕከል' : 'Staff Loans & Salary Advances' ?>
        </h2>
        <p class="text-muted" style="margin:0;font-size:14px">
            <?= current_locale() === 'am' ? 'ለሰራተኞች የተሰጡ ብድሮች እና የቅድመ ክፍያዎች መዝገብ፣ በደመወዝ ወይም በጥሬ ገንዘብ የሚመለሱ ክፍያዎች ክትትል።' : 'Manage employee personal loans and salary advances with automated clearance tracking.' ?>
        </p>
    </div>
    <div style="display:flex;gap:10px">
        <a href="<?= BASE_URL ?>/modules/finance/payroll.php" class="btn secondary">
            💼 <?= current_locale() === 'am' ? 'የደመወዝ ክፍያ' : 'Payroll' ?>
        </a>
        <a href="<?= BASE_URL ?>/modules/finance/expenses.php" class="btn secondary">
            💸 <?= current_locale() === 'am' ? 'ወጪዎች' : 'Expenses' ?>
        </a>
    </div>
</div>

<!-- KPI Cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:16px;margin-bottom:24px">
    <div class="card" style="padding:16px;border-left:5px solid #1976d2;background:linear-gradient(135deg, #ffffff, #f0f7ff)">
        <div style="font-size:12px;font-weight:700;color:#1976d2;text-transform:uppercase">ጠቅላላ የተሰጠ ብድር/ቅድመ ክፍያ</div>
        <div style="font-size:24px;font-weight:800;color:#0d47a1;margin:4px 0"><?= number_format($totalIssued, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">በአጠቃላይ <?= count($allLoans) ?> ብድሮች</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #c62828;background:linear-gradient(135deg, #ffffff, #ffebee)">
        <div style="font-size:12px;font-weight:700;color:#c62828;text-transform:uppercase">ያልተመለሰ ቀሪ ዕዳ (Outstanding)</div>
        <div style="font-size:24px;font-weight:800;color:#b71c1c;margin:4px 0"><?= number_format($totalOutstanding, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:#c62828;font-weight:700"><?= $activeCount ?> ንቁ ብድሮች በሰራተኞች ላይ ያሉ</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #2e7d32;background:linear-gradient(135deg, #ffffff, #e8f5e9)">
        <div style="font-size:12px;font-weight:700;color:#2e7d32;text-transform:uppercase">የተመለሰ ድምር (Total Repaid)</div>
        <div style="font-size:24px;font-weight:800;color:#1b5e20;margin:4px 0"><?= number_format($totalRepaid, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">ከደመወዝ ወይም በጥሬ ገንዘብ የተመለሰ</div>
    </div>
</div>

<!-- Layout: Left Form + Right Loans Table -->
<div style="display:grid;grid-template-columns:360px 1fr;gap:20px;align-items:start">
    <!-- Left Column: Add New Loan / Advance -->
    <div class="card" style="padding:20px;border-top:4px solid #1976d2">
        <h3 style="margin-top:0;font-size:16px;color:#0d47a1;display:flex;align-items:center;gap:8px">
            <span>➕</span> አዲስ ብድር / ቅድመ-ክፍያ መዝግብ
        </h3>
        <p class="text-muted" style="font-size:12px;margin-bottom:14px">
            ለሰራተኛ የሚሰጥ ብድር ወይም የደመወዝ ቅድመ ክፍያ እዚህ ይመዝግቡ። በክሊራንስ ጊዜ በራስ-ሰር ይወራረዳል።
        </p>
        <form method="post"><?= csrf_field() ?>
            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">👤 ሰራተኛ ይምረጡ *</label>
                <select name="employee_id" required style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                    <option value="">— ሰራተኛ ይምረጡ —</option>
                    <?php foreach ($employees as $emp): ?>
                        <option value="<?= (int)$emp['id'] ?>"><?= h($emp['full_name']) ?> (<?= h($emp['employee_number']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">🏷️ የብድር ዓይነት (Type) *</label>
                <select name="loan_type" required style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                    <option value="salary_advance">የደመወዝ ቅድመ ክፍያ (Salary Advance)</option>
                    <option value="staff_loan">የሰራተኛ ብድር (Staff Personal Loan)</option>
                </select>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">💰 የብድሩ መጠን (ETB) *</label>
                <input type="number" step="0.01" min="1" name="amount" required placeholder="0.00" style="width:100%;padding:8px;font-size:15px;font-weight:800;border-radius:4px;border:1px solid var(--border);color:#0d47a1">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📅 የተሰጠበት ቀን *</label>
                <input type="date" name="issue_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">🏦 የሚወጣበት ባንክ / ካዝና</label>
                <select name="bank_account_id" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                    <option value="">— ዋና ካዝና (Petty Cash Vault) —</option>
                    <?php foreach ($bankAccounts as $ba): ?>
                        <option value="<?= (int)$ba['id'] ?>"><?= h($ba['bank_name']) ?> (<?= h($ba['account_type']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📉 በየወሩ ከደመወዝ የሚቆረጥ (Monthly Deduction) *</label>
                <input type="number" step="0.01" min="0.01" name="monthly_deduction" required placeholder="0.00" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                <small class="text-muted" style="font-size:11px">ከ 0 በላይ እና ከብድሩ መጠን ያልበለጠ መሆን አለበት፤ በአንድ ጊዜ የሚመለስ ከሆነ የብድሩን ሙሉ መጠን ያስገቡ።</small>
            </div>

            <div class="form-group" style="margin-bottom:14px">
                <label style="font-size:12.5px;font-weight:700">📝 ምክንያት / ማስታወሻ</label>
                <textarea name="reason" rows="2" placeholder="የብድሩ ምክንያት..." style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)"></textarea>
            </div>

            <input type="text" name="override_reason" placeholder="Super-admin self-approve override reason (only if approving own)" style="width:100%;padding:8px;margin-bottom:8px">
            <button type="submit" name="issue_loan" class="btn primary" style="width:100%;padding:10px;font-size:14px;font-weight:700;background:#0d47a1;border-color:#0d47a1">
                💾 ብድሩን መዝግብ እና ገንዘቡን አውጣ
            </button>
        </form>
    </div>

    <!-- Right Column: Loans List & Repayment Action -->
    <div class="card" style="padding:20px">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:8px">
            <div style="display:flex;gap:8px">
                <a href="?status=active" class="btn <?= $filterStatus === 'active' ? 'primary' : 'secondary' ?>" style="font-size:12.5px;padding:5px 12px">
                    ⚡ ንቁ ብድሮች (<?= $activeCount ?>)
                </a>
                <a href="?status=fully_paid" class="btn <?= $filterStatus === 'fully_paid' ? 'primary' : 'secondary' ?>" style="font-size:12.5px;padding:5px 12px">
                    ✓ ሙሉ የተመለሱ (<?= count($allLoans) - $activeCount ?>)
                </a>
                <a href="?status=all" class="btn <?= $filterStatus === 'all' ? 'primary' : 'secondary' ?>" style="font-size:12.5px;padding:5px 12px">
                    ሁሉንም አሳይ
                </a>
            </div>
        </div>

        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:13px">
                <thead>
                    <tr style="border-bottom:2px solid var(--border);text-align:left">
                        <th style="padding:10px 8px">ሰራተኛ</th>
                        <th style="padding:10px 8px">ዓይነት እና ቀን</th>
                        <th style="padding:10px 8px">ጠቅላላ መጠን</th>
                        <th style="padding:10px 8px">የተመለሰ</th>
                        <th style="padding:10px 8px">ቀሪ ዕዳ (Remaining)</th>
                        <th style="padding:10px 8px">ሁኔታ</th>
                        <th style="padding:10px 8px">እርምጃ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($loans as $l): 
                        $lAmt = (float)$l['amount'];
                        $lRem = (float)$l['remaining_amount'];
                        $lRep = (float)$l['total_repaid'];
                        $isPaid = ($l['status'] === 'fully_paid' || $lRem <= 0.01);
                    ?>
                        <tr style="border-bottom:1px solid var(--border);background:<?= !$isPaid ? 'rgba(198,40,40,0.02)' : '' ?>">
                            <td style="padding:10px 8px">
                                <strong>👤 <?= h($l['employee_name']) ?></strong>
                                <div style="font-size:11.5px;color:var(--text-muted)">መለያ፦ <?= h($l['employee_number']) ?> &bull; <?= h($l['department_name'] ?: 'ጠቅላላ') ?></div>
                                <?php if (!empty($l['reason'])): ?>
                                    <small class="text-muted" style="display:block;font-style:italic"><?= h($l['reason']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;font-size:12px">
                                <span class="badge" style="background:#e3f2fd;color:#0d47a1">
                                    <?= $l['loan_type'] === 'salary_advance' ? 'ቅድመ ክፍያ' : 'ብድር' ?>
                                </span>
                                <div style="font-size:11px;color:var(--text-muted);margin-top:2px">📅 <?= eth_date($l['issue_date']) ?></div>
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                <strong><?= number_format($lAmt, 2) ?> ETB</strong>
                            </td>
                            <td style="padding:10px 8px;color:#2e7d32;font-weight:700;white-space:nowrap">
                                <?= number_format($lRep, 2) ?> ETB
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                <strong style="color:<?= $isPaid ? '#2e7d32' : '#c62828' ?>;font-size:14px">
                                    <?= number_format($lRem, 2) ?> ETB
                                </strong>
                            </td>
                            <td style="padding:10px 8px">
                                <?php if ($isPaid): ?>
                                    <span class="badge" style="background:#e8f5e9;color:#2e7d32;font-weight:700">✓ ሙሉ የተመለሰ</span>
                                <?php else: ?>
                                    <span class="badge" style="background:#ffebee;color:#c62828;font-weight:700">⚡ ንቁ ዕዳ</span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                <?php if (!$isPaid): ?>
                                    <details>
                                        <summary class="btn success" style="padding:4px 10px;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-block">
                                            💵 ክፍያ ተቀበል (Repay)
                                        </summary>
                                        <div style="position:absolute;z-index:99;right:30px;background:#fff;border:1px solid #ccc;padding:12px;border-radius:6px;box-shadow:0 4px 14px rgba(0,0,0,0.15);width:260px;margin-top:4px">
                                            <form method="post"><?= csrf_field() ?>
                                                <input type="hidden" name="loan_id" value="<?= (int)$l['id'] ?>">
                                                <div style="font-size:12px;font-weight:700;margin-bottom:4px">የሚመለሰው መጠን (ETB)፦</div>
                                                <input type="number" step="0.01" min="1" max="<?= $lRem ?>" name="repay_amount" value="<?= $lRem ?>" required style="width:100%;padding:5px;font-weight:700;margin-bottom:8px">
                                                <div style="font-size:12px;font-weight:700;margin-bottom:4px">የተመለሰበት ቀን፦</div>
                                                <input type="date" name="repayment_date" value="<?= date('Y-m-d') ?>" required style="width:100%;padding:5px;font-size:12px;margin-bottom:8px">
                                                <div style="font-size:12px;font-weight:700;margin-bottom:4px">የክፍያ ዘዴ፦</div>
                                                <select name="repayment_source" style="width:100%;padding:5px;font-size:12px;margin-bottom:8px">
                                                    <option value="direct_cash">ጥሬ ገንዘብ (Direct Cash)</option>
                                                    <option value="clearance_settlement">በክሊራንስ ማወራረጃ</option>
                                                </select>
                                                <button type="submit" name="record_repayment" class="btn primary" style="width:100%;padding:6px;font-size:12px;font-weight:700" onclick="return confirm('ክፍያውን መቀበል ይፈልጋሉ?');">
                                                    ✓ ክፍያውን መዝግብ
                                                </button>
                                            </form>
                                        </div>
                                    </details>
                                <?php else: ?>
                                    <span class="text-muted" style="font-size:11px">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($loans)): ?>
                        <tr><td colspan="7" class="text-muted" style="text-align:center;padding:24px">ምንም የተመዘገበ ብድር የለም።</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
