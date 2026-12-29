<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['super_admin', 'general_manager', 'hr_officer']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (isset($_POST['decision'])) {
            // No employees.approve permission gate: the role gate above
            // (super_admin / general_manager / hr_officer) is the authority,
            // so hr_officer can approve.
            $decision = $_POST['decision'];
            $leaveId  = (int)$_POST['leave_id'];
            if ($decision === 'approve') {
                // Nobody except super_admin approves their own leave.
                $actor = current_user();
                $actorRole = $actor['role'] ?? $actor['role_name'] ?? '';
                if ($actorRole !== 'super_admin') {
                    $ownStmt = db()->prepare(
                        "SELECT e.id FROM leave_requests l
                         JOIN employees e ON e.id = l.employee_id
                         WHERE l.id = ? AND e.user_id = ? LIMIT 1"
                    );
                    $ownStmt->execute([$leaveId, (int)($actor['id'] ?? 0)]);
                    if ($ownStmt->fetchColumn()) {
                        throw new RuntimeException(current_locale() === 'am'
                            ? 'የራስዎን የፈቃድ ጥያቄ ማጽደቅ አይችሉም፤ ሌላ ኃላፊ እንዲያጸድቀው ያድርጉ።'
                            : 'You cannot approve your own leave request; another approver must decide it.');
                    }
                }
            }
            leave_decide($leaveId, $decision);
            $uName = (function_exists('current_user') && current_user()) ? (current_user()['full_name'] ?? current_user()['name'] ?? 'system') : 'system';
            log_activity('employees', $decision, 'leave_requests', $leaveId, "Leave {$decision} by " . $uName);
            flash(current_locale() === 'am' ? ($decision === 'approve' ? '✓ የፈቃድ ጥያቄው ጸድቋል፤ ወደ መገኘት መዝገብ ተላልፏል!' : '✕ የፈቃድ ጥያቄው ውድቅ ተደርጓል!') : ('Leave request ' . $decision . 'd.'));
        } else {
            $newId = leave_request_create((int)$_POST['employee_id'], $_POST['start_date'], $_POST['end_date'], $_POST['reason'] ?? '', $_POST['leave_type'] ?? 'annual');
            log_activity('employees', 'create', 'leave_requests', $newId, "Leave {$_POST['start_date']} to {$_POST['end_date']}");
            // Notify HR
            $empStmt = db()->prepare("SELECT full_name, employee_number FROM employees WHERE id = ?");
            $empStmt->execute([(int)$_POST['employee_id']]);
            $empRow = $empStmt->fetch() ?: [];
            notify_role('hr_officer', 'New Leave Request',
                ($empRow['full_name'] ?? 'Employee') . ' (' . ($empRow['employee_number'] ?? '') . ') '
                . $_POST['start_date'] . ' to ' . $_POST['end_date'] . ' (#' . $newId . ') requires approval.',
                BASE_URL . '/modules/employees/leave.php');
            flash(current_locale() === 'am' ? '✓ የፈቃድ ጥያቄው በተሳካ ሁኔታ ቀርቧል!' : 'Leave requested.');
        }
        header('Location: ' . BASE_URL . '/modules/employees/leave.php');
        exit;
    } catch (Throwable $e) {
        flash('Error: ' . $e->getMessage(), 'error');
    }
}
require_once __DIR__ . '/../../includes/header.php';

$employees = db()->query("SELECT id, employee_number, full_name FROM employees WHERE status IN ('active', 'on_leave') ORDER BY full_name")->fetchAll();
$leaves = db()->query(
    "SELECT l.*, e.full_name, e.employee_number, e.user_id AS employee_user_id,
            DATEDIFF(l.end_date, l.start_date) + 1 AS leave_days
     FROM leave_requests l JOIN employees e ON e.id = l.employee_id ORDER BY l.id DESC LIMIT 30"
)->fetchAll();
$actorRole = current_user()['role'] ?? current_user()['role_name'] ?? '';
?>
<h2 class="mt-0">🏖️ <?= h(t('nav.leave_requests', 'Leave Requests')) ?></h2>
<p class="text-muted"><?= current_locale() === 'am' ? 'የሰራተኞች የፈቃድ ጥያቄ ማቅረቢያ፣ መመርመሪያ እና ማጽደቂያ። በአንድ ወቅት የተደራረበ ፈቃድ በሲስተሙ አውቶማቲክ ይከለከላል።' : 'Overlapping already-approved leave for the same employee is blocked automatically.' ?></p>

