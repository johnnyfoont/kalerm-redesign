<?php
/** CRM and Calltouch notifications. Private configuration is outside Git. */
declare(strict_types=1);
require_once __DIR__ . '/telegram.php';

function kny_config(): array
{
    static $config;
    if ($config !== null) return $config;
    $file = __DIR__ . '/notifications-config.php';
    if (!is_file($file)) throw new RuntimeException('Notifications are not configured');
    $value = require $file;
    if (!is_array($value)) throw new RuntimeException('Invalid notification configuration');
    return $config = $value;
}

function kny_response(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function kny_verify(string $provided, string $expected): bool
{
    return $expected !== '' && strlen($expected) >= 32
        && strlen($provided) === strlen($expected) && hash_equals($expected, $provided);
}

function kny_bitrix(string $method, array $payload = []): ?array
{
    if (isset($GLOBALS['kny_test_bitrix']) && is_callable($GLOBALS['kny_test_bitrix'])) {
        return call_user_func($GLOBALS['kny_test_bitrix'], $method, $payload);
    }
    $config = kny_config();
    $url = rtrim((string)($config['bitrix_webhook'] ?? ''), '/') . '/' . $method . '.json';
    if (!filter_var($url, FILTER_VALIDATE_URL)) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $status < 200 || $status >= 300) return null;
    $data = json_decode((string)$raw, true);
    if (!is_array($data) || !array_key_exists('result', $data) || isset($data['error'])) return null;
    return $data;
}

function kny_text($value, int $max = 1800): string
{
    $value = trim((string)$value);
    if (function_exists('mb_substr')) $value = mb_substr($value, 0, $max, 'UTF-8');
    else $value = substr($value, 0, $max);
    return $value;
}

function kny_send(string $text): bool
{
    $config = kny_config();
    if (empty($config['enabled'])) return false;
    if (isset($config['test_transport']) && is_string($config['test_transport'])) {
        file_put_contents($config['test_transport'], $text . "\n", FILE_APPEND | LOCK_EX);
        return true;
    }
    return telegram_send_notification($config, $text);
}

function kny_blocks(string $title, array $blocks): string
{
    return telegram_notification_text($title, $blocks);
}

function kny_base_url(): string
{
    $parts = parse_url((string)(kny_config()['bitrix_webhook'] ?? ''));
    if (!is_array($parts) || empty($parts['host'])) return 'https://multiliga.bitrix24.ru';
    return 'https://' . $parts['host'];
}

function kny_entity_link(string $entity, int $id): string
{
    return kny_base_url() . '/crm/' . ($entity === 'lead' ? 'leads' : 'deals')
        . '/details/' . $id . '/';
}

function kny_person(int $id): string
{
    return $id > 0 ? 'ID #' . $id . ' · открыть профиль' : 'не назначен';
}

function kny_person_link(int $id): string
{
    return $id > 0 ? kny_base_url() . '/company/personal/user/' . $id . '/' : '';
}

function kny_status_names(string $entity): array
{
    $file = __DIR__ . '/notifications-status-cache.php';
    if (is_file($file)) {
        $cached = require $file;
        if (is_array($cached) && isset($cached['time']) && $cached['time'] > time() - 86400
            && isset($cached[$entity]) && is_array($cached[$entity])) return $cached[$entity];
    }
    $response = kny_bitrix('crm.status.list', ['filter' => [
        'ENTITY_ID' => $entity === 'deal' ? 'DEAL_STAGE_' . kny_config()['bitrix_deal_category_id'] : 'STATUS',
    ]]);
    if (!$response) return [];
    $cache = is_file($file) ? require $file : [];
    if (!is_array($cache)) $cache = [];
    $cache['time'] = time();
    $cache[$entity] = [];
    foreach ((array)($response['result'] ?? []) as $status) {
        if (isset($status['STATUS_ID'])) $cache[$entity][(string)$status['STATUS_ID']] = (string)($status['NAME'] ?? $status['STATUS_ID']);
    }
    kny_atomic_write($file, "<?php\nif (!defined('KNY_INTERNAL')) exit;\nreturn " . var_export($cache, true) . ";\n");
    return $cache[$entity];
}

