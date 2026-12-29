<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['general_manager', 'finance_officer', 'super_admin']);

$currentUser = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (isset($_POST['create_contract'])) {
            $empId       = (int)$_POST['employee_id'];
            $title       = trim($_POST['contract_title'] ?? '');
            $totalAmount = (float)$_POST['total_amount'];
            $startDate   = trim($_POST['start_date'] ?? date('Y-m-d'));
            $endDate     = !empty($_POST['end_date']) ? trim($_POST['end_date']) : null;
            $desc        = trim($_POST['description'] ?? '');

            if ($empId <= 0) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'እባክዎ ትክክለኛ ሰራተኛ ይምረጡ።' : 'Please select a valid employee.');
            }
            if (empty($title)) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'የኮንትራቱን ርዕስ ማስገባት ግዴታ ነው።' : 'Contract title is required.');
            }
            if ($totalAmount <= 0) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'የኮንትራቱ ጠቅላላ ዋጋ ከ 0 በላይ መሆን አለበት።' : 'Total contract amount must be greater than zero.');
            }
            if ($endDate !== null && $endDate < $startDate) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'የኮንትራቱ የማብቂያ ቀን ከመነሻ ቀኑ በፊት ሊሆን አይችልም።' : 'Contract end date cannot be before its start date.');
            }
            $empChk = db()->prepare("SELECT status FROM employees WHERE id = ?");
            $empChk->execute([$empId]);
            $empSt = $empChk->fetchColumn();
            if (!$empSt || !in_array($empSt, ['active', 'on_leave'], true)) {
                throw new RuntimeException(current_locale() === 'am' ? 'ለተሰናበተ ወይም ንቁ ላልሆነ ሰራተኛ ኮንትራት መመዝገብ አይቻልም።' : 'Cannot register a contract for an inactive or terminated employee.');
            }

            $stmt = db()->prepare("
                INSERT INTO fin_employee_contracts (employee_id, contract_title, total_amount, start_date, end_date, description, status, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 'active', ?, NOW())
            ");
            $stmt->execute([$empId, $title, $totalAmount, $startDate, $endDate, $desc ?: null, $currentUser['id']]);
            $cId = (int)db()->lastInsertId();

            log_activity('finance', 'create', 'fin_employee_contracts', $cId, "Registered contract #{$cId} for Emp #{$empId}: {$totalAmount} ETB ({$title})");
            flash(current_locale() === 'am' ? '✓ አዲስ የኮንትራት ስራ በተሳካ ሁኔታ ተመዝግቧል!' : 'Employee contract successfully registered.');
        } elseif (isset($_POST['record_payment'])) {
            $contractId = (int)$_POST['contract_id'];
            $payAmount  = (float)$_POST['pay_amount'];
            $payDate    = trim($_POST['payment_date'] ?? date('Y-m-d'));
            $bankId     = !empty($_POST['bank_account_id']) ? (int)$_POST['bank_account_id'] : null;
            $payMethod  = trim($_POST['payment_method'] ?? 'cash');
            $notes      = trim($_POST['notes'] ?? '');

            if ($contractId <= 0 || $payAmount <= 0) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'ትክክለኛ የኮንትራት መለያ እና የክፍያ መጠን ያስገቡ።' : 'Valid contract and positive amount required.');
            }

            if ($bankId && $payMethod !== 'check') {
                $bStmt = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id = ?");
                $bStmt->execute([$bankId]);
                $bType = $bStmt->fetchColumn();
                $payMethod = ($bType === 'cash') ? 'cash' : (($bType === 'mobile') ? 'telebirr' : 'bank');
            } elseif (!in_array($payMethod, ['bank', 'cash', 'telebirr', 'check'], true)) {
                $payMethod = 'cash';
            }

            db()->beginTransaction();

            // Lock contract row to prevent concurrent overpayment
            $cStmt = db()->prepare("
                SELECT c.*, e.full_name AS employee_name, e.status AS employee_status,
                       COALESCE((SELECT SUM(amount) FROM fin_contract_payments WHERE contract_id = c.id AND status = 'approved'), 0) AS already_paid
                FROM fin_employee_contracts c
                JOIN employees e ON e.id = c.employee_id
                WHERE c.id = ? FOR UPDATE
            ");
            $cStmt->execute([$contractId]);
            $contract = $cStmt->fetch();

            if (!$contract || $contract['status'] !== 'active') {
                throw new RuntimeException(current_locale() === 'am' ? 'ንቁ የኮንትራት መረጃ አልተገኘም።' : 'Active contract not found.');
            }
            if (in_array($contract['employee_status'] ?? '', ['terminated', 'inactive'], true)) {
                throw new RuntimeException(current_locale() === 'am' ? 'ለተሰናበተ ወይም ንቁ ላልሆነ ሰራተኛ የኮንትራት ክፍያ መፈጸም አይቻልም።' : 'Cannot pay a contract for a terminated or inactive employee.');
            }

            $remaining = (float)$contract['total_amount'] - (float)$contract['already_paid'];
            if ($payAmount > ($remaining + 0.01)) {
                throw new InvalidArgumentException(current_locale() === 'am' 
                    ? "የክፍያው መጠን ({$payAmount} ETB) ከቀሪው የኮንትራት ሂሳብ ({$remaining} ETB) ሊበልጥ አይችልም።" 
                    : "Payment amount exceeds remaining contract balance.");
            }

            // Insert into contract payments
            $pStmt = db()->prepare("
                INSERT INTO fin_contract_payments (contract_id, employee_id, amount, payment_date, bank_account_id, payment_method, notes, status, approved_by, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?, NOW())
            ");
            $pStmt->execute([$contractId, $contract['employee_id'], $payAmount, $payDate, $bankId, $payMethod, $notes ?: null, $currentUser['id'], $currentUser['id']]);
            $payId = (int)db()->lastInsertId();

            // Record into General Finance Transaction as 'contract_payment' (STRICTLY NOT SALARY)
            finance_record_transaction(
                'outflow',
                $payAmount,
                'general_overhead',
                'የሰራተኛ ኮንትራት ክፍያ (Contract Payment - Not Salary)',
                $payDate,
                "የኮንትራት ክፍያ ለ{$contract['employee_name']} (ኮንትራት #{$contractId}፦ {$contract['contract_title']})",
                'fin_contract_payments',
                $payId,
                null,
                $payMethod,
                $bankId
            );

            if ($payMethod === 'check') {
                $chequeNo = trim($_POST['cheque_number'] ?? '');
                if ($chequeNo === '' || !$bankId) throw new InvalidArgumentException('Cheque contract payment needs cheque number and bank account.');
                $txQ = db()->prepare("SELECT id FROM fin_transactions WHERE source_table='fin_contract_payments' AND source_id=? ORDER BY id DESC LIMIT 1");
                $txQ->execute([$payId]);
                cheque_create_linked('issued', $chequeNo, $bankId, $contract['employee_name'], $payAmount,
                    'fin_contract_payments', $payId, (int)$txQ->fetchColumn(), 'general_overhead', "Contract #{$contractId} payment");
            }

            // Also log into fin_expenses for consistent expense reporting
            $expDesc = "የኮንትራት ክፍያ ለ{$contract['employee_name']} - {$contract['contract_title']}";
            db()->prepare("
                INSERT INTO fin_expenses (unit_tag, category, amount, bank_account_id, withdrawal_type, expense_date, description, recipient_name, requested_by, approved_by, status, created_at)
                VALUES ('general_overhead', 'የኮንትራት ክፍያ (Contract Money)', ?, ?, 'operating_expense', ?, ?, ?, ?, ?, 'approved', NOW())
            ")->execute([$payAmount, $bankId, $payDate, $expDesc, $contract['employee_name'], $currentUser['id'], $currentUser['id']]);

            // If fully paid, update contract status to completed
            $newAlreadyPaid = (float)$contract['already_paid'] + $payAmount;
            if ($newAlreadyPaid >= ((float)$contract['total_amount'] - 0.01)) {
                db()->prepare("UPDATE fin_employee_contracts SET status = 'completed' WHERE id = ?")->execute([$contractId]);
            }

            db()->commit();

            log_activity('finance', 'pay', 'fin_contract_payments', $payId, "Paid {$payAmount} ETB for Contract #{$contractId} to {$contract['employee_name']}");
            flash(current_locale() === 'am' ? "✓ የ {$payAmount} ETB የኮንትራት ክፍያ በተሳካ ሁኔታ ተፈጽሟል! (ከደመወዝ ውጭ ተመዝግቧል)" : 'Contract payment recorded successfully.');
        } elseif (isset($_POST['close_contract'])) {
            $cId = (int)$_POST['contract_id'];
            $cStmt = db()->prepare(
                "SELECT c.*, COALESCE((SELECT SUM(amount) FROM fin_contract_payments WHERE contract_id = c.id AND status = 'approved'), 0) AS already_paid
                 FROM fin_employee_contracts c WHERE c.id = ?"
            );
            $cStmt->execute([$cId]);
            $contract = $cStmt->fetch();
            if (!$contract) {
                throw new RuntimeException(current_locale() === 'am' ? 'የኮንትራት መረጃ አልተገኘም።' : 'Contract not found.');
            }
            if (($contract['status'] ?? '') !== 'active') {
                throw new RuntimeException(current_locale() === 'am' ? 'ይህ ኮንትራት አስቀድሞ ተዘግቷል።' : 'This contract is already closed.');
            }
            $remainder = round((float)$contract['total_amount'] - (float)$contract['already_paid'], 2);
            if ($remainder > 0.01) {
                throw new RuntimeException(current_locale() === 'am'
                    ? "ኮንትራቱን መዝጋት አይቻልም፦ ገና ያልተከፈለ ቀሪ ሂሳብ " . number_format($remainder, 2) . " ETB አለ። መጀመሪያ ክፍያውን ይፈጽሙ።"
                    : "Cannot close contract: " . number_format($remainder, 2) . " ETB is still unpaid.");
            }
            db()->prepare("UPDATE fin_employee_contracts SET status = 'completed' WHERE id = ? AND status = 'active'")->execute([$cId]);
            log_activity('finance', 'update', 'fin_employee_contracts', $cId, "Closed contract #{$cId} ({$contract['contract_title']}) as completed; remainder 0");
            flash('✓ የኮንትራት ስራው እንደተጠናቀቀ ተመዝግቧል።');
        }

        header('Location: ' . BASE_URL . '/modules/finance/contracts.php');
        exit;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash(current_locale() === 'am' ? 'ስህተት፦ ' . $e->getMessage() : 'Error: ' . $e->getMessage(), 'error');
    }
}

