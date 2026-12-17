<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }
/** Copy to notifications-config.php on the host. Never commit the private file. */
return [
    'enabled' => true,
    'bitrix_webhook' => 'https://multiliga.bitrix24.ru/rest/USER_ID/WEBHOOK_CODE/',
    'bitrix_deal_category_id' => 13,
    'telegram_bot_token' => '',
    'telegram_chat_ids' => [],
    'crm_event_token' => '', // auth[application_token] from the NEW outbound CRM webhook
    'crm_add_notifications' => false, // existing site Telegram notifications already cover new submissions
    'calltouch_site_id' => '85505',
    'calltouch_webhook_token' => '', // independent secret for the Calltouch URL
    'calltouch_poll_enabled' => true, // false until the URL is configured in CT
    'state_file' => __DIR__ . '/notifications-state.php',
];
