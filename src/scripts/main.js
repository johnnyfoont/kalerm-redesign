/* Kalerm Russia — UI behaviour */

const qs = (sel, root = document) => root.querySelector(sel);
const qsa = (sel, root = document) => Array.from(root.querySelectorAll(sel));

/* UTM-метки: запоминаем на время визита, чтобы передать в CRM вместе с заявкой */
const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
const readUtm = () => {
  try {
    const params = new URLSearchParams(window.location.search);
    const stored = JSON.parse(window.sessionStorage.getItem('kalerm_utm') || '{}') || {};
    let changed = false;
    UTM_KEYS.forEach((key) => {
      const value = params.get(key);
      if (value) {
        stored[key] = value.slice(0, 120);
        changed = true;
      }
    });
    if (changed) window.sessionStorage.setItem('kalerm_utm', JSON.stringify(stored));
    return stored;
  } catch (error) {
    return {};
  }
};

/* Идентификаторы рекламных кликов: Яндекс Директ (yclid) и Google Ads (gclid).
   Они нужны, когда рекламная ссылка пришла без utm-меток. */
const CLICK_KEYS = ['yclid', 'gclid'];
const readClickIds = () => {
  try {
    const params = new URLSearchParams(window.location.search);
    const stored = JSON.parse(window.sessionStorage.getItem('kalerm_click_ids') || '{}') || {};
    let changed = false;
    CLICK_KEYS.forEach((key) => {
      const value = params.get(key);
      if (value) {
        stored[key] = value.slice(0, 200);
        changed = true;
      }
    });
    if (changed) window.sessionStorage.setItem('kalerm_click_ids', JSON.stringify(stored));
    return stored;
  } catch (error) {
    return {};
  }
};

/* Первую страницу визита и внешний источник сохраняем до перехода к форме.
   UTM и click IDs уже сохраняются в sessionStorage отдельными функциями. */
const ATTRIBUTION_KEY = 'kalerm_attribution';
const readAttribution = () => {
  try {
    const stored = JSON.parse(window.sessionStorage.getItem(ATTRIBUTION_KEY) || '{}') || {};
    if (!stored.url) {
      stored.url = window.location.href.slice(0, 300);
      stored.page = window.location.pathname;
      stored.title = document.title.slice(0, 200);
      stored.referrer = document.referrer.slice(0, 500);
      stored.startedAt = new Date().toISOString();
      window.sessionStorage.setItem(ATTRIBUTION_KEY, JSON.stringify(stored));
    }
    return stored;
  } catch (error) {
    return {};
  }
};
readUtm();
readClickIds();
readAttribution();

/* Сессия Calltouch — чтобы связать заявку с рекламным источником звонка */
const CALLTOUCH_MOD_ID = 'gt34z9yh';
const readCtSession = () => {
  try {
    if (typeof window.ct === 'function') {
      const params = window.ct('calltracking_params', CALLTOUCH_MOD_ID);
      if (params && params.sessionId) return String(params.sessionId);
    }
  } catch (error) {
    /* скрипт Calltouch заблокирован или ещё не загрузился */
  }
  const match = document.cookie.match(/(?:^|;\s*)_ct_session_id=(\d+)/);
  return match ? match[1] : '';
};

/* Номер телефона из Calltouch: страхуем подмену в корзине и оформлении,
   если скрипт Calltouch не успел заменить статический номер в разметке. */
const formatPhoneNumber = (digits) => {
  let value = String(digits || '').replace(/\D/g, '');
  if (value.length === 10) value = `7${value}`;
  if (value.length !== 11 || value[0] !== '7') return '';
  return `+7 (${value.slice(1, 4)}) ${value.slice(4, 7)}-${value.slice(7, 9)}-${value.slice(9, 11)}`;
};

const syncCalltouchPhones = () => {
  let params = null;
  try {
    if (typeof window.ct === 'function') {
      params = window.ct('calltracking_params', CALLTOUCH_MOD_ID);
    }
  } catch (error) {
    /* Calltouch может быть заблокирован или ещё не загрузился */
  }

  const rawNumber =
    params && Array.isArray(params.phoneNumbers) && params.phoneNumbers.length
      ? String(params.phoneNumbers[0])
      : '';
  const text = formatPhoneNumber(rawNumber);
  const digits = String(rawNumber).replace(/\D/g, '');
  if (!text || digits.length < 11) return false;

  const href = `tel:+${digits}`;
  qsa('[data-ct-phone]').forEach((link) => {
    if (!(link instanceof HTMLAnchorElement)) return;
    if (link.getAttribute('href') !== href) link.setAttribute('href', href);
    const textNode = link.querySelector('[data-ct-phone-text]');
    if (textNode) {
      if (textNode.textContent.trim() !== text) textNode.textContent = text;
    } else if (link.textContent.trim().replace(/\s+/g, ' ') !== text) {
      link.textContent = text;
    }
  });
  return true;
};

