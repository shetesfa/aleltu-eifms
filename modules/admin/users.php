<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['super_admin']);

$error = null;

// Handle block/unblock toggle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_active'])) {
    csrf_verify();
    $uid = (int) $_POST['user_id'];
    // Prevent locking yourself out
    if ($uid === (int) current_user()['id']) {
        flash('You cannot block your own account.', 'error');
    } else {
        $current = (int) db()->prepare("SELECT is_active FROM users WHERE id = ?")->execute([$uid]) ? 
            db()->query("SELECT is_active FROM users WHERE id = $uid")->fetchColumn() : 1;
        $newActive = $current ? 0 : 1;
        db()->prepare("UPDATE users SET is_active = ? WHERE id = ?")->execute([$newActive, $uid]);
        $action = $newActive ? 'unblocked' : 'blocked';
        log_activity('admin', 'update', 'users', $uid, "User account {$action} by admin");
        flash("User account " . ($newActive ? 'unblocked and active.' : 'blocked and cannot login.'));
    }
    header('Location: ' . BASE_URL . '/modules/admin/users.php');
    exit;
}

// Handle 2FA reset by admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_2fa'])) {
    csrf_verify();
    $uid = (int) $_POST['user_id'];
    db()->prepare("UPDATE users SET two_factor_enabled = 0, two_factor_secret = NULL WHERE id = ?")->execute([$uid]);
    db()->prepare("DELETE FROM user_2fa_recovery_codes WHERE user_id = ?")->execute([$uid]);
    log_activity('admin', 'update', 'users', $uid, "2FA reset by admin");
    flash(current_locale() === 'am' ? 'የተጠቃሚው 2FA በተሳካ ሁኔታ ተሰርዟል።' : 'Two-factor authentication has been reset for this user.');
    header('Location: ' . BASE_URL . '/modules/admin/users.php');
    exit;
}

