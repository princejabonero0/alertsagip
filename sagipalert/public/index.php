<?php

declare(strict_types=1);

use SagipAlert\Core\Router;
use SagipAlert\Core\Response;
use SagipAlert\Core\Csrf;
use SagipAlert\Controllers\AuthController;
use SagipAlert\Controllers\UserController;
use SagipAlert\Controllers\ReportingController;
use SagipAlert\Controllers\DispatcherController;
use SagipAlert\Controllers\DispatchController;
use SagipAlert\Controllers\CoordinationController;
use SagipAlert\Controllers\NotificationController;
use SagipAlert\Controllers\AnalyticsController;
use SagipAlert\Controllers\RetentionController;

require dirname(__DIR__) . '/src/bootstrap.php';

$config = require dirname(__DIR__) . '/src/config/app.php';

if ($config['key'] === '' || strlen($config['key']) < 32) {
    if ($config['env'] === 'production') {
        http_response_code(500);
        exit('Application is not configured securely.');
    }
}

session_name($config['session_name']);
session_set_cookie_params([
    'lifetime' => $config['session_ttl_minutes'] * 60,
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (!empty($_SESSION['authenticated_at']) && time() - (int) $_SESSION['authenticated_at'] > $config['session_ttl_minutes'] * 60) {
    $_SESSION = [];
}

header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https://*.tile.openstreetmap.org; style-src 'self' 'unsafe-inline' https://unpkg.com; script-src 'self' https://unpkg.com; connect-src 'self' ws: wss:");

$allowedOrigins = array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))));
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $requestOrigin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, Accept');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

set_exception_handler(static function (Throwable $exception): void {
    $logLine = sprintf("[%s] %s: %s %s:%d\n", date('c'), get_class($exception), $exception->getMessage(), $exception->getFile(), $exception->getLine());
    file_put_contents(dirname(__DIR__) . '/storage/logs/app.log', $logLine, FILE_APPEND);

    if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/') || ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
        Response::json(['error' => 'An unexpected error occurred. Please try again.'], 500);
    }

    Response::html('<main><h1>Service unavailable</h1><p>Please try again shortly.</p></main>', 500);
});

$router = new Router();

$router->get('/api/health', function (): void {
    Response::json([
        'ok' => true,
        'service' => 'SagipAlert',
        'time' => gmdate('c'),
    ]);
});

$router->get('/api/csrf', function (): void {
    Response::json(['token' => Csrf::token()]);
});

