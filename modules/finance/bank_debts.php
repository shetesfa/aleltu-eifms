<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['general_manager', 'finance_officer', 'super_admin']);

$currentUser = current_user();
// Simple interest, actual/365: remaining principal * annual rate% * days/365.
// Example: 10,000 at 10% for 30 days = 82.19 ETB.
function bank_accrued_interest(float $remaining, float $ratePct, ?string $from, string $to, float $unpaid = 0): array {
    $days = 0;
    if ($from) { $days = max(0, (int)((strtotime($to) - strtotime($from)) / 86400)); }
    $accrued = round($unpaid + $remaining * ($ratePct / 100) * $days / 365, 2);
    return [$accrued, $days];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (isset($_POST['record_debt'])) {
            $bankName    = trim($_POST['bank_name'] ?? '');
            $debtNumber  = trim($_POST['debt_number'] ?? '');
            $amount      = (float)$_POST['principal_amount'];
            $dueDate     = trim($_POST['due_date'] ?? '');
            $interest    = (float)($_POST['interest_rate'] ?? 0);
            $notes       = trim($_POST['notes'] ?? '');
            $amount = round($amount, 2);
            $proceedsAccId = !empty($_POST['proceeds_account_id']) ? (int)$_POST['proceeds_account_id'] : null;
            $disbDate = trim($_POST['disbursement_date'] ?? date('Y-m-d'));
            $proceedsRecorded = !empty($_POST['proceeds_received']) ? 1 : 0;
            if ($proceedsRecorded && !$proceedsAccId) throw new InvalidArgumentException('Select the account that received the loan money.');
            if ($interest < 0 || $interest > 100) throw new InvalidArgumentException('Interest rate must be 0-100%.');

            if (empty($bankName) || empty($debtNumber) || empty($dueDate) || $amount <= 0) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'እባክዎ የባንኩን ስም፣ የዕዳ ቁጥር፣ መጠን እና የመክፈያ ቀን በትክክል ያስገቡ።' : 'Please fill all required debt fields.');
            }

            db()->beginTransaction();
            $stmt = db()->prepare("
                INSERT INTO fin_bank_debts (bank_name, debt_number, principal_amount, remaining_amount, interest_rate, due_date, status, notes, proceeds_account_id, disbursement_date, proceeds_recorded, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$bankName, $debtNumber, $amount, $amount, $interest, $dueDate, $notes ?: null, $proceedsAccId, $disbDate, $proceedsRecorded]);
            $debtId = (int)db()->lastInsertId();
            if ($proceedsRecorded) {
                $bStmt = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id = ?");
                $bStmt->execute([$proceedsAccId]);
                $bType = $bStmt->fetchColumn();
                if (!$bType) throw new RuntimeException('Proceeds account not found.');
                $method = ($bType === 'cash') ? 'cash' : (($bType === 'mobile') ? 'telebirr' : 'bank');
                // Borrowed money: cash IN once, liability created. Category is
                // excluded from income/P&L (not revenue).
                finance_record_transaction('inflow', $amount, 'general_overhead', 'bank_loan_proceeds', $disbDate,
                    "Bank loan proceeds {$bankName} ({$debtNumber})", 'fin_bank_debts', $debtId, null, $method, $proceedsAccId);
            }
            db()->commit();

            log_activity('finance', 'create', 'fin_bank_debts', $debtId, "Registered bank loan #{$debtId} ({$bankName} - {$debtNumber}) for {$amount} ETB, Due: {$dueDate}");
            flash(current_locale() === 'am' ? '✓ የባንክ ዕዳው በተሳካ ሁኔታ ተመዝግቧል!' : 'Bank debt recorded successfully.');
        } elseif (isset($_POST['mark_paid'])) {
            $debtId     = (int)$_POST['debt_id'];
            $bankAccId  = !empty($_POST['bank_account_id']) ? (int)$_POST['bank_account_id'] : null;
            $payNotes   = trim($_POST['payment_notes'] ?? '');
            $payDate    = trim($_POST['paid_date'] ?? date('Y-m-d'));
            $interestPaid = round((float)($_POST['interest_amount'] ?? 0), 2);
            $principalPaidInput = isset($_POST['principal_amount']) && $_POST['principal_amount'] !== '' ? round((float)$_POST['principal_amount'], 2) : null;

            db()->beginTransaction();

            $dStmt = db()->prepare("SELECT * FROM fin_bank_debts WHERE id = ? FOR UPDATE");
            $dStmt->execute([$debtId]);
            $debt = $dStmt->fetch();

            if (!$debt || $debt['status'] !== 'active') {
                throw new RuntimeException(current_locale() === 'am' ? 'ይህ የባንክ ዕዳ አልተገኘም ወይም ቀድሞ ተከፍሏል።' : 'Bank debt not found or already paid.');
            }

            $remaining = round((float)$debt['remaining_amount'], 2);
            if ($remaining <= 0) { throw new RuntimeException('Bank debt remaining amount is zero.'); }
            $principalPaid = $principalPaidInput ?? $remaining;
            if ($principalPaid < 0 || $interestPaid < 0 || ($principalPaid + $interestPaid) <= 0) throw new InvalidArgumentException('Enter principal and/or interest greater than zero.');
            if ($principalPaid > $remaining + 0.005) throw new InvalidArgumentException("Principal {$principalPaid} exceeds remaining {$remaining} ETB.");
            $principalPaid = min($principalPaid, $remaining);
            if (strtotime($payDate) > strtotime(date('Y-m-d'))) throw new InvalidArgumentException('Payment date cannot be in the future.');
            $interestFrom = $debt['last_interest_date'] ?? $debt['disbursement_date'] ?? null;
            [$accruedInterest, $interestDays] = bank_accrued_interest($remaining, (float)$debt['interest_rate'], $interestFrom, $payDate, (float)($debt['unpaid_interest'] ?? 0));
            $unpaidInterest = round(max(0, $accruedInterest - $interestPaid), 2);
            $settleAmount = round($principalPaid + $interestPaid, 2);
            $newRemaining = round($remaining - $principalPaid, 2);
            $payMethod = 'bank';
            if ($bankAccId) {
                $bStmt = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id = ?");
                $bStmt->execute([$bankAccId]);
                $bType = $bStmt->fetchColumn();
                $payMethod = ($bType === 'cash') ? 'cash' : (($bType === 'mobile') ? 'telebirr' : 'bank');
            }

            // Mark debt as fully paid, set paid_at and paid_by (Never deleted, archived to history)
            $newStatus = $newRemaining <= 0.005 ? 'paid' : 'active';
            $update = db()->prepare("
                UPDATE fin_bank_debts
                SET status = ?, remaining_amount = ?, bank_account_id = ?, unpaid_interest = ?, last_interest_date = ?, paid_at = IF(?='paid', NOW(), paid_at), paid_by = ?
                WHERE id = ? AND status = 'active' AND remaining_amount = ?
            ");
            $update->execute([$newStatus, $newRemaining, $bankAccId, $unpaidInterest, $payDate, $newStatus, $currentUser['id'], $debtId, $remaining]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException(current_locale() === 'am' ? 'ይህ የባንክ ዕዳ ቀድሞ ተከፍሏል።' : 'Bank debt was already settled.');
            }

            // Record into bank debt payments log
            $pLog = db()->prepare("
                INSERT INTO fin_bank_debt_payments (debt_id, amount, principal_amount, interest_amount, payment_date, bank_account_id, reference_no, notes, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $pLog->execute([$debtId, $settleAmount, $principalPaid, $interestPaid, $payDate, $bankAccId, $debt['debt_number'], $payNotes ?: 'Bank loan repayment', $currentUser['id']]);

            // Outflow exactly once, split: principal = liability repayment
            // (not expense), interest = expense. Total = principal+interest.
            if ($principalPaid > 0) finance_record_transaction('outflow', $principalPaid, 'general_overhead', 'bank_loan_principal', $payDate,
                "Bank loan principal {$debt['bank_name']} ({$debt['debt_number']})", 'fin_bank_debts', $debtId, null, $payMethod, $bankAccId);
            if ($interestPaid > 0) finance_record_transaction('outflow', $interestPaid, 'general_overhead', 'bank_loan_interest', $payDate,
                "Bank loan interest {$debt['bank_name']} ({$debt['debt_number']})", 'fin_bank_debts', $debtId, null, $payMethod, $bankAccId);

            db()->commit();

            log_activity('finance', 'pay', 'fin_bank_debts', $debtId, "Bank loan repayment #{$debtId} principal {$principalPaid} interest {$interestPaid} remaining {$newRemaining} ETB");
            flash(current_locale() === 'am' ? '✓ የባንክ ዕዳው ተከፍሎ ወደ ታሪክ ማህደር (Archive History) ተዛውሯል!' : 'Debt marked as paid and moved to History.');
        }

        header('Location: ' . BASE_URL . '/modules/finance/bank_debts.php');
        exit;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash(current_locale() === 'am' ? 'ስህተት፦ ' . $e->getMessage() : 'Error: ' . $e->getMessage(), 'error');
    }
}

require_once __DIR__ . '/../../includes/header.php';

$bankAccounts = db()->query("SELECT id, bank_name, account_type, account_number FROM fin_bank_accounts ORDER BY id ASC")->fetchAll();

// Fetch all debts
$activeTab = $_GET['tab'] ?? 'active';

$debtsStmt = db()->query("
    SELECT d.*, (SELECT COALESCE(SUM(amount),0) FROM fin_bank_debt_payments p WHERE p.debt_id=d.id) AS paid_total, (SELECT COALESCE(SUM(interest_amount),0) FROM fin_bank_debt_payments p WHERE p.debt_id=d.id) AS interest_paid, (SELECT MAX(payment_date) FROM fin_bank_debt_payments p WHERE p.debt_id=d.id) AS last_payment_date,
           b.bank_name AS payment_bank_name,
           u.name AS paid_by_name
    FROM fin_bank_debts d
    LEFT JOIN fin_bank_accounts b ON b.id = d.bank_account_id
    LEFT JOIN users u ON u.id = d.paid_by
    ORDER BY d.due_date ASC, d.id DESC
");
$allDebts = $debtsStmt->fetchAll();

$today = date('Y-m-d');

// Categorize debts and calculate reminders
$activeDebts = [];
$paidDebts   = [];
$overdueDebts = [];
$upcomingWeekDebts = [];

$totalActiveAmount  = 0;
$totalPaidAmount    = 0;
$totalOverdueAmount = 0;

foreach ($allDebts as $d) {
    if ($d['status'] === 'paid') {
        $paidDebts[] = $d;
        $totalPaidAmount += (float)($d['paid_total'] ?? 0);
    } else {
        $activeDebts[] = $d;
        $totalActiveAmount += (float)$d['remaining_amount'];

        $diffDays = (int)((strtotime($d['due_date']) - strtotime($today)) / 86400);
        if ($diffDays < 0) {
            $overdueDebts[] = $d;
            $totalOverdueAmount += (float)$d['remaining_amount'];
        } elseif ($diffDays <= 7) {
            $upcomingWeekDebts[] = $d;
        }
    }
}
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;flex-wrap:wrap;gap:12px">
    <div>
        <h2 class="mt-0" style="margin-bottom:6px;display:flex;align-items:center;gap:10px">
            <span>🏦</span> <?= current_locale() === 'am' ? 'የባንክ ዕዳ እና ብድር መቆጣጠሪያ ስርዓት' : 'Bank Debt & Loan Control' ?>
        </h2>
        <p class="text-muted" style="margin:0;font-size:14px">
            <?= current_locale() === 'am' ? 'የባንክ ብድር መመዝገቢያ፣ የ1 ሳምንት ቅድመ-ማስታወሻ፣ የቀን ተቀን አስቸኳይ ማሳሰቢያ፣ እና የክፍያ ታሪክ ማህደር።' : 'Track bank loans, automated 7-day reminders, daily overdue alerts, and permanent payment history.' ?>
        </p>
    </div>
    <div style="display:flex;gap:10px">
        <a href="<?= BASE_URL ?>/modules/finance/expenses.php" class="btn secondary">
            💸 <?= current_locale() === 'am' ? 'ወደ ወጪዎች ገጽ' : 'Expenses' ?>
        </a>
        <a href="<?= BASE_URL ?>/modules/finance/bank_accounts.php" class="btn secondary">
            🏦 <?= current_locale() === 'am' ? 'የባንክ ሂሳቦች' : 'Bank Accounts' ?>
        </a>
    </div>
</div>

<!-- Critical Alert Banners (Daily Real-time Reminder) -->
<?php if (!empty($overdueDebts)): ?>
    <div class="card" style="margin-bottom:20px;padding:16px 20px;background:linear-gradient(135deg, #b71c1c, #d32f2f);color:#ffffff;border-radius:8px;box-shadow:0 4px 14px rgba(183,28,28,0.3)">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px">
            <div style="display:flex;align-items:center;gap:12px">
                <span style="font-size:32px">🚨</span>
                <div>
                    <h3 style="margin:0;font-size:18px;color:#fff">አስቸኳይ ዕለታዊ ማሳሰቢያ፦ የመክፈያ ቀናቸው ያለፈ የባንክ ዕዳዎች አሉ!</h3>
                    <p style="margin:4px 0 0 0;font-size:13px;opacity:0.95">
                        ያልተከፈሉ <strong><?= count($overdueDebts) ?></strong> የባንክ ዕዳዎች ቀነ-ቀጠሯቸው አልፏል (ድምር፦ <strong><?= number_format($totalOverdueAmount, 2) ?> ETB</strong>)። እባክዎ አሁኑኑ ክፍያውን ፈጽመው "Paid" ያድርጉ!
                    </p>
                </div>
            </div>
            <a href="?tab=overdue" class="btn" style="background:#ffffff;color:#b71c1c;font-weight:800;border:none">
                ቀነ-ቀጠሯቸው ያለፉትን አሳይ (<?= count($overdueDebts) ?>)
            </a>
        </div>
    </div>
<?php endif; ?>

<?php if (!empty($upcomingWeekDebts)): ?>
    <div class="card" style="margin-bottom:20px;padding:14px 18px;background:linear-gradient(135deg, #fff8e1, #ffecb3);border:1px solid #ffe082;border-radius:8px">
        <div style="display:flex;align-items:center;gap:10px">
            <span style="font-size:24px">⚠️</span>
            <div>
                <strong style="font-size:15px;color:#b78103">የ1 ሳምንት ቅድመ-ማስታወሻ፦</strong>
                <span style="font-size:13px;color:#5d4037">
                    የሚቀጥሉት <strong><?= count($upcomingWeekDebts) ?></strong> የባንክ ዕዳዎች በ 7 ቀናት ውስጥ የመክፈያ ቀናቸው ይደርሳል! እባክዎ የገንዘብ ዝግጅት ያድርጉ።
                </span>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Summary KPI Cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:16px;margin-bottom:24px">
    <div class="card" style="padding:16px;border-left:5px solid #1976d2;background:linear-gradient(135deg, #ffffff, #f0f7ff)">
        <div style="font-size:12px;font-weight:700;color:#1976d2;text-transform:uppercase">ያልተከፈለ ንቁ የባንክ ዕዳ</div>
        <div style="font-size:24px;font-weight:800;color:#0d47a1;margin:4px 0"><?= number_format($totalActiveAmount, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">በአጠቃላይ <?= count($activeDebts) ?> ንቁ ዕዳዎች</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #c62828;background:linear-gradient(135deg, #ffffff, #ffebee)">
        <div style="font-size:12px;font-weight:700;color:#c62828;text-transform:uppercase">ቀነ-ቀጠሮ ያለፈበት (Overdue)</div>
        <div style="font-size:24px;font-weight:800;color:#b71c1c;margin:4px 0"><?= number_format($totalOverdueAmount, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:#c62828;font-weight:700"><?= count($overdueDebts) ?> አስቸኳይ ዕዳዎች</div>
    </div>
    <div class="card" style="padding:16px;border-left:5px solid #2e7d32;background:linear-gradient(135deg, #ffffff, #e8f5e9)">
        <div style="font-size:12px;font-weight:700;color:#2e7d32;text-transform:uppercase">ሙሉ በሙሉ የተከፈሉ (Paid)</div>
        <div style="font-size:24px;font-weight:800;color:#1b5e20;margin:4px 0"><?= number_format($totalPaidAmount, 2) ?> <span style="font-size:14px;font-weight:600">ETB</span></div>
        <div style="font-size:12px;color:var(--text-muted)">በታሪክ ማህደር የተቀመጡ፦ <?= count($paidDebts) ?></div>
    </div>
</div>

<!-- Layout: Left Form + Right Debts List -->
<div style="display:grid;grid-template-columns:360px 1fr;gap:20px;align-items:start">
    <!-- Left Column: Record Bank Debt -->
    <div class="card" style="padding:20px;border-top:4px solid #b71c1c">
        <h3 style="margin-top:0;font-size:16px;color:#b71c1c;display:flex;align-items:center;gap:8px">
            <span>➕</span> አዲስ የባንክ ዕዳ መዝግብ
        </h3>
        <p class="text-muted" style="font-size:12px;margin-bottom:14px">
            የባንክ ብድር ወይም ዕዳ መረጃና የመክፈያ ቀኑን እዚህ ይመዝግቡ።
        </p>
        <form method="post"><?= csrf_field() ?>
            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">🏦 የባንኩ ስም (Bank Name) *</label>
                <input type="text" name="bank_name" required placeholder="ምሳሌ፦ የኢትዮጵያ ንግድ ባንክ፣ አቢሲኒያ ባንክ" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">🔢 የዕዳ / ብድር መለያ ቁጥር (Debt/Loan No) *</label>
                <input type="text" name="debt_number" required placeholder="ምሳሌ፦ LN-CBE-2026-901" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">💰 የዕዳው መጠን (ETB) *</label>
                <input type="number" step="0.01" min="1" name="principal_amount" required placeholder="0.00" style="width:100%;padding:8px;font-size:15px;font-weight:800;border-radius:4px;border:1px solid var(--border);color:#b71c1c">
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📅 የመክፈያ ቀን (Due Date) *</label>
                <input type="date" name="due_date" required style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
                <small class="text-muted" style="font-size:11px">ሲስተሙ ይህ ቀን ከመድረሱ 1 ሳምንት በፊት ጀምሮ እና ካለፈ በኋላ በየቀኑ ያሳስባል።</small>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">📈 የዓመት የወለድ መጠን (Annual Interest Rate %)</label>
                <input type="number" step="0.01" min="0" name="interest_rate" value="0.00" style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)">
            </div>

            <div class="form-group" style="margin-bottom:14px">
                <label style="font-size:12.5px;font-weight:700">📝 ማስታወሻ / ዓላማ</label>
                <textarea name="notes" rows="2" placeholder="የብድሩ ምክንያት ወይም ማስታወሻ..." style="width:100%;padding:8px;font-size:13px;border-radius:4px;border:1px solid var(--border)"></textarea>
            </div>

            <div class="form-group" style="margin-bottom:12px">
                <label style="font-size:12.5px;font-weight:700">💵 ገንዘቡ የገባበት ሂሳብ (Proceeds account)</label>
                <select name="proceeds_account_id" style="width:100%;padding:8px;font-size:13px">
                    <option value="">— ምረጥ —</option>
                    <?php foreach (($bankAccounts ?? []) as $ba): ?><option value="<?= (int)$ba['id'] ?>"><?= h($ba['bank_name']) ?></option><?php endforeach; ?>
                </select>
                <label style="font-size:12.5px"><input type="checkbox" name="proceeds_received" value="1" checked> ገንዘቡ አሁን ገብቷል (add inflow once; uncheck for old debt already spent)</label>
                <input type="date" name="disbursement_date" value="<?= date('Y-m-d') ?>" style="width:100%;padding:8px;font-size:13px;margin-top:6px">
            </div>
            <button type="submit" name="record_debt" class="btn primary" style="width:100%;padding:10px;font-size:14px;font-weight:700;background:#b71c1c;border-color:#b71c1c">
                💾 ዕዳውን መዝግብ (Save Debt)
            </button>
        </form>
    </div>

    <!-- Right Column: Debts Tabbed View -->
    <div class="card" style="padding:20px">
        <!-- Navigation Tabs -->
        <div style="display:flex;gap:10px;border-bottom:2px solid var(--border);padding-bottom:12px;margin-bottom:16px;flex-wrap:wrap">
            <a href="?tab=active" class="btn <?= $activeTab === 'active' ? 'primary' : 'secondary' ?>" style="font-size:13px;padding:6px 14px">
                ⚡ ንቁ እና የሚጠበቁ ዕዳዎች (<?= count($activeDebts) ?>)
            </a>
            <a href="?tab=overdue" class="btn <?= $activeTab === 'overdue' ? 'danger' : 'secondary' ?>" style="font-size:13px;padding:6px 14px">
                🚨 ቀነ-ቀጠሮ ያለፈባቸው (<?= count($overdueDebts) ?>)
            </a>
            <a href="?tab=paid" class="btn <?= $activeTab === 'paid' ? '' : 'secondary' ?>" style="font-size:13px;padding:6px 14px;background:<?= $activeTab === 'paid' ? '#1b5e20' : '' ?>;border-color:<?= $activeTab === 'paid' ? '#1b5e20' : '' ?>">
                📜 የተከፈሉ ዕዳዎች ማህደር / ታሪክ (<?= count($paidDebts) ?>)
            </a>
        </div>

        <?php
        $displayList = $activeDebts;
        if ($activeTab === 'overdue') {
            $displayList = $overdueDebts;
        } elseif ($activeTab === 'paid') {
            $displayList = $paidDebts;
        }
        ?>

        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:13px">
                <thead>
                    <tr style="border-bottom:2px solid var(--border);text-align:left">
                        <th style="padding:10px 8px">የባንክ ስም እና የዕዳ ቁጥር</th>
                        <th style="padding:10px 8px">መጠን (ETB)</th>
                        <th style="padding:10px 8px">የመክፈያ ቀን (Due Date)</th>
                        <th style="padding:10px 8px">የማስታወሻ ሁኔታ (Alert Status)</th>
                        <th style="padding:10px 8px">ሁኔታ</th>
                        <th style="padding:10px 8px">እርምጃ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($displayList as $d):
                        $isPaid = ($d['status'] === 'paid');
                        $diffDays = (int)((strtotime($d['due_date']) - strtotime($today)) / 86400);
                    ?>
                        <tr style="border-bottom:1px solid var(--border);background:<?= (!$isPaid && $diffDays < 0) ? 'rgba(211,47,47,0.04)' : '' ?>">
                            <td style="padding:10px 8px">
                                <strong style="font-size:14px;color:#0d47a1">🏦 <?= h($d['bank_name']) ?></strong>
                                <div style="font-size:12px;color:var(--text-muted);margin-top:2px">
                                    ቁጥር፦ <code><?= h($d['debt_number']) ?></code>
                                </div>
                                <?php if (!empty($d['notes'])): ?>
                                    <small class="text-muted" style="display:block;font-style:italic;margin-top:2px"><?= h($d['notes']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                <strong style="color:#b71c1c;font-size:15px"><?= number_format($d['remaining_amount'], 2) ?> ETB remaining</strong><div style="font-size:11px">Principal <?= number_format($d['principal_amount'],2) ?> · Paid <?= number_format($d['paid_total'] ?? 0,2) ?> · Interest paid <?= number_format($d['interest_paid'] ?? 0,2) ?></div>
                                <?php if ((float)$d['interest_rate'] > 0): ?>
                                    <div style="font-size:11px;color:var(--text-muted)">ወለድ፦ <?= number_format($d['interest_rate'], 1) ?>%</div>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                📅 <?= eth_date($d['due_date']) ?>
                                <div style="font-size:11px;color:var(--text-muted)">(<?= $d['due_date'] ?>)</div>
                            </td>
                            <td style="padding:10px 8px">
                                <?php if ($isPaid): ?>
                                    <span class="badge" style="background:#e8f5e9;color:#2e7d32;font-weight:700">✓ ሙሉ የተከፈለ</span>
                                    <div style="font-size:11px;color:#555;margin-top:2px">የተከፈለበት፦ <?= eth_date($d['paid_at']) ?></div>
                                <?php elseif ($diffDays < 0): ?>
                                    <span class="badge" style="background:#ffebee;color:#c62828;font-weight:800;animation:pulse 2s infinite">
                                        🚨 ቀነ-ቀጠሮው ካለፈ <?= abs($diffDays) ?> ቀናት ሆኑት! (የቀን ማሳሰቢያ)
                                    </span>
                                <?php elseif ($diffDays === 0): ?>
                                    <span class="badge" style="background:#fff3e0;color:#e65100;font-weight:800">
                                        🔔 ዛሬ የመክፈያ ቀን ነው!
                                    </span>
                                <?php elseif ($diffDays <= 7): ?>
                                    <span class="badge" style="background:#fffde7;color:#f57f17;font-weight:700">
                                        ⚠️ <?= $diffDays ?> ቀናት ብቻ ቀሩት (ቅድመ-ማስታወሻ)
                                    </span>
                                <?php else: ?>
                                    <span class="badge" style="background:#e3f2fd;color:#1565c0">
                                        ⏳ <?= $diffDays ?> ቀናት ይቀራሉ
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px">
                                <?php if ($isPaid): ?>
                                    <span class="badge" style="background:#e8f5e9;color:#2e7d32">በታሪክ ማህደር ተቀምጧል</span>
                                <?php else: ?>
                                    <span class="badge" style="background:#fff8e1;color:#b78103">ክፍያ ይጠብቃል</span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:10px 8px;white-space:nowrap">
                                <?php if (!$isPaid): ?>
                                    <details>
                                        <summary class="btn success" style="padding:4px 10px;font-size:12px;font-weight:700;cursor:pointer;display:inline-block">
                                            ✓ ተከፍሏል (Paid)
                                        </summary>
                                        <div style="position:absolute;z-index:99;background:#fff;border:1px solid #ccc;padding:12px;border-radius:6px;box-shadow:0 4px 12px rgba(0,0,0,0.15);width:260px;margin-top:4px">
                                            <form method="post"><?= csrf_field() ?>
                                                <input type="hidden" name="debt_id" value="<?= (int)$d['id'] ?>">
                                                <div style="font-size:12px;font-weight:700;margin-bottom:6px">የተከፈለበትን ባንክ/ካዝና ይምረጡ፦</div>
                                                <select name="bank_account_id" style="width:100%;padding:4px;font-size:12px;margin-bottom:8px">
                                                    <option value="">— ጥሬ ገንዘብ / ዋና ካዝና —</option>
                                                    <?php foreach ($bankAccounts as $ba): ?>
                                                        <option value="<?= (int)$ba['id'] ?>"><?= h($ba['bank_name']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <div style="font-size:12px;font-weight:700">Principal ETB (remaining <?= number_format($d['remaining_amount'],2) ?>)</div>
                                                <input type="number" step="0.01" min="0" max="<?= h($d['remaining_amount']) ?>" name="principal_amount" value="<?= h($d['remaining_amount']) ?>" style="width:100%;padding:4px;margin-bottom:6px">
                                                <?php [$suggestedInterest, $interestDays] = bank_accrued_interest((float)$d['remaining_amount'], (float)$d['interest_rate'], $d['last_interest_date'] ?? $d['disbursement_date'] ?? null, date('Y-m-d'), (float)($d['unpaid_interest'] ?? 0)); ?>
                                                <div style="font-size:12px;font-weight:700">Interest ETB (ወለድ)</div>
                                                <input type="number" step="0.01" min="0" name="interest_amount" value="<?= number_format($suggestedInterest, 2, '.', '') ?>" style="width:100%;padding:4px;margin-bottom:6px">
                                                <div style="font-size:11px;color:#555;margin-bottom:6px">Suggested: <?= number_format($d['remaining_amount'],2) ?> × <?= number_format($d['interest_rate'],2) ?>% × <?= $interestDays ?> days / 365<?= !empty($d['unpaid_interest']) ? ' + unpaid '.number_format($d['unpaid_interest'],2) : '' ?> = <strong><?= number_format($suggestedInterest,2) ?> ETB</strong> (editable; unpaid part carries forward, not double-counted)</div>
                                                <div style="font-size:12px;font-weight:700;margin-bottom:4px">የክፍያ ቀን፦</div>
                                                <input type="date" name="paid_date" value="<?= date('Y-m-d') ?>" style="width:100%;padding:4px;font-size:12px;margin-bottom:8px">
                                                <label style="display:block;font-size:12px;margin-bottom:8px"><input type="checkbox" required> እርግጠኛ ነኝ፣ ክፍያው ተፈጽሟል</label>
                                                <button type="submit" name="mark_paid" class="btn primary" style="width:100%;padding:6px;font-size:12px;font-weight:700">
                                                    ክፍያውን አጽድቅ (Confirm Paid)
                                                </button>
                                            </form>
                                        </div>
                                    </details>
                                <?php else: ?>
                                    <span style="font-size:11px;color:#2e7d32;font-weight:700">✓ የተከፈለ</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($displayList)): ?>
                        <tr><td colspan="6" class="text-muted" style="text-align:center;padding:24px">ምንም የተገኘ የባንክ ዕዳ የለም።</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
