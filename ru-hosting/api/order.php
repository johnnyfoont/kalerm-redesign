<?php
/**
 * Обработчик заказов из корзины Kalerm для обычного PHP-хостинга REG.RU.
 *
 * Принимает POST JSON по адресу /api/order (см. .htaccess), проверяет заказ,
 * сохраняет резервную копию в JSONL и создаёт сделку в Битрикс24:
 * контакт клиента + сделка в воронке «Kalerm» с полным составом заказа,
 * доставкой, оплатой, согласиями, UTM и идентификаторами рекламных кликов.
 *
 * Настройки берутся из api/config.php (не хранится в Git). Шаблон настроек —
 * api/config.example.php. Если config.php ещё нет, обработчик отвечает 503,
 * кроме тестового режима dry_run.
 */

declare(strict_types=1);

require_once __DIR__ . '/telegram.php';

$CONFIG = [
    'telegram_enabled'         => true,
    'telegram_bot_token'       => '',
    'telegram_chat_id'         => '',
    'bitrix_webhook'            => '',
    'bitrix_category_id'        => 13,
    'bitrix_stage_id'           => '',
    'bitrix_assigned_by'        => 0,
    'bitrix_default_assigned_by' => 200, // Наталья Мусина; используется, если bitrix_assigned_by = 0
    'bitrix_source_id'          => 'WEB',
    'bitrix_create_deal'        => false,
    'bitrix_create_lead'        => true,
    'bitrix_consent_ok_field'   => 'UF_CRM_KALERM_PD_OK',
    'bitrix_consent_at_field'   => 'UF_CRM_KALERM_PD_AT',
    'bitrix_consent_text_field' => 'UF_CRM_KALERM_PD_TEXT',
    'bitrix_mkt_ok_field'       => 'UF_CRM_KALERM_MKT_OK',
    'bitrix_mkt_at_field'       => 'UF_CRM_KALERM_MKT_AT',
    'bitrix_mkt_text_field'     => 'UF_CRM_KALERM_MKT_TEXT',
    'bitrix_consent_text'       => 'Согласен на обработку персональных данных и получение рекламных материалов в соответствии с политикой (https://kalerm.ru/privacy) и согласием (https://kalerm.ru/consent)',
    'calltouch_enabled'         => true,
    'calltouch_site_id'         => '85505',
    'calltouch_require_session' => true,
    'rate_limit_seconds'        => 30,
    'cors_origins'              => ['https://kalerm.ru', 'https://www.kalerm.ru', 'https://kalerm.pages.dev'],
];

$configFile = __DIR__ . '/config.php';
if (is_file($configFile)) {
    $loadedConfig = require $configFile;
    if (is_array($loadedConfig)) {
        $CONFIG = array_merge($CONFIG, $loadedConfig);
    }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function cors_headers(array $config): void
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $allowed = is_array($config['cors_origins'] ?? null) ? $config['cors_origins'] : [];
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Headers: Content-Type, X-Kalerm-Test');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Max-Age: 86400');
    }
}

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

function clean_url($value, int $max = 500): string
{
    $url = clean($value, $max);
    return preg_match('#^https?://#i', $url) === 1 ? $url : '';
}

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