// Handle new user registration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    csrf_verify();
    $name       = trim($_POST['name'] ?? '');
    $email      = trim($_POST['email'] ?? '');
    $password   = $_POST['password'] ?? '';
    $role_id    = (int) ($_POST['role_id'] ?? 0);
    $dept_id    = ($_POST['department_id'] ?? '') !== '' ? (int) $_POST['department_id'] : null;

    if ($name === '' || $password === '' || $role_id === 0) {
        $error = current_locale() === 'am' ? 'ስም፣ የይለፍ ቃል እና የስራ ሚና የግዴታ ናቸው።' : 'Name, password and role are required.';
    } elseif (strlen($password) < 8) {
        $error = current_locale() === 'am' ? 'የይለፍ ቃል ቢያንስ 8 ፊደላት መሆን አለበት።' : 'Password must be at least 8 characters.';
    } else {
        // Auto-generate email identifier if not provided
        if ($email === '') {
            $baseSlug = preg_replace('/[^a-zA-Z0-9]/', '', strtolower($name));
            if ($baseSlug === '') $baseSlug = 'user';
            $email = $baseSlug . '_' . time() . '@aleltu.farm';
        }
        $chk = db()->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
        $chk->execute([$email]);
        if ((int)$chk->fetchColumn() > 0) {
            $email = preg_replace('/@.*$/', '', $email) . '_' . rand(100, 999) . '@aleltu.farm';
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = db()->prepare(
            "INSERT INTO users (name, email, password, role_id, department_id) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([$name, $email, $hash, $role_id, $dept_id]);
        $newId = (int) db()->lastInsertId();
        // Automatically create linked employee profile for non-super_admin users so workers appear in HR & Self-Service Portal
        $roleTitle = db()->prepare("SELECT name FROM roles WHERE id = ?");
        $roleTitle->execute([$role_id]);
        $roleSlug = (string)$roleTitle->fetchColumn();
        if ($roleSlug === 'super_admin') {
            log_activity('admin', 'create', 'users', $newId, "New super_admin user registered: {$name}");
            flash(current_locale() === 'am' ? "ተጠቃሚ '{$name}' በተሳካ ሁኔታ ተፈጥሯል።" : "User '{$name}' created successfully.");
        } else {
            $jobTitleLabel = ucwords(str_replace('_', ' ', $roleSlug ?: 'Staff'));
            $empLinked = false;
            $empLinkErr = null;
            // If HR already registered this person as an (unlinked)
            // employee, link that record instead of creating a duplicate.
            // Only when exactly one unlinked same-name record exists —
            // with several, guessing would link the wrong person.
            $sameName = db()->prepare(
                "SELECT id FROM employees
                 WHERE user_id IS NULL AND LOWER(TRIM(full_name)) = LOWER(TRIM(?))
                   AND status NOT IN ('terminated', 'inactive')
                 ORDER BY id LIMIT 2"
            );
            $sameName->execute([$name]);
            $sameNameIds = $sameName->fetchAll(PDO::FETCH_COLUMN);
            if (count($sameNameIds) === 1) {
                $linkStmt = db()->prepare(
                    "UPDATE employees SET user_id = ?, department_id = COALESCE(department_id, ?)
                     WHERE id = ? AND user_id IS NULL"
                );
                $linkStmt->execute([$newId, $dept_id, (int)$sameNameIds[0]]);
                $empLinked = $linkStmt->rowCount() === 1;
            }
            for ($attempt = 0; !$empLinked && $attempt < 3; $attempt++) {
                try {
                    $empNum = employee_generate_number();
                    db()->prepare(
                        "INSERT INTO employees (user_id, department_id, employee_number, full_name, job_title, employment_type, hire_date, status)
                         VALUES (?, ?, ?, ?, ?, 'permanent', CURDATE(), 'active')"
                    )->execute([$newId, $dept_id, $empNum, $name, $jobTitleLabel]);
                    $empLinked = true;
                    break;
                } catch (PDOException $e) {
                    $empLinkErr = $e->getMessage();
                    $sqlState = (string)$e->getCode();
                    $driverCode = (int)($e->errorInfo[1] ?? 0);
                    if ($sqlState === '23000' || $driverCode === 1062) {
                        continue; // retry employee_generate_number() on duplicate-key race
                    }
                    break;
                } catch (Throwable $e) {
                    $empLinkErr = $e->getMessage();
                    break;
                }
            }
            if ($empLinked) {
                log_activity('admin', 'create', 'users', $newId, "New user registered and linked to employees: {$name}");
                flash(current_locale() === 'am' ? "ተጠቃሚ '{$name}' ተፈጥሮ ከሰራተኞች መዝገብ (HR) ጋር በራስ-ሰር ተያይዟል።" : "User '{$name}' created and automatically linked to HR employee directory.");
            } else {
                log_activity('admin', 'warning', 'users', $newId, "User '{$name}' created, but automatic HR employee link failed: " . ($empLinkErr ?? 'unknown error'));
                flash(current_locale() === 'am' ? "ተጠቃሚ '{$name}' ተፈጥሯል፣ ነገር ግን ከHR ሰራተኞች መዝገብ ጋር ማያያዝ አልተቻለም — እባክዎ በ Employees > Add በእጅ ያያይዙ።" : "User created, but the HR employee link failed — link manually in Employees > Add.", 'error');
            }
        }
        header('Location: ' . BASE_URL . '/modules/admin/users.php');
        exit;
    }
}

// Handle edit user (name, role, department)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_user'])) {
    csrf_verify();
    $uid     = (int) $_POST['user_id'];
    $name    = trim($_POST['name'] ?? '');
    $email   = trim($_POST['email'] ?? '');
    $role_id = (int) ($_POST['role_id'] ?? 0);
    $dept_id = ($_POST['department_id'] ?? '') !== '' ? (int) $_POST['department_id'] : null;

    // Promotion guard: an employee-linked user must never become
    // super_admin (the owner account must not sit on payroll/attendance,
    // and a terminated employee row must not lock the admin out).
    $newRoleStmt = db()->prepare("SELECT name FROM roles WHERE id = ?");
    $newRoleStmt->execute([$role_id]);
    $newRoleSlug = (string)$newRoleStmt->fetchColumn();
    $curRoleStmt = db()->prepare("SELECT r.name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?");
    $curRoleStmt->execute([$uid]);
    $curRoleSlug = (string)$curRoleStmt->fetchColumn();
    $linkedEmpStmt = db()->prepare("SELECT COUNT(*) FROM employees WHERE user_id = ?");
    $linkedEmpStmt->execute([$uid]);
    $isEmployeeLinked = (int)$linkedEmpStmt->fetchColumn() > 0;

    if ($uid === (int) current_user()['id'] && $role_id !== (int) db()->query("SELECT role_id FROM users WHERE id = $uid")->fetchColumn()) {
        flash("You cannot change your own role.", 'error');
    } elseif ($newRoleSlug === 'super_admin' && $curRoleSlug !== 'super_admin' && $isEmployeeLinked) {
        flash(current_locale() === 'am'
            ? 'ከሰራተኛ መዝገብ ጋር የተያያዘ ተጠቃሚ ወደ የበላይ ኃላፊ (super_admin) ሊሻሻል አይችልም። መጀመሪያ ትስስሩን ይፍቱ ወይም የተለየ አካውንት ይፍጠሩ።'
            : 'An employee-linked user cannot be promoted to super_admin. Unlink the employee record first or create a separate account.', 'error');
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash(current_locale() === 'am' ? 'ኢሜይሉ ትክክል አይደለም።' : 'Email address is not valid.', 'error');
    } elseif ($email !== '' && (function () use ($email, $uid) {
        $c = db()->prepare("SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?");
        $c->execute([$email, $uid]);
        return (int)$c->fetchColumn() > 0;
    })()) {
        flash(current_locale() === 'am' ? 'ይህ ኢሜይል በሌላ ተጠቃሚ ተይዟል።' : 'That email is already used by another user.', 'error');
    } elseif ($name !== '' && $role_id > 0) {
        if ($email !== '') {
            db()->prepare("UPDATE users SET name = ?, email = ?, role_id = ?, department_id = ? WHERE id = ?")->execute([$name, $email, $role_id, $dept_id, $uid]);
        } else {
            db()->prepare("UPDATE users SET name = ?, role_id = ?, department_id = ? WHERE id = ?")->execute([$name, $role_id, $dept_id, $uid]);
        }
        log_activity('admin', 'update', 'users', $uid, "User profile updated by admin");
        flash("User updated.");
    } else {
        flash('Name and Role are required.', 'error');
    }
    header('Location: ' . BASE_URL . '/modules/admin/users.php');
    exit;
}