require_once __DIR__ . '/../../includes/header.php';

// Employees list for contract registration
$employees = db()->query("SELECT id, full_name, employee_number, department_id FROM employees WHERE status IN ('active', 'on_leave') ORDER BY full_name ASC")->fetchAll();

// Bank accounts
$bankAccounts = db()->query("SELECT id, bank_name, account_type, account_number FROM fin_bank_accounts ORDER BY id ASC")->fetchAll();

// Fetch contracts with payment totals
$contractsStmt = db()->query("
    SELECT c.*, e.full_name AS employee_name, e.employee_number,
           d.name AS department_name,
           u.name AS creator_name,
           COALESCE(SUM(p.amount), 0) AS total_paid_amount,
           COUNT(p.id) AS payments_count
    FROM fin_employee_contracts c
    JOIN employees e ON e.id = c.employee_id
    LEFT JOIN departments d ON d.id = e.department_id
    LEFT JOIN users u ON u.id = c.created_by
    LEFT JOIN fin_contract_payments p ON p.contract_id = c.id
    GROUP BY c.id
    ORDER BY c.status ASC, c.id DESC
");
$allContracts = $contractsStmt->fetchAll();

// Summary metrics
$totalContractValue = 0;
$totalDisbursed = 0;
$activeContractsCount = 0;
foreach ($allContracts as $ac) {
    $totalContractValue += (float)$ac['total_amount'];
    $totalDisbursed += (float)$ac['total_paid_amount'];
    if ($ac['status'] === 'active') $activeContractsCount++;
}
$totalRemainingLiability = max(0, $totalContractValue - $totalDisbursed);
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px">
    <div>
        <h2 class="mt-0" style="margin-bottom:6px;display:flex;align-items:center;gap:10px">
            <span>🤝</span> <?= current_locale() === 'am' ? 'የሰራተኞች የኮንትራት ስራ እና ክፍያ አስተዳደር' : 'Staff Contract Payments' ?>
        </h2>
        <p class="text-muted" style="margin:0;font-size:14px">
            <?= current_locale() === 'am' ? 'ለሰራተኞች የተሰጡ የኮንትራት ስራዎች መዝገብ፣ የክፍፍል ክፍያዎች እና የሂሳብ ቀሪ ክትትል (ከመደበኛ ደመወዝ ውጭ የሚመዘገብ)።' : 'Track independent project contracts and staged payments outside regular payroll.' ?>
        </p>
    </div>
    <div style="display:flex;gap:10px">
        <a href="<?= BASE_URL ?>/modules/finance/expenses.php" class="btn secondary">
            💸 <?= current_locale() === 'am' ? 'ወደ ወጪዎች ገጽ' : 'Expenses' ?>
        </a>
        <a href="<?= BASE_URL ?>/modules/finance/payroll.php" class="btn secondary">
            💼 <?= current_locale() === 'am' ? 'መደበኛ ደመወዝ (Payroll)' : 'Payroll' ?>
        </a>
    </div>
</div>

<!-- KPI Cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:16px;margin-bottom:24px">
    <div class="card" style="padding:16px;border-left:5px solid #4a148c;background:linear-gradient(135deg, #ffffff, #f3e5f5)">
        <div style="font-size:12px;font-weight:700;color:#4a148c;text-transform:uppercase">ጠቅላላ የኮንትራት ስራዎች ዋጋ</div>
        <div style="font-size:24px;font-weight:800;color:#4a148c;margin:4px 0"><?= number_format($totalContractValue, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">ከተመዘገቡ <?= count($allContracts) ?> ኮንትራቶች ድምር</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #2e7d32;background:linear-gradient(135deg, #ffffff, #e8f5e9)">
        <div style="font-size:12px;font-weight:700;color:#2e7d32;text-transform:uppercase">እስካሁን የተከፈለ (Paid Out)</div>
        <div style="font-size:24px;font-weight:800;color:#1b5e20;margin:4px 0"><?= number_format($totalDisbursed, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">በክፍልፋይ የተከፈለ የኮንትራት ገንዘብ</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #e65100;background:linear-gradient(135deg, #ffffff, #fff3e0)">
        <div style="font-size:12px;font-weight:700;color:#e65100;text-transform:uppercase">ቀሪ ያልተከፈለ ሂሳብ (Remaining)</div>
        <div style="font-size:24px;font-weight:800;color:#bf360c;margin:4px 0"><?= number_format($totalRemainingLiability, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">ለሰራተኞች ወደፊት የሚከፈል ቀሪ እዳ</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #0288d1;background:linear-gradient(135deg, #ffffff, #e1f5fe)">
        <div style="font-size:12px;font-weight:700;color:#0288d1;text-transform:uppercase">በሂደት ላይ ያሉ ኮንትራቶች</div>
        <div style="font-size:24px;font-weight:800;color:#01579b;margin:4px 0"><?= $activeContractsCount ?> <span style="font-size:14px;font-weight:600">ንቁ</span></div>
        <div style="font-size:12px;color:var(--text-muted)">ያልተጠናቀቁ ክፍያ ያላቸው</div>
    </div>
</div>

<!-- Layout: Left Form + Right Contract Ledger -->
<div style="display:grid;grid-template-columns:360px 1fr;gap:20px;align-items:start">
    <!-- Left Column: Add New Contract -->
    <div class="card" style="padding:20px;border-top:4px solid #4a148c">
        <h3 style="margin-top:0;font-size:16px;color:#4a148c;display:flex;align-items:center;gap:8px">
            <span>➕</span> አዲስ የኮንትራት ስራ መዝግብ
        </h3>
        <p class="text-muted" style="font-size:12px;margin-bottom:14px">
            አንድ ሰራተኛ በኮንትራት የሚያከናውነውን ስራና የብር መጠን እዚህ ይመዝግቡ።
        </p>
        <form method="post"><?= csrf_field() ?>
            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">👤 ሰራተኛ ምረጥ *</label>
                <select name="employee_id" required style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                    <option value="">— ሰራተኛ ይምረጡ —</option>
                    <?php foreach ($employees as $emp): ?>
                        <option value="<?= (int)$emp['id'] ?>"><?= h($emp['full_name']) ?> (<?= h($emp['employee_number']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📋 የኮንትራት ስራ ርዕስ *</label>
                <input type="text" name="contract_title" required placeholder="ምሳሌ፦ የሰብል ማጨድና መውቃት፣ አጥር ግንባታ" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">💰 ጠቅላላ የኮንትራት ዋጋ (ETB) *</label>
                <input type="number" step="0.01" min="1" name="total_amount" required placeholder="ምሳሌ፦ 60000" style="width:100%;padding:8px;font-size:15px;font-weight:800;border-radius:4px;border:1px solid var(--border);color:#4a148c">
                <small class="text-muted" style="font-size:11px">ይህ ገንዘብ ሙሉ ለሙሉ ወይም በክፍልፋይ ይከፈላል።</small>
            </div>

            <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:12px">
                <div class="form-group">
                    <label style="font-size:12px;font-weight:700">📅 የተጀመረበት ቀን *</label>
                    <input type="date" name="start_date" value="<?= date('Y-m-d') ?>" required style="width:100%;padding:7px;font-size:12.5px;border-radius:4px;border:1px solid var(--border)">
                </div>
                <div class="form-group">
                    <label style="font-size:12px;font-weight:700">📅 የሚያበቃበት ቀን</label>
                    <input type="date" name="end_date" style="width:100%;padding:7px;font-size:12.5px;border-radius:4px;border:1px solid var(--border)">
                </div>
            </div>

            <div class="form-group" style="margin-bottom:14px">
                <label style="font-size:12.5px;font-weight:700">📝 የስራው ዝርዝር መግለጫ</label>
                <textarea name="description" rows="2" placeholder="የስራው ወሰን፣ የስምምነት ነጥቦች..." style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)"></textarea>
            </div>

            <button type="submit" name="create_contract" class="btn primary" style="width:100%;padding:10px;font-size:14px;font-weight:700;background:#4a148c;border-color:#4a148c">
                💾 ኮንትራቱን መዝግብ (Register)
            </button>
        </form>
    </div>

    <!-- Right Column: Contracts List & Payment Actions -->
    <div class="card" style="padding:20px">
        <h3 style="margin-top:0;font-size:17px;display:flex;align-items:center;gap:8px">
            <span>📜</span> የሰራተኞች ኮንትራት ማህደር እና የክፍያ ሁኔታ
            <span class="badge" style="background:#f3e5f5;color:#4a148c;font-size:12px"><?= count($allContracts) ?> ኮንትራቶች</span>
        </h3>

        <?php if (!empty($allContracts)): ?>
            <div style="display:flex;flex-direction:column;gap:16px;margin-top:14px">
                <?php foreach ($allContracts as $c): 
                    $cTot = (float)$c['total_amount'];
                    $cPaid = (float)$c['total_paid_amount'];
                    $cRem = max(0, $cTot - $cPaid);
                    $pct = $cTot > 0 ? min(100, round(($cPaid / $cTot) * 100)) : 0;
                    $isDone = ($c['status'] === 'completed' || $cRem <= 0.01);
                ?>
                    <div style="border:1px solid var(--border);border-radius:8px;padding:16px;background:var(--bg-card);transition:box-shadow 0.2s">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:8px">
                            <div>
                                <div style="display:flex;align-items:center;gap:8px">
                                    <h4 style="margin:0;font-size:16px;color:#0d47a1">
                                        <?= h($c['contract_title']) ?>
                                    </h4>
                                    <?php if ($isDone): ?>
                                        <span class="badge" style="background:#e8f5e9;color:#2e7d32;font-weight:700">✓ የተጠናቀቀ (Completed)</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:#fff3e0;color:#e65100;font-weight:700">⚡ በሂደት ላይ (Active)</span>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size:13px;color:var(--text-muted);margin-top:4px">
                                    ሰራተኛ፦ <strong style="color:var(--text-main)">👤 <?= h($c['employee_name']) ?></strong> (<?= h($c['employee_number']) ?>) &bull; ክፍል፦ <?= h($c['department_name'] ?: 'ጠቅላላ') ?>
                                </div>
                            </div>
                            <div style="text-align:right">
                                <div style="font-size:12px;color:var(--text-muted)">ጠቅላላ የኮንትራት ዋጋ</div>
                                <div style="font-size:20px;font-weight:800;color:#4a148c"><?= number_format($cTot, 2) ?> ETB</div>
                            </div>
                        </div>

                        <!-- Progress Bar -->
                        <div style="margin:10px 0">
                            <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:4px">
                                <span style="color:#2e7d32;font-weight:700">የተከፈለ፦ <?= number_format($cPaid, 2) ?> ETB (<?= $pct ?>%)</span>
                                <span style="color:#c62828;font-weight:700">ቀሪ ሂሳብ፦ <?= number_format($cRem, 2) ?> ETB</span>
                            </div>
                            <div style="background:#e0e0e0;border-radius:10px;height:10px;overflow:hidden">
                                <div style="background:linear-gradient(90deg, #4caf50, #2e7d32);height:100%;width:<?= $pct ?>%"></div>
                            </div>
                        </div>

                        <?php if (!empty($c['description'])): ?>
                            <p style="font-size:12.5px;color:var(--text-muted);margin:8px 0;font-style:italic">
                                📝 <?= h($c['description']) ?>
                            </p>
                        <?php endif; ?>

                        <!-- Payment History Sub-table (Collapsible / inline) -->
                        <?php 
                        $paymentsStmt = db()->prepare("
                            SELECT p.*, b.bank_name, b.account_type 
                            FROM fin_contract_payments p 
                            LEFT JOIN fin_bank_accounts b ON b.id = p.bank_account_id 
                            WHERE p.contract_id = ? 
                            ORDER BY p.payment_date DESC, p.id DESC
                        ");
                        $paymentsStmt->execute([$c['id']]);
                        $payments = $paymentsStmt->fetchAll();
                        ?>

                        <?php if (!empty($payments)): ?>
                            <div style="margin-top:10px;background:rgba(0,0,0,0.02);padding:8px 12px;border-radius:6px;font-size:12px">
                                <strong style="display:block;margin-bottom:4px;color:var(--text-muted)">የተከፈሉ ክፍፍሎች ታሪክ (<?= count($payments) ?> ክፍያዎች)፦</strong>
                                <div style="display:flex;flex-wrap:wrap;gap:8px">
                                    <?php foreach ($payments as $pm): ?>
                                        <div style="background:#fff;border:1px solid #ddd;padding:4px 8px;border-radius:4px">
                                            📅 <?= eth_date($pm['payment_date']) ?> — <strong style="color:#2e7d32"><?= number_format($pm['amount'], 2) ?> ETB</strong> (<?= h($pm['bank_name'] ?: 'ካዝና') ?>)
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Action Bar: Make Payment Modal / Form -->
                        <?php if (!$isDone): ?>
                            <div style="margin-top:14px;padding-top:10px;border-top:1px dashed var(--border);display:flex;justify-content:flex-end;align-items:center;gap:10px">
                                <details style="width:100%">
                                    <summary class="btn" style="background:#2e7d32;border-color:#2e7d32;color:#fff;font-size:13px;padding:6px 14px;cursor:pointer;display:inline-block">
                                        💳 ለዚህ ኮንትራት ክፍያ ፈጽም (Pay Installment)
                                    </summary>
                                    <div style="margin-top:10px;background:#f9f9f9;padding:14px;border-radius:6px;border:1px solid #ddd">
                                        <form method="post"><?= csrf_field() ?>
                                            <input type="hidden" name="contract_id" value="<?= (int)$c['id'] ?>">
                                            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:10px;margin-bottom:10px">
                                                <div>
                                                    <label style="font-size:12px;font-weight:700">የክፍያ መጠን (ETB) *</label>
                                                    <input type="number" step="0.01" min="1" max="<?= $cRem ?>" name="pay_amount" value="<?= $cRem ?>" required style="width:100%;padding:6px;font-weight:700">
                                                    <small class="text-muted" style="font-size:11px">ከፍተኛው ቀሪ መጠን፦ <?= number_format($cRem, 2) ?> ETB</small>
                                                </div>
                                                <div>
                                                    <label style="font-size:12px;font-weight:700">የክፍያ ቀን *</label>
                                                    <input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" required style="width:100%;padding:6px">
                                                </div>
                                                <div>
                                                    <label style="font-size:12px;font-weight:700">የሚወጣበት ባንክ / ካዝና</label>
                                                    <select name="bank_account_id" style="width:100%;padding:6px">
                                                        <option value="">— ዋና ካዝና (Cash) —</option>
                                                        <?php foreach ($bankAccounts as $ba): ?>
                                                            <option value="<?= (int)$ba['id'] ?>"><?= h($ba['bank_name']) ?> (<?= h($ba['account_type']) ?>)</option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label style="font-size:12px;font-weight:700">ማስታወሻ / ምክንያት</label>
                                                    <input type="text" name="notes" placeholder="የክፍያው ምክንያት..." style="width:100%;padding:6px">
                                                </div>
                                            </div>
                                            <button type="submit" name="record_payment" class="btn success" style="padding:8px 18px;font-size:13px;font-weight:700" onclick="return confirm('ክፍያውን ማጽደቅ ይፈልጋሉ? ይህ ክፍያ ከደመወዝ ውጭ እንደ ኮንትራት ክፍያ ይመዘገባል።');">
                                                ✓ ክፍያውን ፈጽም እና መዝግብ
                                            </button>
                                        </form>
                                    </div>
                                </details>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="text-muted" style="text-align:center;padding:30px">እስካሁን የተመዘገበ የሰራተኛ የኮንትራት ስራ የለም። በግራ በኩል ያለውን ቅጽ ተጠቅመው አዲስ መመዝገብ ይችላሉ።</p>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