function order_item_label(array $item): string
{
    $name = trim((string) ($item['model'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($item['title'] ?? ''));
    }
    return preg_match('/^kalerm\b/iu', $name) === 1 ? $name : 'Kalerm ' . $name;
}

function order_comment(array $order): string
{
    $customer = $order['customer'];
    $delivery = $order['delivery'];
    $address = implode(', ', array_filter([
        $delivery['city'],
        $delivery['street'],
        $delivery['house'],
        $delivery['office'],
    ]));
    $items = [];
    foreach ($order['items'] as $item) {
        $items[] = '— ' . order_item_label($item) . ': ' . $item['qty'] . ' шт. (' . $item['price'] . ')';
    }

    $utmLine = [];
    foreach ($order['utm'] as $key => $value) {
        $utmLine[] = $key . '=' . $value;
    }
    $clickLine = [];
    foreach ($order['clickIds'] as $key => $value) {
        $clickLine[] = $key . '=' . $value;
    }
    $coords = $delivery['lat'] !== '' && $delivery['lon'] !== ''
        ? 'https://yandex.ru/maps/?ll=' . $delivery['lon'] . '%2C' . $delivery['lat']
            . '&z=17&pt=' . $delivery['lon'] . ',' . $delivery['lat'] . ',pm2rdm'
        : '';

    return implode("\n", array_filter([
        'Заказ: ' . $order['orderId'],
        'Состав заказа:',
        implode("\n", $items),
        '',
        'Клиент:',
        'Имя: ' . $customer['name'],
        'Телефон: ' . $customer['phone'],
        $customer['email'] !== '' ? 'Email: ' . $customer['email'] : '',
        $customer['company'] !== '' ? 'Компания: ' . $customer['company'] : '',
        $customer['inn'] !== '' ? 'ИНН: ' . $customer['inn'] : '',
        '',
        'Доставка: ' . $delivery['methodLabel'],
        $delivery['method'] !== 'pickup'
            ? 'Адрес: ' . ($delivery['addressFull'] !== '' ? $delivery['addressFull'] : $address)
            : 'Самовывоз: Москва, 2-я ул. Энтузиастов, 5к10',
        $delivery['method'] !== 'pickup' && $delivery['addressFull'] !== '' && $address !== ''
            ? 'Адрес по полям: ' . $address
            : '',
        $delivery['postcode'] !== '' ? 'Индекс: ' . $delivery['postcode'] : '',
        $coords !== '' ? 'Точка на карте: ' . $coords : '',
        $delivery['transportCompany'] !== '' ? 'Транспортная компания: ' . $delivery['transportCompany'] : '',
        $delivery['comment'] !== '' ? 'Комментарий к доставке: ' . $delivery['comment'] : '',
        '',
        'Оплата: ' . $order['payment']['methodLabel'],
        $order['comment'] !== '' ? 'Комментарий к заказу: ' . $order['comment'] : '',
        '',
        'Согласие на обработку ПД и рекламные материалы: да (' . $order['consentAt'] . ')',
        'Страница оформления: ' . $order['pageUrl'],
        $order['referrer'] !== '' ? 'Источник перехода: ' . $order['referrer'] : '',
        $utmLine ? 'UTM: ' . implode(', ', $utmLine) : '',
        $clickLine ? 'Click ID: ' . implode(', ', $clickLine) : '',
        $order['ctSessionId'] !== '' ? 'Calltouch session: ' . $order['ctSessionId'] : '',
    ]));
}

/**
 * Создаёт контакт и сделку. Возвращает dealId/contactId или null.
 */
function bitrix_resolve_assigned_by(array $config): int
{
    $assigned = (int) ($config['bitrix_assigned_by'] ?? 0);
    if ($assigned <= 0) {
        $assigned = (int) ($config['bitrix_default_assigned_by'] ?? 0);
    }
    return max(0, $assigned);
}

function bitrix_add_order(array $config, array $order): ?array
{
    $webhook = (string) ($config['bitrix_webhook'] ?? '');
    if ($webhook === '') {
        return null;
    }

    $comment = order_comment($order);
    $customer = $order['customer'];
    $sourceId = (string) ($config['bitrix_source_id'] ?? 'WEB');
    $assigned = bitrix_resolve_assigned_by($config);

    // New website orders create a lead only. Preserve the legacy deal branch
    // for explicit compatibility, but default to false for every handler.
    $createDeal = !empty($config['bitrix_create_deal']);
    if (!$createDeal) {
        $leadId = bitrix_add_lead_order($config, $order, $comment);
        if ($leadId <= 0) {
            return null;
        }
        return [
            'dealId' => 0,
            'leadId' => $leadId,
            'contactId' => 0,
            'comment' => $comment,
        ];
    }

    $contactFields = [
        'NAME'      => $customer['name'],
        'PHONE'     => [['VALUE' => $customer['phone'], 'VALUE_TYPE' => 'WORK']],
        'SOURCE_ID' => $sourceId,
        'OPENED'    => 'Y',
    ];
    if ($assigned > 0) {
        $contactFields['ASSIGNED_BY_ID'] = $assigned;
    }
    if ($customer['email'] !== '') {
        $contactFields['EMAIL'] = [['VALUE' => $customer['email'], 'VALUE_TYPE' => 'WORK']];
    }
    $contactComment = implode("\n", array_filter([
        $customer['company'] !== '' ? 'Компания: ' . $customer['company'] : '',
        $customer['inn'] !== '' ? 'ИНН: ' . $customer['inn'] : '',
    ]));
    if ($contactComment !== '') {
        $contactFields['COMMENTS'] = $contactComment;
    }

    $contact = bitrix_call($webhook, 'crm.contact.add', ['fields' => $contactFields]);
    $contactId = $contact !== null ? (int) ($contact['result'] ?? 0) : 0;

    $utmLine = [];
    foreach ($order['utm'] as $key => $value) {
        $utmLine[] = $key . '=' . $value;
    }
    $clickLine = [];
    foreach ($order['clickIds'] as $key => $value) {
        $clickLine[] = $key . '=' . $value;
    }

    $fields = [
        'TITLE'              => text_cut('Заказ с сайта ' . $order['orderId'] . ' — ' . $customer['name'], 255),
        'SOURCE_ID'          => $sourceId,
        'SOURCE_DESCRIPTION' => text_cut(implode(' | ', array_filter([
            'Сайт kalerm.ru · Корзина · ' . $order['pageUrl'],
            $utmLine ? implode(', ', $utmLine) : '',
            $clickLine ? implode(', ', $clickLine) : '',
        ])), 255),
        'COMMENTS'           => $comment,
        'OPENED'             => 'Y',
    ];
    if ($contactId > 0) {
        $fields['CONTACT_ID'] = $contactId;
    }

    $category = (int) ($config['bitrix_category_id'] ?? 0);
    if ($category > 0) {
        $fields['CATEGORY_ID'] = $category;
    }
    if ((string) ($config['bitrix_stage_id'] ?? '') !== '') {
        $fields['STATUS_ID'] = (string) $config['bitrix_stage_id'];
    }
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
        if (isset($order['utm'][$key]) && $order['utm'][$key] !== '') {
            $fields[$field] = $order['utm'][$key];
        }
    }

    if ($order['pageUrl'] !== '') {
        $fields['UF_CRM_KALERM_LANDING'] = $order['pageUrl'];
    }
    if ($order['referrer'] !== '') {
        $fields['UF_CRM_KALERM_REF'] = $order['referrer'];
    }
    if (isset($order['clickIds']['yclid'])) {
        $fields['UF_CRM_KALERM_YCLID'] = $order['clickIds']['yclid'];
    }
    if (isset($order['clickIds']['gclid'])) {
        $fields['UF_CRM_KALERM_GCLID'] = $order['clickIds']['gclid'];
    }

    $consentAt = $order['consentAt'];
    $consentText = (string) ($config['bitrix_consent_text'] ?? '');
    if ($consentText !== '') {
        $consentText .= ' Согласие получено при оформлении заказа ' . $order['orderId'] . '.';
    }
    $consentFields = [
        'bitrix_consent_ok_field'   => 1,
        'bitrix_consent_at_field'   => $consentAt,
        'bitrix_consent_text_field' => $consentText,
        'bitrix_mkt_ok_field'       => 1,
        'bitrix_mkt_at_field'       => $consentAt,
        'bitrix_mkt_text_field'     => $consentText,
    ];
    foreach ($consentFields as $configKey => $value) {
        $field = (string) ($config[$configKey] ?? '');
        if ($field !== '' && $value !== '') {
            $fields[$field] = $value;
        }
    }

    $dealId = 0;
    $result = bitrix_call($webhook, 'crm.deal.add', [
        'fields' => $fields,
        'params' => ['REGISTER_SONET_EVENT' => 'Y'],
    ]);
    if ($result !== null) {
        $dealId = (int) ($result['result'] ?? 0);
    }

    // Битрикс при создании сделки в воронке может переставить ответственного
    // на пользователя вебхука. Закрепляем нужного сотрудника отдельным update.
    if ($dealId > 0 && $assigned > 0) {
        bitrix_call($webhook, 'crm.deal.update', [
            'id' => $dealId,
            'fields' => ['ASSIGNED_BY_ID' => $assigned],
        ]);
    }

    // Параллельно создаём лид в разделе «Лиды». Он не заменяет сделку:
    // менеджеры видят заказ в воронке, а колл-центр — входящий лид.
    $leadId = bitrix_add_lead_order($config, $order, $comment);
    if ($dealId <= 0 && $leadId <= 0) {
        return null;
    }

    return [
        'dealId'    => $dealId,
        'leadId'    => $leadId,
        'contactId' => $contactId,
        'comment'   => $comment,
    ];
}