// Handle employee link/unlink (super_admin only — whole page is).
// Self-service needs employees.user_id; until now there was no UI here
// to fix a wrong/missing link, so a worker could never see own records.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['link_employee']) || isset($_POST['unlink_employee']))) {
    csrf_verify();
    $uid   = (int) ($_POST['user_id'] ?? 0);
    $empId = (int) ($_POST['employee_id'] ?? 0);
    try {
        if ($uid <= 0 || $empId <= 0) {
            throw new InvalidArgumentException(current_locale() === 'am' ? 'ተጠቃሚና ሰራተኛ ይምረጡ።' : 'Select a user and an employee.');
        }
        db()->beginTransaction();
        $uStmt = db()->prepare("SELECT u.name, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? FOR UPDATE");
        $uStmt->execute([$uid]);
        $targetUser = $uStmt->fetch();
        if (!$targetUser) {
            throw new RuntimeException(current_locale() === 'am' ? 'ተጠቃሚው አልተገኘም።' : 'User not found.');
        }
        $eStmt = db()->prepare("SELECT full_name, employee_number, status, user_id FROM employees WHERE id = ? FOR UPDATE");
        $eStmt->execute([$empId]);
        $targetEmp = $eStmt->fetch();
        if (!$targetEmp) {
            throw new RuntimeException(current_locale() === 'am' ? 'ሰራተኛው አልተገኘም።' : 'Employee not found.');
        }
        if (isset($_POST['link_employee'])) {
            if ($targetUser['role_name'] === 'super_admin') {
                throw new RuntimeException(current_locale() === 'am' ? 'የበላይ ኃላፊ ከሰራተኛ መዝገብ ጋር ሊያያዝ አይችልም።' : 'A super_admin cannot be linked to an employee record.');
            }
            if (!in_array($targetEmp['status'], ['active', 'on_leave'], true)) {
                throw new RuntimeException(current_locale() === 'am' ? 'ንቁ ያልሆነ ሰራተኛ ሊያያዝ አይችልም።' : 'Only an active/on-leave employee can be linked.');
            }
            if (!empty($targetEmp['user_id'])) {
                throw new RuntimeException(current_locale() === 'am' ? 'ይህ ሰራተኛ አስቀድሞ ከሌላ ተጠቃሚ ጋር ተያይዟል። መጀመሪያ ትስስሩን ይፍቱ።' : 'This employee is already linked to another user. Unlink first.');
            }
            // employee_link_user() re-checks super_admin + user-not-linked-elsewhere.
            employee_link_user($empId, $uid);
            db()->commit();
            flash(current_locale() === 'am'
                ? "✓ {$targetEmp['full_name']} ከተጠቃሚ {$targetUser['name']} ጋር ተያይዟል።"
                : "Linked {$targetEmp['full_name']} to user {$targetUser['name']}.");
        } else {
            if ((int)($targetEmp['user_id'] ?? 0) !== $uid) {
                throw new RuntimeException(current_locale() === 'am' ? 'ይህ ሰራተኛ ከዚህ ተጠቃሚ ጋር አልተያያዘም።' : 'This employee is not linked to this user.');
            }
            employee_link_user($empId, null);
            db()->commit();
            flash(current_locale() === 'am'
                ? "✓ የ{$targetEmp['full_name']} ትስስር ተፈትቷል።"
                : "Unlinked {$targetEmp['full_name']}.");
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash($e->getMessage(), 'error');
    }
    header('Location: ' . BASE_URL . '/modules/admin/users.php');
    exit;
}

