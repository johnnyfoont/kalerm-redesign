/**
 * Cloudflare Pages advanced worker.
 * Handles lead submissions and serves static assets for everything else.
 *
 * Bindings:
 *   LEADS            — KV namespace (optional) for storing submissions
 *   LEAD_WEBHOOK_URL — optional webhook (Telegram/Slack/CRM) for instant delivery
 *   BITRIX_WEBHOOK_URL   — Bitrix24 inbound webhook (optional), e.g.
 *                          https://company.bitrix24.ru/rest/1/abcd1234efgh5678/
 *   BITRIX_ENTITY        — 'lead' (default) or 'deal'
 *   BITRIX_CATEGORY_ID   — funnel (category) ID
 *   BITRIX_STAGE_ID      — stage code, e.g. 'NEW' or 'C3:NEW'
 *   BITRIX_ASSIGNED_BY   — responsible user ID
 *   BITRIX_SOURCE_ID     — CRM source, default 'WEB'
 *   ORDER_WEBHOOK_URL    — optional generic webhook for cart orders
 *   ORDER_BITRIX_ENABLED — '0' temporarily disables cart orders in Bitrix24
 *   ORDER_RELAY_URL      — PHP relay for orders, default https://kalerm.ru/api/order.php
 */

const json = (data, status = 200) =>
  new Response(JSON.stringify(data), {
    status,
    headers: {
      'content-type': 'application/json; charset=utf-8',
      'cache-control': 'no-store',
    },
  });

const clean = (value, max = 500) =>
  typeof value === 'string' ? value.trim().slice(0, max) : '';

const digits = (value) => (value || '').replace(/\D/g, '');

const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

/**
 * ТЕСТОВЫЕ настройки Битрикс24 (воронка «Kalerm», сделки).
 * Используются, пока в переменных окружения Cloudflare не задан BITRIX_WEBHOOK_URL.
 * Вебхук временный: после проверок его нужно перевыпустить в Битрикс24,
 * удалить отсюда и задать через Environment variables проекта Pages.
 */
const BITRIX_TEST = {
  webhook: '', // задаётся через переменную окружения BITRIX_WEBHOOK_URL
  entity: 'deal',
  categoryId: 13,
};

const bitrixCall = async (webhook, method, payload) => {
  try {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 8000);
    const response = await fetch(`${String(webhook).replace(/\/$/, '')}/${method}.json`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify(payload),
      signal: controller.signal,
    });
    clearTimeout(timer);
    const data = await response.json().catch(() => null);
    if (response.ok && data && data.result !== undefined && data.result !== null) return data;
    console.error('Bitrix24', method, response.status, JSON.stringify(data));
    return null;
  } catch (error) {
    console.error('Bitrix24 request failed', error);
    return null;
  }
};

/**
 * Исходящий вебхук Битрикс24: секретный ключ в URL обработчика.
 * URL для настройки: https://<домен>/api/bitrix-event?key=<BITRIX_EVENT_KEY>
 *
 * По завершении входящего состоявшегося звонка ставим «Да» в поля согласия
 * на обработку ПД и на рекламные материалы (как в форме сайта).
 * Пропущенные и нулевые по длительности звонки не трогаем.
 */
const BITRIX_EVENT_KEY = ''; // задаётся через переменную окружения, в коде ключей нет

// Токен исходящего вебхука Битрикс24 (показывается при создании).
// Приходит в auth[application_token] — по нему проверяем подлинность запроса.
const BITRIX_EVENT_TOKEN = ''; // задаётся через переменную окружения, в коде ключей нет

const callConsentText = (duration) =>
  'Согласен на обработку персональных данных и получение рекламных материалов ' +
  'в соответствии с политикой (https://kalerm.ru/privacy) и согласием (https://kalerm.ru/consent). ' +
  'Согласие подтверждено клиентом в ходе входящего звонка (озвучено оператором, разговор записывается). ' +
  `Длительность звонка: ${duration} с.`;

const secondsBetween = (start, end) => {
  const a = Date.parse(start || '');
  const b = Date.parse(end || '');
  if (!Number.isFinite(a) || !Number.isFinite(b) || b <= a) return 0;
  return Math.round((b - a) / 1000);
};