let ctPhoneAttempts = 0;
const startCalltouchPhoneSync = () => {
  if (syncCalltouchPhones()) return;
  if (ctPhoneAttempts >= 40) return;
  ctPhoneAttempts += 1;
  window.setTimeout(startCalltouchPhoneSync, 500);
};

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', startCalltouchPhoneSync);
} else {
  startCalltouchPhoneSync();
}
window.addEventListener('load', () => window.setTimeout(syncCalltouchPhones, 1200));

/* Header shadow on scroll */
const header = qs('#site-header');
if (header) {
  const onScroll = () => header.classList.toggle('is-scrolled', window.scrollY > 6);
  onScroll();
  window.addEventListener('scroll', onScroll, { passive: true });
}

/* Mobile menu */
const menu = qs('#mobile-menu');
const openBtn = qs('[data-menu-open]');
const closeBtn = qs('[data-menu-close]');

const setMenu = (open) => {
  if (!menu) return;
  menu.classList.toggle('is-open', open);
  menu.setAttribute('aria-hidden', String(!open));
  document.body.classList.toggle('is-locked', open);
  if (openBtn) openBtn.setAttribute('aria-expanded', String(open));
};

openBtn?.addEventListener('click', () => setMenu(true));
closeBtn?.addEventListener('click', () => setMenu(false));
qsa('.mobile-menu__link, .mobile-menu__foot .btn', menu || document).forEach((link) =>
  link.addEventListener('click', () => setMenu(false))
);
document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape') setMenu(false);
});

/* Reveal on scroll */
const revealItems = qsa('.reveal');
if ('IntersectionObserver' in window && revealItems.length) {
  const observer = new IntersectionObserver(
    (entries) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-visible');
          observer.unobserve(entry.target);
        }
      });
    },
    { rootMargin: '0px 0px -8% 0px', threshold: 0.08 }
  );
  revealItems.forEach((item) => observer.observe(item));
} else {
  revealItems.forEach((item) => item.classList.add('is-visible'));
}

/* FAQ accordion */
qsa('.faq__item').forEach((item) => {
  const button = qs('.faq__q', item);
  const panel = qs('.faq__a', item);
  if (!button || !panel) return;

  button.addEventListener('click', () => {
    const isOpen = item.classList.contains('is-open');

    qsa('.faq__item.is-open').forEach((other) => {
      if (other === item) return;
      other.classList.remove('is-open');
      const otherBtn = qs('.faq__q', other);
      const otherPanel = qs('.faq__a', other);
      otherBtn?.setAttribute('aria-expanded', 'false');
      if (otherPanel) otherPanel.style.height = '0px';
    });

    item.classList.toggle('is-open', !isOpen);
    button.setAttribute('aria-expanded', String(!isOpen));
    panel.style.height = isOpen ? '0px' : `${panel.scrollHeight}px`;
  });
});

/* Cookie banner */
const cookieBanner = qs('#cookie-banner');
const COOKIE_KEY = 'kalerm-cookie-consent';
if (cookieBanner) {
  let stored = null;
  try {
    stored = localStorage.getItem(COOKIE_KEY);
  } catch (error) {
    stored = 'unavailable';
  }

  if (!stored) {
    window.setTimeout(() => cookieBanner.classList.add('is-visible'), 1200);
  }

  const dismiss = (value) => {
    try {
      localStorage.setItem(COOKIE_KEY, value);
    } catch (error) {
      /* ignore */
    }
    cookieBanner.classList.remove('is-visible');
  };

  qs('[data-cookie-accept]', cookieBanner)?.addEventListener('click', () => dismiss('accepted'));
  qs('[data-cookie-decline]', cookieBanner)?.addEventListener('click', () => dismiss('necessary'));
}

/* Phone input formatting */
const formatPhone = (value) => {
  let digits = value.replace(/\D/g, '');
  if (!digits) return '';
  if (digits[0] === '8') digits = '7' + digits.slice(1);
  if (digits[0] !== '7') digits = '7' + digits;
  digits = digits.slice(0, 11);

  let out = '+7';
  if (digits.length > 1) out += ` (${digits.slice(1, 4)}`;
  if (digits.length >= 5) out += `) ${digits.slice(4, 7)}`;
  if (digits.length >= 8) out += `-${digits.slice(7, 9)}`;
  if (digits.length >= 10) out += `-${digits.slice(9, 11)}`;
  return out;
};