function kny_atomic_write(string $file, string $contents): void
{
    $temporary = $file . '.' . bin2hex(random_bytes(5)) . '.tmp';
    if (file_put_contents($temporary, $contents, LOCK_EX) === false || !rename($temporary, $file)) {
        @unlink($temporary);
        throw new RuntimeException('Unable to write notification state');
    }
    @chmod($file, 0600);
}

function kny_state(): array
{
    $file = kny_config()['state_file'];
    if (!is_file($file)) return ['version' => 1, 'entities' => [], 'calls' => [], 'comments' => [], 'updated' => time()];
    $state = require $file;
    return is_array($state) ? $state : [];
}

function kny_save_state(array $state): void
{
    foreach (['entities', 'calls', 'comments'] as $key) {
        if (!isset($state[$key]) || !is_array($state[$key])) $state[$key] = [];
        $cutoff = time() - 14 * 86400;
        foreach ($state[$key] as $id => $item) {
            if (!is_array($item) || (int)($item['seen'] ?? time()) < $cutoff) unset($state[$key][$id]);
        }
    }
    $state['updated'] = time();
    kny_atomic_write(kny_config()['state_file'], "<?php\nif (!defined('KNY_INTERNAL')) exit;\nreturn " . var_export($state, true) . ";\n");
}