const bitrixEvent = async (env, request, ctx) => {
  const webhook = env.BITRIX_WEBHOOK_URL || BITRIX_TEST.webhook;
  const contentType = request.headers.get('content-type') || '';
  let params = {};
  try {
    if (contentType.includes('application/x-www-form-urlencoded')) {
      const form = await request.formData();
      form.forEach((value, key) => {
        params[key] = String(value);
      });
    } else {
      params = await request.json();
    }
  } catch (error) {
    return json({ ok: false, error: 'invalid_body' }, 400);
  }

  const token = params['auth[application_token]'] || (params.auth && params.auth.application_token) || '';
  if (!BITRIX_EVENT_TOKEN || token !== BITRIX_EVENT_TOKEN) {
    return json({ ok: false, error: 'forbidden' }, 403);
  }

  const event = params.event || '';
  if (event !== 'ONCRMACTIVITYADD' && event !== 'ONCRMACTIVITYUPDATE') {
    return json({ ok: true, skipped: 'event' });
  }
  const activityId = Number(
    params['data[FIELDS][ID]'] || (params.data && params.data.FIELDS && params.data.FIELDS.ID) || 0
  );
  if (!activityId) return json({ ok: true, skipped: 'no_activity' });

  const activity = await bitrixCall(webhook, 'crm.activity.get', { id: activityId });
  const call = activity && activity.result;
  if (!call) return json({ ok: true, skipped: 'activity_not_found' });
  if (String(call.TYPE_ID) !== '2' || String(call.DIRECTION) !== '1') {
    return json({ ok: true, skipped: 'not_incoming_call' });
  }
  // Ждём именно окончания разговора: у звонка должен быть END_TIME.
  // Статус «завершён» Битрикс иногда ставит с задержкой до 10 минут,
  // поэтому на него не опираемся — достаточно END_TIME и длительности.
  if (!call.END_TIME) return json({ ok: true, skipped: 'not_ended' });
  const duration =
    Number(call.DURATION) > 0 ? Number(call.DURATION) : secondsBetween(call.START_TIME, call.END_TIME);
  // Короче 3 секунд — считаем, что фразу IVR клиент не услышал.
  if (!(duration >= 3)) return json({ ok: true, skipped: 'too_short' });

  const ownerType = String(call.OWNER_TYPE_ID);
  const ownerId = Number(call.OWNER_ID);
  const entity = ownerType === '1' ? 'lead' : ownerType === '2' ? 'deal' : '';
  if (!entity || !ownerId) return json({ ok: true, skipped: 'owner' });

  const getMethod = entity === 'lead' ? 'crm.lead.get' : 'crm.deal.get';
  const updateMethod = entity === 'lead' ? 'crm.lead.update' : 'crm.deal.update';
  const existing = await bitrixCall(webhook, getMethod, { id: ownerId });
  const item = existing && existing.result;
  if (!item) return json({ ok: true, skipped: 'entity_not_found' });
  if (String(item.UF_CRM_KALERM_PD_OK) === '1' && String(item.UF_CRM_KALERM_MKT_OK) === '1') {
    return json({ ok: true, skipped: 'already_set' });
  }

  const at = new Date().toISOString();
  const text = callConsentText(duration);
  const fields = {
    UF_CRM_KALERM_PD_OK: 1,
    UF_CRM_KALERM_PD_AT: at,
    UF_CRM_KALERM_PD_TEXT: text,
    UF_CRM_KALERM_MKT_OK: 1,
    UF_CRM_KALERM_MKT_AT: at,
    UF_CRM_KALERM_MKT_TEXT: text,
  };
  const updated = await bitrixCall(webhook, updateMethod, { id: ownerId, fields });
  if (!updated) return json({ ok: false, error: 'update_failed' }, 502);

  const comment = bitrixCall(webhook, 'crm.timeline.comment.add', {
    fields: {
      ENTITY_ID: ownerId,
      ENTITY_TYPE: entity,
      COMMENT:
        `Согласие по звонку: состоялся, длительность ${duration} с. ` +
        'Проставлены «Да»: обработка персональных данных и рекламные материалы.',
    },
  });
  if (ctx && typeof ctx.waitUntil === 'function') {
    ctx.waitUntil(comment);
  } else {
    await comment;
  }

  return json({ ok: true, entity, id: ownerId, duration });
};

