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

    // Битрикс24 (необязательно): входящий вебхук с правами CRM.
    // URL вида https://company.bitrix24.ru/rest/1/abcd1234efgh5678/
    // Пока строка пустая — интеграция выключена, заявки идут только на почту.
    'bitrix_webhook'       => '',
    'bitrix_entity'        => 'lead', // 'lead' — лид, 'deal' — сделка
    'bitrix_category_id'   => 0,      // ID воронки; 0 — воронка по умолчанию
    'bitrix_stage_id'      => '',     // стадия, например 'NEW' или 'C3:NEW'; пусто — первая
    'bitrix_assigned_by'   => 0,      // ID ответственного; 0 — по умолчанию
    'bitrix_source_id'     => 'WEB',  // источник в CRM
    // Поля карточки сделки для фиксации согласия на обработку ПД
    // и на получение рекламных материалов.
    // Это пользовательские поля вашего Битрикс24; пустая строка — не заполнять.
    'bitrix_consent_ok_field'   => 'UF_CRM_KALERM_PD_OK',
    'bitrix_consent_at_field'   => 'UF_CRM_KALERM_PD_AT',
    'bitrix_consent_text_field' => 'UF_CRM_KALERM_PD_TEXT',
    'bitrix_mkt_ok_field'       => 'UF_CRM_KALERM_MKT_OK',
    'bitrix_mkt_at_field'       => 'UF_CRM_KALERM_MKT_AT',
    'bitrix_mkt_text_field'     => 'UF_CRM_KALERM_MKT_TEXT',
    'bitrix_consent_text'       => 'Согласен на обработку персональных данных и получение рекламных материалов в соответствии с политикой (https://kalerm.ru/privacy) и согласием (https://kalerm.ru/consent)',
    // Calltouch: заявки с сайта попадают в журнал и связываются с сессией
    // посетителя (рекламным источником). site_id — ID сайта в Calltouch.
    'calltouch_enabled'         => true,
    'calltouch_site_id'         => '85505',
    'calltouch_require_session' => true,
    // Разные воронки под разные формы: ключ — source формы, значение — ID воронки.
    // Если source нет в списке, используется bitrix_category_id.
    'bitrix_category_by_source' => [
        // 'rental-cta'  => 3,
        // 'service-cta' => 4,
    ],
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

/**
 * Вызов метода Битрикс24 через входящий вебхук.
 * Возвращает ответ REST (массив с result) или null, если метод не выполнен.
 */
function bitrix_call(string $webhook, string $method, array $payload): ?array
{
    $url = rtrim($webhook, '/') . '/' . $method . '.json';
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $response = null;
    $status = 0;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    } elseif (ini_get('allow_url_fopen')) {
        // Запасной вариант для хостингов без curl.
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/json\r\n",
                'content'       => $body,
                'timeout'       => 8,
                'ignore_errors' => true,
            ],
        ]);
        $response = @file_get_contents($url, false, $context);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $match)) {
            $status = (int) $match[1];
        }
    } else {
        error_log('Bitrix24: на хостинге нет ни curl, ни allow_url_fopen');
        return null;
    }

    $data = is_string($response) ? json_decode($response, true) : null;
    if ($status >= 200 && $status < 300 && is_array($data) && isset($data['result'])) {
        return $data;
    }

    error_log(
        'Bitrix24: ' . $method . ' не выполнен (HTTP ' . $status . '): '
        . (is_string($response) ? text_cut($response, 500) : 'нет ответа')
    );
    return null;
}

/**
 * Создаёт лид или сделку в Битрикс24.
 * Для сделки сначала создаётся контакт — в него попадают имя, телефон и почта,
 * а сделка привязывается к этому контакту.
 * Возвращает true, если CRM приняла заявку.
 */