/**
 * Создаёт лид из заказа корзины с полным составом, доставкой, оплатой,
 * согласиями и рекламными метками. Возвращает ID лида или 0.
 */
function bitrix_add_lead_order(array $config, array $order, string $comment): int
{
    $webhook = (string) ($config['bitrix_webhook'] ?? '');
    if ($webhook === '') {
        return 0;
    }

    $customer = $order['customer'];
    $sourceId = (string) ($config['bitrix_source_id'] ?? 'WEB');
    $utmLine = [];
    foreach ($order['utm'] as $key => $value) {
        $utmLine[] = $key . '=' . $value;
    }
    $clickLine = [];
    foreach ($order['clickIds'] as $key => $value) {
        $clickLine[] = $key . '=' . $value;
    }

    $fields = [
        'TITLE'              => text_cut('Заказ с сайта ' . $order['orderId'] . ' — ' . $customer['name'], 255),
        'NAME'               => $customer['name'],
        'PHONE'              => [['VALUE' => $customer['phone'], 'VALUE_TYPE' => 'WORK']],
        'SOURCE_ID'          => $sourceId,
        'SOURCE_DESCRIPTION' => text_cut(implode(' | ', array_filter([
            'Сайт kalerm.ru · Корзина · ' . $order['pageUrl'],
            $utmLine ? implode(', ', $utmLine) : '',
            $clickLine ? implode(', ', $clickLine) : '',
        ])), 255),
        'COMMENTS'           => $comment,
        'STATUS_ID'          => (string) ($config['bitrix_lead_status_id'] ?? 'NEW'),
        'OPENED'             => 'Y',
    ];
    if ($customer['email'] !== '') {
        $fields['EMAIL'] = [['VALUE' => $customer['email'], 'VALUE_TYPE' => 'WORK']];
    }
    $assigned = bitrix_resolve_assigned_by($config);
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
        if (isset($order['utm'][$key]) && $order['utm'][$key] !== '') {
            $fields[$field] = $order['utm'][$key];
        }
    }

    if ($order['pageUrl'] !== '') {
        $fields['UF_CRM_KALERM_LANDING'] = $order['pageUrl'];
    }
    if ($order['referrer'] !== '') {
        $fields['UF_CRM_KALERM_REF'] = $order['referrer'];
    }
    if (isset($order['clickIds']['yclid'])) {
        $fields['UF_CRM_KALERM_YCLID'] = $order['clickIds']['yclid'];
    }
    if (isset($order['clickIds']['gclid'])) {
        $fields['UF_CRM_KALERM_GCLID'] = $order['clickIds']['gclid'];
    }

    $consentAt = $order['consentAt'];
    $consentText = (string) ($config['bitrix_consent_text'] ?? '');
    if ($consentText !== '') {
        $consentText .= ' Согласие получено при оформлении заказа ' . $order['orderId'] . '.';
    }
    $consentFields = [
        'bitrix_consent_ok_field'   => 1,
        'bitrix_consent_at_field'   => $consentAt,
        'bitrix_consent_text_field' => $consentText,
        'bitrix_mkt_ok_field'       => 1,
        'bitrix_mkt_at_field'       => $consentAt,
        'bitrix_mkt_text_field'     => $consentText,
    ];
    foreach ($consentFields as $configKey => $value) {
        $field = (string) ($config[$configKey] ?? '');
        if ($field !== '' && $value !== '') {
            $fields[$field] = $value;
        }
    }

    $result = bitrix_call($webhook, 'crm.lead.add', [
        'fields' => $fields,
        'params' => ['REGISTER_SONET_EVENT' => 'Y'],
    ]);
    if ($result === null) {
        return 0;
    }

    $leadId = (int) ($result['result'] ?? 0);
    if ($leadId > 0) {
        bitrix_call($webhook, 'crm.timeline.comment.add', [
            'fields' => [
                'ENTITY_ID'   => $leadId,
                'ENTITY_TYPE' => 'lead',
                'COMMENT'     => $comment,
            ],
        ]);
    }

    return $leadId;
}