const bitrixAdd = async (env, lead) => {
  const webhook = env.BITRIX_WEBHOOK_URL || BITRIX_TEST.webhook;
  if (!webhook) return false;

  const isDeal = (env.BITRIX_ENTITY || BITRIX_TEST.entity) === 'deal';
  const sourceId = env.BITRIX_SOURCE_ID || 'WEB';
  const utmLine = UTM_KEYS.filter((key) => lead.utm[key])
    .map((key) => `${key}=${lead.utm[key]}`)
    .join(', ');
  const category = Number(env.BITRIX_CATEGORY_ID || BITRIX_TEST.categoryId || 0);

  const comments = [
    lead.comment ? `Задача: ${lead.comment}` : '',
    isDeal ? `Имя: ${lead.name}` : '',
    isDeal ? `Телефон: ${lead.phone}` : '',
    isDeal && lead.email ? `Email: ${lead.email}` : '',
    `Страница: ${lead.page}`,
    `Источник формы: ${lead.source}`,
    utmLine ? `UTM: ${utmLine}` : '',
  ]
    .filter(Boolean)
    .join('\n');

  let contactId = 0;
  if (isDeal) {
    const contactFields = {
      NAME: lead.name,
      PHONE: [{ VALUE: lead.phone, VALUE_TYPE: 'WORK' }],
      SOURCE_ID: sourceId,
      OPENED: 'Y',
    };
    if (lead.email) contactFields.EMAIL = [{ VALUE: lead.email, VALUE_TYPE: 'WORK' }];
    const contact = await bitrixCall(webhook, 'crm.contact.add', {
      fields: contactFields,
    });
    if (contact) contactId = Number(contact.result) || 0;
  }

  const fields = {
    TITLE: `Заявка с сайта — ${lead.name}`,
    SOURCE_ID: sourceId,
    SOURCE_DESCRIPTION: [lead.page, utmLine].filter(Boolean).join(' | '),
    COMMENTS: comments,
    OPENED: 'Y',
  };
  if (isDeal) {
    if (contactId > 0) fields.CONTACT_ID = contactId;
  } else {
    fields.NAME = lead.name;
    fields.PHONE = [{ VALUE: lead.phone, VALUE_TYPE: 'WORK' }];
    if (lead.email) fields.EMAIL = [{ VALUE: lead.email, VALUE_TYPE: 'WORK' }];
  }
  if (category > 0) fields.CATEGORY_ID = category;
  if (env.BITRIX_STAGE_ID) fields.STATUS_ID = env.BITRIX_STAGE_ID;
  const assigned = Number(env.BITRIX_ASSIGNED_BY || 0);
  if (assigned > 0) fields.ASSIGNED_BY_ID = assigned;
  const utmFields = {
    utm_source: 'UTM_SOURCE',
    utm_medium: 'UTM_MEDIUM',
    utm_campaign: 'UTM_CAMPAIGN',
    utm_content: 'UTM_CONTENT',
    utm_term: 'UTM_TERM',
  };
  Object.entries(utmFields).forEach(([key, field]) => {
    if (lead.utm[key]) fields[field] = lead.utm[key];
  });

  // Согласие на обработку ПД и на рекламные материалы — в пользовательские поля сделки.
  if (isDeal) {
    const consentAt = new Date().toISOString();
    const consentText =
      'Согласен на обработку персональных данных и получение рекламных материалов ' +
      'в соответствии с политикой (https://kalerm.ru/privacy) и согласием (https://kalerm.ru/consent)';
    fields[env.BITRIX_CONSENT_OK_FIELD || 'UF_CRM_KALERM_PD_OK'] = 1;
    fields[env.BITRIX_CONSENT_AT_FIELD || 'UF_CRM_KALERM_PD_AT'] = consentAt;
    fields[env.BITRIX_CONSENT_TEXT_FIELD || 'UF_CRM_KALERM_PD_TEXT'] = consentText;
    fields[env.BITRIX_MKT_OK_FIELD || 'UF_CRM_KALERM_MKT_OK'] = 1;
    fields[env.BITRIX_MKT_AT_FIELD || 'UF_CRM_KALERM_MKT_AT'] = consentAt;
    fields[env.BITRIX_MKT_TEXT_FIELD || 'UF_CRM_KALERM_MKT_TEXT'] = consentText;
  }

  const method = isDeal ? 'crm.deal.add' : 'crm.lead.add';
  const result = await bitrixCall(webhook, method, {
    fields,
    params: { REGISTER_SONET_EVENT: 'Y' },
  });

  // Комментарий из формы — отдельной записью в ленте сделки.
  if (isDeal && result && result.result) {
    await bitrixCall(webhook, 'crm.timeline.comment.add', {
      fields: { ENTITY_ID: Number(result.result), ENTITY_TYPE: 'deal', COMMENT: comments },
    });
  }

  return result !== null;
};