require_once __DIR__ . '/../../includes/header.php';

$searchQ = trim($_GET['q'] ?? '');
$userWhere = '';
$userParams = [];
if ($searchQ !== '') {
    $userWhere = "WHERE (u.name LIKE ? OR u.email LIKE ? OR r.name LIKE ? OR d.name LIKE ?)";
    $like = '%' . $searchQ . '%';
    $userParams = [$like, $like, $like, $like];
}
$usersStmt = db()->prepare(
    "SELECT u.id, u.name, u.email, u.is_active, u.two_factor_enabled, u.last_login_at, u.created_at,
            r.name AS role_name, r.id AS role_id,
            d.name AS department_name, d.id AS department_id,
            e.id AS employee_id, e.full_name AS employee_name,
            e.employee_number, e.status AS employee_status
     FROM users u
     JOIN roles r ON r.id = u.role_id
     LEFT JOIN departments d ON d.id = u.department_id
     LEFT JOIN employees e ON e.id = (SELECT MIN(e2.id) FROM employees e2 WHERE e2.user_id = u.id)
     {$userWhere}
     ORDER BY u.created_at DESC"
);
$usersStmt->execute($userParams);
$users = $usersStmt->fetchAll();

$roles = db()->query("SELECT id, name, description FROM roles ORDER BY name")->fetchAll();
$unlinkedEmployees = db()->query(
    "SELECT id, full_name, employee_number FROM employees
     WHERE user_id IS NULL AND status IN ('active', 'on_leave')
     ORDER BY full_name ASC"
)->fetchAll();
$departments = db()->query("SELECT id, name FROM departments ORDER BY name")->fetchAll();
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0">
    <h2 class="mt-0">👤 <?= h(t('nav.user_mgmt', 'User Management')) ?></h2>
    <button class="btn" onclick="document.getElementById('modal-create').style.display='flex'">+ <?= current_locale() === 'am' ? 'አዲስ ተጠቃሚ ጨምር' : 'Add New User' ?></button>
