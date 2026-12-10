/**
 * Cloudflare Pages Function: POST /api/order
 *
 * Принимает заказ из корзины. По умолчанию работает в демо-режиме:
 * проверяет данные и возвращает номер заказа, никуда его не отправляя.
 *
 * Для реальной отправки задайте переменную окружения ORDER_WEBHOOK_URL
 * (например, вебхук n8n, Make или отдельный обработчик Битрикс24).
 */

const json = (body, status = 200) => {
  return new Response(JSON.stringify(body), {
    status,
    headers: {
      'Content-Type': 'application/json; charset=utf-8',
      'Cache-Control': 'no-store',
    },
  });
};

const digits = (value) => String(value || '').replace(/\D/g, '');

const isNonEmptyString = (value, min = 1) =>
  typeof value === 'string' && value.trim().length >= min;

export async function onRequestPost({ request, env }) {
  let payload;
  try {
    payload = await request.json();
  } catch (error) {
    return json({ ok: false, error: 'Некорректный JSON' }, 400);
  }

  if (!payload || typeof payload !== 'object') {
    return json({ ok: false, error: 'Пустой заказ' }, 400);
  }

  if (payload.website) {
    return json({ ok: false, error: 'Заказ отклонён' }, 400);
  }

  const items = Array.isArray(payload.items) ? payload.items : [];
  if (items.length === 0) {
    return json({ ok: false, error: 'Корзина пуста' }, 400);
  }

  const customer = payload.customer || {};
  if (!isNonEmptyString(customer.name, 2)) {
    return json({ ok: false, error: 'Укажите имя' }, 400);
  }
  if (digits(customer.phone).length < 11) {
    return json({ ok: false, error: 'Укажите корректный телефон' }, 400);
  }
  if (!payload.consent) {
    return json({ ok: false, error: 'Нужно согласие на обработку данных' }, 400);
  }

  const delivery = payload.delivery || {};
  if (delivery.method !== 'pickup') {
    if (!isNonEmptyString(delivery.city, 2) || !isNonEmptyString(delivery.street, 2) || !isNonEmptyString(delivery.house, 1)) {
      return json({ ok: false, error: 'Укажите город, улицу и дом' }, 400);
    }
  }

  const order = {
    ...payload,
    orderId: isNonEmptyString(payload.orderId) ? payload.orderId : `KLM-${Date.now()}`,
    receivedAt: new Date().toISOString(),
    userAgent: request.headers.get('user-agent') || '',
    referer: request.headers.get('referer') || '',
  };

  // Демо-режим: заказ никуда не уходит, чтобы тесты не создавали сделки.
  if (!env.ORDER_WEBHOOK_URL) {
    console.log('Kalerm order (demo):', JSON.stringify(order));
    return json({
      ok: true,
      demo: true,
      orderId: order.orderId,
      message: 'Заказ принят в демо-режиме',
    });
  }

  try {
    const response = await fetch(env.ORDER_WEBHOOK_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(order),
    });

    if (!response.ok) {
      console.error('ORDER_WEBHOOK_URL response:', response.status, await response.text());
      return json({ ok: false, error: 'Не удалось передать заказ' }, 502);
    }
  } catch (error) {
    console.error('ORDER_WEBHOOK_URL error:', error);
    return json({ ok: false, error: 'Не удалось передать заказ' }, 502);
  }

  return json({ ok: true, demo: false, orderId: order.orderId });
}

export async function onRequestGet() {
  return json({ ok: false, error: 'Используйте POST' }, 405);
}
