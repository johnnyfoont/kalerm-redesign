<?php
/**
 * Шаблон настроек для api/order.php на хостинге REG.RU.
 *
 * Скопируйте файл в api/config.php на сервере и заполните реальным
 * входящим вебхуком Битрикс24. config.php не хранится в Git и не
 * перезаписывается деплоем.
 */

return [
    // Telegram: заполняется только в api/config.php на сервере.
    // Файл не попадает в публичный репозиторий и не перезаписывается деплоем.
    'telegram_enabled'          => true,
    'telegram_bot_token'        => '',
    'telegram_chat_id'          => '',
    'telegram_chat_ids'         => [], // Дополнительные пользователи и группы

    // Входящий вебхук Битрикс24 с правами CRM.
    'bitrix_webhook'            => 'https://multiliga.bitrix24.ru/rest/375/ВАШ_КОД/',
    'bitrix_category_id'        => 13, // воронка «Kalerm»
    'bitrix_stage_id'           => '',
    'bitrix_assigned_by'        => 0,
    'bitrix_default_assigned_by' => 200, // Наталья Мусина; используется, если bitrix_assigned_by = 0
    'bitrix_source_id'          => 'WEB',
    // Создавать обе карточки: сделку в воронке и лид в разделе «Лиды».
    'bitrix_create_deal'        => true,
    'bitrix_create_lead'        => true,
    'bitrix_lead_status_id'     => 'NEW',

    // Поля согласий в карточках сделки и лида.
    'bitrix_consent_ok_field'   => 'UF_CRM_KALERM_PD_OK',
    'bitrix_consent_at_field'   => 'UF_CRM_KALERM_PD_AT',
    'bitrix_consent_text_field' => 'UF_CRM_KALERM_PD_TEXT',
    'bitrix_mkt_ok_field'       => 'UF_CRM_KALERM_MKT_OK',
    'bitrix_mkt_at_field'       => 'UF_CRM_KALERM_MKT_AT',
    'bitrix_mkt_text_field'     => 'UF_CRM_KALERM_MKT_TEXT',
    'bitrix_consent_text'       => 'Согласен на обработку персональных данных и получение рекламных материалов в соответствии с политикой (https://kalerm.ru/privacy) и согласием (https://kalerm.ru/consent)',

    // Calltouch: заказ привязывается к сессии посетителя.
    'calltouch_enabled'         => true,
    'calltouch_site_id'         => '85505',
    'calltouch_require_session' => true,

    // Не чаще одного заказа с одного IP за N секунд.
    'rate_limit_seconds'        => 30,

    // Откуда разрешены CORS-запросы (production и preview).
    'cors_origins'              => [
        'https://kalerm.ru',
        'https://www.kalerm.ru',
        'https://kalerm.pages.dev',
    ],
];