</div>
<p class="text-muted"><?= current_locale() === 'am' ? 'የተጠቃሚዎች አካውንት መመዝገቢያ፣ የስራ ሚና መመደቢያ እና አካውንት ማገጃ/ማንሻ። ይህን የሚያከናውነው የበላይ ኃላፊ (Super Admin) ብቻ ነው።' : 'Register users, assign roles, and block/unblock access. Only super_admin can do this.' ?></p>

<?php if ($error): ?>
    <div class="flash error"><?= h($error) ?></div>
<?php endif; ?>

<form method="get" style="display:flex;gap:8px;margin-bottom:12px;flex-wrap:wrap">
    <input type="text" name="q" value="<?= h($searchQ) ?>" placeholder="<?= current_locale() === 'am' ? 'ስም፣ ኢሜይል፣ ሚና ወይም መምሪያ ፈልግ…' : 'Search name, email, role or department…' ?>" style="min-width:280px">
    <button class="btn secondary" type="submit">🔍 <?= current_locale() === 'am' ? 'ፈልግ' : 'Search' ?></button>
    <?php if ($searchQ !== ''): ?><a class="btn secondary" href="<?= BASE_URL ?>/modules/admin/users.php"><?= current_locale() === 'am' ? 'አጽዳ' : 'Clear' ?></a>
    <span class="text-muted" style="align-self:center"><?= count($users) ?> <?= current_locale() === 'am' ? 'ተገኝቷል' : 'found' ?></span><?php endif; ?>