$router->get('/', function (): void {
    $html = <<<'HTML'
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>SagipAlert</title><style>body{font-family:Arial,sans-serif;margin:0;background:#fff7f5;color:#241c1a}.shell{min-height:100vh;display:grid;place-items:center;padding:24px}.card{max-width:680px;text-align:center}.report{display:inline-block;padding:18px 28px;border-radius:12px;background:#c62828;color:white;text-decoration:none;font-size:20px;font-weight:700}.notice{margin-top:24px;font-size:.9rem;color:#5f514d}</style></head><body><main class="shell"><section class="card"><h1>SagipAlert</h1><p>Minglanilla Community Emergency Coordination</p><a class="report" href="/api/health">Report Emergency</a><p class="notice">Digital support only. This system does not replace trained emergency responders or emergency hotlines. Location tracking depends on device GPS and signal. Incident information depends on user-provided data.</p></section></main></body></html>
HTML;
    Response::html($html);
});

$router->post('/api/auth/register', function (): void { AuthController::register(); });
$router->post('/api/auth/login', function (): void { AuthController::login(); });
$router->post('/api/auth/logout', function (): void { AuthController::logout(); });
$router->post('/api/auth/password-reset/request', function (): void { AuthController::passwordResetRequest(); });
$router->post('/api/auth/password-reset/confirm', function (): void { AuthController::passwordResetConfirm(); });
$router->get('/api/auth/me', function (): void { AuthController::me(); });

$router->get('/api/profile', function (): void { UserController::profile(); });
$router->put('/api/profile', function (): void { UserController::updateProfile(); });

$router->get('/api/admin/users', function (): void { UserController::adminListUsers(); });
$router->post('/api/admin/users', function (): void { UserController::adminCreateUser(); });
$router->put('/api/admin/users/{id}/status', function (array $parameters): void { UserController::adminSetStatus($parameters); });
$router->get('/api/admin/responder-units', function (): void { UserController::adminListUnits(); });
$router->post('/api/admin/responder-units', function (): void { UserController::adminCreateUnit(); });

$router->get('/api/barangays', function (): void { ReportingController::barangays(); });
$router->post('/api/reports/otp/send', function (): void { ReportingController::sendOtp(); });
$router->post('/api/reports/otp/verify', function (): void { ReportingController::verifyOtp(); });
$router->post('/api/reports', function (): void { ReportingController::submit(); });
$router->get('/api/track/{token}', function (array $parameters): void { ReportingController::tracking($parameters); });
$router->post('/api/track/{token}/feedback', function (array $parameters): void { ReportingController::feedback($parameters); });
$router->get('/api/resident/incidents', function (): void { ReportingController::residentHistory(); });
$router->post('/api/admin/blacklisted-numbers', function (): void { ReportingController::adminBlacklist(); });
$router->delete('/api/admin/blacklisted-numbers/{phone}', function (array $parameters): void { ReportingController::adminRemoveBlacklist($parameters); });

$router->get('/api/dispatcher/incidents', function (): void { DispatcherController::queue(); });
$router->get('/api/dispatcher/incidents/{id}', function (array $parameters): void { DispatcherController::show($parameters); });
$router->put('/api/dispatcher/incidents/{id}/verification', function (array $parameters): void { DispatcherController::verify($parameters); });
$router->post('/api/dispatcher/incidents/{id}/contact-attempts', function (array $parameters): void { DispatcherController::contact($parameters); });
$router->post('/api/dispatcher/incidents/{id}/duplicate-action', function (array $parameters): void { DispatcherController::duplicateAction($parameters); });
$router->get('/api/dispatcher/alerts', function (): void { DispatcherController::alerts(); });
$router->put('/api/dispatcher/alerts/{id}/acknowledge', function (array $parameters): void { DispatcherController::acknowledgeAlert($parameters); });
$router->get('/api/records/incidents', function (): void { DispatcherController::archive(); });

$router->get('/api/dispatch/incidents', function (): void { DispatchController::availability(); });
$router->post('/api/dispatch/incidents', function (): void { Response::json(['error' => 'Use responder assignments endpoint'], 405); });
$router->get('/api/dispatch/incidents/{id}', function (array $parameters): void { DispatchController::suggestions($parameters); });
$router->put('/api/dispatch/incidents/{id}', function (array $parameters): void { Response::json(['error' => 'Use verification and assignment endpoints'], 405); });
$router->delete('/api/dispatch/incidents/{id}', function (array $parameters): void { Response::json(['error' => 'Incidents cannot be deleted'], 405); });
$router->post('/api/dispatch/incidents/{id}/responder-assign', function (array $parameters): void { DispatchController::assign($parameters); });
$router->post('/api/dispatch/incidents/{id}/responder-unassign', function (array $parameters): void { Response::json(['error' => 'Assignments are declined or reassigned through dispatcher workflow'], 405); });
$router->get('/api/dispatcher/responders/availability', function (): void { DispatchController::availability(); });
$router->get('/api/dispatcher/incidents/{id}/suggestions', function (array $parameters): void { DispatchController::suggestions($parameters); });
$router->post('/api/dispatcher/incidents/{id}/assignments', function (array $parameters): void { DispatchController::assign($parameters); });
$router->get('/api/responder/assignments', function (): void { DispatchController::responderAssignments(); });
$router->put('/api/responder/assignments/{id}/response', function (array $parameters): void { DispatchController::assignmentResponse($parameters); });
$router->put('/api/responder/availability', function (): void { DispatchController::responderAvailability(); });
$router->put('/api/responder/incidents/{id}/status', function (array $parameters): void { CoordinationController::updateStatus($parameters); });
$router->post('/api/responder/incidents/{id}/location', function (array $parameters): void { CoordinationController::pingLocation($parameters); });
$router->get('/api/incidents/{id}/live-location', function (array $parameters): void { CoordinationController::liveForIncident($parameters); });
$router->get('/api/incidents/{id}/live-stream', function (array $parameters): void { CoordinationController::liveStream($parameters); });
$router->post('/api/incidents/{id}/activities', function (array $parameters): void { CoordinationController::addActivity($parameters); });
$router->get('/api/track/{token}/live-location', function (array $parameters): void { CoordinationController::liveForGuest($parameters); });
$router->put('/api/incidents/{id}/close', function (array $parameters): void { CoordinationController::close($parameters); });

$router->get('/api/notifications', function (): void { NotificationController::list(); });
$router->put('/api/notifications/{id}/read', function (array $parameters): void { NotificationController::markRead($parameters); });
$router->get('/api/admin/dashboard', function (): void { AnalyticsController::dashboard(); });
$router->get('/api/reports/incidents', function (): void { AnalyticsController::report(); });
$router->get('/api/admin/audit-logs', function (): void { AnalyticsController::auditTrail(); });
$router->get('/api/admin/retention-settings', function (): void { RetentionController::list(); });
$router->put('/api/admin/retention-settings/{key}', function (array $parameters): void { RetentionController::update($parameters); });
$router->get('/api/public/config', function (): void {
    SagipAlert\Core\Response::json([
        'dispatcher_phone' => (string) env('DISPATCHER_PHONE', '09000000002'),
        'language_default' => 'en',
    ]);
});

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$router->dispatch($method, $uri);