/**
 * Заказ из корзины — отдельная сделка с полным составом заказа.
 * В комментарий сделки и ленту попадают товары, контакты, компания, ИНН,
 * адрес и точка на карте, доставка, оплата, согласие и рекламные метки.
 */
const bitrixAddOrder = async (env, order) => {
  const webhook = env.BITRIX_WEBHOOK_URL || BITRIX_TEST.webhook;
  if (!webhook) return false;

  const sourceId = env.BITRIX_SOURCE_ID || 'WEB';
  const category = Number(env.BITRIX_CATEGORY_ID || BITRIX_TEST.categoryId || 0);
  const comments = orderComment(order);

  const contactFields = {
    NAME: order.customer.name,
    PHONE: [{ VALUE: order.customer.phone, VALUE_TYPE: 'WORK' }],
    SOURCE_ID: sourceId,
    OPENED: 'Y',
  };
  if (order.customer.email) {
    contactFields.EMAIL = [{ VALUE: order.customer.email, VALUE_TYPE: 'WORK' }];
  }
  const contactComment = [
    order.customer.company ? `Компания: ${order.customer.company}` : '',
    order.customer.inn ? `ИНН: ${order.customer.inn}` : '',
  ]
    .filter(Boolean)
    .join('\n');
  if (contactComment) contactFields.COMMENTS = contactComment;

  const contact = await bitrixCall(webhook, 'crm.contact.add', {
    fields: contactFields,
  });
  const contactId = contact ? Number(contact.result) || 0 : 0;

  const utmLine = UTM_KEYS.filter((key) => order.utm && order.utm[key])
    .map((key) => `${key}=${order.utm[key]}`)
    .join(', ');
  const clickLine = Object.entries(order.clickIds || {})
    .filter(([, value]) => value)
    .map(([key, value]) => `${key}=${value}`)
    .join(', ');

  const fields = {
    TITLE: `Заказ с сайта ${order.orderId} — ${order.customer.name}`,
    SOURCE_ID: sourceId,
    SOURCE_DESCRIPTION: [`Сайт kalerm.ru · Корзина · ${order.pageUrl || '/checkout'}`, utmLine]
      .filter(Boolean)
      .join(' | ')
      .slice(0, 255),
    COMMENTS: comments,
    OPENED: 'Y',
  };
  if (contactId > 0) fields.CONTACT_ID = contactId;
  if (category > 0) fields.CATEGORY_ID = category;
  if (env.BITRIX_STAGE_ID) fields.STATUS_ID = env.BITRIX_STAGE_ID;
  const assigned = Number(env.BITRIX_ASSIGNED_BY || 0);
  if (assigned > 0) fields.ASSIGNED_BY_ID = assigned;

  const utmFields = {
    utm_source: 'UTM_SOURCE',
    utm_medium: 'UTM_MEDIUM',
    utm_campaign: 'UTM_CAMPAIGN',
    utm_content: 'UTM_CONTENT',
    utm_term: 'UTM_TERM',
  };
  Object.entries(utmFields).forEach(([key, field]) => {
    if (order.utm && order.utm[key]) fields[field] = order.utm[key];
  });
  if (order.pageUrl) fields.UF_CRM_KALERM_LANDING = order.pageUrl;
  if (order.referrer) fields.UF_CRM_KALERM_REF = order.referrer;
  if (order.clickIds?.yclid) fields.UF_CRM_KALERM_YCLID = order.clickIds.yclid;
  if (order.clickIds?.gclid) fields.UF_CRM_KALERM_GCLID = order.clickIds.gclid;

  const consentAt = order.consentAt || new Date().toISOString();
  const consentText =
    'Согласен на обработку персональных данных и получение рекламных материалов ' +
    'в соответствии с политикой (https://kalerm.ru/privacy) и согласием (https://kalerm.ru/consent). ' +
    `Согласие получено при оформлении заказа ${order.orderId}.`;
  fields[env.BITRIX_CONSENT_OK_FIELD || 'UF_CRM_KALERM_PD_OK'] = 1;
  fields[env.BITRIX_CONSENT_AT_FIELD || 'UF_CRM_KALERM_PD_AT'] = consentAt;
  fields[env.BITRIX_CONSENT_TEXT_FIELD || 'UF_CRM_KALERM_PD_TEXT'] = consentText;
  fields[env.BITRIX_MKT_OK_FIELD || 'UF_CRM_KALERM_MKT_OK'] = 1;
  fields[env.BITRIX_MKT_AT_FIELD || 'UF_CRM_KALERM_MKT_AT'] = consentAt;
  fields[env.BITRIX_MKT_TEXT_FIELD || 'UF_CRM_KALERM_MKT_TEXT'] = consentText;

  const result = await bitrixCall(webhook, 'crm.deal.add', {
    fields,
    params: { REGISTER_SONET_EVENT: 'Y' },
  });

  if (result && result.result) {
    await bitrixCall(webhook, 'crm.timeline.comment.add', {
      fields: {
        ENTITY_ID: Number(result.result),
        ENTITY_TYPE: 'deal',
        COMMENT: comments,
      },
    });
  }

  return result !== null;
};