function bitrix_add_timeline(array $config, int $dealId, string $comment): void
{
    $webhook = (string) ($config['bitrix_webhook'] ?? '');
    if ($webhook === '' || $dealId <= 0 || $comment === '') {
        return;
    }
    bitrix_call($webhook, 'crm.timeline.comment.add', [
        'fields' => [
            'ENTITY_ID'   => $dealId,
            'ENTITY_TYPE' => 'deal',
            'COMMENT'     => $comment,
        ],
    ]);
}

function calltouch_send_order(array $config, array $order): bool
{
    if (empty($config['calltouch_enabled'])) {
        return false;
    }
    $siteId = (string) ($config['calltouch_site_id'] ?? '');
    if ($siteId === '') {
        return false;
    }
    $sessionId = (string) $order['ctSessionId'];
    if ($sessionId === '' && !empty($config['calltouch_require_session'])) {
        return false;
    }

    $tags = array_filter([
        (string) ($order['utm']['utm_source'] ?? ''),
        (string) ($order['utm']['utm_medium'] ?? ''),
        (string) ($order['utm']['utm_campaign'] ?? ''),
        isset($order['clickIds']['yclid']) ? 'yclid:' . $order['clickIds']['yclid'] : '',
        isset($order['clickIds']['gclid']) ? 'gclid:' . $order['clickIds']['gclid'] : '',
    ]);

    $data = [
        'subject'     => 'Заказ с сайта kalerm.ru — ' . $order['orderId'],
        'sessionId'   => $sessionId,
        'fio'         => $order['customer']['name'],
        'phoneNumber' => $order['customer']['phone'],
        'comment'     => order_comment($order),
        'requestUrl'  => $order['pageUrl'],
    ];
    if ($order['customer']['email'] !== '') {
        $data['email'] = $order['customer']['email'];
    }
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
            error_log('Calltouch: order request failed');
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

function orders_storage_dir(array $config): ?string
{
    $candidates = [
        (string) ($config['orders_dir'] ?? (dirname(__DIR__, 2) . '/kalerm-leads')),
        dirname(__DIR__) . '/kalerm-leads',
        sys_get_temp_dir() . '/kalerm-leads',
    ];
    foreach ($candidates as $candidate) {
        if (!is_dir($candidate)) {
            @mkdir($candidate, 0775, true);
        }
        if (is_dir($candidate) && is_writable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

cors_headers($CONFIG);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    respond(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

$raw = file_get_contents('php://input');
$body = json_decode((string) $raw, true);
if (!is_array($body)) {
    respond(['ok' => false, 'error' => 'invalid_json'], 400);
}

if (clean($body['website'] ?? '') !== '') {
    respond(['ok' => true]);
}

$dryRun = !empty($body['dry_run']) || (string) ($_SERVER['HTTP_X_KALERM_TEST'] ?? '') === '1';

$orderId = clean($body['orderId'] ?? '', 40);
if (preg_match('/^[A-Za-z0-9_-]{3,40}$/', $orderId) !== 1) {
    $orderId = 'KLM-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
}

$customerBody = is_array($body['customer'] ?? null) ? $body['customer'] : [];
$customer = [
    'name'    => clean($customerBody['name'] ?? '', 120),
    'phone'   => clean($customerBody['phone'] ?? '', 40),
    'email'   => clean($customerBody['email'] ?? '', 160),
    'company' => clean($customerBody['company'] ?? '', 160),
    'inn'     => clean($customerBody['inn'] ?? '', 20),
];
$digits = preg_replace('/\D/', '', $customer['phone']) ?? '';
if (text_len($customer['name']) < 2 || strlen($digits) < 11) {
    respond(['ok' => false, 'error' => 'validation', 'field' => 'customer'], 422);
}
if ($customer['email'] !== '' && filter_var($customer['email'], FILTER_VALIDATE_EMAIL) === false) {
    respond(['ok' => false, 'error' => 'validation', 'field' => 'email'], 422);
}
if (empty($body['consent'])) {
    respond(['ok' => false, 'error' => 'consent_required'], 422);
}

$items = [];
$itemsBody = is_array($body['items'] ?? null) ? array_slice($body['items'], 0, 20) : [];
foreach ($itemsBody as $itemBody) {
    if (!is_array($itemBody)) {
        continue;
    }
    $model = clean($itemBody['model'] ?? '', 80);
    $title = clean($itemBody['title'] ?? '', 160);
    if ($model === '' && $title === '') {
        continue;
    }
    $qty = (int) ($itemBody['qty'] ?? 1);
    $items[] = [
        'model' => $model !== '' ? $model : $title,
        'title' => $title,
        'price' => clean($itemBody['price'] ?? '', 80) ?: 'Цена по запросу',
        'qty'   => max(1, min(99, $qty)),
    ];
}
if (count($items) === 0) {
    respond(['ok' => false, 'error' => 'empty_cart'], 422);
}

$deliveryBody = is_array($body['delivery'] ?? null) ? $body['delivery'] : [];
$deliveryMethods = [
    'courier'   => 'Курьером',
    'pickup'    => 'Самовывоз',
    'transport' => 'Транспортной компанией',
];
$deliveryMethod = clean($deliveryBody['method'] ?? 'courier', 20);
if (!isset($deliveryMethods[$deliveryMethod])) {
    $deliveryMethod = 'courier';
}
$lat = clean($deliveryBody['lat'] ?? '', 20);
$lon = clean($deliveryBody['lon'] ?? '', 20);
if (!is_numeric($lat) || !is_numeric($lon)) {
    $lat = '';
    $lon = '';
}
$delivery = [
    'method'           => $deliveryMethod,
    'methodLabel'      => $deliveryMethods[$deliveryMethod],
    'city'             => clean($deliveryBody['city'] ?? '', 120),
    'street'           => clean($deliveryBody['street'] ?? '', 160),
    'house'            => clean($deliveryBody['house'] ?? '', 40),
    'office'           => clean($deliveryBody['office'] ?? '', 40),
    'postcode'         => clean($deliveryBody['postcode'] ?? '', 20),
    'addressFull'      => clean($deliveryBody['addressFull'] ?? '', 500),
    'lat'              => $lat,
    'lon'              => $lon,
    'transportCompany' => clean($deliveryBody['transportCompany'] ?? '', 160),
    'comment'          => clean($deliveryBody['comment'] ?? '', 500),
];
if ($deliveryMethod !== 'pickup' && ($delivery['city'] === '' || $delivery['street'] === '' || $delivery['house'] === '')) {
    respond(['ok' => false, 'error' => 'address_required', 'field' => 'delivery'], 422);
}

$paymentBody = is_array($body['payment'] ?? null) ? $body['payment'] : [];
$paymentMethods = [
    'invoice'     => 'Счёт для юрлица',
    'card_online' => 'Картой онлайн',
    'installment' => 'Рассрочка или аренда',
];
$paymentMethod = clean($paymentBody['method'] ?? 'invoice', 20);
if (!isset($paymentMethods[$paymentMethod])) {
    $paymentMethod = 'invoice';
}

$utm = [];
if (isset($body['utm']) && is_array($body['utm'])) {
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $key) {
        $value = clean($body['utm'][$key] ?? '', 120);
        if ($value !== '') {
            $utm[$key] = $value;
        }
    }
}
$clickIds = [];
if (isset($body['clickIds']) && is_array($body['clickIds'])) {
    foreach (['yclid', 'gclid'] as $key) {
        $value = clean($body['clickIds'][$key] ?? '', 200);
        if ($value !== '') {
            $clickIds[$key] = $value;
        }
    }
}
if (isset($body['click_ids']) && is_array($body['click_ids'])) {
    foreach (['yclid', 'gclid'] as $key) {
        $value = clean($body['click_ids'][$key] ?? '', 200);
        if ($value !== '' && !isset($clickIds[$key])) {
            $clickIds[$key] = $value;
        }
    }
}

$consentAtRaw = clean($body['consentAt'] ?? '', 40);
$consentAt = $consentAtRaw !== '' && strtotime($consentAtRaw) !== false
    ? date('c', (int) strtotime($consentAtRaw))
    : date('c');
$pageUrl = clean_url($body['pageUrl'] ?? '', 500);
if ($pageUrl === '') {
    $pageUrl = 'https://kalerm.ru/checkout';
}
$landingUrl = clean_url($body['landingUrl'] ?? $body['landing_url'] ?? '', 500);
if ($landingUrl === '') {
    $landingUrl = $pageUrl;
}
$landingReferrer = clean_url($body['landingReferrer'] ?? $body['landing_referrer'] ?? '', 500);

$order = [
    'orderId'    => $orderId,
    'items'      => $items,
    'customer'   => $customer,
    'delivery'   => $delivery,
    'payment'    => ['method' => $paymentMethod, 'methodLabel' => $paymentMethods[$paymentMethod]],
    'comment'    => clean($body['comment'] ?? '', 2000),
    'consent'    => true,
    'consentAt'  => $consentAt,
    'pageUrl'    => $pageUrl,
    'pageTitle'  => clean($body['pageTitle'] ?? $body['page_title'] ?? '', 200),
    'landingUrl' => $landingUrl,
    'landingPage'=> clean($body['landingPage'] ?? $body['landing_page'] ?? '', 200),
    'landingTitle'=> clean($body['landingTitle'] ?? $body['landing_title'] ?? '', 200),
    'landingReferrer' => $landingReferrer,
    'utm'        => $utm,
    'clickIds'   => $clickIds,
    'ctSessionId'=> clean($body['ctSessionId'] ?? $body['ct_session_id'] ?? '', 64),
    'referrer'   => clean_url($body['referrer'] ?? '', 500),
    'createdAt'  => date('c'),
    'ip'         => clean($_SERVER['REMOTE_ADDR'] ?? '', 64),
    'userAgent'  => clean($_SERVER['HTTP_USER_AGENT'] ?? '', 300),
];

if ($dryRun) {
    respond(['ok' => true, 'dry_run' => true, 'orderId' => $orderId, 'order' => $order]);
}

$webhook = (string) ($CONFIG['bitrix_webhook'] ?? '');
if ($webhook === '') {
    respond(['ok' => false, 'error' => 'bitrix_not_configured', 'orderId' => $orderId], 503);
}

$storageDir = orders_storage_dir($CONFIG);
if ($storageDir !== null) {
    $rateFile = $storageDir . '/rate_order_' . md5($order['ip']) . '.txt';
    $rateLimit = (int) ($CONFIG['rate_limit_seconds'] ?? 30);
    if (is_file($rateFile) && (time() - (int) filemtime($rateFile)) < $rateLimit) {
        respond(['ok' => false, 'error' => 'too_many_requests', 'orderId' => $orderId], 429);
    }
    @touch($rateFile);
    @file_put_contents(
        $storageDir . '/orders-' . date('Y-m') . '.jsonl',
        json_encode($order, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

$result = bitrix_add_order($CONFIG, $order);
if ($result === null) {
    respond(['ok' => false, 'error' => 'bitrix', 'orderId' => $orderId], 502);
}

$response = [
    'ok'        => true,
    'delivered' => true,
    'orderId'   => $orderId,
    'dealId'    => $result['dealId'],
    'leadId'    => $result['leadId'],
];
http_response_code(200);
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    ignore_user_abort(true);
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

telegram_send_notification($CONFIG, telegram_order_message($order));
bitrix_add_timeline($CONFIG, (int) $result['dealId'], (string) $result['comment']);
calltouch_send_order($CONFIG, $order);
exit;