</form>
<div class="card" style="padding:0;overflow:hidden">
    <table>
        <thead>
            <tr>
                <th><?= h(t('common.name', 'Name')) ?></th>
                <th><?= h(t('login.email', 'Email')) ?></th>
                <th><?= current_locale() === 'am' ? 'የስራ ሚና' : 'Role' ?></th>
                <th><?= current_locale() === 'am' ? 'መምሪያ' : 'Department' ?></th>
                <th><?= current_locale() === 'am' ? 'የሰራተኛ መዝገብ' : 'Employee Record' ?></th>
                <th><?= current_locale() === 'am' ? 'የመጨረሻ መግቢያ' : 'Last Login' ?></th>
                <th><?= h(t('common.status', 'Status')) ?></th>
                <th>2FA</th>
                <th><?= h(t('common.actions', 'Actions')) ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr style="<?= !$u['is_active'] ? 'opacity:0.55' : '' ?>">
                <td><strong><?= h($u['name']) ?></strong></td>
                <td><?= h($u['email']) ?></td>
                <td><span class="badge"><?= h(str_replace('_', ' ', $u['role_name'])) ?></span></td>
                <td><?= h($u['department_name'] ?? '—') ?></td>
                <td style="font-size:12px">
                    <?php if (!empty($u['employee_id'])): ?>
                        <strong><?= h($u['employee_name']) ?></strong>
                        <span class="text-muted">(<?= h($u['employee_number'] ?? '') ?>)</span>
                        <form method="post" style="display:block;margin-top:4px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <input type="hidden" name="employee_id" value="<?= (int)$u['employee_id'] ?>">
                            <label style="font-size:11px"><input type="checkbox" required> <?= current_locale() === 'am' ? 'እርግጠኛ ነኝ' : 'Sure' ?></label>
                            <button type="submit" name="unlink_employee" value="1" class="btn secondary" style="padding:2px 8px;font-size:11px;margin-bottom:0">
                                🔓 <?= current_locale() === 'am' ? 'ትስስር ፍታ' : 'Unlink' ?>
                            </button>
                        </form>
                    <?php elseif ($u['role_name'] === 'super_admin'): ?>
                        <span class="text-muted">—</span>
                    <?php elseif (!empty($unlinkedEmployees)): ?>
                        <form method="post" style="display:flex;gap:4px;align-items:center">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <select name="employee_id" required style="font-size:12px;padding:3px;max-width:170px">
                                <option value="">— <?= current_locale() === 'am' ? 'ሰራተኛ ምረጥ' : 'Select employee' ?> —</option>
                                <?php foreach ($unlinkedEmployees as $ue): ?>
                                    <option value="<?= (int)$ue['id'] ?>"><?= h($ue['full_name']) ?> (<?= h($ue['employee_number'] ?? '') ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" name="link_employee" value="1" class="btn secondary" style="padding:2px 8px;font-size:11px;margin-bottom:0">
                                🔗 <?= current_locale() === 'am' ? 'አያይዝ' : 'Link' ?>
                            </button>
                        </form>
                    <?php else: ?>
                        <span class="text-muted"><?= current_locale() === 'am' ? 'ያልተያያዘ ሰራተኛ የለም' : 'No unlinked employee' ?></span>
                    <?php endif; ?>
                </td>
                <td class="text-muted" style="font-size:12px"><?= $u['last_login_at'] ? h(eth_datetime($u['last_login_at'])) : (current_locale() === 'am' ? 'አልገባም' : 'Never') ?></td>
                <td>
                    <?php if ($u['is_active']): ?>
                        <span class="badge milking"><?= h(t('common.approved', 'Active')) ?></span>
                    <?php else: ?>
                        <span class="badge sold"><?= current_locale() === 'am' ? 'የታገደ' : 'Blocked' ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($u['two_factor_enabled']): ?>
                        <span class="badge milking" style="font-size:11px;">🔐 <?= current_locale() === 'am' ? 'በርቷል' : 'Enabled' ?></span>
                    <?php else: ?>
                        <span class="text-muted" style="font-size:12px;"><?= current_locale() === 'am' ? 'አልበራም' : 'Off' ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <button class="btn secondary" style="padding:4px 10px;font-size:12px;margin-bottom:0"
                        onclick="openEdit(<?= $u['id'] ?>, <?= h(json_encode($u['name'])) ?>, <?= h(json_encode($u['email'])) ?>, <?= $u['role_id'] ?>, <?= $u['department_id'] ?: 'null' ?>)">
                        ✏️ <?= h(t('common.edit', 'Edit')) ?>
                    </button>
                    <?php if ($u['two_factor_enabled']): ?>
                        <form method="post" style="display:inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                            <button type="submit" name="reset_2fa" value="1"
                                class="btn secondary"
                                style="padding:4px 8px;font-size:12px;margin-bottom:0;color:#c0392b;border-color:#e74c3c;"
                                onclick="return confirm('<?= current_locale() === 'am' ? 'የዚህን ተጠቃሚ 2FA ዳግም ማስጀመር ይፈልጋሉ? ተጠቃሚው ያለ 2FA መግባት ይችላል።' : 'Reset 2FA for this user? Their 2FA and recovery codes will be removed.' ?>')">
                                🔄 Reset 2FA
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($u['id'] !== (int) current_user()['id']): ?>
                        <form method="post" style="display:inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                            <button type="submit" name="toggle_active" value="1"
                                class="btn <?= $u['is_active'] ? 'danger' : 'secondary' ?>"
                                style="padding:4px 10px;font-size:12px;margin-bottom:0"
                                onclick="return confirm('<?= $u['is_active'] ? (current_locale() === 'am' ? 'ይህን ተጠቃሚ ማገድ ይፈልጋሉ?' : 'Block this user?') : (current_locale() === 'am' ? 'የዚህን ተጠቃሚ እገዳ ማንሳት ይፈልጋሉ?' : 'Unblock this user?') ?>')">
                                <?= $u['is_active'] ? '🔒 ' . (current_locale() === 'am' ? 'እገድ' : 'Block') : '✅ ' . (current_locale() === 'am' ? 'እገዳ አንሳ' : 'Unblock') ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (empty($users)): ?><tr><td colspan="9" class="text-muted"><?= current_locale() === 'am' ? 'ምንም ተጠቃሚ አልተገኘም።' : 'No users match this search.' ?></td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<!-- CREATE USER MODAL -->
<div id="modal-create" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:999;align-items:center;justify-content:center">
    <div style="background:var(--card);border-radius:12px;padding:32px;width:480px;max-width:95vw;box-shadow:0 20px 50px rgba(0,0,0,0.2)">
        <h3 style="margin-top:0"><?= current_locale() === 'am' ? 'አዲስ ተጠቃሚ መመዝገቢያ' : 'Create New User' ?></h3>
        <form method="post">
            <?= csrf_field() ?>
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'የተጠቃሚው ሙሉ ስም / የተጠቃሚ ስም *' : 'Full Name / Username *' ?></label>
                <input type="text" name="name" required placeholder="ለምሳሌ፡ አበበ በቀለ" style="width:100%">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label><?= current_locale() === 'am' ? 'የይለፍ ቃል * (ቢያንስ 8 ፊደላት)' : 'Password * (min 8 chars)' ?></label>
                    <input type="password" name="password" required minlength="8">
                </div>
                <div class="form-group">
                    <label><?= current_locale() === 'am' ? 'የስራ ሚና *' : 'Role *' ?></label>
                    <select name="role_id" required>
                        <option value="">— <?= h(t('common.select', 'Select Role')) ?> —</option>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= $r['id'] ?>"><?= h(str_replace('_', ' ', ucfirst($r['name']))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'የስራ ክፍል / መምሪያ (አማራጭ)' : 'Department (optional)' ?></label>
                <select name="department_id">
                    <option value="">— <?= current_locale() === 'am' ? 'የለም' : 'None' ?> —</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= $d['id'] ?>"><?= h($d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:8px">
                <button type="button" class="btn secondary" onclick="document.getElementById('modal-create').style.display='none'"><?= h(t('common.cancel', 'Cancel')) ?></button>
                <button type="submit" name="create_user" value="1" class="btn"><?= current_locale() === 'am' ? 'ተጠቃሚ ፍጠር' : 'Create User' ?></button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT USER MODAL -->
<div id="modal-edit" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:999;align-items:center;justify-content:center">
    <div style="background:var(--card);border-radius:12px;padding:32px;width:480px;max-width:95vw;box-shadow:0 20px 50px rgba(0,0,0,0.2)">
        <h3 style="margin-top:0"><?= current_locale() === 'am' ? 'የተጠቃሚ መረጃ ማስተካከያ' : 'Edit User' ?></h3>
        <form method="post" id="form-edit">
            <?= csrf_field() ?>
            <input type="hidden" name="user_id" id="edit_user_id">
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'ሙሉ ስም *' : 'Full Name *' ?></label>
                <input type="text" name="name" id="edit_name" required>
            </div>
            <div class="form-group">
                <label><?= current_locale() === 'am' ? 'ኢሜይል (የመግቢያ ስም)' : 'Email (login name)' ?></label>
                <input type="email" name="email" id="edit_email">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label><?= current_locale() === 'am' ? 'የስራ ሚና *' : 'Role *' ?></label>
                    <select name="role_id" id="edit_role_id" required>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= $r['id'] ?>"><?= h(str_replace('_', ' ', ucfirst($r['name']))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label><?= current_locale() === 'am' ? 'የስራ ክፍል / መምሪያ' : 'Department' ?></label>
                    <select name="department_id" id="edit_dept_id">
                        <option value="">— <?= current_locale() === 'am' ? 'የለም' : 'None' ?> —</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['id'] ?>"><?= h($d['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:8px">
                <button type="button" class="btn secondary" onclick="document.getElementById('modal-edit').style.display='none'"><?= h(t('common.cancel', 'Cancel')) ?></button>
                <button type="submit" name="edit_user" value="1" class="btn"><?= h(t('common.save', 'Save Changes')) ?></button>
            </div>
        </form>
    </div>
</div>

<script>
function openEdit(id, name, email, roleId, deptId) {
    document.getElementById('edit_user_id').value = id;
    document.getElementById('edit_name').value = name;
    document.getElementById('edit_email').value = email ?? '';
    document.getElementById('edit_role_id').value = roleId;
    document.getElementById('edit_dept_id').value = deptId ?? '';
    document.getElementById('modal-edit').style.display = 'flex';
}
// Close modals on outside click
['modal-create','modal-edit'].forEach(function(id) {
    document.getElementById(id).addEventListener('click', function(e) {
        if (e.target === this) this.style.display = 'none';
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
