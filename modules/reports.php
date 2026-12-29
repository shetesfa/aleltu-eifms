<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/charts.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['super_admin', 'general_manager', 'hr_officer']);
require_once __DIR__ . '/../includes/header.php';

// ---- Milk yield, last 7 days ----
$milkRows = db()->query(
    "SELECT s.session_date AS d, COALESCE(SUM(e.yield_liters),0) AS total
     FROM dairy_milking_sessions s
     LEFT JOIN dairy_milk_yield_entries e ON e.milking_session_id = s.id
     WHERE s.session_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
     GROUP BY s.session_date ORDER BY s.session_date"
)->fetchAll();
$milkByDate = [];
foreach ($milkRows as $r) { $milkByDate[$r['d']] = (float) $r['total']; }
$milkLabels = $milkValues = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days"));
    $w = (int)date('w', strtotime($d));
    $dayName = current_locale() === 'am' ? mb_substr(EthiopianDate::$weekdays[$w], 0, 3) : date('D', strtotime($d));
    $ethShort = eth_date($d, 'short');
    $dayNum = explode('/', $ethShort)[0] ?? '';
    $milkLabels[] = current_locale() === 'am' ? "{$dayName} {$dayNum}" : date('D', strtotime($d));
    $milkValues[] = round($milkByDate[$d] ?? 0, 1);
}

// ---- Egg collection, last 7 days ----
$eggRows = db()->query(
    "SELECT collection_date AS d, SUM(whole_count + cracked_count + broken_count) AS total
     FROM poultry_egg_collections
     WHERE collection_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
     GROUP BY collection_date ORDER BY collection_date"
)->fetchAll();
$eggByDate = [];
foreach ($eggRows as $r) { $eggByDate[$r['d']] = (int) $r['total']; }
$eggLabels = $eggValues = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days"));
    $w = (int)date('w', strtotime($d));
    $dayName = current_locale() === 'am' ? mb_substr(EthiopianDate::$weekdays[$w], 0, 3) : date('D', strtotime($d));
    $ethShort = eth_date($d, 'short');
    $dayNum = explode('/', $ethShort)[0] ?? '';
    $eggLabels[] = current_locale() === 'am' ? "{$dayName} {$dayNum}" : date('D', strtotime($d));
    $eggValues[] = $eggByDate[$d] ?? 0;
}

