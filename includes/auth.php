<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

// Revalidate a logged-in session against the DB once per request: a user
// who was blocked, demoted/promoted, or whose linked employee record was
// terminated/inactivated after login must not keep the old session rights.
// No-op when nobody is logged in yet, so the login and 2FA-pending flows
// (which only set pending_2fa_user_id) are untouched.
function session_revalidate_user(): void
{
    static $done = false;
    if ($done || empty($_SESSION['user']['id'])) {
        return;
    }
    $done = true;
    try {
        $stmt = db()->prepare(
            "SELECT u.id, u.name, u.email, u.role_id, u.is_active, u.locale, u.theme,
                    r.name AS role, r.name AS role_name,
                    EXISTS (
                        SELECT 1 FROM employees e
                        WHERE e.user_id = u.id AND e.status IN ('terminated', 'inactive')
                    ) AS employee_blocked
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.id = ? LIMIT 1"
        );
        $stmt->execute([(int)$_SESSION['user']['id']]);
        $row = $stmt->fetch();
    } catch (Throwable) {
        return; // DB hiccup: do not log everyone out over a transient error.
    }
    if (!$row || (int)$row['is_active'] === 0 || (int)$row['employee_blocked'] === 1) {
        logout();
        session_start();
        flash(current_locale() === 'am'
            ? 'አካውንትዎ ታግዷል ወይም የሰራተኛ መዝገብዎ ተቋርጧል፤ እባክዎ እንደገና ይግቡ።'
            : 'Your account has been blocked or your employee record ended. Please sign in again.', 'error');
        return;
    }
    unset($row['is_active'], $row['employee_blocked']);
    $_SESSION['user'] = array_merge($_SESSION['user'], $row);
}

function require_login(): void
{
    session_revalidate_user();
    if (!current_user()) {
        header('Location: ' . url('/modules/auth/login.php'));
        exit;
    }
}

function has_role($allowedRoles): bool
{
    $user = current_user();
    if (!$user) {
        return false;
    }
    $userRole = $user['role'] ?? $user['role_name'] ?? '';
    if ($userRole === 'super_admin') {
        return true;
    }
    if (is_string($allowedRoles)) {
        $allowedRoles = [$allowedRoles];
    }
    return in_array($userRole, $allowedRoles, true);
}

// Simple role-based access check (mirrors SAD section 13's role list).
// Usage: require_role(['super_admin', 'dairy_manager'])
function require_role(array|string $allowedRoles): void
{
    require_login();
    if (is_string($allowedRoles)) {
        $allowedRoles = [$allowedRoles];
    }
    if (!has_role($allowedRoles)) {
        http_response_code(403);
        // Styled 403 in the app's own look (fix 2026-11-28: the old bare
        // <h2> died outside the layout). Self-contained on purpose: this
        // runs before the page includes header.php, so it links the app
        // stylesheet directly instead of including the header twice.
        $back = url('/index.php');
        $msg = current_locale() === 'am'
            ? 'ይህን ገጽ ለማየት ፈቃድ የለዎትም።'
            : 'You do not have permission to view this page.';
        $backLabel = current_locale() === 'am' ? 'ወደ ዳሽቦርድ ተመለስ' : 'Back to dashboard';
        $roleLabel = current_locale() === 'am' ? 'የእርስዎ ሚና' : 'Your role';
        $roleName = (string)(current_user()['role'] ?? current_user()['role_name'] ?? '');
        $goBackLabel = current_locale() === 'am' ? 'ወደ ኋላ ተመለስ' : 'Go back';
        die('<!DOCTYPE html><html lang="' . h(current_locale()) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>403</title><link rel="stylesheet" href="' . BASE_URL . '/assets/css/app.css"></head><body><div style="max-width:560px;margin:15vh auto 0;padding:24px" class="card"><h2 style="margin-top:0">403</h2><p class="text-muted">' . h($msg) . '</p>'
            . ($roleName !== '' ? '<p class="text-muted">' . h($roleLabel) . ': <strong>' . h($roleName) . '</strong></p>' : '')
            . '<p><a href="#" onclick="history.back();return false;">' . h($goBackLabel) . '</a> &bull; <a href="' . $back . '">' . h($backLabel) . '</a></p></div></body></html>');
    }
}

/* ===================== CSRF PROTECTION ===================== */
// Every POST form includes csrf_field(); every POST handler calls
// csrf_verify() as its first statement. A mismatched or missing token
// stops the request before any business logic runs.

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function csrf_verify(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    if (!hash_equals(csrf_token(), $submitted)) {
        http_response_code(419);
        die('<h2>419 - Your session expired or this form was submitted from an untrusted source.</h2><p><a href="javascript:history.back()">Go back and try again</a></p>');
    }
}

/** True when the user's linked employee profile is terminated/inactive (login blocked). */
function employee_login_blocked(int $userId): bool
{
    $empStmt = db()->prepare("SELECT status FROM employees WHERE user_id = ? LIMIT 1");
    $empStmt->execute([$userId]);
    $empStatus = $empStmt->fetchColumn();
    return $empStatus && in_array($empStatus, ['terminated', 'inactive'], true);
}