/** All webhook deliveries share one lock: no lost changes and no duplicate alerts. */
function kny_transaction(callable $handler, bool $readonly = false): void
{
    if (!defined('KNY_INTERNAL')) define('KNY_INTERNAL', true);
    $lockFile = kny_config()['state_file'] . '.lock';
    $lock = fopen($lockFile, 'c');
    if (!$lock || !flock($lock, $readonly ? LOCK_SH : LOCK_EX)) {
        throw new RuntimeException('Unable to lock notification state');
    }
    try {
        $state = kny_state();
        $handler($state, $readonly);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function kny_entity(string $entity, int $id): ?array
{
    $response = kny_bitrix('crm.' . $entity . '.get', ['id' => $id]);
    return is_array($response['result'] ?? null) ? $response['result'] : null;
}

function kny_is_kalerm(string $entity, array $item): bool
{
    if ($entity === 'deal') return (int)($item['CATEGORY_ID'] ?? 0) === (int)kny_config()['bitrix_deal_category_id'];
    // Other sites have their own leads. Site-created Kalerm leads contain its
    // consent/technical fields, even though Bitrix omits empty UF fields in list.
    foreach ($item as $key => $value) {
        if (strpos((string)$key, 'UF_CRM_KALERM_') === 0 && is_scalar($value) && trim((string)$value) !== '') return true;
    }
    return false;
}

function kny_snapshot(string $entity, array $item): array
{
    return [
        'kind' => $entity,
        'id' => (int)$item['ID'],
        'title' => kny_text($item['TITLE'] ?? '', 200),
        'stage' => (string)($item['STAGE_ID'] ?? $item['STATUS_ID'] ?? ''),
        'assigned' => (int)($item['ASSIGNED_BY_ID'] ?? 0),
        'comment' => kny_text($item['COMMENTS'] ?? '', 1000),
        'seen' => time(),
    ];
}

function kny_stage_name(string $entity, string $id): string
{
    if ($id === '') return 'не задан';
    return kny_status_names($entity)[$id] ?? $id;
}

function kny_owner_label(string $entity): string
{
    return $entity === 'lead' ? 'Лид' : 'Сделка Kalerm';
}

function kny_crm_notification(string $action, string $entity, array $current, ?array $old = null): void
{
    $id = (int)$current['id'];
    $title = $current['title'] !== '' ? $current['title'] : kny_owner_label($entity) . ' #' . $id;
    $url = kny_entity_link($entity, $id);
    $rows = [['label' => 'Карточка', 'value' => $title, 'url' => $url]];
    if ($action === 'deleted') {
        if ($old) {
            $rows[] = ['label' => 'Бывший этап', 'value' => kny_stage_name($entity, $old['stage'])];
            $rows[] = ['label' => 'Ответственный', 'value' => kny_person((int)$old['assigned']), 'url' => kny_person_link((int)$old['assigned'])];
        }
    } else {
        $rows[] = ['label' => 'Этап', 'value' => kny_stage_name($entity, $current['stage'])];
        $rows[] = ['label' => 'Ответственный', 'value' => kny_person((int)$current['assigned']), 'url' => kny_person_link((int)$current['assigned'])];
        $rows[] = ['label' => 'ID', 'value' => (string)$id];
    }
    $blocks = [['title' => kny_owner_label($entity), 'rows' => $rows]];
    $changed = [];
    if ($old) {
        if ($old['stage'] !== $current['stage']) $changed[] = ['label' => 'Смена этапа', 'value' => kny_stage_name($entity, $old['stage']) . ' → ' . kny_stage_name($entity, $current['stage'])];
        if ($old['assigned'] !== $current['assigned']) $changed[] = ['label' => 'Смена ответственного', 'value' => kny_person((int)$old['assigned']) . ' → ' . kny_person((int)$current['assigned'])];
        if ($old['title'] !== $current['title']) $changed[] = ['label' => 'Название', 'value' => 'изменено'];
        if ($old['comment'] !== $current['comment']) $changed[] = ['label' => 'Комментарий', 'value' => kny_text($current['comment'], 700) ?: 'очищен'];
    }
    if ($changed) $blocks[] = ['title' => 'Что изменилось', 'rows' => $changed];
    kny_send(kny_blocks('Bitrix24 · ' . kny_owner_label($entity), $blocks));
}

function kny_comment_notification(array $comment, array $snapshot): void
{
    $body = kny_text(strip_tags(html_entity_decode((string)($comment['COMMENT'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 800);
    if ($body === '' || strpos($body, 'Согласие по звонку: состоялся') === 0) return;
    kny_send(kny_blocks('Новый комментарий в Bitrix24', [['title' => 'Карточка Kalerm', 'rows' => [
        ['label' => 'Карточка', 'value' => $snapshot['title'] ?: '#' . $snapshot['id'], 'url' => kny_entity_link($snapshot['kind'], $snapshot['id'])],
        ['label' => 'Комментарий', 'value' => $body],
        ['label' => 'Автор', 'value' => kny_person((int)($comment['AUTHOR_ID'] ?? 0)), 'url' => kny_person_link((int)($comment['AUTHOR_ID'] ?? 0))],
    ]]]));
}

function kny_call_notification(array $activity, string $entity, array $owner, bool $started): void
{
    $phone = (string)($activity['COMMUNICATIONS'][0]['VALUE'] ?? $owner['PHONE'][0]['VALUE'] ?? '');
    $rows = [
        ['label' => 'Клиент', 'value' => $phone ?: (string)($owner['NAME'] ?? $owner['TITLE'] ?? 'Неизвестный клиент')],
        ['label' => 'Состояние', 'value' => $started ? 'Начало входящего звонка' : 'Входящий звонок завершён'],
        ['label' => 'Время МСК', 'value' => telegram_notification_time()],
        ['label' => 'Карточка', 'value' => $owner['TITLE'] ?? ('#' . $owner['ID']), 'url' => kny_entity_link($entity, (int)$owner['ID'])],
    ];
    if (!$started) {
        $duration = (int)($activity['DURATION'] ?? 0);
        $rows[] = ['label' => 'Длительность', 'value' => $duration . ' с'];
        $rows[] = ['label' => 'Результат', 'value' => (string)($activity['DESCRIPTION'] ?? ($duration > 0 ? 'Разговор состоялся' : 'Нет ответа / пропущенный'))];
        if (!empty($activity['ORIGIN_ID'])) $rows[] = ['label' => 'ID звонка Calltouch', 'value' => (string)$activity['ORIGIN_ID']];
    }
    kny_send(kny_blocks('Входящий звонок с сайта Kalerm', [['title' => 'Телефония Bitrix24', 'rows' => $rows]]));
}

function kny_calltouch_notification(array $call): bool
{
    $phase = strtolower((string)($call['callphase'] ?? ''));
    $outgoing = filter_var($call['callback'] ?? false, FILTER_VALIDATE_BOOLEAN)
        || strtolower((string)($call['leadtype'] ?? '')) === 'outgoing'
        || strtolower((string)($call['direction'] ?? 'in')) === 'out';
    if ($outgoing) return false;
    if (!in_array($phase, ['start', 'end'], true)) return false;
    $id = (string)($call['id'] ?? $call['callId'] ?? '');
    if ($id === '') return false;
    $sent = false;
    kny_transaction(static function (array &$state, bool $readonly) use ($call, $id, $phase, &$sent): void {
        if ($readonly) return;
        $old = $call['calltime'] ?? $call['date'] ?? '';
        $key = $id . ':' . $old;
        $last = $state['calls'][$key]['phase'] ?? '';
        if ($last === $phase) return;
        $rows = [
            ['label' => 'Телефон', 'value' => (string)($call['callerphone'] ?? $call['callerNumber'] ?? 'Неизвестный')],
            ['label' => 'Время МСК', 'value' => telegram_notification_time()],
            ['label' => 'Состояние', 'value' => $phase === 'start' ? 'Начало входящего звонка' : 'Входящий звонок завершён'],
        ];
        if ($phase === 'end') {
            $rows[] = ['label' => 'Длительность', 'value' => (int)($call['duration'] ?? 0) . ' с'];
            $rows[] = ['label' => 'Результат', 'value' => (string)($call['statusDetails'] ?? $call['status'] ?? '')];
        }
        $rows[] = ['label' => 'ID звонка', 'value' => $id];
        $analytics = [];
        foreach (['source' => 'Source', 'medium' => 'Medium', 'utm_source' => 'UTM Source', 'utm_campaign' => 'UTM Campaign', 'city' => 'Город'] as $field => $label) {
            if (isset($call[$field]) && is_scalar($call[$field])) $analytics[] = ['label' => $label, 'value' => kny_text($call[$field], 180)];
        }
        $blocks = [['title' => 'Calltouch', 'rows' => $rows]];
        if ($analytics) $blocks[] = ['title' => 'Источник звонка', 'rows' => $analytics];
        $sent = kny_send(kny_blocks('Входящий звонок с сайта Kalerm', $blocks));
        $state['calls'][$key] = ['phase' => $phase, 'seen' => time()];
        kny_save_state($state);
    });
    return $sent;
}

function kny_baseline(): array
{
    $count = 0;
    kny_transaction(static function (array &$state, bool $readonly) use (&$count): void {
        if ($readonly) return;
        foreach (['deal', 'lead'] as $entity) {
            $response = kny_bitrix('crm.' . $entity . '.list', ['filter' => $entity === 'deal'
                ? ['CATEGORY_ID' => (int)kny_config()['bitrix_deal_category_id']]
                : ['SOURCE_ID' => ['WEB', 'WEBFORM']],
                'select' => ['ID', 'TITLE', 'STAGE_ID', 'STATUS_ID', 'CATEGORY_ID', 'ASSIGNED_BY_ID', 'COMMENTS', 'UF_CRM_KALERM_IP', 'UF_CRM_KALERM_TZ', 'UF_CRM_KALERM_PD_OK']]);
            if (!$response) throw new RuntimeException('Bitrix list request failed');
            foreach ((array)($response['result'] ?? []) as $item) {
                if (!isset($item['ID']) || !kny_is_kalerm($entity, $item)) continue;
                $snapshot = kny_snapshot($entity, $item);
                $state['entities'][$entity . ':' . $snapshot['id']] = $snapshot;
                $count++;
            }
        }
        kny_save_state($state);
    });
    return ['ok' => true, 'baseline_records' => $count];
}