function bitrix_send_lead(array $config, array $lead): bool
{
    $webhook = (string) $config['bitrix_webhook'];
    $isDeal  = $config['bitrix_entity'] === 'deal';

    $category = (int) $config['bitrix_category_id'];
    $map = is_array($config['bitrix_category_by_source'] ?? null) ? $config['bitrix_category_by_source'] : [];
    if (isset($map[$lead['source']])) {
        $category = (int) $map[$lead['source']];
    }

    $utmLine = '';
    if (!empty($lead['utm'])) {
        $parts = [];
        foreach ($lead['utm'] as $key => $value) {
            $parts[] = $key . '=' . $value;
        }
        $utmLine = implode(', ', $parts);
    }

    $comments = [];
    if ($lead['comment'] !== '') {
        $comments[] = 'Задача: ' . $lead['comment'];
    }
    if ($isDeal) {
        $comments[] = 'Имя: ' . $lead['name'];
        $comments[] = 'Телефон: ' . $lead['phone'];
        if ($lead['email'] !== '') {
            $comments[] = 'Email: ' . $lead['email'];
        }
    }
    $comments[] = 'Страница: ' . $lead['page'];
    $comments[] = 'Источник формы: ' . $lead['source'];
    if ($utmLine !== '') {
        $comments[] = 'UTM: ' . $utmLine;
    }

    // Контакт для сделки: имя, телефон, почта.
    $contactId = 0;
    if ($isDeal) {
        $contactFields = [
            'NAME'      => $lead['name'],
            'PHONE'     => [['VALUE' => $lead['phone'], 'VALUE_TYPE' => 'WORK']],
            'SOURCE_ID' => (string) $config['bitrix_source_id'],
            'OPENED'    => 'Y',
        ];
        if ($lead['email'] !== '') {
            $contactFields['EMAIL'] = [['VALUE' => $lead['email'], 'VALUE_TYPE' => 'WORK']];
        }
        $contact = bitrix_call($webhook, 'crm.contact.add', ['fields' => $contactFields]);
        if ($contact !== null) {
            $contactId = (int) $contact['result'];
        }
    }

    $fields = [
        'TITLE'              => 'Заявка с сайта — ' . $lead['name'],
        'SOURCE_ID'          => (string) $config['bitrix_source_id'],
        'SOURCE_DESCRIPTION' => $lead['page'] . ($utmLine !== '' ? ' | ' . $utmLine : ''),
        'COMMENTS'           => implode("\n", $comments),
        'OPENED'             => 'Y',
    ];
    if ($isDeal) {
        if ($contactId > 0) {
            $fields['CONTACT_ID'] = $contactId;
        }
    } else {
        $fields['NAME']  = $lead['name'];
        $fields['PHONE'] = [['VALUE' => $lead['phone'], 'VALUE_TYPE' => 'WORK']];
        if ($lead['email'] !== '') {
            $fields['EMAIL'] = [['VALUE' => $lead['email'], 'VALUE_TYPE' => 'WORK']];
        }
    }
    if ($category > 0) {
        $fields['CATEGORY_ID'] = $category;
    }
    if ((string) $config['bitrix_stage_id'] !== '') {
        $fields['STATUS_ID'] = (string) $config['bitrix_stage_id'];
    }
    $assigned = (int) $config['bitrix_assigned_by'];
    if ($assigned > 0) {
        $fields['ASSIGNED_BY_ID'] = $assigned;
    }
    $utmFields = [
        'utm_source'   => 'UTM_SOURCE',
        'utm_medium'   => 'UTM_MEDIUM',
        'utm_campaign' => 'UTM_CAMPAIGN',
        'utm_content'  => 'UTM_CONTENT',
        'utm_term'     => 'UTM_TERM',
    ];
    foreach ($utmFields as $key => $field) {
        if (isset($lead['utm'][$key])) {
            $fields[$field] = $lead['utm'][$key];
        }
    }

    // Согласие на обработку ПД и на рекламные материалы — в поля карточки сделки.
    if ($isDeal) {
        $consentOkField = (string) ($config['bitrix_consent_ok_field'] ?? '');
        $consentAtField = (string) ($config['bitrix_consent_at_field'] ?? '');
        $consentTextField = (string) ($config['bitrix_consent_text_field'] ?? '');
        $mktOkField = (string) ($config['bitrix_mkt_ok_field'] ?? '');
        $mktAtField = (string) ($config['bitrix_mkt_at_field'] ?? '');
        $mktTextField = (string) ($config['bitrix_mkt_text_field'] ?? '');
        $consentAt = date('c');
        $consentText = (string) ($config['bitrix_consent_text'] ?? '');
        if ($consentOkField !== '') {
            $fields[$consentOkField] = 1;
        }
        if ($consentAtField !== '') {
            $fields[$consentAtField] = $consentAt;
        }
        if ($consentTextField !== '' && $consentText !== '') {
            $fields[$consentTextField] = $consentText;
        }
        if ($mktOkField !== '') {
            $fields[$mktOkField] = 1;
        }
        if ($mktAtField !== '') {
            $fields[$mktAtField] = $consentAt;
        }
        if ($mktTextField !== '' && $consentText !== '') {
            $fields[$mktTextField] = $consentText;
        }
    }

    $method = $isDeal ? 'crm.deal.add' : 'crm.lead.add';
    $result = bitrix_call(
        $webhook,
        $method,
        ['fields' => $fields, 'params' => ['REGISTER_SONET_EVENT' => 'Y']]
    );

    // Комментарий из формы — отдельной записью в ленте сделки, чтобы он был
    // на виду в карточке, а не только в поле «Комментарий».
    if ($isDeal && $result !== null) {
        $dealId = (int) ($result['result'] ?? 0);
        if ($dealId > 0) {
            bitrix_call($webhook, 'crm.timeline.comment.add', [
                'fields' => [
                    'ENTITY_ID'   => $dealId,
                    'ENTITY_TYPE' => 'deal',
                    'COMMENT'     => implode("\n", $comments),
                ],
            ]);
        }
    }

    return $result !== null;
}

