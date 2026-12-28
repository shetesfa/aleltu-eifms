<?php
/**
 * POST /api/v1/employees/attendance
 * Body: { "employee_id": 1, "attendance_date": "2024-01-15", "status": "present", "notes": "" }
 * HR roles only. Session-authenticated calls must also send the session
 * CSRF token (body "csrf_token" or X-CSRF-Token header); Bearer-token
 * calls are not cookie-based and need no CSRF token.
 */
require_once dirname(__DIR__, 3) . '/includes/functions.php';
$user = api_require_auth();

session_revalidate_user();
$user = current_user();
if (!$user) api_error('Unauthorized', 401);

// Role gate, deliberately NOT the DB attendance.create permission: that
// permission was seeded to field_worker, who must not mark attendance.
if (!in_array($user['role'] ?? $user['role_name'] ?? '', ['super_admin', 'general_manager', 'hr_officer'], true)) {
    api_error('Forbidden', 403);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    api_error('Method not allowed', 405);
}

$body   = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];

$isBearer = (bool)preg_match('/^Bearer\s+\S+$/i', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!$isBearer) {
    $submitted = (string)($body['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], $submitted)) {
        api_error('Invalid or missing CSRF token', 419);
    }
}

$empId  = filter_var($body['employee_id'] ?? null, FILTER_VALIDATE_INT);
$date   = is_string($body['attendance_date'] ?? null) ? trim($body['attendance_date']) : '';
$status = is_string($body['status'] ?? null) ? trim($body['status']) : '';
$notes  = is_string($body['notes'] ?? null) ? trim($body['notes']) : '';

if ($empId === false || $empId <= 0) api_error('employee_id required');
if (!hr_valid_date($date)) api_error('attendance_date must be a valid Y-m-d date');
// on_leave is written only by approved leave (leave_decide), never here.
if (!in_array($status, ['present', 'absent', 'half_day', 'late'], true)) {
    api_error('Invalid status: must be present, absent, half_day or late');
}

$empStmt = db()->prepare("SELECT id, status FROM employees WHERE id = ? LIMIT 1");
$empStmt->execute([$empId]);
$emp = $empStmt->fetch();
if (!$emp) api_error('Employee not found', 404);
if ($emp['status'] === 'terminated') api_error('Employee is terminated', 409);

try {
    // Single write path: validates date/employee, blocks overwriting an
    // approved-leave day, maintains check_in_at, upserts on re-mark.
    attendance_mark($empId, $date, $status);
} catch (InvalidArgumentException $e) {
    api_error($e->getMessage(), 422);
} catch (RuntimeException $e) {
    api_error($e->getMessage(), 409);
}

if ($notes !== '') {
    db()->prepare("UPDATE attendance SET notes = ? WHERE employee_id = ? AND attendance_date = ?")
        ->execute([$notes, $empId, $date]);
}

$idStmt = db()->prepare("SELECT id FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1");
$idStmt->execute([$empId, $date]);
api_json(['message' => 'Attendance recorded', 'id' => (int)$idStmt->fetchColumn()], 201);
