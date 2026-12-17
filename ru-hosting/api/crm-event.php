<?php
/** Outbound Bitrix24 webhook: CRM changes and incoming call notifications. */
declare(strict_types=1);
require_once __DIR__ . '/notifications.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') kny_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
if (!count($_POST)) {
    $decoded = json_decode((string)file_get_contents('php://input', false, null, 0, 131072), true);
    if (is_array($decoded)) $_POST = $decoded;
}
$token = (string)($_POST['auth']['application_token'] ?? '');
if (!kny_verify($token, (string)(kny_config()['crm_event_token'] ?? ''))) kny_response(['ok' => false, 'error' => 'forbidden'], 403);
$event = strtoupper((string)($_POST['event'] ?? ''));
$id = (int)($_POST['data']['FIELDS']['ID'] ?? 0);
$allowed = ['ONCRMDEALADD', 'ONCRMDEALUPDATE', 'ONCRMDEALDELETE', 'ONCRMDEALMOVETORECYCLEBIN', 'ONCRMLEADADD', 'ONCRMLEADUPDATE', 'ONCRMLEADDELETE', 'ONCRMLEADMOVETORECYCLEBIN', 'ONCRMTIMELINECOMMENTADD', 'ONCRMACTIVITYADD', 'ONCRMACTIVITYUPDATE'];
if (!in_array($event, $allowed, true)) kny_response(['ok' => true, 'skipped' => 'event']);
if ($id <= 0) kny_response(['ok' => true, 'skipped' => 'id']);
try {
    if (!defined('KNY_INTERNAL')) define('KNY_INTERNAL', true);
    $isEntityEvent = preg_match('/^ONCRM(DEAL|LEAD)(ADD|UPDATE|DELETE|MOVETORECYCLEBIN)$/', $event, $eventMatch);
    $entity = $isEntityEvent ? strtolower($eventMatch[1]) : null;
    if ($entity !== null) {
        $action = strtolower($eventMatch[2]);
        $toRecycleBin = $action === 'movetorecyclebin';
        $key = $entity . ':' . $id;
        $sent = false;
        $skipped = '';
        kny_transaction(static function (array &$state, bool $readonly) use ($entity, $action, $toRecycleBin, $id, $key, &$sent, &$skipped): void {
            if ($readonly) return;
            $old = $state['entities'][$key] ?? null;
            if ($action === 'delete' || $toRecycleBin) {
                if (!$old) { $skipped = 'untracked_record'; return; }
                kny_crm_notification('deleted', $entity, $old, $old);
                if (!$toRecycleBin) unset($state['entities'][$key]);
                $sent = true;
                kny_save_state($state);
                return;
            }
            $item = kny_entity($entity, $id);
            if (!$item) { $skipped = 'entity_not_found'; return; }
            if (!kny_is_kalerm($entity, $item)) {
                unset($state['entities'][$key]);
                $skipped = 'outside_kalerm';
                kny_save_state($state);
                return;
            }
            $current = kny_snapshot($entity, $item);
            $isNew = $old === null && $action === 'add';
            if ($old === null) $oldForMessage = null;
            else $oldForMessage = $old;
            $hasChanges = $oldForMessage === null || $oldForMessage['stage'] !== $current['stage']
                || $oldForMessage['assigned'] !== $current['assigned']
                || $oldForMessage['title'] !== $current['title']
                || $oldForMessage['comment'] !== $current['comment'];
            if ($isNew && empty(kny_config()['crm_add_notifications'])) {
                $skipped = 'add_notifications_disabled';
            } elseif (!$hasChanges) {
                $skipped = 'no_tracked_changes';
            } else {
                kny_crm_notification($isNew ? 'added' : 'updated', $entity, $current, $oldForMessage);
                $sent = true;
            }
            $state['entities'][$key] = $current;
            kny_save_state($state);
        });
        kny_response(['ok' => true, 'entity' => $entity, 'id' => $id, 'action' => $toRecycleBin ? 'deleted_to_recycle_bin' : $action, 'notified' => $sent, 'skipped' => $skipped]);
    }
    if ($event === 'ONCRMTIMELINECOMMENTADD') {
        $sent = false;
        $skipped = '';
        kny_transaction(static function (array &$state, bool $readonly) use ($id, &$sent, &$skipped): void {
            if ($readonly) return;
            if (isset($state['comments'][$id])) { $skipped = 'duplicate'; return; }
            $response = kny_bitrix('crm.timeline.comment.get', ['id' => $id]);
            $comment = $response['result'] ?? null;
            if (!is_array($comment)) { $skipped = 'comment_not_found'; return; }
            $entity = (string)($comment['ENTITY_TYPE'] ?? '');
            $ownerId = (int)($comment['ENTITY_ID'] ?? 0);
            if (!in_array($entity, ['deal', 'lead'], true) || $ownerId <= 0) { $skipped = 'owner_type'; return; }
            $owner = kny_entity($entity, $ownerId);
            if (!$owner || !kny_is_kalerm($entity, $owner)) { $skipped = 'outside_kalerm'; return; }
            $snapshot = kny_snapshot($entity, $owner);
            kny_comment_notification($comment, $snapshot);
            $state['comments'][$id] = ['kind' => $entity, 'owner' => $ownerId, 'seen' => time()];
            $key = $entity . ':' . $ownerId;
            if (isset($state['entities'][$key])) $state['entities'][$key]['last_comment_id'] = $id;
            $sent = true;
            kny_save_state($state);
        });
        kny_response(['ok' => true, 'comment_id' => $id, 'notified' => $sent, 'skipped' => $skipped]);
    }
    $sent = false;
    $skipped = '';
    kny_transaction(static function (array &$state, bool $readonly) use ($id, &$sent, &$skipped): void {
        if ($readonly) return;
        $activity = kny_bitrix('crm.activity.get', ['id' => $id])['result'] ?? null;
        if (!is_array($activity) || (string)($activity['TYPE_ID'] ?? '') !== '2' || (string)($activity['DIRECTION'] ?? '') !== '1') { $skipped = 'not_incoming_call'; return; }
        $ownerType = (string)($activity['OWNER_TYPE_ID'] ?? '');
        $ownerId = (int)($activity['OWNER_ID'] ?? 0);
        $entity = $ownerType === '1' ? 'lead' : ($ownerType === '2' ? 'deal' : '');
        if (!$entity || $ownerId <= 0) { $skipped = 'owner'; return; }
        $owner = kny_entity($entity, $ownerId);
        if (!$owner || !kny_is_kalerm($entity, $owner)) { $skipped = 'outside_kalerm'; return; }
        $started = empty($activity['END_TIME']);
        $phase = $started ? 'start' : 'end';
        $key = 'activity:' . $id;
        if (($state['calls'][$key]['phase'] ?? '') === $phase) { $skipped = 'duplicate'; return; }
        // A separate completed event must still arrive if a start event was not emitted.
        if ($started && isset($state['calls'][$key])) { $skipped = 'duplicate'; return; }
        if (!$started) {
            $duration = (int)($activity['DURATION'] ?? 0);
            if ($duration <= 0 && !empty($activity['START_TIME'])) $duration = max(0, strtotime((string)$activity['END_TIME']) - strtotime((string)$activity['START_TIME']));
            if ($duration > 0 && $duration < 3) { $skipped = 'too_short'; return; }
        }
        kny_call_notification($activity, $entity, $owner, $started);
        $state['calls'][$key] = ['phase' => $phase, 'owner' => $entity . ':' . $ownerId, 'seen' => time()];
        $sent = true;
        kny_save_state($state);
    });
    kny_response(['ok' => true, 'activity_id' => $id, 'notified' => $sent, 'skipped' => $skipped]);
} catch (Throwable $error) {
    error_log('Kalerm CRM notification failed: ' . $error->getMessage());
    kny_response(['ok' => false, 'error' => 'notification_failed'], 500);
}
