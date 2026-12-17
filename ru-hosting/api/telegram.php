<?php
/**
 * Telegram Bot API: уведомления о заявках и заказах Kalerm.
 * Токен и chat_id задаются только в api/config.php (не в Git).
 */
declare(strict_types=1);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

function telegram_text_cut(string $value, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max);
    }
    if (preg_match('/^.{0,' . $max . '}/us', $value, $match) === 1) {
        return $match[0];
    }
    return substr($value, 0, $max);
}

function telegram_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function telegram_url($value): string
{
    if (!is_string($value)) {
        return '';
    }
    $value = trim($value);
    return filter_var($value, FILTER_VALIDATE_URL) !== false
        && preg_match('#^https?://#i', $value) === 1 ? $value : '';
}

function telegram_notification_text(string $title, array $blocks): string
{
    $lines = ['<b>' . telegram_escape($title) . '</b>'];
    foreach ($blocks as $block) {
        $rows = [];
        foreach (($block['rows'] ?? []) as $row) {
            $value = trim((string) ($row['value'] ?? ''));
            if ($value === '') {
                continue;
            }
            $label = (string) ($row['label'] ?? '');
            $url = telegram_url($row['url'] ?? '');
            $formatted = $url !== ''
                ? '<a href="' . telegram_escape($url) . '">' . telegram_escape($value) . '</a>'
                : telegram_escape($value);
            $rows[] = ($label !== '' ? '<b>' . telegram_escape($label) . ':</b> ' : '') . $formatted;
        }
        if ($rows) {
            $lines[] = "\n" . (string) ($block['title'] ?? '') . "\n" . implode("\n", $rows);
        }
    }
    return telegram_text_cut(trim(implode("\n", $lines)), 3900);
}

function telegram_page_path(string $url): string
{
    $path = parse_url($url, PHP_URL_PATH);
    return is_string($path) && $path !== '' ? $path : '/';
}

function telegram_source_label(string $source): string
{
    $labels = [
        'site' => 'Форма на сайте',
        'home-cta' => 'Запрос КП на главной',
        'rental-cta' => 'Форма аренды',
        'service-cta' => 'Форма сервиса',
        'solutions-cta' => 'Подбор решения',
        'contacts-cta' => 'Форма контактов',
        'ny-promo' => 'Новогодняя акция',
        'site-cart' => 'Корзина',
    ];
    return $labels[$source] ?? $source;
}

function telegram_analytics_blocks(array $data): array
{
    $utmLabels = [
        'utm_source' => 'Source',
        'utm_medium' => 'Medium',
        'utm_campaign' => 'Campaign',
        'utm_content' => 'Content',
        'utm_term' => 'Term',
    ];
    $clickIds = $data['click_ids'] ?? $data['clickIds'] ?? [];
    $rows = [];
    foreach ($utmLabels as $key => $label) {
        if (isset($data['utm'][$key]) && is_string($data['utm'][$key])) {
            $rows[] = ['label' => 'UTM ' . $label, 'value' => $data['utm'][$key]];
        }
    }
    foreach (['yclid', 'gclid'] as $key) {
        if (isset($clickIds[$key]) && is_string($clickIds[$key])) {
            $rows[] = ['label' => $key, 'value' => $clickIds[$key]];
        }
    }
    $session = $data['ctSessionId'] ?? $data['ct_session_id'] ?? '';
    $rows[] = ['label' => 'Calltouch Session', 'value' => is_string($session) && $session !== '' ? $session : 'не определена'];
    return $rows ? [['title' => 'Рекламный источник', 'rows' => $rows]] : [];
}

function telegram_navigation_blocks(array $data): array
{
    $submitUrl = telegram_url($data['pageUrl'] ?? $data['page_url'] ?? '');
    $submitTitle = trim((string) ($data['pageTitle'] ?? $data['page_title'] ?? '')) ?: telegram_page_path($submitUrl);
    $landingUrl = telegram_url($data['landingUrl'] ?? $data['landing_url'] ?? '');
    $landingTitle = trim((string) ($data['landingTitle'] ?? $data['landing_title'] ?? '')) ?: telegram_page_path($landingUrl);
    $referrer = telegram_url($data['landingReferrer'] ?? $data['landing_referrer'] ?? $data['referrer'] ?? '');
    return [['title' => 'Откуда пришла заявка', 'rows' => [
        ['label' => 'Страница отправки', 'value' => $submitTitle, 'url' => $submitUrl],
        ['label' => 'Страница входа', 'value' => $landingTitle, 'url' => $landingUrl],
        ['label' => 'Referrer', 'value' => $referrer, 'url' => $referrer],
    ]]];
}

function telegram_notification_time(): string
{
    try {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format('d.m.Y H:i');
    } catch (Throwable $error) {
        return gmdate('d.m.Y H:i') . ' UTC';
    }
}

function telegram_lead_message(array $lead): string
{
    $blocks = [
        ['title' => 'Клиент', 'rows' => [
            ['label' => 'Имя', 'value' => $lead['name'] ?? ''],
            ['label' => 'Телефон', 'value' => $lead['phone'] ?? ''],
            ['label' => 'Email', 'value' => $lead['email'] ?? ''],
        ]],
        ['title' => 'Заявка', 'rows' => [
            ['label' => 'Комментарий / задача', 'value' => $lead['comment'] ?? ''],
            ['label' => 'Форма', 'value' => telegram_source_label($lead['source'] ?? 'site')],
            ['label' => 'Время МСК', 'value' => telegram_notification_time()],
        ]],
    ];
    return telegram_notification_text('Новая заявка с сайта Kalerm', array_merge(
        $blocks,
        telegram_navigation_blocks($lead),
        telegram_analytics_blocks($lead)
    ));
}