/**
 * Передача заявки в журнал Calltouch. Без sessionId источник не определить,
 * поэтому по умолчанию такие заявки не отправляем (в Битрикс они уже ушли).
 */
function calltouch_send_lead(array $config, array $lead): bool
{
    if (empty($config['calltouch_enabled'])) {
        return false;
    }
    $siteId = (string) ($config['calltouch_site_id'] ?? '');
    if ($siteId === '') {
        return false;
    }
    $sessionId = (string) ($lead['ct_session_id'] ?? '');
    if ($sessionId === '' && !empty($config['calltouch_require_session'])) {
        return false;
    }

    $data = [
        'subject'     => 'Заявка с сайта kalerm.ru — ' . (string) ($lead['source'] ?? 'site'),
        'sessionId'   => $sessionId,
        'fio'         => (string) ($lead['name'] ?? ''),
        'phoneNumber' => (string) ($lead['phone'] ?? ''),
    ];
    if (!empty($lead['email'])) {
        $data['email'] = (string) $lead['email'];
    }
    if (!empty($lead['comment'])) {
        $data['comment'] = (string) $lead['comment'];
    }
    $pageUrl = (string) ($lead['page_url'] ?? '');
    if ($pageUrl !== '' && preg_match('#^https?://#i', $pageUrl)) {
        $data['requestUrl'] = $pageUrl;
    } elseif (!empty($lead['page'])) {
        $data['requestUrl'] = 'https://kalerm.ru' . $lead['page'];
    }
    $tags = array_filter([
        (string) ($lead['utm']['utm_source'] ?? ''),
        (string) ($lead['utm']['utm_medium'] ?? ''),
        (string) ($lead['utm']['utm_campaign'] ?? ''),
    ]);
    if ($tags) {
        $data['tags'] = implode(',', $tags);
    }

    $url = 'https://api.calltouch.ru/calls-service/RestAPI/requests/'
        . rawurlencode($siteId) . '/register/';
    $payload = http_build_query($data);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded;charset=UTF-8'],
        ]);
        $response = @curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($response === false) {
            error_log('Calltouch: request failed');
            return false;
        }
        return $code >= 200 && $code < 300;
    }

    $context = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded;charset=UTF-8\r\n",
            'content' => $payload,
            'timeout' => 6,
        ],
    ]);
    return @file_get_contents($url, false, $context) !== false;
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
$pageUrl = clean($body['page_url'] ?? '', 300);
$ctSessionId = clean($body['ct_session_id'] ?? '', 40);
$consent = !empty($body['consent']);
$utm = [];
if (isset($body['utm']) && is_array($body['utm'])) {
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $utmKey) {
        $utmValue = clean($body['utm'][$utmKey] ?? '', 120);
        if ($utmValue !== '') {
            $utm[$utmKey] = $utmValue;
        }
    }
}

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
    'page_url'  => $pageUrl,
    'ct_session_id' => $ctSessionId,
    'utm'       => $utm,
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

$bitrixConfigured = (string) $CONFIG['bitrix_webhook'] !== '';

// Заявка уже сохранена в файл или отправлена письмом/в Telegram — отвечаем
// человеку сразу, а сделку в Битрикс24 создаём после ответа, чтобы он не ждал
// CRM (на хостинге с php-fpm для этого есть fastcgi_finish_request).
if ($saved || $mailed || $telegramSent) {
    http_response_code(200);
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        ignore_user_abort(true);
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }

    if ($bitrixConfigured) {
        bitrix_send_lead($CONFIG, $lead);
    }
    calltouch_send_lead($CONFIG, $lead);
    exit;
}

// Ни файла, ни письма, ни Telegram — последний шанс сохранить заявку в CRM.
if ($bitrixConfigured && bitrix_send_lead($CONFIG, $lead)) {
    respond(['ok' => true]);
}

respond(['ok' => false, 'error' => 'storage'], 500);
