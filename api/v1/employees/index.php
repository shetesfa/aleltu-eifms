<?php
/**
 * GET /api/v1/employees — list active employees (HR roles only, no salary)
 */
require_once dirname(__DIR__, 3) . '/includes/functions.php';
$user = api_require_auth();

// api_require_auth() already includes auth.php; revalidate so a session
// whose role/status changed since login cannot keep old rights.
session_revalidate_user();
$user = current_user();
if (!$user) api_error('Unauthorized', 401);

// Role gate, deliberately NOT the DB employees.view permission: that
// permission was seeded to finance/dairy/etc. roles, who must not pull
// the employee directory through the API.
if (!in_array($user['role'] ?? $user['role_name'] ?? '', ['super_admin', 'general_manager', 'hr_officer'], true)) {
    api_error('Forbidden', 403);
}

$stmt = db()->query("
    SELECT e.id,
           e.employee_number,
           e.full_name,
           d.name AS department,
           e.job_title AS position,
           e.status,
           e.hire_date
    FROM employees e
    LEFT JOIN departments d ON d.id = e.department_id
    WHERE e.status = 'active'
    ORDER BY e.full_name
");
api_json(['employees' => $stmt->fetchAll()]);