function telegram_order_message(array $order): string
{
    $customer = $order['customer'] ?? [];
    $delivery = $order['delivery'] ?? [];
    $items = [];
    foreach (($order['items'] ?? []) as $item) {
        $name = trim((string) ($item['model'] ?? '')) ?: trim((string) ($item['title'] ?? ''));
        if (preg_match('/^kalerm\b/iu', $name) !== 1) {
            $name = 'Kalerm ' . $name;
        }
        $items[] = ['label' => '', 'value' => $name . ' — ' . (int) ($item['qty'] ?? 1) . ' шт.; ' . ($item['price'] ?? 'Цена по запросу')];
    }
    $address = implode(', ', array_filter([
        $delivery['city'] ?? '', $delivery['street'] ?? '', $delivery['house'] ?? '', $delivery['office'] ?? '',
    ]));
    $mapUrl = '';
    if (!empty($delivery['lat']) && !empty($delivery['lon'])) {
        $mapUrl = 'https://yandex.ru/maps/?ll=' . rawurlencode($delivery['lon']) . '%2C' . rawurlencode($delivery['lat']) . '&z=17&pt=' . rawurlencode($delivery['lon']) . ',' . rawurlencode($delivery['lat']) . ',pm2rdm';
    }
    $blocks = [
        ['title' => 'Заказ', 'rows' => [
            ['label' => 'Номер', 'value' => $order['orderId'] ?? ''],
            ['label' => 'Время МСК', 'value' => telegram_notification_time()],
        ]],
        ['title' => 'Клиент', 'rows' => [
            ['label' => 'Имя', 'value' => $customer['name'] ?? ''],
            ['label' => 'Телефон', 'value' => $customer['phone'] ?? ''],
            ['label' => 'Email', 'value' => $customer['email'] ?? ''],
            ['label' => 'Компания', 'value' => $customer['company'] ?? ''],
            ['label' => 'ИНН', 'value' => $customer['inn'] ?? ''],
        ]],
        ['title' => 'Состав заказа', 'rows' => $items],
        ['title' => 'Доставка и оплата', 'rows' => [
            ['label' => 'Способ', 'value' => $delivery['methodLabel'] ?? ''],
            ['label' => 'Адрес', 'value' => ($delivery['addressFull'] ?? '') !== '' ? $delivery['addressFull'] : ($delivery['method'] === 'pickup' ? 'Москва, 2-я ул. Энтузиастов, 5к10' : $address)],
            ['label' => 'Точка на Яндекс Картах', 'value' => $mapUrl !== '' ? 'Открыть карту' : '', 'url' => $mapUrl],
            ['label' => 'Транспортная компания', 'value' => $delivery['transportCompany'] ?? ''],
            ['label' => 'Комментарий к доставке', 'value' => $delivery['comment'] ?? ''],
            ['label' => 'Оплата', 'value' => $order['payment']['methodLabel'] ?? ''],
            ['label' => 'Комментарий к заказу', 'value' => $order['comment'] ?? ''],
        ]],
    ];
    return telegram_notification_text('Новый заказ с сайта Kalerm', array_merge(
        $blocks,
        telegram_navigation_blocks($order),
        telegram_analytics_blocks($order)
    ));
}

function telegram_send_notification(array $config, string $text): bool
{
    if (array_key_exists('telegram_enabled', $config) && empty($config['telegram_enabled'])) {
        return false;
    }
    $token = trim((string) ($config['telegram_bot_token'] ?? ''));
    $chatIds = $config['telegram_chat_ids'] ?? ($config['telegram_chat_id'] ?? []);
    if (!is_array($chatIds)) {
        $chatIds = [$chatIds];
    }
    $chatIds = array_values(array_unique(array_filter(array_map(static function ($chatId): string {
        return is_scalar($chatId) ? trim((string) $chatId) : '';
    }, $chatIds), static fn ($chatId): bool => $chatId !== '')));
    if ($token === '' || !$chatIds || $text === '') {
        return false;
    }
    $delivered = false;
    foreach ($chatIds as $chatId) {
        $url = 'https://api.telegram.org/bot' . rawurlencode($token) . '/sendMessage';
        $payload = json_encode([
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            continue;
        }
        $response = null;
        $status = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=UTF-8'],
            ]);
            $response = @curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
        } elseif (ini_get('allow_url_fopen')) {
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json; charset=UTF-8\r\n",
                'content' => $payload,
                'timeout' => 4,
                'ignore_errors' => true,
            ]]);
            $response = @file_get_contents($url, false, $context);
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $match)) {
                $status = (int) $match[1];
            }
        } else {
            error_log('Telegram: хостинг не поддерживает отправку HTTP-запросов');
            return false;
        }
        $data = is_string($response) ? json_decode($response, true) : null;
        if ($status >= 200 && $status < 300 && is_array($data) && ($data['ok'] ?? false) === true && isset($data['result']['message_id'])) {
            $delivered = true;
            continue;
        }
        error_log('Telegram: уведомление не отправлено (HTTP ' . $status . '): ' . (is_string($response) ? telegram_text_cut($response, 300) : 'нет ответа'));
    }
    return $delivered;
}