// Заявка в журнал Calltouch: привязываем к сессии посетителя, чтобы был виден
// рекламный источник. Если скрипт Calltouch не отработал (домен не отслеживается
// или скрипт заблокирован), заявку не отправляем — в Битрикс она уже ушла.
const calltouchAdd = async (env, lead) => {
  if (!lead.ctSessionId && (env.CALLTOUCH_REQUIRE_SESSION || '1') !== '0') return false;
  const siteId = env.CALLTOUCH_SITE_ID || '85505';
  const base = env.CALLTOUCH_API_BASE || 'https://api.calltouch.ru/calls-service/RestAPI';
  const params = new URLSearchParams();
  params.set('subject', `Заявка с сайта kalerm.ru — ${lead.source}`);
  params.set('sessionId', lead.ctSessionId || '');
  params.set('fio', lead.name);
  params.set('phoneNumber', lead.phone);
  if (lead.email) params.set('email', lead.email);
  if (lead.comment) params.set('comment', lead.comment);
  params.set('requestUrl', lead.pageUrl || (lead.page ? `https://kalerm.ru${lead.page}` : 'https://kalerm.ru/'));
  const tags = [lead.utm?.utm_source, lead.utm?.utm_medium, lead.utm?.utm_campaign].filter(Boolean);
  if (tags.length) params.set('tags', tags.join(','));

  try {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 6000);
    const response = await fetch(`${base}/requests/${siteId}/register/`, {
      method: 'POST',
      headers: { 'content-type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: params.toString(),
      signal: controller.signal,
    });
    clearTimeout(timer);
    return response.ok;
  } catch (error) {
    console.error('Calltouch request failed', error);
    return false;
  }
};

const orderItemLabel = (item) => {
  const name = String(item?.model || item?.title || '').trim();
  return /^kalerm\b/i.test(name) ? name : `Kalerm ${name}`;
};