// ---- Cash flow: inflow vs outflow, last 6 Ethiopian months ----
[$curY, $curM] = EthiopianDate::today();
$cashLabels = $cashIn = $cashOut = [];
for ($i = 5; $i >= 0; $i--) {
    $m = $curM - $i;
    $y = $curY;
    while ($m <= 0) {
        $m += 13;
        $y -= 1;
    }
    $monthRange = EthiopianDate::ethMonthRange($y, $m);
    $monthName = EthiopianDate::$months[$m] ?? "ወር {$m}";
    $cashLabels[] = $y !== $curY ? "{$monthName} '{$y}" : $monthName; // always named month (incl. ጳጉሜን 13), never M13
    
    $stmt = db()->prepare("SELECT direction, COALESCE(SUM(amount), 0) AS total 
                           FROM fin_transactions 
                           WHERE category NOT IN ('opening_balance','internal_transfer') AND transaction_date BETWEEN ? AND ? GROUP BY direction");
    $stmt->execute([$monthRange['from'], $monthRange['to']]);
    $totals = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    
    $cashIn[]  = round((float)($totals['inflow'] ?? 0));
    $cashOut[] = round((float)($totals['outflow'] ?? 0));
}

// ---- Warehouse stock levels by item ----
$stockRows = db()->query(
    "SELECT i.name, i.unit, COALESCE(SUM(b.quantity_on_hand),0) AS total
     FROM wh_stock_items i LEFT JOIN wh_stock_batches b ON b.stock_item_id = i.id
     GROUP BY i.id ORDER BY total DESC LIMIT 8"
)->fetchAll();
$stockLabels = array_map(fn ($r) => mb_strimwidth($r['name'], 0, 10, '…') . ' (' . $r['unit'] . ')', $stockRows);
$stockValues = array_map(fn ($r) => round((float) $r['total'], 1), $stockRows);

// ---- Top expense categories (approved, all-time) ----
$expenseRows = db()->query(
    "SELECT category, SUM(amount) AS total FROM (
        SELECT category, amount FROM fin_expenses WHERE status IN ('approved','paid') AND category NOT LIKE '%(Salary Advance)%' AND category NOT LIKE '%(Staff Loan)%'
        UNION ALL
        SELECT 'Bank loan interest' AS category, amount FROM fin_transactions WHERE direction='outflow' AND category='bank_loan_interest'
     ) x GROUP BY category ORDER BY total DESC LIMIT 6"
)->fetchAll();
$expenseLabels = array_map(fn ($r) => mb_strimwidth($r['category'], 0, 12, '…'), $expenseRows);
$expenseValues = array_map(fn ($r) => round((float) $r['total']), $expenseRows);
?>
<h2 class="mt-0">📈 <?= h(t('nav.reports', 'Reports & Analytics')) ?></h2>
<p class="text-muted"><?= current_locale() === 'am' ? 'የድርጅቱ አጠቃላይ የቀጥታ መረጃ ትንታኔ እና ገላጭ ግራፎች — የወተት ምርት፣ የእንቁላል ስብሰባ፣ የገንዘብ ፍሰት እና የክምችት መጠን' : 'Company-wide view, built from live data across every module — no separate export step needed.' ?></p>

<div class="card no-print">
    <button class="btn secondary" onclick="window.print()">🖨️ <?= current_locale() === 'am' ? 'ሪፖርቱን አትም / በ PDF አስቀምጥ' : 'Print / Save as PDF' ?></button>
    <p class="text-muted" style="margin-top:8px;margin-bottom:0"><?= current_locale() === 'am' ? 'የኮምፒውተርዎን ፕሪንተር ወይም "Save as PDF" በመምረጥ በቀላሉ ፒዲኤፍ ማውጣት ይችላሉ።' : 'Uses your browser\'s own print dialog — choose "Save as PDF" as the destination. No extra software needed.' ?></p>
</div>

<div class="card">
    <h3><?= current_locale() === 'am' ? 'የወተት ምርት — ያለፉት 7 ቀናት (በሊትር)' : 'Milk Production — Last 7 Days (liters)' ?></h3>
    <?= svg_line_chart($milkLabels, $milkValues, 'L') ?>
</div>

<div class="card">
    <h3><?= current_locale() === 'am' ? 'የእንቁላል ስብሰባ — ያለፉት 7 ቀናት (በቁጥር)' : 'Egg Collection — Last 7 Days (count)' ?></h3>
    <?= svg_bar_chart($eggLabels, $eggValues, current_locale() === 'am' ? 'እንቁላል' : 'eggs') ?>
</div>

<div class="card">
    <h3><?= current_locale() === 'am' ? 'የገንዘብ ፍሰት ገቢ እና ወጪ — ያለፉት 6 ወራት (በብር)' : 'Cash Flow — Last 6 Months (ETB)' ?></h3>
    <?= svg_grouped_bar_chart($cashLabels, $cashIn, $cashOut, current_locale() === 'am' ? 'ገቢ' : 'Inflow', current_locale() === 'am' ? 'ወጪ' : 'Outflow') ?>
</div>

<div class="card">
    <h3><?= current_locale() === 'am' ? 'የመጋዘን ክምችት በዕቃ ዓይነት' : 'Warehouse Stock by Item (current)' ?></h3>
    <?= svg_bar_chart($stockLabels, $stockValues) ?>
</div>

