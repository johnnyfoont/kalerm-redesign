/* Kalerm Russia — оформление заказа: карта адреса, доставка, оплата и отправка. */

const initCheckout = () => {
  const form = document.querySelector('[data-checkout-form]');
  if (!form) return;

  const cart = window.KalermCart;
  if (!cart) return;

  const qs = (selector, root = form) => root.querySelector(selector);
  const qsa = (selector, root = form) => Array.from(root.querySelectorAll(selector));

  const status = qs('[data-checkout-status]');
  const submit = qs('[data-checkout-submit]');
  const success = document.querySelector('[data-checkout-success]');
  const paymentLabel = document.querySelector('[data-payment-label]');

  const addressBlock = qs('[data-delivery-address]');
  const mapBlock = qs('[data-map-block]');
  const pickupBlock = qs('[data-delivery-pickup]');
  const transportCompany = qs('[name="transport_company"]');
  const mapElement = qs('[data-delivery-map]');
  const mapStatus = qs('[data-map-status]');
  const zoomControls = qs('[data-map-zoom-controls]');
  const zoomButtons = qsa('[data-map-zoom]');

  const cityInput = qs('[name="city"]');
  const streetInput = qs('[name="street"]');
  const houseInput = qs('[name="house"]');
  const officeInput = qs('[name="office"]');
  const postcodeInput = qs('[name="postcode"]');
  const latInput = qs('[data-lat]');
  const lonInput = qs('[data-lon]');
  const addressFullInput = qs('[data-address-full]');
  const addressQuery = qs('[data-address-query]');
  const suggestions = qs('[data-address-suggestions]');
  const searchButton = qs('[data-address-search]');

  const PAYMENT_LABELS = {
    invoice: 'Счёт для юрлица',
    card_online: 'Картой онлайн',
    installment: 'Рассрочка или аренда',
  };

  const DELIVERY_LABELS = {
    courier: 'Курьером',
    pickup: 'Самовывоз',
    transport: 'Транспортной компанией',
  };

  const getChecked = (name) => form.querySelector(`input[name="${name}"]:checked`)?.value || '';
  const digits = (value) => String(value || '').replace(/\D/g, '');
  const safeJson = (value, fallback = {}) => {
    try {
      const parsed = JSON.parse(value);
      return parsed && typeof parsed === 'object' ? parsed : fallback;
    } catch (error) {
      return fallback;
    }
  };
  const escapeHtml = (value) =>
    String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');

  const setStatus = (message, type = 'error') => {
    if (!status) return;
    status.textContent = message;
    status.className = `form__status is-${type}`;
    status.style.display = 'block';
  };

  const clearStatus = () => {
    if (!status) return;
    status.textContent = '';
    status.className = 'form__status';
    status.style.display = 'none';
  };

  const setFieldError = (input, hasError) => {
    if (!input) return;
    const field = input.closest('.field, .checkbox');
    field?.classList.toggle('has-error', Boolean(hasError));
  };

  const clearErrors = () => {
    qsa('.field.has-error, .checkbox.has-error').forEach((el) => el.classList.remove('has-error'));
    clearStatus();
  };

  const updatePaymentLabel = () => {
    if (!paymentLabel) return;
    const method = getChecked('payment') || 'invoice';
    paymentLabel.textContent = PAYMENT_LABELS[method] || 'Счёт для юрлица';
  };

  const updateDelivery = () => {
    const method = getChecked('delivery') || 'courier';
    const isPickup = method === 'pickup';
    const isTransport = method === 'transport';

    if (addressBlock) addressBlock.hidden = isPickup;
    if (mapBlock) mapBlock.hidden = isPickup || isTransport;
    if (pickupBlock) pickupBlock.hidden = !isPickup;
    if (transportCompany) {
      const field = transportCompany.closest('.field');
      if (field) field.hidden = !isTransport;
    }

    qsa('input[name="delivery"]').forEach((input) => {
      input.closest('.choice')?.classList.toggle('is-selected', input.checked);
    });
    qsa('input[name="payment"]').forEach((input) => {
      input.closest('.choice')?.classList.toggle('is-selected', input.checked);
    });

    if (!isPickup && !isTransport && map) {
      window.setTimeout(fitMap, 80);
    }
  };

  /* ----------------------------- Map ----------------------------- */

  const YANDEX_MAPS_API_KEY = '94bc240b-3202-410b-997c-1ed7bb07e42b';
  const YANDEX_GEOCODER_API_KEY = '8d4d6b68-fe31-4636-b48c-94d46328c700';
  const YANDEX_MAPS_API_URL = `https://api-maps.yandex.ru/v3/?apikey=${encodeURIComponent(
    YANDEX_MAPS_API_KEY
  )}&lang=ru_RU`;
  const YANDEX_GEOCODER_URL = 'https://geocode-maps.yandex.ru/v1/';

  let map = null;
  let mapVersion = 0;
  let marker = null;
  let markerElement = null;
  let searchTimer = 0;
  let searchController = null;
  let reverseController = null;
  let ymapsPromise = null;
  let ymaps21Promise = null;

  const setMapStatus = (text) => {
    if (mapStatus) mapStatus.textContent = text;
  };

  const fitMap = () => {
    if (!map) return;
    try {
      if (mapVersion === 21) {
        map.container.fitToViewport();
        return;
      }
      const center = map.center;
      map.update({
        location: {
          center: [center[0], center[1]],
          zoom: map.zoom,
        },
      });
    } catch (error) {
      /* контейнер мог быть скрыт */
    }
  };

  const changeZoom = (delta) => {
    if (!map) return;
    try {
      if (mapVersion === 21) {
        map.setZoom(map.getZoom() + delta, { duration: 200 });
        return;
      }
      const center = map.center;
      map.setLocation({
        center: [center[0], center[1]],
        zoom: map.zoom + delta,
        duration: 200,
      });
    } catch (error) {
      /* карта могла быть скрыта или ещё не готова */
    }
  };

  zoomButtons.forEach((button) => {
    button.addEventListener('click', () => {
      changeZoom(button.getAttribute('data-map-zoom') === 'in' ? 1 : -1);
    });
  });

  const loadYandexMaps = () => {
    if (window.ymaps3?.ready) return window.ymaps3.ready.then(() => window.ymaps3);
    if (ymapsPromise) return ymapsPromise;

    ymapsPromise = new Promise((resolve, reject) => {
      let settled = false;
      const finish = () => {
        if (settled) return;
        if (!window.ymaps3?.ready) {
          reject(new Error('ymaps3 is not available'));
          return;
        }
        window.ymaps3.ready.then(() => {
          settled = true;
          resolve(window.ymaps3);
        });
      };

      const script = document.createElement('script');
      script.src = YANDEX_MAPS_API_URL;
      script.async = true;
      script.dataset.yandexMaps = 'true';
      script.onload = finish;
      script.onerror = () => reject(new Error('Yandex Maps script failed to load'));
      document.head.appendChild(script);

      window.setTimeout(() => {
        if (!settled) reject(new Error('Yandex Maps API timeout'));
      }, 15000);
    }).catch((error) => {
      ymapsPromise = null;
      throw error;
    });

    return ymapsPromise;
  };

  const loadYmaps21 = () => {
    if (window.ymaps?.ready) {
      return new Promise((resolve) => window.ymaps.ready(() => resolve(window.ymaps)));
    }
    if (ymaps21Promise) return ymaps21Promise;

    ymaps21Promise = new Promise((resolve, reject) => {
      let settled = false;
      const script = document.createElement('script');
      script.src = 'https://api-maps.yandex.ru/2.1/?lang=ru_RU';
      script.async = true;
      script.dataset.yandexMaps21 = 'true';
      script.onload = () => {
        if (!window.ymaps?.ready) {
          reject(new Error('ymaps 2.1 is not available'));
          return;
        }
        window.ymaps.ready(() => {
          settled = true;
          resolve(window.ymaps);
        });
      };
      script.onerror = () => reject(new Error('Yandex Maps 2.1 script failed to load'));
      document.head.appendChild(script);

      window.setTimeout(() => {
        if (!settled && !window.ymaps?.ready) reject(new Error('Yandex Maps 2.1 timeout'));
      }, 15000);
    }).catch((error) => {
      ymaps21Promise = null;
      throw error;
    });

    return ymaps21Promise;
  };

  const getAddressComponents = (meta = {}) =>
    Array.isArray(meta?.Address?.Components) ? meta.Address.Components : [];

  const getComponent = (meta, kind) =>
    getAddressComponents(meta).find((component) => component.kind === kind)?.name || '';

  const fillAddress = (meta = {}, displayName = '') => {
    const city =
      getComponent(meta, 'locality') ||
      getComponent(meta, 'province') ||
      getComponent(meta, 'area') ||
      '';
    const street = getComponent(meta, 'street') || getComponent(meta, 'route') || '';
    const house = getComponent(meta, 'house') || '';
    const postcode = meta?.Address?.postal_code || getComponent(meta, 'postal_code') || '';

    if (city && cityInput) cityInput.value = city;
    if (street && streetInput) streetInput.value = street;
    if (house && houseInput) houseInput.value = house;
    if (postcode && postcodeInput) postcodeInput.value = postcode;
    if (displayName && addressFullInput) addressFullInput.value = displayName;
  };

  const parseGeoObject = (geoObject) => {
    const meta = geoObject?.metaDataProperty?.GeocoderMetaData || {};
    const [lon, lat] = String(geoObject?.Point?.pos || meta?.Point?.pos || '')
      .split(' ')
      .map((value) => Number(value));

    if (!Number.isFinite(lat) || !Number.isFinite(lon)) return null;

    return {
      lat,
      lon,
      meta,
      displayName: meta?.text || geoObject?.name || '',
    };
  };

  const geocode = async (params, signal) => {
    const url = new URL(YANDEX_GEOCODER_URL);
    url.searchParams.set('apikey', YANDEX_GEOCODER_API_KEY);
    url.searchParams.set('format', 'json');
    url.searchParams.set('lang', 'ru_RU');
    Object.entries(params).forEach(([key, value]) => {
      if (value !== undefined && value !== null && value !== '') {
        url.searchParams.set(key, String(value));
      }
    });

    const response = await fetch(url.toString(), {
      signal,
      headers: { Accept: 'application/json' },
    });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);

    const data = await response.json();
    const members = data?.response?.GeoObjectCollection?.featureMember;
    if (!Array.isArray(members)) return [];

    return members.map((item) => parseGeoObject(item?.GeoObject)).filter(Boolean);
  };

  const setPoint = (lat, lon, options = {}) => {
    if (!Number.isFinite(lat) || !Number.isFinite(lon)) return;
    if (latInput) latInput.value = lat.toFixed(6);
    if (lonInput) lonInput.value = lon.toFixed(6);

    if (!map) return;
    if (mapVersion === 21) {
      if (!marker) {
        marker = new window.ymaps.Placemark(
          [lat, lon],
          { hintContent: 'Адрес доставки', balloonContent: 'Адрес доставки' },
          { preset: 'islands#redDotIcon', draggable: true }
        );
        marker.events.add('dragend', () => {
          const coords = marker.geometry.getCoordinates();
          setPoint(coords[0], coords[1]);
          reverseGeocode(coords[0], coords[1]);
        });
        map.geoObjects.add(marker);
      } else {
        marker.geometry.setCoordinates([lat, lon]);
      }

      if (options.center) {
        map.setCenter([lat, lon], options.zoom || 16, { duration: 250 });
      }
      return;
    }
    if (!marker) {
      markerElement = document.createElement('div');
      markerElement.className = 'checkout-map__pin';
      markerElement.innerHTML = '<span class="checkout-map__pin-dot"></span>';

      marker = new window.ymaps3.YMapMarker(
        {
          coordinates: [lon, lat],
          draggable: true,
          mapFollowsOnDrag: true,
          onDragEnd: (coords) => {
            const [nextLon, nextLat] = coords;
            setPoint(nextLat, nextLon);
            reverseGeocode(nextLat, nextLon);
          },
        },
        markerElement
      );
      map.addChild(marker);
    } else {
      marker.update({ coordinates: [lon, lat] });
    }

    if (options.center) {
      map.update({
        location: {
          center: [lon, lat],
          zoom: options.zoom || 16,
          duration: 250,
        },
      });
    }
  };

  const reverseGeocode = async (lat, lon) => {
    setMapStatus('Определяем адрес…');
    reverseController?.abort();
    reverseController = new AbortController();

    try {
      let results = await geocode(
        { geocode: `${lon},${lat}`, results: 1, kind: 'house' },
        reverseController.signal
      );
      if (results.length === 0) {
        results = await geocode(
          { geocode: `${lon},${lat}`, results: 1 },
          reverseController.signal
        );
      }
      if (results.length === 0) throw new Error('Address not found');

      fillAddress(results[0].meta, results[0].displayName);
      setMapStatus('Адрес определён. Проверьте город, улицу и дом.');
    } catch (error) {
      if (error.name === 'AbortError') return;
      setMapStatus('Не удалось определить адрес автоматически. Заполните поля вручную.');
    }
  };

  const showMapFallback = () => {
    if (!mapElement) return;
    if (zoomControls) zoomControls.hidden = true;
    if (map) {
      try {
        map.destroy();
      } catch (error) {
        /* карта уже могла быть удалена */
      }
      map = null;
      marker = null;
      mapVersion = 0;
    }

    mapElement.innerHTML = `<iframe src="https://yandex.ru/map-widget/v1/?ll=37.734488%2C55.74826&z=16&pt=37.734488%2C55.74826%2Cpm2rdm&text=${encodeURIComponent(
      'Москва, 2-я улица Энтузиастов, 5к10'
    )}" title="Карта: Москва, 2-я улица Энтузиастов, 5к10" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>`;
    setMapStatus('Карта работает в упрощённом режиме. Найдите адрес на карте и заполните поля вручную.');
  };

  const initMap = async () => {
    if (!mapElement) return;
    setMapStatus('Загружаем Яндекс Карту…');
    try {
      const ymaps3 = await loadYandexMaps();
      map = new ymaps3.YMap(mapElement, {
        location: {
          center: [37.734488, 55.74826],
          zoom: 12,
        },
        showScaleInCopyrights: true,
      });

      mapVersion = 3;
      map.addChild(new ymaps3.YMapDefaultSchemeLayer({}));
      map.addChild(new ymaps3.YMapDefaultFeaturesLayer({}));
      map.addChild(
        new ymaps3.YMapListener({
          layer: 'any',
          onClick: (object, event) => {
            if (object?.type === 'marker') return;
            const coords = event?.coordinates;
            if (!Array.isArray(coords)) return;
            setPoint(coords[1], coords[0]);
            reverseGeocode(coords[1], coords[0]);
          },
        })
      );

      if (zoomControls) zoomControls.hidden = false;
      window.setTimeout(fitMap, 100);
      window.addEventListener('resize', fitMap, { passive: true });

      const initialLat = Number(latInput?.value);
      const initialLon = Number(lonInput?.value);
      if (Number.isFinite(initialLat) && Number.isFinite(initialLon) && initialLat && initialLon) {
        setPoint(initialLat, initialLon);
      }

      setMapStatus('Кликните на карту, перетащите маркер или найдите адрес — поля заполнятся автоматически.');
    } catch (error) {
      console.warn('Yandex Maps API 3.0 недоступен, пробуем 2.1.', error);
      try {
        if (map) {
          map.destroy();
          map = null;
        }
        mapElement.innerHTML = '';
        mapVersion = 21;
        const ymaps = await loadYmaps21();
        map = new ymaps.Map(mapElement, {
          center: [55.74826, 37.734488],
          zoom: 12,
          controls: ['zoomControl'],
        });
        map.events.add('click', (event) => {
          const coords = event.get('coords');
          if (!Array.isArray(coords)) return;
          setPoint(coords[0], coords[1]);
          reverseGeocode(coords[0], coords[1]);
        });

        if (zoomControls) zoomControls.hidden = false;
        const initialLat = Number(latInput?.value);
        const initialLon = Number(lonInput?.value);
        if (Number.isFinite(initialLat) && Number.isFinite(initialLon) && initialLat && initialLon) {
          setPoint(initialLat, initialLon);
        }

        window.setTimeout(fitMap, 100);
        window.addEventListener('resize', fitMap, { passive: true });
        setMapStatus('Кликните на карту, перетащите маркер или найдите адрес — поля заполнятся автоматически.');
      } catch (fallbackError) {
        console.warn('Yandex Maps API 2.1 недоступен, показываем виджет.', fallbackError);
        showMapFallback();
      }
    }
  };

  const hideSuggestions = () => {
    if (!suggestions) return;
    suggestions.hidden = true;
    suggestions.innerHTML = '';
  };

  const renderSuggestions = (results) => {
    if (!suggestions) return;
    if (!Array.isArray(results) || results.length === 0) {
      suggestions.hidden = true;
      suggestions.innerHTML = '';
      setMapStatus('Адрес не найден. Попробуйте уточнить улицу и дом.');
      return;
    }

    suggestions.innerHTML = results
      .map(
        (item, index) => `
          <button type="button" class="address-suggestions__item" data-address-index="${index}">
            ${escapeHtml(item.displayName || '')}
          </button>
        `
      )
      .join('');
    suggestions.hidden = false;
    suggestions._results = results;
    setMapStatus('Выберите адрес из списка — поля заполнятся автоматически.');
  };

  const selectSuggestion = (item) => {
    if (!item) return;
    const lat = Number(item.lat);
    const lon = Number(item.lon);
    setPoint(lat, lon, { center: true, zoom: 17 });
    fillAddress(item.meta, item.displayName);
    if (addressQuery) addressQuery.value = item.displayName || '';
    hideSuggestions();
    setMapStatus('Адрес выбран. Проверьте город, улицу и дом.');
  };

  const searchAddress = async () => {
    if (!addressQuery) return;
    const query = addressQuery.value.trim();
    if (query.length < 3) {
      setMapStatus('Введите хотя бы 3 символа адреса.');
      return;
    }

    setMapStatus('Ищем адрес…');
    searchController?.abort();
    searchController = new AbortController();

    try {
      const results = await geocode(
        { geocode: query, results: 5, kind: 'house' },
        searchController.signal
      );
      renderSuggestions(results.length > 0 ? results : await geocode(
        { geocode: query, results: 5 },
        searchController.signal
      ));
    } catch (error) {
      if (error.name !== 'AbortError') {
        setMapStatus('Не удалось найти адрес. Заполните поля вручную.');
      }
    }
  };

  addressQuery?.addEventListener('input', () => {
    window.clearTimeout(searchTimer);
    const query = addressQuery.value.trim();
    if (query.length < 3) {
      hideSuggestions();
      return;
    }
    searchTimer = window.setTimeout(searchAddress, 700);
  });

  addressQuery?.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') {
      event.preventDefault();
      searchAddress();
    }
  });

  searchButton?.addEventListener('click', searchAddress);

  suggestions?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-address-index]');
    if (!button) return;
    const index = Number(button.getAttribute('data-address-index'));
    const item = suggestions._results?.[index];
    selectSuggestion(item);
  });

  document.addEventListener('click', (event) => {
    if (!event.target.closest('.address-search, .address-suggestions')) hideSuggestions();
  });

  /* --------------------------- Validation --------------------------- */

  const validate = () => {
    clearErrors();
    let valid = true;
    let firstError = null;

    const name = form.elements.namedItem('name');
    if (!name || name.value.trim().length < 2) {
      setFieldError(name, true);
      valid = false;
      firstError ||= name;
    }

    const phone = form.elements.namedItem('phone');
    if (!phone || digits(phone.value).length < 11) {
      setFieldError(phone, true);
      valid = false;
      firstError ||= phone;
    }

    const email = form.elements.namedItem('email');
    if (email && email.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
      setFieldError(email, true);
      valid = false;
      firstError ||= email;
    }

    const delivery = getChecked('delivery');
    if (delivery !== 'pickup') {
      [
        [cityInput, 2],
        [streetInput, 2],
        [houseInput, 1],
      ].forEach(([input, minLength]) => {
        if (!input || input.value.trim().length < minLength) {
          setFieldError(input, true);
          valid = false;
          firstError ||= input;
        }
      });
    }

    const consent = form.elements.namedItem('consent');
    if (!consent || !consent.checked) {
      setFieldError(consent, true);
      valid = false;
      firstError ||= consent;
    }

    if (cart.getItems().length === 0) {
      setStatus('Корзина пуста. Добавьте кофемашину из каталога.');
      valid = false;
    }

    if (!valid) {
      setStatus('Проверьте, пожалуйста, выделенные поля.');
      firstError?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      firstError?.focus?.({ preventScroll: true });
    }

    return valid;
  };

  /* --------------------------- Order --------------------------- */

  const getCtSession = () => {
    try {
      if (typeof window.ct === 'function') {
        const params = window.ct('calltracking_params', 'gt34z9yh');
        if (params && params.sessionId) return String(params.sessionId);
      }
    } catch (error) {
      /* Calltouch может быть заблокирован */
    }
    const match = document.cookie.match(/(?:^|;\s*)_ct_session_id=(\d+)/);
    return match ? match[1] : '';
  };

  const makeOrderId = () => {
    const now = new Date();
    const date = `${now.getFullYear()}${String(now.getMonth() + 1).padStart(2, '0')}${String(
      now.getDate()
    ).padStart(2, '0')}`;
    const random = Math.random().toString(36).slice(2, 6).toUpperCase();
    return `KLM-${date}-${random}`;
  };

  const buildOrder = (orderId) => {
    const data = new FormData(form);
    const items = cart.getItems();
    const delivery = getChecked('delivery') || 'courier';
    const payment = getChecked('payment') || 'invoice';
    const attribution = safeJson(window.sessionStorage.getItem('kalerm_attribution'), {});

    return {
      orderId,
      source: 'site-cart',
      website: String(data.get('website') || '').trim(),
      items: items.map((item) => ({
        slug: item.slug,
        model: item.model,
        title: item.title,
        price: item.price,
        qty: item.qty,
      })),
      customer: {
        name: String(data.get('name') || '').trim(),
        phone: String(data.get('phone') || '').trim(),
        email: String(data.get('email') || '').trim(),
        company: String(data.get('company') || '').trim(),
        inn: String(data.get('inn') || '').trim(),
      },
      delivery: {
        method: delivery,
        methodLabel: DELIVERY_LABELS[delivery] || delivery,
        city: String(data.get('city') || '').trim(),
        street: String(data.get('street') || '').trim(),
        house: String(data.get('house') || '').trim(),
        office: String(data.get('office') || '').trim(),
        postcode: String(data.get('postcode') || '').trim(),
        addressFull: String(data.get('address_full') || '').trim(),
        lat: String(data.get('lat') || '').trim(),
        lon: String(data.get('lon') || '').trim(),
        transportCompany: String(data.get('transport_company') || '').trim(),
        comment: String(data.get('delivery_comment') || '').trim(),
      },
      payment: {
        method: payment,
        methodLabel: PAYMENT_LABELS[payment] || payment,
      },
      comment: String(data.get('comment') || '').trim(),
      consent: true,
      consentAt: new Date().toISOString(),
      pageUrl: window.location.href,
      pageTitle: document.title,
      landingUrl: attribution.url || window.location.href,
      landingPage: attribution.page || window.location.pathname,
      landingTitle: attribution.title || document.title,
      landingReferrer: attribution.referrer || document.referrer || '',
      referrer: document.referrer || '',
      utm: safeJson(window.sessionStorage.getItem('kalerm_utm'), {}),
      clickIds: safeJson(window.sessionStorage.getItem('kalerm_click_ids'), {}),
      ctSessionId: getCtSession(),
      createdAt: new Date().toISOString(),
    };
  };

  const itemLabel = (item) => {
    const name = String(item.model || item.title || '').trim();
    return /^kalerm\b/i.test(name) ? name : `Kalerm ${name}`;
  };

  const buildEmailText = (order) => {
    const lines = [
      `Заказ ${order.orderId}`,
      '',
      'Состав:',
      ...order.items.map((item) => `— ${itemLabel(item)}: ${item.qty} шт. (${item.price})`),
      '',
      `Имя: ${order.customer.name}`,
      `Телефон: ${order.customer.phone}`,
      `Email: ${order.customer.email || '—'}`,
      `Компания: ${order.customer.company || '—'}`,
      `ИНН: ${order.customer.inn || '—'}`,
      '',
      `Доставка: ${order.delivery.methodLabel}`,
      order.delivery.method !== 'pickup'
        ? `Адрес: ${[order.delivery.city, order.delivery.street, order.delivery.house, order.delivery.office]
            .filter(Boolean)
            .join(', ')}`
        : 'Самовывоз: Москва, 2-я ул. Энтузиастов, 5к10',
      order.delivery.transportCompany ? `Транспортная компания: ${order.delivery.transportCompany}` : '',
      order.delivery.comment ? `Комментарий к доставке: ${order.delivery.comment}` : '',
      '',
      `Оплата: ${order.payment.methodLabel}`,
      order.comment ? `Комментарий: ${order.comment}` : '',
      '',
      'Согласие на обработку ПД и рекламные материалы: да',
    ];
    return lines.filter(Boolean).join('\n');
  };

  const buildLeadPayload = (order) => ({
    name: order.customer.name,
    phone: order.customer.phone,
    email: order.customer.email,
    comment: buildEmailText(order),
    source: 'site-cart',
    page: '/checkout',
    page_url: order.pageUrl,
    website: '',
    consent: true,
    utm: order.utm,
    click_ids: order.clickIds,
    ct_session_id: order.ctSessionId,
  });

  const showSuccess = (order, meta = {}) => {
    if (!success) return;
    form.hidden = true;
    success.hidden = false;
    const emptyState = document.querySelector('[data-checkout-empty]');
    if (emptyState) emptyState.hidden = true;

    const idEl = success.querySelector('[data-order-id]');
    if (idEl) idEl.textContent = order.orderId;

    const title = success.querySelector('[data-order-title]');
    if (title) {
      title.textContent = meta.demo ? 'Заказ оформлен в тестовом режиме' : 'Спасибо, заказ принят';
    }

    const message = success.querySelector('[data-order-message]');
    if (message) {
      if (meta.demo) {
        message.textContent =
          'Данные проверены, но заявка не отправлена в CRM. Это тестовый режим — продублируйте заказ на почту или сообщите менеджеру.';
      } else if (meta.sent) {
        message.textContent =
          'Менеджер свяжется с вами в рабочее время, подтвердит стоимость и условия доставки.';
      } else {
        message.textContent = 'Заказ сформирован. Продублируйте его на почту, чтобы мы получили заявку.';
      }
    }

    const mail = success.querySelector('[data-order-mail]');
    if (mail) {
      mail.href = `mailto:info@kalerm.ru?subject=${encodeURIComponent(
        `Заказ ${order.orderId}`
      )}&body=${encodeURIComponent(buildEmailText(order))}`;
    }

    try {
      window.sessionStorage.setItem('kalerm_last_order', JSON.stringify(order));
    } catch (error) {
      /* storage может быть недоступен */
    }

    success.scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (typeof window.ym === 'function') {
      window.ym(112743822, 'reachGoal', 'order');
    }
  };

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!validate()) return;

    const items = cart.getItems();
    if (items.length === 0) {
      setStatus('Корзина пуста. Добавьте кофемашину из каталога.');
      return;
    }

    const order = buildOrder(makeOrderId());
    const originalLabel = submit ? submit.innerHTML : '';

    if (submit) {
      submit.disabled = true;
      submit.textContent = 'Отправляем…';
    }
    setStatus('Отправляем заказ…', 'info');

    let sent = false;
    let demo = false;
    try {
      let response = await fetch('/api/order', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(order),
      });
      /* На старом хостинге без /api/order заказ не должен теряться:
         отправляем его через уже работающий обработчик заявок. */
      if (!response.ok && (response.status === 404 || response.status === 405)) {
        response = await fetch('/api/lead', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(buildLeadPayload(order)),
        });
      }
      if (response.ok) {
        const result = await response.json().catch(() => null);
        if (result?.orderId) order.orderId = result.orderId;
        demo = Boolean(result?.demo) || result?.delivered === false;
        sent = result?.ok === true && result?.delivered !== false;
      }
    } catch (error) {
      console.warn('Order endpoint недоступен, показываем демо-подтверждение.', error);
    }

    cart.clear();
    showSuccess(order, { sent, demo });

    if (!sent) {
      setStatus('Демо-режим: заказ сохранён в браузере. Продублируйте его на почту.', 'error');
    } else {
      clearStatus();
      window.setTimeout(() => window.kalermShowAfterHoursNotice?.(), 100);
    }

    if (submit) {
      submit.disabled = false;
      submit.innerHTML = originalLabel;
    }
  });

  form.addEventListener('input', (event) => {
    const target = event.target;
    if (target instanceof HTMLElement) {
      target.closest('.field, .checkbox')?.classList.remove('has-error');
    }
  });

  qsa('input[name="delivery"]').forEach((input) => input.addEventListener('change', updateDelivery));
  qsa('input[name="payment"]').forEach((input) => input.addEventListener('change', updatePaymentLabel));

  updateDelivery();
  updatePaymentLabel();
  initMap();

  document.addEventListener('kalerm:cart-change', () => {
    if (map) window.setTimeout(fitMap, 80);
  });
};

let checkoutStarted = false;
let checkoutAttempts = 0;
const startCheckout = () => {
  if (checkoutStarted) return;
  if (!window.KalermCart && checkoutAttempts < 120) {
    checkoutAttempts += 1;
    window.setTimeout(startCheckout, 25);
    return;
  }
  checkoutStarted = true;
  initCheckout();
};

startCheckout();
