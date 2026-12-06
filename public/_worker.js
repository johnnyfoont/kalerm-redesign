/**
 * Cloudflare Pages advanced worker.
 * Handles lead submissions and serves static assets for everything else.
 *
 * Bindings:
 *   LEADS            — KV namespace (optional) for storing submissions
 *   LEAD_WEBHOOK_URL — optional webhook (Telegram/Slack/CRM) for instant delivery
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

export default {
  async fetch(request, env) {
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

      return json({ ok: true });
    }

    return env.ASSETS.fetch(request);
  },
};
