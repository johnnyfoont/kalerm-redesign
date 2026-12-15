/* Kalerm Russia — корзина. Работает на статическом сайте: данные хранятся в localStorage. */

(() => {
  const STORAGE_KEY = 'kalerm_cart_v1';
  const MAX_QTY = 10;
  const NY_PRICES = {
    E30: '76 550 ₽',
    X580: '255 164 ₽',
    P700: '318 956 ₽',
    O203: '701 703 ₽',
  };
  const showNyPrices = document.documentElement.dataset.nyPrices === 'true';

  const safeParse = (value, fallback) => {
    try {
      const parsed = JSON.parse(value);
      return parsed ?? fallback;
    } catch (error) {
      return fallback;
    }
  };

  const normalizeItem = (item) => {
    if (!item || typeof item !== 'object' || !item.slug) return null;
    const qty = Number(item.qty);
    const model = String(item.model || item.slug);
    return {
      slug: String(item.slug),
      model,
      title: String(item.title || `Kalerm ${item.model || item.slug}`),
      image: String(item.image || ''),
      price: showNyPrices && NY_PRICES[model] ? NY_PRICES[model] : String(item.price || 'Цена по запросу'),
      qty: Number.isFinite(qty) ? Math.min(MAX_QTY, Math.max(1, Math.round(qty))) : 1,
    };
  };

  const read = () => {
    const data = safeParse(window.localStorage.getItem(STORAGE_KEY), []);
    if (!Array.isArray(data)) return [];
    return data.map(normalizeItem).filter(Boolean);
  };

  const count = (items = read()) => items.reduce((sum, item) => sum + item.qty, 0);

  const escapeHtml = (value) =>
    String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');

  const plural = (n, one, few, many) => {
    const mod10 = n % 10;
    const mod100 = n % 100;
    if (mod10 === 1 && mod100 !== 11) return one;
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return few;
    return many;
  };

  const itemTemplate = (item) => `
    <article class="cart-item" data-cart-item="${escapeHtml(item.slug)}">
      <a class="cart-item__media" href="/catalog/${escapeHtml(item.slug)}" aria-label="${escapeHtml(item.title)}">
        <img src="${escapeHtml(item.image)}" alt="${escapeHtml(item.title)}" width="160" height="160" loading="lazy" />
      </a>
      <div class="cart-item__body">
        <div class="cart-item__head">
          <div>
            <a class="cart-item__model" href="/catalog/${escapeHtml(item.slug)}">Kalerm ${escapeHtml(item.model)}</a>
            <p class="cart-item__title">${escapeHtml(item.title)}</p>
          </div>
          <button class="cart-item__remove" type="button" data-cart-remove="${escapeHtml(item.slug)}" aria-label="Удалить ${escapeHtml(item.model)} из корзины">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M6 7l1 13h10l1-13"/><path d="M9 7V4h6v3"/></svg>
          </button>
        </div>
        <div class="cart-item__foot">
          <div class="qty" aria-label="Количество ${escapeHtml(item.model)}">
            <button class="qty__btn" type="button" data-cart-minus="${escapeHtml(item.slug)}" aria-label="Уменьшить количество">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14"/></svg>
            </button>
            <span class="qty__value">${item.qty}</span>
            <button class="qty__btn" type="button" data-cart-plus="${escapeHtml(item.slug)}" aria-label="Увеличить количество">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14"/><path d="M5 12h14"/></svg>
            </button>
          </div>
          <span class="cart-item__price">${escapeHtml(item.price)}</span>
        </div>
      </div>
    </article>
  `;

  const checkoutItemTemplate = (item) => `
    <div class="checkout-item">
      <img class="checkout-item__img" src="${escapeHtml(item.image)}" alt="" width="56" height="56" loading="lazy" />
      <div class="checkout-item__body">
        <b>Kalerm ${escapeHtml(item.model)}</b>
        <span>${item.qty} ${plural(item.qty, 'штука', 'штуки', 'штук')}</span>
      </div>
      <span class="checkout-item__price">${escapeHtml(item.price)}</span>
    </div>
  `;

  const sync = () => {
    const items = read();
    const total = count(items);

    document.querySelectorAll('[data-cart-count]').forEach((el) => {
      el.textContent = String(total);
      el.hidden = total === 0;
    });

    document.querySelectorAll('[data-cart-link]').forEach((el) => {
      el.setAttribute('aria-label', total ? `Корзина, ${total} ${plural(total, 'товар', 'товара', 'товаров')}` : 'Корзина');
    });

    document.querySelectorAll('[data-cart-total-count]').forEach((el) => {
      el.textContent = String(total);
    });

    document.querySelectorAll('[data-checkout-count]').forEach((el) => {
      el.textContent = String(total);
    });

    document.querySelectorAll('[data-cart-summary]').forEach((el) => {
      el.hidden = total === 0;
    });

    document.querySelectorAll('[data-cart-empty]').forEach((el) => {
      el.hidden = total !== 0;
    });

    document.querySelectorAll('[data-checkout-content]').forEach((el) => {
      el.hidden = total === 0;
    });

    document.querySelectorAll('[data-checkout-empty]').forEach((el) => {
      el.hidden = total !== 0;
    });
  };

  const renderCartPage = () => {
    const list = document.querySelector('[data-cart-list]');
    if (!list) return;
    const items = read();
    list.innerHTML = items.map(itemTemplate).join('');
  };

  const renderCheckoutSummary = () => {
    const container = document.querySelector('[data-checkout-items]');
    if (!container) return;
    const items = read();
    container.innerHTML = items.map(checkoutItemTemplate).join('');
  };

  const renderAll = () => {
    renderCartPage();
    renderCheckoutSummary();
    sync();
  };

  const save = (items) => {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(items));
    renderAll();
    document.dispatchEvent(new CustomEvent('kalerm:cart-change', { detail: { items } }));
  };

  const addItem = (data) => {
    const items = read();
    const slug = String(data.slug || '');
    if (!slug) return;
    const existing = items.find((item) => item.slug === slug);
    if (existing) {
      if (existing.qty >= MAX_QTY) {
        toast(`Максимум ${MAX_QTY} штук одной модели`);
        return;
      }
      existing.qty += 1;
    } else {
      const item = normalizeItem({ ...data, qty: 1 });
      if (!item) return;
      items.push(item);
    }
    save(items);
  };

  const setQty = (slug, nextQty) => {
    const items = read();
    const item = items.find((entry) => entry.slug === slug);
    if (!item) return;
    if (nextQty <= 0) {
      removeItem(slug);
      return;
    }
    item.qty = Math.min(MAX_QTY, Math.max(1, Math.round(nextQty)));
    save(items);
  };

  const removeItem = (slug) => {
    const items = read().filter((item) => item.slug !== slug);
    save(items);
  };

  const clear = () => {
    save([]);
  };

  let toastTimer = 0;
  const toast = (message) => {
    let el = document.querySelector('.cart-toast');
    if (!el) {
      el = document.createElement('div');
      el.className = 'cart-toast';
      el.setAttribute('role', 'status');
      el.setAttribute('aria-live', 'polite');
      document.body.appendChild(el);
    }
    el.textContent = message;
    el.classList.add('is-visible');
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(() => el.classList.remove('is-visible'), 2800);
  };

  document.addEventListener('click', (event) => {
    const add = event.target.closest('[data-add-to-cart]');
    if (add) {
      event.preventDefault();
      addItem({
        slug: add.getAttribute('data-slug'),
        model: add.getAttribute('data-model'),
        title: add.getAttribute('data-title'),
        image: add.getAttribute('data-image'),
        price: add.getAttribute('data-price'),
      });
      toast(`Kalerm ${add.getAttribute('data-model') || ''} добавлен в корзину`);
      return;
    }

    const plus = event.target.closest('[data-cart-plus]');
    if (plus) {
      const slug = plus.getAttribute('data-cart-plus');
      const item = read().find((entry) => entry.slug === slug);
      if (item) setQty(slug, item.qty + 1);
      return;
    }

    const minus = event.target.closest('[data-cart-minus]');
    if (minus) {
      const slug = minus.getAttribute('data-cart-minus');
      const item = read().find((entry) => entry.slug === slug);
      if (item) setQty(slug, item.qty - 1);
      return;
    }

    const remove = event.target.closest('[data-cart-remove]');
    if (remove) {
      removeItem(remove.getAttribute('data-cart-remove'));
      toast('Товар удалён из корзины');
      return;
    }

    const clearButton = event.target.closest('[data-cart-clear]');
    if (clearButton) {
      if (window.confirm('Очистить корзину?')) {
        clear();
        toast('Корзина очищена');
      }
    }
  });

  window.addEventListener('storage', (event) => {
    if (event.key === STORAGE_KEY) renderAll();
  });

  window.KalermCart = {
    getItems: read,
    addItem,
    setQty,
    removeItem,
    clear,
    count,
    refresh: renderAll,
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', renderAll);
  } else {
    renderAll();
  }
})();
