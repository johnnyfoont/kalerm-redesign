<?php
/**
 * Обработчик заявок с форм Kalerm для обычного PHP-хостинга.
 *
 * Принимает POST JSON по адресу /api/lead (см. .htaccess), проверяет данные,
 * сохраняет заявку в файл и отправляет уведомления.
 *
 * Настройки — в блоке $CONFIG ниже.
 */

declare(strict_types=1);

$CONFIG = [
    // Куда присылать заявки
    'email_to'   => 'info@kalerm.ru',
    'email_from' => 'site@kalerm.ru',

    // Папка для заявок. Сначала пробуем положить её выше корня сайта,
    // чтобы файлы точно не были доступны из браузера. Если хостинг не даёт
    // писать выше корня — используем папку внутри сайта (она закрыта
    // правилами в .htaccess и собственным .htaccess).
    'leads_dir'  => dirname(__DIR__, 2) . '/kalerm-leads',

    // Не чаще одной заявки с одного IP в N секунд
    'rate_limit_seconds' => 60,

    // Уведомления в Telegram (необязательно): создайте бота у @BotFather,
    // узнайте chat_id и заполните оба поля.
    'telegram_bot_token' => '',
    'telegram_chat_id'   => '',
];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Хостинги иногда собирают PHP без mbstring — на этот случай есть запасные
 * реализации через регулярные выражения (корректно режут UTF-8).
 */
function text_len(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value);
    }
    $count = preg_match_all('/./us', $value);
    return $count === false ? strlen($value) : $count;
}

function text_cut(string $value, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max);
    }
    if (preg_match('/^.{0,' . $max . '}/us', $value, $match) === 1) {
        return $match[0];
    }
    return substr($value, 0, $max);
}

function clean($value, int $max = 500): string
{
    if (!is_string($value)) {
        return '';
    }
    $value = strip_tags($value);
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return text_cut($value, $max);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    respond(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

$raw = file_get_contents('php://input');
$body = json_decode((string) $raw, true);
if (!is_array($body)) {
    respond(['ok' => false, 'error' => 'invalid_json'], 400);
}

// Honeypot: боты заполняют скрытое поле, люди — нет.
if (clean($body['website'] ?? '') !== '') {
    respond(['ok' => true]);
}

$name    = clean($body['name'] ?? '', 120);
$phone   = clean($body['phone'] ?? '', 40);
$email   = clean($body['email'] ?? '', 160);
$comment = clean($body['comment'] ?? '', 2000);
$source  = clean($body['source'] ?? 'site', 120) ?: 'site';
$page    = clean($body['page'] ?? '', 200);
$consent = !empty($body['consent']);

$digits = preg_replace('/\D/', '', $phone) ?? '';
if (text_len($name) < 2 || strlen($digits) < 11) {
    respond(['ok' => false, 'error' => 'validation'], 422);
}
if (!$consent) {
    respond(['ok' => false, 'error' => 'consent_required'], 422);
}

$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

// Выбираем первую папку, куда реально можем писать.
$dir = null;
$candidates = [
    $CONFIG['leads_dir'],                 // выше корня сайта
    dirname(__DIR__) . '/kalerm-leads',   // в корне сайта, закрыта .htaccess
    sys_get_temp_dir() . '/kalerm-leads', // крайний случай
];
foreach ($candidates as $candidate) {
    if (!is_dir($candidate)) {
        @mkdir($candidate, 0775, true);
    }
    if (is_dir($candidate) && is_writable($candidate)) {
        $dir = $candidate;
        break;
    }
}
if ($dir === null) {
    respond(['ok' => false, 'error' => 'storage'], 500);
}

// Если папка оказалась внутри сайта — дополнительно закрываем её от браузера.
$insideRoot = strpos(realpath($dir) ?: $dir, realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '') === 0;
if ($insideRoot && !is_file($dir . '/.htaccess')) {
    @file_put_contents($dir . '/.htaccess', implode("\n", [
        '<IfModule mod_authz_core.c>',
        '  Require all denied',
        '</IfModule>',
        '<IfModule !mod_authz_core.c>',
        '  Order allow,deny',
        '  Deny from all',
        '</IfModule>',
        '',
    ]));
}

// Ограничение частоты по IP
$rateFile = $dir . '/rate_' . md5($ip) . '.txt';
if (is_file($rateFile) && (time() - (int) filemtime($rateFile)) < $CONFIG['rate_limit_seconds']) {
    respond(['ok' => false, 'error' => 'too_many_requests'], 429);
}
@touch($rateFile);

$lead = [
    'name'      => $name,
    'phone'     => $phone,
    'email'     => $email,
    'comment'   => $comment,
    'source'    => $source,
    'page'      => $page,
    'createdAt' => gmdate('c'),
    'ip'        => $ip,
    'referer'   => clean($_SERVER['HTTP_REFERER'] ?? '', 300),
    'userAgent' => clean($_SERVER['HTTP_USER_AGENT'] ?? '', 300),
];

$line = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
$saved = @file_put_contents($dir . '/leads-' . date('Y-m') . '.jsonl', $line, FILE_APPEND | LOCK_EX) !== false;

$text = implode("\n", array_filter([
    'Новая заявка с сайта Kalerm',
    'Имя: ' . $name,
    'Телефон: ' . $phone,
    $email !== '' ? 'Email: ' . $email : '',
    $comment !== '' ? 'Задача: ' . $comment : '',
    'Источник: ' . $source,
    'Страница: ' . $page,
    'Время: ' . date('d.m.Y H:i'),
]));

// Письмо
$subject = '=?UTF-8?B?' . base64_encode('Новая заявка с сайта Kalerm') . '?=';
$headers = implode("\r\n", [
    'From: Kalerm Site <' . $CONFIG['email_from'] . '>',
    'Reply-To: ' . ($email !== '' ? $email : $CONFIG['email_from']),
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
]);
$mailed = @mail($CONFIG['email_to'], $subject, $text, $headers);

// Telegram
$telegramSent = false;
if (
    $CONFIG['telegram_bot_token'] !== ''
    && $CONFIG['telegram_chat_id'] !== ''
    && function_exists('curl_init')
) {
    $url = 'https://api.telegram.org/bot' . $CONFIG['telegram_bot_token'] . '/sendMessage';
    $payload = http_build_query([
        'chat_id' => $CONFIG['telegram_chat_id'],
        'text'    => $text,
    ]);
    $ch = curl_init($url);
    if ($ch !== false) {
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $telegramSent = @curl_exec($ch) !== false;
        curl_close($ch);
    }
}

// Если заявку не удалось ни записать в файл, ни отправить письмом или в Telegram,
// честно сообщаем об ошибке — человек напишет на почту напрямую.
if (!$saved && !$mailed && !$telegramSent) {
    respond(['ok' => false, 'error' => 'storage'], 500);
}

respond(['ok' => true]);
