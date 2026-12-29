<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['general_manager', 'finance_officer', 'super_admin']);

$currentUser = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (isset($_POST['record_expense'])) {
            $cat      = trim($_POST['category'] ?? '');
            $amount   = (float)$_POST['amount'];
            $bankId   = !empty($_POST['bank_account_id']) ? (int)$_POST['bank_account_id'] : null;
            $wType    = trim($_POST['withdrawal_type'] ?? 'operating_expense');
            $unitTag  = trim($_POST['unit_tag'] ?? 'dairy');
            $expDate  = trim($_POST['expense_date'] ?? date('Y-m-d'));
            $desc     = trim($_POST['description'] ?? '');
            $rcptName = trim($_POST['recipient_name'] ?? '');
            $payMethodInput = strtolower(trim($_POST['payment_method'] ?? 'bank'));
            if (!in_array($payMethodInput, ['bank','cash','telebirr','check'], true)) $payMethodInput = 'bank';
            $chequeNumber = trim($_POST['cheque_number'] ?? '') ?: null;
            if ($payMethodInput === 'check' && (!$chequeNumber || !$bankId)) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'በቼክ ሲከፈል የቼክ ቁጥርና የባንክ አካውንት ያስፈልጋል።' : 'Cheque expense needs cheque number and bank account.');
            }

            if ($amount <= 0) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'የወጪው መጠን ከ 0 በላይ መሆን አለበት።' : 'Amount must be positive.');
            }
            if (empty($cat)) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'የወጪ ምድብ ማስገባት ግዴታ ነው።' : 'Category is required.');
            }

            // No self-approval: direct entry stays pending for another
            // approver, unless super_admin gives an override reason (logged).
            $overrideReason = trim($_POST['override_reason'] ?? '');
            $autoApprove = has_role(['super_admin']) && $overrideReason !== '';
            if ($autoApprove) finance_assert_not_self_approve((int)$currentUser['id'], 'direct expense entry', $overrideReason);
            // Block at creation too (pending included): amount must not
            // exceed the chosen account balance (Cash Safe -1000 case).
            if ($bankId) finance_assert_sufficient_balance($bankId, $amount);
            $status = $autoApprove ? 'approved' : 'pending';
            $approverId = $autoApprove ? $currentUser['id'] : null;

            $expCols = "unit_tag, category, amount, bank_account_id, withdrawal_type, expense_date, description, recipient_name, requested_by, approved_by, status, created_at";
            $expVals = [$unitTag, $cat, $amount, $bankId, $wType, $expDate, $desc ?: null, $rcptName ?: null, $currentUser['id'], $approverId, $status];
            $expMarks = "?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()";
            if (db_column_exists('fin_expenses', 'payment_method')) {
                $expCols .= ", payment_method, cheque_number"; $expMarks .= ", ?, ?";
                $expVals[] = $payMethodInput; $expVals[] = $chequeNumber;
            }
            db()->prepare("INSERT INTO fin_expenses ({$expCols}) VALUES ({$expMarks})")->execute($expVals);
            $expId = (int) db()->lastInsertId();

            if ($autoApprove) {
                $payMethod = $payMethodInput === 'check' ? 'check' : 'cash';
                if ($bankId && $payMethod !== 'check') {
                    $accStmt = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id = ?");
                    $accStmt->execute([$bankId]);
                    $accType = $accStmt->fetchColumn();
                    if ($accType === 'cash') {
                        $payMethod = 'cash';
                    } elseif ($accType === 'mobile') {
                        $payMethod = 'telebirr';
                    } else {
                        $payMethod = 'bank';
                    }
                }
                $txId = finance_record_transaction(
                    'outflow', $amount, $unitTag, 'expense', $expDate,
                    ($desc ?: "የወጪ ክፍያ #{$expId}") . ($payMethod === 'check' ? " [Cheque #{$chequeNumber}]" : ''),
                    'fin_expenses', $expId, null, $payMethod, $bankId
                );
                if ($payMethod === 'check') {
                    cheque_create_linked('issued', $chequeNumber, $bankId, $rcptName ?: $cat, $amount,
                        'fin_expenses', $expId, $txId, $unitTag, "Expense #{$expId}: {$cat}");
                }
            }

            log_activity('finance', 'create', 'fin_expenses', $expId, "Recorded {$amount} ETB expense for {$unitTag} (Status: {$status})");
            flash(current_locale() === 'am' ? '✓ የወጪ መዝገቡ በተሳካ ሁኔታ ተመዝግቧል!' : 'Expense recorded successfully.');
        } elseif (isset($_POST['approve_expense'])) {
            require_role(['super_admin', 'general_manager']);
            $expId = (int)$_POST['expense_id'];
            expense_approve($expId, trim($_POST['override_reason'] ?? '') ?: null);
            flash(current_locale() === 'am' ? '✓ ወጪው ጸድቆ በፋይናንስ መዝገብ ተይዟል።' : 'Expense approved and booked.');
        } elseif (isset($_POST['reject_expense'])) {
            require_role(['super_admin', 'general_manager']);
            $expId = (int)$_POST['expense_id'];
            $rejStmt = db()->prepare("UPDATE fin_expenses SET status = 'rejected', approved_by = ? WHERE id = ? AND status = 'pending'");
            $rejStmt->execute([$currentUser['id'], $expId]);
            if ($rejStmt->rowCount() > 0) {
                log_activity('finance', 'reject', 'fin_expenses', $expId, "Rejected expense #{$expId} by User #{$currentUser['id']}");
                flash(current_locale() === 'am' ? '✕ ወጪው ውድቅ ተደርጓል።' : 'Expense rejected.');
            } else {
                flash(current_locale() === 'am' ? 'ይህ ወጪ ቀድሞ ውሳኔ ስላገኘ ውድቅ ማድረግ አይቻልም።' : 'Only pending expenses can be rejected.', 'error');
            }
        }

        header('Location: ' . BASE_URL . '/modules/finance/expenses.php');
        exit;
    } catch (Throwable $e) {
        flash(current_locale() === 'am' ? 'ስህተት፦ ' . $e->getMessage() : 'Error: ' . $e->getMessage(), 'error');
    }
}

