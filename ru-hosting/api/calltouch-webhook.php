<?php
/** Calltouch Webhooks: incoming call start and finish. Configure token in private PHP config. */
declare(strict_types=1);
require_once __DIR__ . '/notifications.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') kny_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
if (!count($_POST)) {
    $decoded = json_decode((string)file_get_contents('php://input', false, null, 0, 131072), true);
    if (is_array($decoded)) $_POST = $decoded;
}
$token = (string)($_GET['token'] ?? $_SERVER['HTTP_X_KALERM_WEBHOOK_TOKEN'] ?? '');
if (!kny_verify($token, (string)(kny_config()['calltouch_webhook_token'] ?? ''))) kny_response(['ok' => false, 'error' => 'forbidden'], 403);
if (empty(kny_config()['calltouch_poll_enabled'])) kny_response(['ok' => true, 'skipped' => 'disabled']);
$payload = $_POST;
if (!count($payload)) {
    $raw = file_get_contents('php://input', false, null, 0, 131072);
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) $payload = $decoded;
}
$call = $payload['data'] ?? $payload['call'] ?? $payload;
if (!is_array($call) || json_encode($call) === false) kny_response(['ok' => false, 'error' => 'invalid_payload'], 400);
$phase = strtolower((string)($call['callphase'] ?? $call['phase'] ?? ''));
if (in_array($phase, ['call_start', 'begin', 'started', 'ringing'], true)) $phase = 'start';
if (in_array($phase, ['call_end', 'finish', 'finished', 'end', 'completed'], true)) $phase = 'end';
if ($phase !== '' && $call['callphase'] !== $phase) $call['callphase'] = $phase;
// An ordinary CT notification without callphase is a completed-call event.
if ($phase === '') $call['callphase'] = 'end';
try {
    $notified = kny_calltouch_notification($call);
    kny_response(['ok' => true, 'notified' => $notified]);
} catch (Throwable $error) {
    error_log('Kalerm Calltouch notification failed: ' . $error->getMessage());
    kny_response(['ok' => false, 'error' => 'notification_failed'], 500);
}