const orderComment = (order) => {
  const delivery = order.delivery || {};
  const customer = order.customer || {};
  const address = [delivery.city, delivery.street, delivery.house, delivery.office]
    .filter(Boolean)
    .join(', ');
  const items = (order.items || [])
    .map((item) => `— ${orderItemLabel(item)}: ${item.qty} шт. (${item.price})`)
    .join('\n');
  const utmLine = UTM_KEYS.filter((key) => order.utm && order.utm[key])
    .map((key) => `${key}=${order.utm[key]}`)
    .join(', ');
  const clickLine = Object.entries(order.clickIds || {})
    .filter(([, value]) => value)
    .map(([key, value]) => `${key}=${value}`)
    .join(', ');
  const coords =
    delivery.lat && delivery.lon
      ? `https://yandex.ru/maps/?ll=${delivery.lon}%2C${delivery.lat}&z=17&pt=${delivery.lon},${delivery.lat},pm2rdm`
      : '';

  return [
    `Заказ: ${order.orderId}`,
    'Состав заказа:',
    items,
    '',
    'Клиент:',
    `Имя: ${customer.name}`,
    `Телефон: ${customer.phone}`,
    customer.email ? `Email: ${customer.email}` : '',
    customer.company ? `Компания: ${customer.company}` : '',
    customer.inn ? `ИНН: ${customer.inn}` : '',
    '',
    `Доставка: ${delivery.methodLabel}`,
    delivery.method !== 'pickup' ? `Адрес: ${delivery.addressFull || address}` : 'Самовывоз: Москва, 2-я ул. Энтузиастов, 5к10',
    delivery.method !== 'pickup' && delivery.addressFull && address ? `Адрес по полям: ${address}` : '',
    delivery.postcode ? `Индекс: ${delivery.postcode}` : '',
    coords ? `Точка на карте: ${coords}` : '',
    delivery.transportCompany ? `Транспортная компания: ${delivery.transportCompany}` : '',
    delivery.comment ? `Комментарий к доставке: ${delivery.comment}` : '',
    '',
    `Оплата: ${order.payment.methodLabel}`,
    order.comment ? `Комментарий к заказу: ${order.comment}` : '',
    '',
    `Согласие на обработку ПД и рекламные материалы: да (${order.consentAt || '—'})`,
    `Страница оформления: ${order.pageUrl || '/checkout'}`,
    order.referrer ? `Источник перехода: ${order.referrer}` : '',
    utmLine ? `UTM: ${utmLine}` : '',
    clickLine ? `Click ID: ${clickLine}` : '',
    order.ctSessionId ? `Calltouch session: ${order.ctSessionId}` : '',
  ]
    .filter(Boolean)
    .join('\n');
};

/**
 * Резервная отправка заказа через уже настроенный PHP-обработчик kalerm.ru.
 * Нужна для pages.dev, где переменная BITRIX_WEBHOOK_URL может быть не задана:
 * PHP-обработчик создаёт сделку в воронке 13 и проставляет согласия.
 */
const orderRelay = async (env, order) => {
  const configuredRelay = env.ORDER_RELAY_URL || 'https://kalerm.ru/api/order.php';
  // Если в настройках остался старый relay на lead.php, переключаем его на
  // order.php: иначе состав заказа, доставка и кастомные поля потеряются.
  const relayUrl = configuredRelay.replace(/\/api\/lead(?:\.php)?\/?$/, '/api/order.php');
  if (!relayUrl) return false;

  try {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 10000);
    const response = await fetch(relayUrl, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ ...order, website: '' }),
      signal: controller.signal,
    });
    clearTimeout(timer);
    const data = await response.json().catch(() => null);
    if (!response.ok || !data || data.ok !== true) {
      console.error('Order relay', response.status, JSON.stringify(data));
      return false;
    }
    return true;
  } catch (error) {
    console.error('Order relay failed', error);
    return false;
  }
};

const orderAdd = async (env, order, ctx) => {
  let delivered = false;

  if (env.ORDER_WEBHOOK_URL) {
    try {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 8000);
      const response = await fetch(env.ORDER_WEBHOOK_URL, {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        body: JSON.stringify(order),
        signal: controller.signal,
      });
      clearTimeout(timer);
      delivered = response.ok;
      if (!delivered) console.error('Order webhook', response.status, await response.text());
    } catch (error) {
      console.error('Order webhook failed', error);
    }
  }

  // Заказы уходят в Битрикс по умолчанию. Если прямой вебхук в Cloudflare
  // не задан, используем уже настроенный PHP-обработчик kalerm.ru.
  // Для временного отключения достаточно ORDER_BITRIX_ENABLED=0.
  if (env.ORDER_BITRIX_ENABLED !== '0') {
    const directWebhook = env.BITRIX_WEBHOOK_URL || BITRIX_TEST.webhook;
    if (directWebhook) {
      const comment = orderComment(order);
      const lead = {
        name: order.customer.name,
        phone: order.customer.phone,
        email: order.customer.email,
        comment,
        source: 'site-cart',
        page: '/checkout',
        pageUrl: order.pageUrl,
        ctSessionId: order.ctSessionId,
        utm: order.utm,
      };
      const bitrixDelivered = await bitrixAddOrder(env, order);
      delivered = delivered || bitrixDelivered;
      if (bitrixDelivered && ctx && typeof ctx.waitUntil === 'function') {
        ctx.waitUntil(calltouchAdd(env, lead));
      }
    } else {
      delivered = (await orderRelay(env, order)) || delivered;
    }
  }

  return delivered;
};