<div class="card">
    <h3><?= current_locale() === 'am' ? 'ዋና ዋና የወጪ ዓይነቶች (የተፈቀዱ ወጪዎች በብር)' : 'Top Expense Categories (approved, all-time, ETB)' ?></h3>
    <?= svg_bar_chart($expenseLabels, $expenseValues) ?>
</div>

<?php
// ---- HR summary (hr_officer / GM / super_admin) ----
$hrCounts = db()->query("SELECT SUM(status IN ('active','on_leave')) AS active_cnt, SUM(status='terminated') AS terminated_cnt, SUM(department_id IS NULL AND status IN ('active','on_leave')) AS no_dept_cnt FROM employees")->fetch();
$hrDraft = db()->query("SELECT COUNT(DISTINCT r.id) AS runs, COALESCE(SUM(p.net_pay),0) AS net FROM fin_payroll_runs r LEFT JOIN fin_payslips p ON p.payroll_run_id=r.id WHERE r.status='draft'")->fetch();
try { $hrLoans = (float) db()->query("SELECT COALESCE(SUM(remaining_amount),0) FROM fin_staff_loans WHERE status='active'")->fetchColumn(); }
catch (Throwable) { $hrLoans = 0.0; }
$hrPendingLeave = (int) db()->query("SELECT COUNT(*) FROM leave_requests WHERE status='pending'")->fetchColumn();
?>
<div class="card">
    <h3><?= current_locale() === 'am' ? 'የሰራተኞች (HR) ማጠቃለያ' : 'Human Resources Summary' ?></h3>
    <p><?= current_locale() === 'am' ? 'ንቁ ሰራተኞች' : 'Active staff' ?>: <strong><?= (int)($hrCounts['active_cnt'] ?? 0) ?></strong>
       &bull; <?= current_locale() === 'am' ? 'የተሰናበቱ' : 'Terminated' ?>: <strong><?= (int)($hrCounts['terminated_cnt'] ?? 0) ?></strong>
       &bull; <?= current_locale() === 'am' ? 'መምሪያ የሌላቸው ንቁ' : 'Active without department' ?>: <strong><?= (int)($hrCounts['no_dept_cnt'] ?? 0) ?></strong></p>
    <p><?= current_locale() === 'am' ? 'ረቂቅ ደመወዝ ዙሮች' : 'Draft payroll runs' ?>: <strong><?= (int)$hrDraft['runs'] ?></strong>
       (<?= number_format((float)$hrDraft['net'], 2) ?> ETB)
       &bull; <?= current_locale() === 'am' ? 'ያልተከፈለ የሰራተኞች ብድር' : 'Staff loans outstanding' ?>: <strong><?= number_format($hrLoans, 2) ?> ETB</strong>
       &bull; <?= current_locale() === 'am' ? 'በጥበቃ ላይ ያሉ የፈቃድ ጥያቄዎች' : 'Pending leave requests' ?>: <strong><?= $hrPendingLeave ?></strong></p>
    <p>
        <a class="btn secondary" href="<?= BASE_URL ?>/modules/finance/payroll.php"><?= current_locale() === 'am' ? 'ደመወዝ' : 'Payroll' ?></a>
        <a class="btn secondary" href="<?= BASE_URL ?>/modules/finance/staff_loans.php"><?= current_locale() === 'am' ? 'የሰራተኞች ብድር' : 'Staff Loans' ?></a>
        <a class="btn secondary" href="<?= BASE_URL ?>/modules/employees/list.php"><?= current_locale() === 'am' ? 'የሰራተኞች ዝርዝር' : 'Employee Directory' ?></a>
        <a class="btn secondary" href="<?= BASE_URL ?>/modules/employees/attendance.php"><?= current_locale() === 'am' ? 'መገኘት' : 'Attendance' ?></a>
        <a class="btn secondary" href="<?= BASE_URL ?>/modules/employees/leave.php"><?= current_locale() === 'am' ? 'ፈቃድ' : 'Leave' ?></a>
    </p>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