require_once __DIR__ . '/../../includes/header.php';

$bankAccounts = db()->query("SELECT id, bank_name, account_type, account_number FROM fin_bank_accounts ORDER BY id ASC")->fetchAll();

$unitLabels = [
    'dairy'            => ['name' => 'የላም እርባታ (Dairy)', 'color' => '#1b5e20'],
    'poultry'          => ['name' => 'የዶሮ እርባታ (Poultry)', 'color' => '#b71c1c'],
    'fish'             => ['name' => 'የዓሣ እርባታ (Fish Farm)', 'color' => '#0288d1'],
    'feed_production'  => ['name' => 'የመኖና ሰብል (Feed Production)', 'color' => '#f57f17'],
    'veterinary'       => ['name' => 'የእንስሳት ሕክምና (Veterinary)', 'color' => '#4a148c'],
    'warehouse'        => ['name' => 'መጋዘንና ግዢ (Warehouse)', 'color' => '#546e7a'],
    'distribution'     => ['name' => 'ስርጭትና ሱቆች (Distribution)', 'color' => '#00838f'],
    'general_overhead' => ['name' => 'ጠቅላላ አስተዳደር (General Overhead)', 'color' => '#37474f']
];

// Available categories for filter dropdown
$distinctCategories = db()->query("SELECT DISTINCT category FROM fin_expenses WHERE category IS NOT NULL AND category != '' ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);

// Filter Parameters
$filterUnit     = trim($_GET['unit'] ?? '');
$filterPerson   = trim($_GET['person'] ?? '');
$filterCategory = trim($_GET['category'] ?? '');
$filterStatus   = trim($_GET['status'] ?? '');
$filterFrom     = trim($_GET['from_date'] ?? '');
$filterTo       = trim($_GET['to_date'] ?? '');

$where = "1=1";
$params = [];

if (!empty($filterUnit)) {
    $where .= " AND e.unit_tag = ?";
    $params[] = $filterUnit;
}
if (!empty($filterPerson)) {
    $where .= " AND (e.recipient_name LIKE ? OR u.name LIKE ?)";
    $params[] = '%' . $filterPerson . '%';
    $params[] = '%' . $filterPerson . '%';
}
if (!empty($filterCategory)) {
    $where .= " AND e.category = ?";
    $params[] = $filterCategory;
}
if (!empty($filterStatus)) {
    $where .= " AND e.status = ?";
    $params[] = $filterStatus;
}
if (!empty($filterFrom)) {
    $where .= " AND e.expense_date >= ?";
    $params[] = $filterFrom;
}
if (!empty($filterTo)) {
    $where .= " AND e.expense_date <= ?";
    $params[] = $filterTo;
}

// Fetch filtered expenses
$expensesStmt = db()->prepare("
    SELECT e.*, b.bank_name, b.account_type, b.account_number,
           u.name AS requester_name, ru.name AS requester_role,
           app.name AS approver_name, rapp.name AS approver_role
    FROM fin_expenses e
    LEFT JOIN fin_bank_accounts b ON b.id = e.bank_account_id
    LEFT JOIN users u ON u.id = e.requested_by
    LEFT JOIN roles ru ON ru.id = u.role_id
    LEFT JOIN users app ON app.id = e.approved_by
    LEFT JOIN roles rapp ON rapp.id = app.role_id
    WHERE {$where}
    ORDER BY e.expense_date DESC, e.id DESC LIMIT 150
");
$expensesStmt->execute($params);
$expenses = $expensesStmt->fetchAll();

// Calculate Summary Statistics for filtered results
$totalFilteredAmount = 0;
$approvedAmount = 0;
$pendingAmount = 0;
foreach ($expenses as $ex) {
    $totalFilteredAmount += (float)$ex['amount'];
    if ($ex['status'] === 'approved') $approvedAmount += (float)$ex['amount'];
    if ($ex['status'] === 'pending') $pendingAmount += (float)$ex['amount'];
}

// If a specific person is searched, fetch their deep historical analytics
$personStats = null;
if (!empty($filterPerson)) {
    $pStmt = db()->prepare("
        SELECT 
            COUNT(*) as total_trans,
            COALESCE(SUM(amount), 0) as total_spent,
            COALESCE(AVG(amount), 0) as avg_spent,
            MIN(expense_date) as first_trans,
            MAX(expense_date) as last_trans,
            COUNT(DISTINCT unit_tag) as units_count
        FROM fin_expenses e
        LEFT JOIN users u ON u.id = e.requested_by
        WHERE e.status = 'approved' AND (e.recipient_name LIKE ? OR u.name LIKE ?)
    ");
    $pStmt->execute(['%' . $filterPerson . '%', '%' . $filterPerson . '%']);
    $personStats = $pStmt->fetch();
}
?>

<!-- Header Section -->
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px">
    <div>
        <h2 class="mt-0" style="margin-bottom:6px;display:flex;align-items:center;gap:10px">
            <span>💸</span> <?= current_locale() === 'am' ? 'ዕለታዊ ወጪዎች፣ ጥሬ ገንዘብ ማውጫ እና ዝርዝር ማጣሪያ' : 'Expenses & Disbursements' ?>
        </h2>
        <p class="text-muted" style="margin:0;font-size:14px">
            <?= current_locale() === 'am' ? 'የስራ ማስኬጃ ወጪዎች መመዝገቢያ፣ በሰው ስም እና በቀን ዝርዝር መፈለጊያ፣ እና የተሟላ የኦዲት መዝገብ።' : 'Filter expenses by person, date range, department, and view deep transaction histories.' ?>
        </p>
    </div>
    <div style="display:flex;gap:10px">
        <a href="<?= BASE_URL ?>/modules/finance/contracts.php" class="btn" style="background:#4a148c;border-color:#4a148c">
            🤝 <?= current_locale() === 'am' ? 'የኮንትራት ክፍያዎች' : 'Contract Payments' ?>
        </a>
        <a href="<?= BASE_URL ?>/modules/finance/bank_debts.php" class="btn" style="background:#b71c1c;border-color:#b71c1c">
            🏦 <?= current_locale() === 'am' ? 'የባንክ ዕዳ ቁጥጥር' : 'Bank Debt Control' ?>
        </a>
        <a href="<?= BASE_URL ?>/modules/finance/dashboard.php" class="btn secondary">
            📊 <?= current_locale() === 'am' ? 'ዳሽቦርድ' : 'Dashboard' ?>
        </a>
    </div>
</div>

<!-- Modern KPI Cards for Filtered Results -->
<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:16px;margin-bottom:24px">
    <div class="card" style="padding:16px;border-left:5px solid #1976d2;background:linear-gradient(135deg, #ffffff, #f0f7ff)">
        <div style="font-size:12px;font-weight:700;color:#1976d2;text-transform:uppercase">የተጣራው ጠቅላላ ወጪ</div>
        <div style="font-size:24px;font-weight:800;color:#0d47a1;margin:4px 0"><?= number_format($totalFilteredAmount, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">ከተገኙት <?= count($expenses) ?> ግብይቶች ውስጥ</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #2e7d32;background:linear-gradient(135deg, #ffffff, #f1f8e9)">
        <div style="font-size:12px;font-weight:700;color:#2e7d32;text-transform:uppercase">የጸደቀ ወጪ (Approved)</div>
        <div style="font-size:24px;font-weight:800;color:#1b5e20;margin:4px 0"><?= number_format($approvedAmount, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">የተከፈለ ወይም ጸድቆ የወጣ</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #f57f17;background:linear-gradient(135deg, #ffffff, #fffde7)">
        <div style="font-size:12px;font-weight:700;color:#f57f17;text-transform:uppercase">ውሳኔ የሚጠብቅ (Pending)</div>
        <div style="font-size:24px;font-weight:800;color:#e65100;margin:4px 0"><?= number_format($pendingAmount, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">የማኔጅመንት ይሁንታ በመጠባበቅ ላይ</div>
    </div>
</div>

<!-- Deep Person Profile Banner (if person filter is applied) -->
<?php if (!empty($filterPerson) && $personStats && $personStats['total_trans'] > 0): ?>
    <div class="card" style="margin-bottom:24px;padding:20px;background:linear-gradient(135deg, #0d47a1, #1565c0);color:#ffffff;border-radius:10px;box-shadow:0 4px 14px rgba(13,71,161,0.25)">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px">
            <div>
                <span style="background:rgba(255,255,255,0.2);padding:4px 10px;border-radius:20px;font-size:12px;font-weight:600">👤 የአንድ ሰው ጥልቅ የወጪ ታሪክ መዝገብ</span>
                <h3 style="margin:8px 0 4px 0;font-size:22px;color:#ffffff">« <?= h($filterPerson) ?> »</h3>
                <p style="margin:0;font-size:13px;opacity:0.9">
                    በዚህ ስም እስካሁን የተመዘገቡ አጠቃላይ የወጪ ግብይቶች እና የሂሳብ ዝርዝር
                </p>
            </div>
            <div style="display:flex;gap:16px;flex-wrap:wrap">
                <div style="background:rgba(255,255,255,0.15);padding:10px 16px;border-radius:8px;text-align:center">
                    <div style="font-size:11px;opacity:0.85">አጠቃላይ የወጣለት ገንዘብ</div>
                    <div style="font-size:20px;font-weight:800"><?= number_format($personStats['total_spent'], 2) ?> ETB</div>
                </div>
                <div style="background:rgba(255,255,255,0.15);padding:10px 16px;border-radius:8px;text-align:center">
                    <div style="font-size:11px;opacity:0.85">የግብይቶች ብዛት</div>
                    <div style="font-size:20px;font-weight:800"><?= $personStats['total_trans'] ?> ጊዜ</div>
                </div>
                <div style="background:rgba(255,255,255,0.15);padding:10px 16px;border-radius:8px;text-align:center">
                    <div style="font-size:11px;opacity:0.85">የመጀመሪያ - የመጨረሻ ቀን</div>
                    <div style="font-size:13px;font-weight:700;margin-top:4px"><?= eth_date($personStats['first_trans']) ?> — <?= eth_date($personStats['last_trans']) ?></div>
                </div>
                <a href="expenses.php" class="btn" style="background:#ffffff;color:#0d47a1;border:none;align-self:center;font-weight:700">✕ ማጣሪያውን አጥፋ</a>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Comprehensive Multi-Search & Filter Toolbar -->
<div class="card" style="margin-bottom:24px;padding:18px;background:var(--bg-card);border:1px solid var(--border)">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:8px">
        <strong style="font-size:15px;display:flex;align-items:center;gap:6px">
            <span>🔍</span> የላቀ የወጪ መፈለጊያ እና ማጣሪያ (Multi-Filter)
        </strong>
        <?php if (!empty($filterUnit) || !empty($filterPerson) || !empty($filterCategory) || !empty($filterStatus) || !empty($filterFrom) || !empty($filterTo)): ?>
            <a href="expenses.php" style="font-size:12.5px;color:#c62828;text-decoration:none;font-weight:700">
                ↺ ሁሉንም ማጣሪያዎች አጽዳ (Reset All)
            </a>
        <?php endif; ?>
    </div>

    <form method="get" action="expenses.php" style="margin:0">
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:12px;margin-bottom:12px">
            <!-- Person Search -->
            <div>
                <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">👤 በሰው ስም / ተቀባይ / ጠያቂ</label>
                <input type="text" name="person" value="<?= h($filterPerson) ?>" placeholder="የሰው ስም ጽፈው ይፈልጉ..." style="width:100%;padding:8px 10px;font-size:13px;border-radius:6px;border:1px solid var(--border)">
            </div>

            <!-- Date From -->
            <div>
                <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">📅 ከመነሻ ቀን (From)</label>
                <input type="date" name="from_date" value="<?= h($filterFrom) ?>" style="width:100%;padding:7px 10px;font-size:13px;border-radius:6px;border:1px solid var(--border)">
            </div>

            <!-- Date To -->
            <div>
                <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">📅 እስከ ማብቂያ ቀን (To)</label>
                <input type="date" name="to_date" value="<?= h($filterTo) ?>" style="width:100%;padding:7px 10px;font-size:13px;border-radius:6px;border:1px solid var(--border)">
            </div>

            <!-- Department / Unit -->
            <div>
                <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">🏢 የስራ ክፍል (Department)</label>
                <select name="unit" style="width:100%;padding:8px 10px;font-size:13px;border-radius:6px;border:1px solid var(--border)">
                    <option value="">— ሁሉም የስራ ክፍሎች —</option>
                    <?php foreach ($unitLabels as $uKey => $uMeta): ?>
                        <option value="<?= h($uKey) ?>" <?= $filterUnit === $uKey ? 'selected' : '' ?>><?= h($uMeta['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Category -->
            <div>
                <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">📂 የወጪ ምድብ (Category)</label>
                <select name="category" style="width:100%;padding:8px 10px;font-size:13px;border-radius:6px;border:1px solid var(--border)">
                    <option value="">— ሁሉም ምድቦች —</option>
                    <?php foreach ($distinctCategories as $dc): ?>
                        <option value="<?= h($dc) ?>" <?= $filterCategory === $dc ? 'selected' : '' ?>><?= h($dc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Status -->
            <div>
                <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">⚡ የፍቃድ ሁኔታ (Status)</label>
                <select name="status" style="width:100%;padding:8px 10px;font-size:13px;border-radius:6px;border:1px solid var(--border)">
                    <option value="">— ሁሉም ሁኔታዎች —</option>
                    <option value="approved" <?= $filterStatus === 'approved' ? 'selected' : '' ?>>✓ የጸደቁ ብቻ (Approved)</option>
                    <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>⏳ ውሳኔ የሚጠብቁ (Pending)</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>✕ ውድቅ የተደረጉ (Rejected)</option>
                </select>
            </div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px">
            <a href="expenses.php" class="btn secondary" style="padding:7px 16px;font-size:13px">አጽዳ</a>
            <button type="submit" class="btn primary" style="padding:7px 22px;font-size:13px">
                🔎 ፈልግና አጣራ (Filter)
            </button>
        </div>
    </form>
</div>

<!-- Main Layout: Form (Collapsible/Side) & History Table -->
<div style="display:grid;grid-template-columns:360px 1fr;gap:20px;align-items:start">
    <!-- Left Column: Record Expense Form -->
    <div class="card" style="padding:20px;border-top:4px solid #1976d2">
        <h3 style="margin-top:0;font-size:16px;display:flex;align-items:center;gap:8px">
            <span>➕</span> <?= current_locale() === 'am' ? 'አዲስ ወጪ መዝግብ' : 'Record Expense' ?>
        </h3>
        <form method="post"><?= csrf_field() ?>
            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">🏢 የስራ ክፍል (Unit/Department) *</label>
                <select name="unit_tag" required style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                    <?php foreach ($unitLabels as $uKey => $uMeta): ?>
                        <option value="<?= h($uKey) ?>"><?= h($uMeta['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📂 የወጪ ምድብ (Category) *</label>
                <input type="text" name="category" required placeholder="ምሳሌ፦ የእለት ሰራተኞች ክፍያ፣ ነዳጅ፣ እቃ ግዢ" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">👤 ተቀባይ / የወሰደው ሰው ስም (Recipient Name)</label>
                <input type="text" name="recipient_name" placeholder="ገንዘቡን የተቀበለው ሰው ሙሉ ስም" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                <small class="text-muted" style="font-size:11px">በዚህ ስም ወጪዎችን በቀላሉ ለይቶ መፈለግ ይቻላል።</small>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">💰 የወጪ መጠን (ETB) *</label>
                <input type="number" step="0.01" min="0.01" name="amount" required placeholder="0.00" style="width:100%;padding:8px;font-size:14px;font-weight:700;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📅 የወጣበት ቀን (Date) *</label>
                <input type="date" name="expense_date" value="<?= date('Y-m-d') ?>" required style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">🏦 የወጣበት ባንክ / ካዝና</label>
                <select name="bank_account_id" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                    <option value="">— ዋና ካዝና (Petty Cash Vault) —</option>
                    <?php foreach ($bankAccounts as $ba): ?>
                        <option value="<?= (int)$ba['id'] ?>"><?= h($ba['bank_name']) ?> (<?= h($ba['account_type']) ?> - <?= h($ba['account_number']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">💳 የክፍያ ዘዴ (Payment Method)</label>
                <select name="payment_method" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                    <option value="bank">ባንክ (Bank)</option>
                    <option value="cash">ጥሬ ገንዘብ (Cash)</option>
                    <option value="telebirr">Telebirr</option>
                    <option value="check">ቼክ (Cheque — አንድ ጊዜ ብቻ ይቀነሳል)</option>
                </select>
                <input type="text" name="cheque_number" placeholder="የቼክ ቁጥር (ለቼክ ግዴታ / Cheque #)" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border);margin-top:6px">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📝 ዝርዝር መግለጫ (Description)</label>
                <textarea name="description" rows="2" placeholder="የወጪው ዝርዝር ምክንያት..." style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)"></textarea>
            </div>

            <input type="text" name="override_reason" placeholder="Super-admin self-approve override reason (only if approving own)" style="width:100%;padding:8px;margin-bottom:8px">
            <button type="submit" name="record_expense" class="btn primary" style="width:100%;padding:10px;font-size:14px;font-weight:700">
                💾 ወጪውን መዝግብ (Save)
            </button>
        </form>
    </div>

    <!-- Right Column: Filtered Expenses Audit Table -->
    <div class="card" style="padding:20px">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:8px">
            <h3 style="margin:0;font-size:17px;display:flex;align-items:center;gap:8px">
                <span>📜</span> የወጪዎች ማህደር እና ዝርዝር ታሪክ 
                <span class="badge" style="background:#e3f2fd;color:#1976d2;font-size:12px"><?= count($expenses) ?> ግብይቶች</span>
            </h3>
        </div>

        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:13px">
                <thead>
                    <tr style="border-bottom:2px solid var(--border);text-align:left">
                        <th style="padding:10px 8px">ቀን</th>
                        <th style="padding:10px 8px">የስራ ክፍል</th>
                        <th style="padding:10px 8px">ምድብ እና ተቀባይ ሰው</th>
                        <th style="padding:10px 8px">ባንክ/ካዝና</th>
                        <th style="padding:10px 8px">መጠን</th>
                        <th style="padding:10px 8px">ሁኔታ</th>
                        <th style="padding:10px 8px">ያስመዘገበው</th>
                        <th style="padding:10px 8px">ያጸደቀው</th>
                        <th style="padding:10px 8px">እርምጃ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($expenses as $e): 
                        $uInfo = $unitLabels[$e['unit_tag']] ?? ['name' => $e['unit_tag'], 'color' => '#555'];
                    ?>
                        <tr style="border-bottom:1px solid var(--border)">
                            <td style="padding:10px 8px;font-size:12px;white-space:nowrap">
                                📅 <?= eth_date($e['expense_date']) ?>
                            </td>
                            <td style="padding:10px 8px">
                                <a href="expenses.php?unit=<?= urlencode($e['unit_tag']) ?>" style="text-decoration:none">
                                    <span class="badge" style="background:<?= $uInfo['color'] ?>15;color:<?= $uInfo['color'] ?>;font-weight:700">
                                        <?= h($uInfo['name']) ?>
                                    </span>
                                </a>
                            </td>
                            <td style="padding:10px 8px">
                                <strong><?= h($e['category']) ?></strong>
                                <?php if (!empty($e['recipient_name'])): ?>
                                    <div style="font-size:12.5px;margin-top:2px">
                                        <a href="expenses.php?person=<?= urlencode($e['recipient_name']) ?>" title="የዚህን ሰው የወጪ ታሪክ ብቻ አጣራ" style="color:#0d47a1;font-weight:700;text-decoration:none;display:inline-flex;align-items:center;gap:4px;background:#e8eaf6;padding:2px 8px;border-radius:4px">
                                            👤 <?= h($e['recipient_name']) ?> <span style="font-size:10px;opacity:0.7">🔍</span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($e['description'])): ?>
                                    <small class="text-muted" style="display:block;font-style:italic;margin-top:2px"><?= h($e['description']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;font-size:12px">
                                🏦 <?= h($e['bank_name'] ?: 'ካዝና') ?>
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                <strong style="color:#c62828;font-size:14.5px"><?= number_format($e['amount'], 2) ?> ETB</strong>
                            </td>
                            <td style="padding:10px 8px">
                                <?php if ($e['status'] === 'approved'): ?>
                                    <span class="badge" style="background:#e8f5e9;color:#2e7d32;font-weight:700">✓ የጸደቀ</span>
                                <?php elseif ($e['status'] === 'rejected'): ?>
                                    <span class="badge" style="background:#ffebee;color:#c62828;font-weight:700">✕ ውድቅ</span>
                                <?php else: ?>
                                    <span class="badge" style="background:#fff8e1;color:#f57c00;font-weight:700">⏳ ውሳኔ ይጠብቃል</span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;font-size:12px">
                                <a href="expenses.php?person=<?= urlencode($e['requester_name']) ?>" title="የዚህን ሰው ታሪክ እይ" style="color:#283593;font-weight:600;text-decoration:none">
                                    👤 <?= h($e['requester_name']) ?>
                                </a>
                                <br><small class="text-muted"><?= h($e['requester_role']) ?></small>
                            </td>
                            <td style="padding:10px 8px;font-size:12px">
                                <?php if (!empty($e['approver_name'])): ?>
                                    <span style="color:#1b5e20;font-weight:700">🛡️ <?= h($e['approver_name']) ?></span><br>
                                    <small class="text-muted"><?= h($e['approver_role']) ?></small>
                                <?php elseif ($e['status'] === 'pending'): ?>
                                    <span class="text-muted" style="font-style:italic">⏳ ውሳኔ በመጠባበቅ ላይ</span>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                <?php if ($e['status'] === 'pending' && has_role(['super_admin', 'general_manager'])): ?>
                                    <div style="display:flex;gap:4px">
                                        <form method="post" onsubmit="return confirm('ወጪውን ማጽደቅ ይፈልጋሉ?');" style="margin:0">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="expense_id" value="<?= (int)$e['id'] ?>">
                                            <input type="text" name="override_reason" placeholder="override reason" style="width:110px;padding:4px;font-size:11px"><button class="btn success" type="submit" name="approve_expense" style="padding:4px 8px;font-size:11px">✓ አጽድቅ</button>
                                        </form>
                                        <form method="post" onsubmit="return confirm('ወጪውን ውድቅ ማድረግ ይፈልጋሉ?');" style="margin:0">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="expense_id" value="<?= (int)$e['id'] ?>">
                                            <button class="btn danger" type="submit" name="reject_expense" style="padding:4px 8px;font-size:11px">✕ ውድቅ</button>
                                        </form>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($expenses)): ?>
                        <tr><td colspan="9" class="text-muted" style="text-align:center;padding:24px">ምንም የተመዘገበ ወጪ አልተገኘም።</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