<div class="card" style="max-width:500px">
    <h3><?= current_locale() === 'am' ? 'አዲስ የፈቃድ ጥያቄ አቅርብ' : 'New Leave Request' ?></h3>
    <form method="post"><?= csrf_field() ?>
        <div class="form-group"><label><?= h(t('common.name', 'Employee')) ?> *</label>
            <select name="employee_id" required>
                <?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"><?= h($e['employee_number']) ?> — <?= h($e['full_name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="form-row">
            <div class="form-group"><label><?= current_locale() === 'am' ? 'የመጀመሪያ ቀን *' : 'Start Date *' ?></label><input type="date" name="start_date" required></div>
            <div class="form-group"><label><?= current_locale() === 'am' ? 'የማብቂያ ቀን *' : 'End Date *' ?></label><input type="date" name="end_date" required></div>
        </div>
            <div class="form-group"><label><?= current_locale() === 'am' ? 'የፈቃድ አይነት' : 'Leave Type' ?></label>
                <select name="leave_type">
                    <option value="annual"><?= current_locale() === 'am' ? 'የዓመት ፈቃድ (ከቀሪ ይቆረጣል)' : 'Annual (deducts balance)' ?></option>
                    <option value="medical"><?= current_locale() === 'am' ? 'የህክምና ፈቃድ' : 'Medical' ?></option>
                    <option value="other"><?= current_locale() === 'am' ? 'ሌላ' : 'Other' ?></option>
                </select>
            </div>
        <div class="form-group"><label><?= current_locale() === 'am' ? 'የፈቃድ ምክንያት' : 'Reason' ?></label><input type="text" name="reason" placeholder="<?= current_locale() === 'am' ? 'ለምሳሌ፡ የዓመት ፈቃድ ወይም የህክምና' : 'e.g. Annual leave or medical' ?>"></div>
        <button class="btn" type="submit"><?= current_locale() === 'am' ? 'ጥያቄውን አስገባ' : 'Submit Request' ?></button>
    </form>
</div>

<div class="card">
    <h3 style="margin-top:0">📋 <?= current_locale() === 'am' ? 'ሁሉም የፈቃድ ጥያቄዎች' : 'All Leave Requests' ?></h3>
    <div style="overflow-x:auto">
        <table>
            <thead>
                <tr>
                    <th><?= h(t('common.name', 'Employee')) ?></th>
                    <th><?= current_locale() === 'am' ? 'የፈቃድ ቀናት (ኢትዮጵያ)' : 'Dates' ?></th>
                    <th><?= current_locale() === 'am' ? 'ቀናት ብዛት' : 'Days' ?></th>
                    <th><?= current_locale() === 'am' ? 'የፈቃድ ቀሪ' : 'Balance Remaining' ?></th>
                    <th><?= current_locale() === 'am' ? 'ምክንያት' : 'Reason' ?></th>
                    <th><?= h(t('common.status', 'Status')) ?></th>
                    <th><?= h(t('common.actions', 'Decide')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($leaves as $l): 
                    $stText = match($l['status']) {
                        'approved' => (current_locale() === 'am' ? 'ተፈቅዷል' : 'Approved'),
                        'rejected' => (current_locale() === 'am' ? 'ተቀባይነት አላገኘም' : 'Rejected'),
                        default => (current_locale() === 'am' ? 'በመጠባበቅ ላይ' : 'Pending')
                    };
                ?>
                    <tr>
                        <td><strong><?= h($l['full_name']) ?></strong> (<code><?= h($l['employee_number']) ?></code>)</td>
                        <td style="white-space:nowrap">📅 <?= eth_date($l['start_date']) ?> → <?= eth_date($l['end_date']) ?></td>
                        <td><?= (int) $l['leave_days'] ?> <?= current_locale() === 'am' ? 'ቀን' : ((int) $l['leave_days'] === 1 ? 'day' : 'days') ?><?php if (!empty($l['leave_type'])): ?> <small class="text-muted">(<?= h($l['leave_type']) ?>)</small><?php endif; ?></td>
                        <td><?php $lb = leave_balance((int)$l['employee_id'], (int)substr($l['start_date'],0,4)); ?>
                            <strong><?= rtrim(rtrim(number_format($lb['remaining'],1),'0'),'.') ?></strong> / <?= rtrim(rtrim(number_format($lb['entitlement'],1),'0'),'.') ?>
                            <small class="text-muted">(<?= current_locale() === 'am' ? 'የተጠቀመ' : 'used' ?> <?= rtrim(rtrim(number_format($lb['used'],1),'0'),'.') ?>)</small></td>
                        <td><?= h($l['reason'] ?: '—') ?></td>
                        <td><span class="badge <?= $l['status']==='approved'?'active':($l['status']==='rejected'?'sold':'dry') ?>"><?= h($stText) ?></span></td>
                        <td>
                            <?php if ($l['status'] === 'pending' && $actorRole !== 'super_admin'
                                      && !empty($l['employee_user_id'])
                                      && (int) $l['employee_user_id'] === (int) (current_user()['id'] ?? 0)): ?>
                                <span class="text-muted" style="font-size:12px"><?= current_locale() === 'am' ? 'የራስዎ ጥያቄ — ሌላ ኃላፊ ይወስናል' : 'Your own request — another approver decides' ?></span>
                            <?php elseif ($l['status'] === 'pending'): ?>
                                <form method="post" style="display:inline"><?= csrf_field() ?>
                                    <input type="hidden" name="leave_id" value="<?= (int) $l['id'] ?>">
                                    <input type="hidden" name="decision" value="approve">
                                    <button class="btn secondary" type="submit" style="padding:4px 10px;white-space:nowrap">✓ <?= current_locale() === 'am' ? 'ፍቀድ' : 'Approve' ?></button>
                                </form>
                                <form method="post" style="display:inline"><?= csrf_field() ?>
                                    <input type="hidden" name="leave_id" value="<?= (int) $l['id'] ?>">
                                    <input type="hidden" name="decision" value="reject">
                                    <button class="btn danger" type="submit" style="padding:4px 10px;white-space:nowrap">✕ <?= current_locale() === 'am' ? 'ከልክል' : 'Reject' ?></button>
                                </form>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($leaves)): ?><tr><td colspan="7" class="text-muted"><?= h(t('common.no_records', 'No leave requests yet.')) ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