export default {
  async fetch(request, env, ctx) {
    const url = new URL(request.url);

    if (url.pathname === '/api/lead') {
      if (request.method !== 'POST') {
        return json({ ok: false, error: 'method_not_allowed' }, 405);
      }

      let body;
      try {
        body = await request.json();
      } catch (error) {
        return json({ ok: false, error: 'invalid_json' }, 400);
      }

      // Honeypot: silently accept bot submissions.
      if (clean(body.website)) {
        return json({ ok: true });
      }

      const name = clean(body.name, 120);
      const phone = clean(body.phone, 40);
      const email = clean(body.email, 160);
      const comment = clean(body.comment, 2000);
      const source = clean(body.source, 120) || 'site';
      const page = clean(body.page, 200);
      const pageUrl = clean(body.page_url, 300);
      const ctSessionId = clean(body.ct_session_id, 40);
      const utm = {};
      if (body.utm && typeof body.utm === 'object') {
        UTM_KEYS.forEach((key) => {
          const value = clean(body.utm[key], 120);
          if (value) utm[key] = value;
        });
      }

      if (name.length < 2 || digits(phone).length < 11) {
        return json({ ok: false, error: 'validation' }, 422);
      }
      if (!body.consent) {
        return json({ ok: false, error: 'consent_required' }, 422);
      }

      const ip = request.headers.get('cf-connecting-ip') || 'unknown';
      const rateKey = `rate:${ip}`;
      if (env.LEADS) {
        try {
          const recent = await env.LEADS.get(rateKey);
          if (recent) return json({ ok: false, error: 'too_many_requests' }, 429);
        } catch (error) {
          /* KV unavailable — continue */
        }
      }

      const lead = {
        name,
        phone,
        email,
        comment,
        source,
        page,
        pageUrl,
        ctSessionId,
        utm,
        createdAt: new Date().toISOString(),
        country: request.cf?.country || '',
        city: request.cf?.city || '',
        referer: clean(request.headers.get('referer'), 300),
      };

      if (env.LEADS) {
        try {
          const key = `lead:${Date.now()}:${Math.random().toString(36).slice(2, 8)}`;
          await env.LEADS.put(key, JSON.stringify(lead), {
            metadata: { name, phone, source, createdAt: lead.createdAt },
          });
          await env.LEADS.put(rateKey, '1', { expirationTtl: 60 });
        } catch (error) {
          console.error('KV write failed', error);
        }
      }

      if (env.LEAD_WEBHOOK_URL) {
        try {
          await fetch(env.LEAD_WEBHOOK_URL, {
            method: 'POST',
            headers: { 'content-type': 'application/json' },
            body: JSON.stringify({
              text: [
                'Новая заявка с сайта Kalerm',
                `Имя: ${name}`,
                `Телефон: ${phone}`,
                email ? `Email: ${email}` : '',
                comment ? `Задача: ${comment}` : '',
                `Источник: ${source}`,
                `Страница: ${page}`,
              ]
                .filter(Boolean)
                .join('\n'),
              lead,
            }),
          });
        } catch (error) {
          console.error('Webhook failed', error);
        }
      }

      // Заявка уже сохранена в KV — отвечаем сразу, а сделку в Битрикс24
      // создаём после ответа, чтобы человек не ждал CRM.
      const task = bitrixAdd(env, lead);
      if (ctx && typeof ctx.waitUntil === 'function') {
        ctx.waitUntil(task);
        ctx.waitUntil(calltouchAdd(env, lead));
      } else {
        await task;
        await calltouchAdd(env, lead);
      }

      return json({ ok: true });
    }

    if (url.pathname === '/api/order') {
      if (request.method !== 'POST') {
        return json({ ok: false, error: 'method_not_allowed' }, 405);
      }

      let body;
      try {
        body = await request.json();
      } catch (error) {
        return json({ ok: false, error: 'invalid_json' }, 400);
      }

      // Honeypot: silently accept bot submissions.
      if (clean(body.website)) {
        return json({ ok: true });
      }

      const items = (Array.isArray(body.items) ? body.items : [])
        .slice(0, 20)
        .map((item) => ({
          slug: clean(item?.slug, 80),
          model: clean(item?.model, 80),
          title: clean(item?.title, 160),
          price: clean(item?.price, 80),
          qty: Math.min(10, Math.max(1, Number(item?.qty) || 1)),
        }))
        .filter((item) => item.model);

      const customer = body.customer && typeof body.customer === 'object' ? body.customer : {};
      const delivery = body.delivery && typeof body.delivery === 'object' ? body.delivery : {};
      const payment = body.payment && typeof body.payment === 'object' ? body.payment : {};

      const name = clean(customer.name, 120);
      const phone = clean(customer.phone, 40);
      const email = clean(customer.email, 160);
      const company = clean(customer.company, 160);
      const inn = clean(customer.inn, 20);
      const method = ['courier', 'pickup', 'transport'].includes(delivery.method)
        ? delivery.method
        : 'courier';
      const paymentMethod = ['invoice', 'card_online', 'installment'].includes(
        payment.method
      )
        ? payment.method
        : 'invoice';
      const deliveryLabels = {
        courier: 'Курьером',
        pickup: 'Самовывоз',
        transport: 'Транспортной компанией',
      };
      const paymentLabels = {
        invoice: 'Счёт для юрлица',
        card_online: 'Картой онлайн',
        installment: 'Рассрочка или аренда',
      };

      if (items.length === 0) {
        return json({ ok: false, error: 'empty_cart' }, 422);
      }
      if (name.length < 2 || digits(phone).length < 11) {
        return json({ ok: false, error: 'validation' }, 422);
      }
      if (!body.consent) {
        return json({ ok: false, error: 'consent_required' }, 422);
      }
      if (
        method !== 'pickup' &&
        (!clean(delivery.city, 120) || !clean(delivery.street, 160) || !clean(delivery.house, 40))
      ) {
        return json({ ok: false, error: 'address_required' }, 422);
      }

      const utm = {};
      if (body.utm && typeof body.utm === 'object') {
        UTM_KEYS.forEach((key) => {
          const value = clean(body.utm[key], 120);
          if (value) utm[key] = value;
        });
      }

      const order = {
        orderId: clean(body.orderId, 40) || `KLM-${Date.now()}`,
        source: 'site-cart',
        items,
        customer: { name, phone, email, company, inn },
        delivery: {
          method,
          methodLabel: deliveryLabels[method],
          city: clean(delivery.city, 120),
          street: clean(delivery.street, 160),
          house: clean(delivery.house, 40),
          office: clean(delivery.office, 80),
          postcode: clean(delivery.postcode, 20),
          addressFull: clean(delivery.addressFull, 300),
          lat: clean(delivery.lat, 30),
          lon: clean(delivery.lon, 30),
          transportCompany: clean(delivery.transportCompany, 120),
          comment: clean(delivery.comment, 1000),
        },
        payment: { method: paymentMethod, methodLabel: paymentLabels[paymentMethod] },
        comment: clean(body.comment, 2000),
        consent: true,
        consentAt: new Date().toISOString(),
        pageUrl: clean(body.pageUrl, 300),
        utm,
        clickIds: {
          yclid: clean(body.clickIds?.yclid, 120),
          gclid: clean(body.clickIds?.gclid, 120),
        },
        ctSessionId: clean(body.ctSessionId, 40),
        receivedAt: new Date().toISOString(),
        referrer: clean(body.referrer, 500) || clean(request.headers.get('referer'), 300),
      };

      if (env.LEADS) {
        try {
          await env.LEADS.put(
            `order:${Date.now()}:${Math.random().toString(36).slice(2, 8)}`,
            JSON.stringify(order),
            { metadata: { orderId: order.orderId, name, phone, createdAt: order.receivedAt } }
          );
        } catch (error) {
          console.error('Order KV write failed', error);
        }
      }

      const delivered = await orderAdd(env, order, ctx);
      return json({ ok: true, demo: !delivered, delivered, orderId: order.orderId });
    }

    if (url.pathname === '/api/bitrix-event') {
      if (request.method !== 'POST') {
        return json({ ok: false, error: 'method_not_allowed' }, 405);
      }
      if (!BITRIX_EVENT_KEY || url.searchParams.get('key') !== BITRIX_EVENT_KEY) {
        return json({ ok: false, error: 'forbidden' }, 403);
      }
      return bitrixEvent(env, request, ctx);
    }

    return env.ASSETS.fetch(request);
  },
};