/**
 * Two-step when 2FA is enabled: password success alone does NOT create a
 * logged-in session — it returns 'needs_2fa' and stashes a pending user ID
 * in the session, which complete_2fa_login() consumes after a valid code.
 * Returns: 'ok' | 'needs_2fa' | 'invalid' | 'inactive'
 *
 * Login is now by username (u.name) instead of email.
 */
function attempt_login(string $username, string $password): string
{
    $stmt = db()->prepare(
        "SELECT u.id, u.name, u.email, u.password, u.role_id, u.is_active, u.locale, u.theme, u.two_factor_enabled, u.two_factor_secret, r.name AS role, r.name AS role_name
         FROM users u JOIN roles r ON r.id = u.role_id
         WHERE u.name = ? OR u.email = ?
         LIMIT 1"
    );
    $stmt->execute([$username, $username]);
    $row = $stmt->fetch();

    if (!$row) {
        return 'invalid';
    }

    // Brute-force lockout (audit 2026-11-15, Batch 2): 5 failed attempts
    // lock the account for 15 minutes. Checked BEFORE password_verify so
    // a locked account cannot be probed.
    if (login_is_locked($row)) {
        return 'locked';
    }
    if (!password_verify($password, $row['password'])) {
        login_record_failed_attempt((int)$row['id']);
        return 'invalid';
    }

    // Check if user account is deactivated
    if ((int)$row['is_active'] === 0) {
        return 'inactive';
    }

    // Check if linked employee profile is terminated / inactive
    if (employee_login_blocked((int)$row['id'])) {
        return 'inactive';
    }

    if ($row['two_factor_enabled']) {
        $_SESSION['pending_2fa_user_id'] = (int) $row['id'];
        return 'needs_2fa';
    }

    unset($row['password'], $row['two_factor_enabled'], $row['two_factor_secret']);
    session_regenerate_id(true);
    $_SESSION['user'] = $row;
    login_reset_failed_attempts((int)$row['id']);
    db()->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$row['id']]);
    if (function_exists('log_activity')) {
        log_activity('auth', 'login', 'users', (int) $row['id'], 'User logged in');
    }
    return 'ok';
}

/**
 * Second step of a 2FA login: verifies the submitted code against the
 * pending user set by attempt_login(), and only NOW creates the session.
 */
function complete_2fa_login(string $code): bool
{
    require_once __DIR__ . '/totp.php';

    $pendingId = $_SESSION['pending_2fa_user_id'] ?? null;
    if (!$pendingId) {
        return false;
    }

    $stmt = db()->prepare(
        "SELECT u.id, u.name, u.email, u.role_id, u.locale, u.theme, u.two_factor_secret, r.name AS role, r.name AS role_name
         FROM users u JOIN roles r ON r.id = u.role_id
         WHERE u.id = ? AND u.is_active = 1"
    );
    $stmt->execute([$pendingId]);
    $row = $stmt->fetch();

    if (!$row || !totp_verify_code($row['two_factor_secret'], $code)) {
        login_record_failed_attempt((int)$pendingId);
        return false;
    }

    if (employee_login_blocked((int)$row['id'])) {
        unset($_SESSION['pending_2fa_user_id']);
        return false;
    }

    unset($_SESSION['pending_2fa_user_id'], $row['two_factor_secret']);
    session_regenerate_id(true);
    $_SESSION['user'] = $row;
    login_reset_failed_attempts((int)$row['id']);
    db()->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$row['id']]);
    if (function_exists('log_activity')) {
        log_activity('auth', 'login', 'users', (int) $row['id'], 'User logged in (2FA)');
    }
    return true;
}

/**
 * Second step of a 2FA login via a one-time backup recovery code.
 */
function complete_2fa_recovery_login(string $recoveryCode): bool
{
    require_once __DIR__ . '/totp.php';

    $pendingId = $_SESSION['pending_2fa_user_id'] ?? null;
    if (!$pendingId) {
        return false;
    }

    if (!totp_verify_recovery_code((int) $pendingId, $recoveryCode)) {
        login_record_failed_attempt((int)$pendingId);
        return false;
    }

    $stmt = db()->prepare(
        "SELECT u.id, u.name, u.email, u.role_id, u.locale, u.theme, r.name AS role, r.name AS role_name
         FROM users u JOIN roles r ON r.id = u.role_id
         WHERE u.id = ? AND u.is_active = 1"
    );
    $stmt->execute([$pendingId]);
    $row = $stmt->fetch();

    if (!$row || employee_login_blocked((int)$row['id'])) {
        unset($_SESSION['pending_2fa_user_id']);
        return false;
    }

    unset($_SESSION['pending_2fa_user_id']);
    session_regenerate_id(true);
    $_SESSION['user'] = $row;
    login_reset_failed_attempts((int)$row['id']);
    db()->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$row['id']]);
    if (function_exists('log_activity')) {
        log_activity('auth', 'login', 'users', (int) $row['id'], 'User logged in (2FA Recovery Code)');
    }
    return true;
}

function logout(): void
{
    if (current_user() && function_exists('log_activity')) {
        log_activity('auth', 'logout', 'users', (int) current_user()['id'], 'User logged out');
    }
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();
}

// FR-X03: every module calls this after create/update/delete so nothing
// is silently unaudited (SAD section 18).
// log_activity() is defined in includes/functions.php
