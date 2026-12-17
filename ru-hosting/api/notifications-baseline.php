<?php
/** Run on the server only: php notifications-baseline.php. No client PII is printed. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/notifications.php';
if (!defined('KNY_INTERNAL')) define('KNY_INTERNAL', true);
try { echo json_encode(kny_baseline(), JSON_UNESCAPED_UNICODE) . "\n"; }
catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . "\n"); exit(1); }
