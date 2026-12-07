<?php
/**
 * Обработчик исходящего вебхука Битрикс24 (вариант для обычного PHP-хостинга).
 *
 * По завершении входящего состоявшегося звонка ставит «Да» в поля согласия
 * на обработку персональных данных и на рекламные материалы — так же, как
 * это делает форма сайта. Пропущенные и слишком короткие звонки не трогает.
 *
 * Настройка в Битрикс24: Разработчикам → Готовые сценарии → Другое →
 * Исходящий вебхук, URL: https://kalerm.ru/api/bitrix-event.php
 * События: ONCRMACTIVITYADD и ONCRMACTIVITYUPDATE.
 */

declare(strict_types=1);

// Входящий вебхук Битрикс24 с правами CRM (тот же, что в lead.php).
const BITRIX_WEBHOOK = '';

// Токен исходящего вебхука (auth[application_token]).
const EVENT_TOKEN = '';

// Минимальная длительность разговора, секунды: короче — считаем, что
// клиент не услышал фразу IVR.
const MIN_DURATION = 3;

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function bitrix_call(string $method, array $payload): ?array
{
    $url = rtrim(BITRIX_WEBHOOK, '/') . '/' . $method . '.json';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $status >= 400) {
        return null;
    }
    $data = json_decode((string) $raw, true);
    return is_array($data) && array_key_exists('result', $data) ? $data : null;
}

function seconds_between(string $start, string $end): int
{
    $a = strtotime($start);
    $b = strtotime($end);
    if (!$a || !$b || $b <= $a) {
        return 0;
    }
    return $b - $a;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

$token = (string) ($_POST['auth']['application_token'] ?? '');
if (EVENT_TOKEN === '' || !hash_equals(EVENT_TOKEN, $token)) {
    respond(['ok' => false, 'error' => 'forbidden'], 403);
}

$event = (string) ($_POST['event'] ?? '');
if (!in_array($event, ['ONCRMACTIVITYADD', 'ONCRMACTIVITYUPDATE'], true)) {
    respond(['ok' => true, 'skipped' => 'event']);
}

$activityId = (int) ($_POST['data']['FIELDS']['ID'] ?? 0);
if ($activityId <= 0) {
    respond(['ok' => true, 'skipped' => 'no_activity']);
}

$response = bitrix_call('crm.activity.get', ['id' => $activityId]);
$call = $response['result'] ?? null;
if (!is_array($call)) {
    respond(['ok' => true, 'skipped' => 'activity_not_found']);
}
if ((string) ($call['TYPE_ID'] ?? '') !== '2' || (string) ($call['DIRECTION'] ?? '') !== '1') {
    respond(['ok' => true, 'skipped' => 'not_incoming_call']);
}
if (empty($call['END_TIME'])) {
    respond(['ok' => true, 'skipped' => 'not_ended']);
}
$duration = (int) ($call['DURATION'] ?? 0);
if ($duration <= 0) {
    $duration = seconds_between((string) ($call['START_TIME'] ?? ''), (string) ($call['END_TIME'] ?? ''));
}
if ($duration < MIN_DURATION) {
    respond(['ok' => true, 'skipped' => 'too_short']);
}

$ownerType = (string) ($call['OWNER_TYPE_ID'] ?? '');
$ownerId = (int) ($call['OWNER_ID'] ?? 0);
$entity = $ownerType === '1' ? 'lead' : ($ownerType === '2' ? 'deal' : '');
if ($entity === '' || $ownerId <= 0) {
    respond(['ok' => true, 'skipped' => 'owner']);
}

$getMethod = $entity === 'lead' ? 'crm.lead.get' : 'crm.deal.get';
$updateMethod = $entity === 'lead' ? 'crm.lead.update' : 'crm.deal.update';
$existing = bitrix_call($getMethod, ['id' => $ownerId]);
$item = $existing['result'] ?? null;
if (!is_array($item)) {
    respond(['ok' => true, 'skipped' => 'entity_not_found']);
}
if ((string) ($item['UF_CRM_KALERM_PD_OK'] ?? '') === '1'
    && (string) ($item['UF_CRM_KALERM_MKT_OK'] ?? '') === '1') {
    respond(['ok' => true, 'skipped' => 'already_set']);
}

$at = date('c');
$text = 'Согласен на обработку персональных данных и получение рекламных материалов '
    . 'в соответствии с политикой (https://kalerm.ru/privacy) и согласием (https://kalerm.ru/consent). '
    . 'Согласие подтверждено клиентом в ходе входящего звонка (озвучено оператором, разговор записывается). '
    . "Длительность звонка: {$duration} с.";

$fields = [
    'UF_CRM_KALERM_PD_OK' => 1,
    'UF_CRM_KALERM_PD_AT' => $at,
    'UF_CRM_KALERM_PD_TEXT' => $text,
    'UF_CRM_KALERM_MKT_OK' => 1,
    'UF_CRM_KALERM_MKT_AT' => $at,
    'UF_CRM_KALERM_MKT_TEXT' => $text,
];
$updated = bitrix_call($updateMethod, ['id' => $ownerId, 'fields' => $fields]);
if (!$updated) {
    respond(['ok' => false, 'error' => 'update_failed'], 502);
}

// Комментарий в ленту — после ответа Битриксу, чтобы не задерживать вебхук.
register_shutdown_function(static function () use ($entity, $ownerId, $duration): void {
    bitrix_call('crm.timeline.comment.add', [
        'fields' => [
            'ENTITY_ID' => $ownerId,
            'ENTITY_TYPE' => $entity,
            'COMMENT' => "Согласие по звонку: состоялся, длительность {$duration} с. "
                . 'Проставлены «Да»: обработка персональных данных и рекламные материалы.',
        ],
    ]);
});

respond(['ok' => true, 'entity' => $entity, 'id' => $ownerId, 'duration' => $duration]);
