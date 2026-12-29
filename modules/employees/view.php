<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['super_admin', 'general_manager', 'hr_officer']);

$id = (int) ($_GET['id'] ?? 0);

$empStmt = db()->prepare("SELECT e.*, d.name AS department_name FROM employees e LEFT JOIN departments d ON d.id = e.department_id WHERE e.id = ?");
$empStmt->execute([$id]);
$emp = $id > 0 ? $empStmt->fetch() : null;
if (!$emp) {
    // Missing/invalid id: never fall back to the first employee (a POST
    // must never silently act on a default record either).
    flash(current_locale() === 'am' ? 'ሰራተኛው አልተገኘም።' : 'Employee not found.', 'error');
    header('Location: ' . BASE_URL . '/modules/employees/list.php');
    exit;
}

// Actual role of the actor (has_role() always passes super_admin, so it
// cannot tell an hr_officer apart).
$actorRole = current_user()['role'] ?? current_user()['role_name'] ?? '';
$linkedRoleStmt = db()->prepare(
    "SELECT r.name FROM employees e JOIN users u ON u.id = e.user_id
     JOIN roles r ON r.id = u.role_id WHERE e.id = ? LIMIT 1"
);
$linkedRoleStmt->execute([$id]);
$linkedUserRole = $linkedRoleStmt->fetchColumn() ?: null;
// hr_officer may not link/unlink/terminate/status-change an employee whose
// linked login is a super_admin / general_manager / finance_officer.
$hrRestrictedTarget = $actorRole === 'hr_officer'
    && in_array($linkedUserRole, ['super_admin', 'general_manager', 'finance_officer'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        if (isset($_POST['edit_employee'])) {
            $fullName = trim($_POST['full_name'] ?? '');
            $amharicName = trim($_POST['amharic_name'] ?? '');
            if ($fullName === '' || mb_strlen($fullName) > 150 || mb_strlen($amharicName) > 150) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'ሙሉ ስም ያስፈልጋል (ከ150 ፊደል አይበልጥም)።' : 'Full name is required (max 150 characters).');
            }
            $annualLeaveRaw = trim($_POST['annual_leave_days'] ?? '');
            if ($annualLeaveRaw !== '' && (!is_numeric($annualLeaveRaw) || (float)$annualLeaveRaw < 0 || (float)$annualLeaveRaw > 365)) {
                throw new InvalidArgumentException('Annual leave days must be between 0 and 365.');
            }
            $salaryRaw = trim($_POST['base_salary'] ?? '');
            if ($salaryRaw !== '' && (!is_numeric($salaryRaw) || (float) $salaryRaw < 0)) {
                throw new InvalidArgumentException('Base salary must be a number of 0 or more.');
            }
            $deptId = ($_POST['department_id'] ?? '') !== '' ? (int) $_POST['department_id'] : null;
            if ($deptId === null) {
                throw new InvalidArgumentException(current_locale() === 'am' ? 'የሰራተኛው መምሪያ (ዲፓርትመንት) የግዴታ ነው።' : 'Employee department is required.');
            }
            if ($deptId !== null) {
                $deptChk = db()->prepare("SELECT COUNT(*) FROM departments WHERE id = ?");
                $deptChk->execute([$deptId]);
                if ((int) $deptChk->fetchColumn() === 0) {
                    throw new InvalidArgumentException('Selected department does not exist.');
                }
            }
            $empType = $_POST['employment_type'] ?? '';
            if (!in_array($empType, ['permanent', 'contract', 'daily', 'temporary'], true)) {
                throw new InvalidArgumentException('Invalid employment type.');
            }
            $hireDate = trim($_POST['hire_date'] ?? '');
            if ($hireDate !== '') {
                $hireDt = DateTime::createFromFormat('Y-m-d', $hireDate);
                if (!$hireDt || $hireDt->format('Y-m-d') !== $hireDate) {
                    throw new InvalidArgumentException('Invalid hire date.');
                }
                if ($hireDate > date('Y-m-d')) {
                    throw new InvalidArgumentException('Hire date cannot be in the future.');
                }
            }
            $nationalId = trim($_POST['national_id'] ?? '');
            $phone      = trim($_POST['phone'] ?? '');
            $position   = trim($_POST['job_title'] ?? '');
            try {
                db()->prepare(
                    "UPDATE employees
                     SET full_name = ?, amharic_name = ?, annual_leave_days = ?,
                         base_salary = ?, department_id = ?, employment_type = ?,
                         hire_date = ?, national_id = ?, phone = ?, job_title = ?
                     WHERE id = ?"
                )->execute([$fullName, $amharicName === '' ? null : $amharicName,
                    $annualLeaveRaw === '' ? 16 : (float) $annualLeaveRaw,
                    $salaryRaw === '' ? null : (float) $salaryRaw, $deptId, $empType,
                    $hireDate === '' ? null : $hireDate, $nationalId === '' ? null : $nationalId,
                    $phone === '' ? null : $phone, $position === '' ? null : $position, $id]);
            } catch (Throwable) { // annual_leave_days arrives with sql/024
                db()->prepare(
                    "UPDATE employees SET full_name = ?, amharic_name = ?, base_salary = ?,
                        department_id = ?, employment_type = ?, hire_date = ?,
                        national_id = ?, phone = ?, job_title = ? WHERE id = ?"
                )->execute([$fullName, $amharicName === '' ? null : $amharicName,
                    $salaryRaw === '' ? null : (float) $salaryRaw, $deptId, $empType,
                    $hireDate === '' ? null : $hireDate, $nationalId === '' ? null : $nationalId,
                    $phone === '' ? null : $phone, $position === '' ? null : $position, $id]);
            }
            $renameNote = ($emp['full_name'] !== $fullName)
                ? " Renamed employee '{$emp['full_name']}' -> '{$fullName}'." : '';
            log_activity('employees', 'update', 'employees', $id, 'HR edited employee details.' . $renameNote);
            flash(current_locale() === 'am' ? '✓ የሰራተኛው መረጃ ተዘምኗል።' : 'Employee details updated.');
        } elseif (isset($_POST['link_user'])) {
            if ($hrRestrictedTarget) {
                throw new RuntimeException('HR officer cannot link/unlink an employee whose login is a super admin, general manager or finance officer.');
            }
            $newUserId = $_POST['user_id'] !== '' ? (int) $_POST['user_id'] : null;
            if ($actorRole === 'hr_officer' && $newUserId !== null) {
                $newRoleStmt = db()->prepare("SELECT r.name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
                $newRoleStmt->execute([$newUserId]);
                if (in_array($newRoleStmt->fetchColumn(), ['super_admin', 'general_manager', 'finance_officer'], true)) {
                    throw new RuntimeException('HR officer cannot link a super admin, general manager or finance officer login to an employee.');
                }
            }
            employee_link_user($id, $newUserId);
            flash(t('ss.login_updated', 'Self-service login account updated.'));
        } elseif (isset($_POST['change_status'])) {
            if ($hrRestrictedTarget) {
                throw new RuntimeException('HR officer cannot change the status of an employee whose login is a super admin, general manager or finance officer.');
            }
            $newStatus = $_POST['new_status'] ?? 'active';
            if (!in_array($newStatus, ['active', 'on_leave', 'inactive', 'terminated'], true)) {
                throw new InvalidArgumentException('Invalid employment status.');
            }
            $reason = trim($_POST['status_reason'] ?? '');
            if (empty($reason)) {
                throw new InvalidArgumentException('A reason is mandatory for employment status changes.');
            }

            $oldStatus = $emp['status'];
            db()->beginTransaction();

            // Update employee status (+ termination_date for final-pay
            // proration when the sql/023 column exists)
            try {
                if ($newStatus === 'terminated') {
                    db()->prepare("UPDATE employees SET status = ?, termination_date = CURDATE() WHERE id = ?")->execute([$newStatus, $id]);
                } elseif ($oldStatus === 'terminated') {
                    db()->prepare("UPDATE employees SET status = ?, termination_date = NULL WHERE id = ?")->execute([$newStatus, $id]);
                } else {
                    db()->prepare("UPDATE employees SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
                }
            } catch (Throwable) {
                db()->prepare("UPDATE employees SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
            }

            // inactive/terminated disables the linked login & revokes its
            // API token. Reactivation deliberately does NOT touch
            // is_active: an account an admin deactivated for another
            // reason must stay deactivated until re-enabled separately.
            $loginLeftInactive = false;
            if ($emp['user_id']) {
                if (in_array($newStatus, ['inactive', 'terminated'], true)) {
                    db()->prepare("UPDATE users SET is_active = 0, api_token = NULL, api_token_expires_at = NULL WHERE id = ?")
                        ->execute([(int)$emp['user_id']]);
                } else {
                    $activeChk = db()->prepare("SELECT is_active FROM users WHERE id = ?");
                    $activeChk->execute([(int)$emp['user_id']]);
                    $loginLeftInactive = (int) $activeChk->fetchColumn() === 0;
                }
            }

            // Record status change log
            $stmt = db()->prepare("INSERT INTO emp_status_logs (employee_id, old_status, new_status, reason, changed_by) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$id, $oldStatus, $newStatus, $reason, current_user()['id']]);

            db()->commit();
            log_activity('employees', 'update', 'employees', $id, "Changed employee status from {$oldStatus} to {$newStatus}. Reason: {$reason}");
            flash("Employment status updated to {$newStatus}."
                . ($loginLeftInactive ? ' Note: the linked login account is still inactive and was left as-is; re-enable it separately if needed.' : ''));
        }
        header("Location: " . BASE_URL . "/modules/employees/view.php?id={$id}");
        exit;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('Error: ' . $e->getMessage(), 'error');
    }
}

require_once __DIR__ . '/../../includes/header.php';

$linkedUser = null;
if ($emp['user_id']) {
    $linkedUser = db()->query("SELECT id, name, email, is_active FROM users WHERE id = " . (int) $emp['user_id'])->fetch();
}

$departments = db()->query("SELECT id, name FROM departments ORDER BY name")->fetchAll();

$roleFilter = $actorRole === 'super_admin' ? '1=1' : "r.name != 'super_admin'";
$availableUsersStmt = db()->prepare(
    "SELECT u.id, u.name, u.email FROM users u
     JOIN roles r ON r.id = u.role_id
     WHERE {$roleFilter}
       AND NOT EXISTS (SELECT 1 FROM employees e2 WHERE e2.user_id = u.id AND e2.id != ?)
     ORDER BY u.name"
);
$availableUsersStmt->execute([$id]);
$availableUsers = $availableUsersStmt->fetchAll();

$attendance = db()->prepare("SELECT * FROM attendance WHERE employee_id = ? ORDER BY attendance_date DESC LIMIT 14");
$attendance->execute([$id]);
$attendance = $attendance->fetchAll();

$leaves = db()->prepare("SELECT * FROM leave_requests WHERE employee_id = ? ORDER BY start_date DESC LIMIT 10");
$leaves->execute([$id]);
$leaves = $leaves->fetchAll();

$tasks = db()->prepare("SELECT * FROM tasks WHERE assigned_to = ? ORDER BY due_date DESC LIMIT 10");
$tasks->execute([$id]);
$tasks = $tasks->fetchAll();

$statusLogs = db()->prepare("SELECT s.*, u.name AS changer_name FROM emp_status_logs s JOIN users u ON u.id = s.changed_by WHERE s.employee_id = ? ORDER BY s.created_at DESC");
$statusLogs->execute([$id]);
$statusLogs = $statusLogs->fetchAll();
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px">
    <div>
        <h2 class="mt-0" style="margin-bottom:4px"><?= h($emp['full_name']) ?>
            <span class="badge <?= $emp['status'] === 'active' ? 'milking' : ($emp['status'] === 'on_leave' ? 'dry' : 'sold') ?>">
                <?= h(ucfirst(str_replace('_', ' ', $emp['status']))) ?>
            </span>
        </h2>
        <p class="text-muted" style="margin:0"><?= h($emp['employee_number']) ?> &bull; <?= h($emp['department_name'] ?: 'No Department') ?> &bull; <?= h($emp['job_title'] ?: 'No Title') ?></p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a href="<?= BASE_URL ?>/modules/employees/clearance.php?id=<?= (int)$id ?>" class="btn" style="background:#00695c;border-color:#00695c;color:#fff;font-weight:700">📄 <?= current_locale() === 'am' ? 'የክሊራንስና የዕዳ ነፃ ሰነድ' : 'Clearance & Exit Certificate' ?></a>
        <a href="<?= BASE_URL ?>/modules/employees/photo_upload.php?id=<?= (int)$id ?>" class="btn secondary">📷 Photo</a>
        <a href="<?= BASE_URL ?>/modules/employees/id_card.php?id=<?= (int)$id ?>" target="_blank" class="btn secondary">🆔 ID Card</a>
        <a href="<?= BASE_URL ?>/modules/employees/list.php" class="btn secondary">&larr; Back to Directory</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px">
    <!-- Employment Status Management Card -->
    <div class="card">
        <h3>⚖️ Employment Status Management</h3>
        <p class="text-muted" style="font-size:13px">Change staff active status with mandatory documentation. Historical records will remain intact.</p>
        
        <form method="post"><?= csrf_field() ?>
            <input type="hidden" name="change_status" value="1">
            <div class="form-group">
                <label>New Employment Status *</label>
                <select name="new_status" required>
                    <option value="active" <?= $emp['status'] === 'active' ? 'selected' : '' ?>>Active (Working)</option>
                    <option value="on_leave" <?= $emp['status'] === 'on_leave' ? 'selected' : '' ?>>On Approved Leave</option>
                    <option value="inactive" <?= $emp['status'] === 'inactive' ? 'selected' : '' ?>>Inactive (Temporarily Not Working)</option>
                    <option value="terminated" <?= $emp['status'] === 'terminated' ? 'selected' : '' ?>>Terminated (No Longer Employed)</option>
                </select>
            </div>
            <div class="form-group">
                <label>Reason for Status Change *</label>
                <select name="status_reason" required style="margin-bottom:8px">
                    <option value="Normal active duty">Normal active duty</option>
                    <option value="Annual / Medical leave">Annual / Medical leave</option>
                    <option value="Resigned">Resigned</option>
                    <option value="Contract ended">Contract ended</option>
                    <option value="Temporarily inactive">Temporarily inactive</option>
                    <option value="Disciplinary termination">Disciplinary termination</option>
                </select>
            </div>
            <button class="btn" type="submit">Update Employment Status</button>
        </form>
    </div>

    <!-- Self-Service Account Linkage -->
    <div class="card" style="<?= $linkedUser ? '' : 'border-left:4px solid #c62828' ?>">
        <h3>👤 Self-Service Login Linkage</h3>
        <?php if ($linkedUser): ?>
            <p>✅ Linked to login account: <strong><?= h($linkedUser['name']) ?></strong>
                <span class="text-muted" style="font-size:12px">(Email: <?= h($linkedUser['email']) ?>)</span>
                <?php if ($linkedUser['is_active'] == 0): ?>
                    <br><strong style="color:#b3261e">⚠️ Account is currently INACTIVE.</strong>
                <?php endif; ?>
            </p>
            <p class="text-muted" style="font-size:12px;margin-top:0">
                🔑 Login username: <code style="background:var(--bg);padding:2px 6px;border-radius:4px"><?= h($linkedUser['name']) ?></code>
            </p>
        <?php else: ?>
            <p class="text-muted">⚠️ Not linked to any login account yet — employee cannot access self-service portal.</p>
        <?php endif; ?>

        <form method="post" style="display:flex;gap:8px;margin-top:10px"><?= csrf_field() ?>
            <input type="hidden" name="link_user" value="1">
            <select name="user_id" style="flex:1">
                <option value="">— No login account —</option>
                <?php foreach ($availableUsers as $u): ?>
                    <option value="<?= (int) $u['id'] ?>" <?= $linkedUser && $linkedUser['id'] == $u['id'] ? 'selected' : '' ?>>
                        <?= h($u['name']) ?> <span style="color:#999">(<?= h($u['email']) ?>)</span>
                    </option>
                <?php endforeach; ?>
            </select>
            <button class="btn secondary" type="submit">Save Link</button>
        </form>
    </div>
</div>

<!-- HR Edit Employee Details -->
<div class="card" style="margin-bottom:20px">
    <h3 style="margin-top:0">✏️ <?= current_locale() === 'am' ? 'የሰራተኛ መረጃ አርትዕ' : 'Edit Employee Details' ?></h3>
    <form method="post"><?= csrf_field() ?>
        <input type="hidden" name="edit_employee" value="1">
        <div class="form-row">
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'ሙሉ ስም (ትክክለኛ ስም) *' : 'Full Name (correct name) *' ?></label>
                <input type="text" name="full_name" required maxlength="150" value="<?= h($emp['full_name']) ?>">
            </div>
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'የአማርኛ ስም' : 'Amharic Name' ?></label>
                <input type="text" name="amharic_name" maxlength="150" value="<?= h($emp['amharic_name'] ?? '') ?>">
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'መሰረታዊ ደመወዝ (ETB)' : 'Base Salary (ETB)' ?></label>
                <input type="number" step="0.01" min="0" name="base_salary" value="<?= h($emp['base_salary'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'መምሪያ / የስራ ክፍል *' : 'Department *' ?></label>
                <select name="department_id" required>
                    <option value="">— <?= current_locale() === 'am' ? 'ምረጥ' : 'Select department' ?> —</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= (int) $d['id'] ?>" <?= (int) ($emp['department_id'] ?? 0) === (int) $d['id'] ? 'selected' : '' ?>><?= h($d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'የቅጥር አይነት' : 'Employment Type' ?></label>
                <select name="employment_type" required>
                    <?php foreach (['permanent' => 'Permanent', 'contract' => 'Contract', 'daily' => 'Daily', 'temporary' => 'Temporary'] as $typeVal => $typeLabel): ?>
                        <option value="<?= $typeVal ?>" <?= ($emp['employment_type'] ?? 'permanent') === $typeVal ? 'selected' : '' ?>><?= $typeLabel ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'የተቀጠሩበት ቀን' : 'Hire Date' ?></label>
                <input type="date" name="hire_date" max="<?= date('Y-m-d') ?>" value="<?= h($emp['hire_date'] ?? '') ?>">
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'ብሔራዊ መታወቂያ / ፋይዳ (National ID)' : 'National ID' ?></label>
                <input type="text" name="national_id" value="<?= h($emp['national_id'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'ስልክ ቁጥር' : 'Phone' ?></label>
                <input type="tel" name="phone" value="<?= h($emp['phone'] ?? '') ?>">
            </div>
        </div>
        <div class="form-group">
            <label><?= current_locale() === 'am' ? 'የዓመት ፈቃድ ቀናት' : 'Annual Leave Days / Year' ?></label>
            <input type="number" step="0.5" min="0" max="365" name="annual_leave_days" value="<?= h($emp['annual_leave_days'] ?? 16) ?>">
        </div>
        <div class="form-group">
            <label><?= current_locale() === 'am' ? 'የስራ መደብ / ኃላፊነት' : 'Position / Job Title' ?></label>
            <input type="text" name="job_title" value="<?= h($emp['job_title'] ?? '') ?>">
        </div>
        <button class="btn" type="submit"><?= current_locale() === 'am' ? 'ለውጦቹን አስቀምጥ' : 'Save Changes' ?></button>
    </form>
</div>

<!-- Status Change Audit Trail -->
<?php if (!empty($statusLogs)): ?>
<div class="card" style="margin-bottom:20px">
    <h3 style="margin-top:0">📜 Employment Status Change History</h3>
    <table>
        <thead>
            <tr>
                <th>Date / Time</th>
                <th>Previous Status</th>
                <th>New Status</th>
                <th>Reason</th>
                <th>Changed By</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($statusLogs as $log): ?>
                <tr>
                    <td style="font-size:12px"><?= eth_datetime($log['created_at']) ?></td>
                    <td><span class="badge"><?= h($log['old_status']) ?></span></td>
                    <td><span class="badge active"><?= h($log['new_status']) ?></span></td>
                    <td><?= h($log['reason']) ?></td>
                    <td><strong><?= h($log['changer_name']) ?></strong></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
    <!-- Recent Attendance -->
    <div class="card">
        <h3>Recent Attendance (14 Days)</h3>
        <table>
            <tr><th>Date</th><th>Status</th><th>Check-in</th></tr>
            <?php foreach ($attendance as $a): ?>
                <tr>
                    <td><?= eth_date($a['attendance_date']) ?></td>
                    <td><span class="badge <?= in_array($a['status'], ['present','late'], true) ? 'milking' : ($a['status'] === 'half_day' ? 'dry' : 'sold') ?>"><?= h(ucfirst(str_replace('_',' ',$a['status']))) ?></span></td>
                    <td><?= $a['check_in_at'] ? eth_time($a['check_in_at']) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($attendance)): ?>
                <tr><td colspan="3" class="text-muted">No attendance logs.</td></tr>
            <?php endif; ?>
        </table>
    </div>

    <!-- Leave Requests -->
    <div class="card">
        <h3>Leave Requests</h3>
        <?php $lb = leave_balance($id); $lbNext = leave_balance($id, (int)date('Y') + 1); ?>
        <p><strong><?= current_locale() === 'am' ? 'የፈቃድ ቀሪ' : 'Leave balance' ?> <?= $lb['year'] ?>:</strong>
           <?= rtrim(rtrim(number_format($lb['remaining'],1),'0'),'.') ?> / <?= rtrim(rtrim(number_format($lb['entitlement'],1),'0'),'.') ?>
           <?= current_locale() === 'am' ? 'ቀን ቀርቷል' : 'days remaining' ?>
           (<?= current_locale() === 'am' ? 'የተጠቀመ' : 'used' ?> <?= rtrim(rtrim(number_format($lb['used'],1),'0'),'.') ?>)</p>
        <?php if ($lbNext['used'] > 0 || $lbNext['pending'] > 0): ?><p><strong><?= current_locale() === 'am' ? 'የፈቃድ ቀሪ' : 'Leave balance' ?> <?= $lbNext['year'] ?>:</strong> <?= rtrim(rtrim(number_format($lbNext['remaining'],1),'0'),'.') ?> / <?= rtrim(rtrim(number_format($lbNext['entitlement'],1),'0'),'.') ?> <?= current_locale() === 'am' ? 'ቀን ቀርቷል' : 'days remaining' ?> (<?= current_locale() === 'am' ? 'የተጠቀመ' : 'used' ?> <?= rtrim(rtrim(number_format($lbNext['used'],1),'0'),'.') ?>)</p><?php endif; ?>
        <table>
            <tr><th>Dates</th><th>Reason</th><th>Status</th></tr>
            <?php foreach ($leaves as $l): ?>
                <tr>
                    <td><?= eth_date($l['start_date']) ?> → <?= eth_date($l['end_date']) ?></td>
                    <td><?= h($l['reason'] ?: '—') ?></td>
                    <td><span class="badge <?= $l['status'] === 'approved' ? 'milking' : 'dry' ?>"><?= h($l['status']) ?></span></td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($leaves)): ?>
                <tr><td colspan="3" class="text-muted">No leave requests.</td></tr>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