qsa('input[type="tel"]').forEach((input) => {
  input.addEventListener('input', () => {
    input.value = formatPhone(input.value);
  });
  input.addEventListener('focus', () => {
    if (!input.value) input.value = '+7 (';
  });
  input.addEventListener('blur', () => {
    if (input.value === '+7 (' || input.value === '+7') input.value = '';
  });
});

/* Lead forms */
qsa('.js-lead-form').forEach((form) => {
  const status = qs('.form__status', form);
  const success = qs('.form__success', form);
  const submit = qs('button[type="submit"]', form);

  const showError = (message) => {
    if (!status) return;
    status.textContent = message;
    status.className = 'form__status is-error';
  };

  const clearError = () => {
    if (!status) return;
    status.textContent = '';
    status.className = 'form__status';
  };

  const setFieldError = (field, hasError) => {
    field?.closest('.field, .checkbox')?.classList.toggle('has-error', hasError);
  };

  form.addEventListener('input', (event) => {
    const target = event.target;
    if (target instanceof HTMLElement) setFieldError(target, false);
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    clearError();

    const name = qs('input[name="name"]', form);
    const phone = qs('input[name="phone"]', form);
    const email = qs('input[name="email"]', form);
    const comment = qs('textarea[name="comment"]', form);
    const consent = qs('input[name="consent"]', form);

    let valid = true;
    const attribution = readAttribution();
    if (!name || name.value.trim().length < 2) {
      setFieldError(name, true);
      valid = false;
    }
    const digits = phone ? phone.value.replace(/\D/g, '') : '';
    if (!phone || digits.length < 11) {
      setFieldError(phone, true);
      valid = false;
    }
    if (email && email.value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value)) {
      setFieldError(email, true);
      valid = false;
    }
    if (!consent || !consent.checked) {
      setFieldError(consent, true);
      valid = false;
    }

    if (!valid) {
      showError('Проверьте, пожалуйста, поля формы и согласие на обработку данных.');
      return;
    }

    const payload = {
      name: name.value.trim(),
      phone: phone.value.trim(),
      email: email ? email.value.trim() : '',
      comment: comment ? comment.value.trim() : '',
      source: form.dataset.source || 'site',
      page: window.location.pathname,
      page_url: window.location.href.slice(0, 300),
      page_title: document.title.slice(0, 200),
      landing_url: attribution.url || window.location.href.slice(0, 300),
      landing_page: attribution.page || window.location.pathname,
      landing_title: attribution.title || document.title.slice(0, 200),
      landing_referrer: attribution.referrer || document.referrer.slice(0, 500),
      website: qs('input[name="website"]', form)?.value || '',
      consent: true,
      utm: readUtm(),
      click_ids: readClickIds(),
      referrer: document.referrer.slice(0, 300),
      ct_session_id: readCtSession(),
    };

    const originalLabel = submit ? submit.innerHTML : '';
    if (submit) {
      submit.disabled = true;
      submit.textContent = 'Отправляем…';
    }

    try {
      const response = await fetch('/api/lead', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });

      if (!response.ok) {
        if (response.status === 429) {
          showError('Заявка уже отправлена. Если нужно что-то добавить, напишите на info@kalerm.ru.');
        } else if (response.status === 422) {
          showError('Проверьте, пожалуйста, имя и телефон — они заполнены не полностью.');
        } else {
          showError(
            'Не удалось отправить заявку. Напишите нам на info@kalerm.ru — ответим в рабочее время.'
          );
        }
        return;
      }

      form.querySelectorAll('.field, .checkbox, .form__note, button[type="submit"]').forEach((el) => {
        el.style.display = 'none';
      });
      success?.classList.add('is-visible');
      window.kalermShowAfterHoursNotice?.();
    } catch (error) {
      showError(
        'Не удалось отправить заявку. Напишите нам на info@kalerm.ru — ответим в рабочее время.'
      );
    } finally {
      if (submit) {
        submit.disabled = false;
        submit.innerHTML = originalLabel;
      }
    }
  });
});

/* Catalog filters */
const filters = qsa('.filter');
const catalogItems = qsa('.catalog-item');
const filterEmpty = qs('#filter-empty');

if (filters.length && catalogItems.length) {
  filters.forEach((button) => {
    button.addEventListener('click', () => {
      filters.forEach((other) => other.classList.toggle('is-active', other === button));
      const filter = button.dataset.filter;
      let visible = 0;

      catalogItems.forEach((item) => {
        const segments = (item.dataset.segments || '').split(' ');
        const show = filter === 'all' || segments.includes(filter);
        item.classList.toggle('is-hidden', !show);
        if (show) visible += 1;
      });

      if (filterEmpty) filterEmpty.hidden = visible > 0;
    });
  });
}
