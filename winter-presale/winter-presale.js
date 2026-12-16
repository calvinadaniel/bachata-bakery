(function () {
  'use strict';

  const MAX_QTY = 12;

  const ITEMS = [
    {
      key: 'single',
      card: 'personalized',
      name: 'Single',
      price: 700,
      names: 'style'
    },
    {
      key: 'duo',
      card: 'thank-you',
      name: 'Duo',
      price: 1200,
      names: 'plaque'
    },
    {
      key: 'mini',
      card: 'mini-stack',
      name: 'Mini cookie set',
      price: 1000,
      names: null
    }
  ];

  const form = document.getElementById('wp-order-form');
  const status = document.getElementById('wp-status');
  const summaryLines = document.getElementById('wp-summary-lines');
  const summaryTotal = document.getElementById('wp-summary-total');
  const payBtn = document.getElementById('wp-pay-btn');
  const formStatus = document.getElementById('wp-form-status');
  const cardSlot = document.getElementById('wp-card');
  let submitting = false;
  let cardReady = false;
  let payments = null;
  let card = null;
  const captcha = { siteKey: '', widgetId: null, token: null };

  const money = (cents) => `$${(cents / 100).toFixed(2)}`;

  const qtyOf = (key) => {
    const el = form.querySelector(`[data-qty-for="${key}"]`);
    return el ? Number(el.textContent) || 0 : 0;
  };

  const field = (labelText, control) => {
    const group = document.createElement('div');
    group.className = 'form-group';
    const label = document.createElement('label');
    label.className = 'form-label';
    label.htmlFor = control.id;
    label.append(document.createTextNode(labelText + ' '));
    const star = document.createElement('span');
    star.className = 'required';
    star.textContent = '*';
    label.append(star);
    const error = document.createElement('p');
    error.className = 'no-field-error';
    error.id = control.id + '-error';
    control.setAttribute('aria-describedby', error.id);
    group.append(label, control, error);
    return group;
  };

  const radioChoice = (name, value, id, labelText) => {
    const wrap = document.createElement('div');
    wrap.className = 'radio-card';
    const input = document.createElement('input');
    input.type = 'radio';
    input.name = name;
    input.id = id;
    input.value = value;
    input.required = true;
    const label = document.createElement('label');
    label.htmlFor = id;
    label.textContent = labelText;
    wrap.append(input, label);
    return wrap;
  };

  const renderNames = (key) => {
    const spec = ITEMS.find((item) => item.key === key);
    const box = form.querySelector(`[data-names="${key}"]`);
    if (!spec || !box || !spec.names) return;

    const keptText = {};
    const keptShape = {};
    box.querySelectorAll('input[type="text"][data-keep]').forEach((el) => {
      keptText[el.name] = el.value;
    });
    box.querySelectorAll('input[type="radio"]:checked').forEach((el) => {
      keptShape[el.name] = el.value;
    });

    const n = qtyOf(key);
    box.replaceChildren();
    box.hidden = n === 0;
    if (!n) return;

    for (let i = 0; i < n; i += 1) {
      const card = document.createElement('div');
      card.className = 'wp-name-card';

      if (spec.names === 'style') {
        const shapeName = `${key}-shape-${i}`;
        const fieldset = document.createElement('fieldset');
        fieldset.className = 'form-group no-fieldset wp-shape';
        const legend = document.createElement('legend');
        legend.className = 'form-label';
        legend.textContent = n === 1 ? 'Which shape?' : `Cookie ${i + 1}: which shape?`;
        const group = document.createElement('div');
        group.className = 'radio-card-group wp-shape-choices';
        group.append(
          radioChoice(shapeName, 'gingerbread', `wp-${shapeName}-gingerbread`, 'Gingerbread man'),
          radioChoice(shapeName, 'snowman', `wp-${shapeName}-snowman`, 'Snowman')
        );
        const shapeError = document.createElement('p');
        shapeError.className = 'no-field-error';
        shapeError.id = `wp-${shapeName}-error`;
        fieldset.append(legend, group, shapeError);
        group.querySelectorAll('input').forEach((input) => {
          input.setAttribute('aria-describedby', shapeError.id);
        });

        const nameGroup = field(`What name will go on the cookie?`, Object.assign(document.createElement('input'), {
          className: 'form-input',
          type: 'text',
          id: `wp-${key}-name-${i}`,
          name: `${key}-name-${i}`,
          required: true,
          maxLength: 40,
          autocomplete: 'off',
          placeholder: 'Name on the cookie'
        }));
        nameGroup.querySelector('input').dataset.keep = '1';
        nameGroup.hidden = true;
        if (keptText[`${key}-name-${i}`]) nameGroup.querySelector('input').value = keptText[`${key}-name-${i}`];

        const showName = (focus) => {
          const chosen = fieldset.querySelector('input:checked');
          nameGroup.hidden = !chosen;
          if (chosen) shapeError.textContent = '';
          if (chosen && focus) nameGroup.querySelector('input').focus();
        };
        fieldset.addEventListener('change', () => showName(true));
        if (keptShape[shapeName]) {
          const prior = fieldset.querySelector(`input[value="${keptShape[shapeName]}"]`);
          if (prior) prior.checked = true;
          showName(false);
        }

        card.append(fieldset, nameGroup);
      } else {
        const input = document.createElement('input');
        input.className = 'form-input';
        input.type = 'text';
        input.id = `wp-${key}-name-${i}`;
        input.name = `${key}-name-${i}`;
        input.required = true;
        input.maxLength = 40;
        input.autocomplete = 'off';
        input.dataset.keep = '1';
        input.placeholder = 'Name on the snowman plaque';
        if (keptText[input.name]) input.value = keptText[input.name];
        const nameLabel = n === 1 ? 'Name on the snowman' : `Duo ${i + 1} name`;
        card.append(field(nameLabel, input));
      }

      box.append(card);
    }
  };

  const renderSummary = () => {
    const lines = ITEMS.filter((item) => qtyOf(item.key) > 0);
    const total = lines.reduce((sum, item) => sum + qtyOf(item.key) * item.price, 0);
    summaryLines.replaceChildren();
    if (!lines.length) {
      const empty = document.createElement('li');
      empty.className = 'no-summary-empty';
      empty.textContent = 'No items yet.';
      summaryLines.append(empty);
    } else {
      lines.forEach((item) => {
        const li = document.createElement('li');
        const label = document.createElement('span');
        const qty = qtyOf(item.key);
        label.textContent = `${item.name} × ${qty}`;
        const amount = document.createElement('span');
        amount.textContent = money(qty * item.price);
        li.append(label, amount);
        summaryLines.append(li);
      });
    }
    summaryTotal.textContent = money(total);
    if (payBtn && !submitting) {
      payBtn.textContent = `Pay ${money(total)}`;
      payBtn.disabled = total === 0 || !cardReady;
    }
  };

  const setQty = (key, next) => {
    const n = Math.max(0, Math.min(MAX_QTY, next));
    const el = form.querySelector(`[data-qty-for="${key}"]`);
    if (!el) return;
    el.textContent = String(n);
    const row = form.querySelector(`.no-item[data-key="${key}"]`);
    if (row) row.classList.toggle('is-selected', n > 0);
    const dec = form.querySelector(`[data-dec="${key}"]`);
    const inc = form.querySelector(`[data-inc="${key}"]`);
    if (dec) dec.disabled = n === 0;
    if (inc) inc.disabled = n === MAX_QTY;
    renderNames(key);
    renderSummary();
    const itemsError = document.getElementById('wp-items-error');
    if (itemsError) itemsError.textContent = '';
  };

  const clearInvalid = (el) => {
    el.removeAttribute('aria-invalid');
    const described = el.getAttribute('aria-describedby');
    const error = described ? document.getElementById(described) : null;
    if (error) error.textContent = '';
  };

  const markInvalid = (el, message) => {
    el.setAttribute('aria-invalid', 'true');
    const described = el.getAttribute('aria-describedby');
    const error = described ? document.getElementById(described) : null;
    if (error) error.textContent = message;
  };

  const validate = () => {
    let first = null;
    const fail = (el, message) => {
      markInvalid(el, message);
      if (!first) first = el;
    };

    const total = ITEMS.reduce((sum, item) => sum + qtyOf(item.key), 0);
    const itemsError = document.getElementById('wp-items-error');
    if (itemsError) itemsError.textContent = '';
    if (!total) {
      if (itemsError) itemsError.textContent = 'Choose at least one cookie.';
      first = form.querySelector('[data-inc]');
    }

    form.querySelectorAll('[data-names] fieldset').forEach((fieldset) => {
      const radios = [...fieldset.querySelectorAll('input[type="radio"]')];
      radios.forEach((el) => clearInvalid(el));
      if (!radios.some((el) => el.checked)) fail(radios[0], 'Choose a gingerbread man or a snowman.');
    });

    form.querySelectorAll('[data-names] input[type="text"]').forEach((el) => {
      if (el.closest('[hidden]')) return;
      clearInvalid(el);
      if (!el.value.trim()) fail(el, 'Enter the name for this cookie.');
    });

    ['wp_first', 'wp_last', 'wp_email', 'wp_phone'].forEach((id) => {
      const el = document.getElementById(id);
      clearInvalid(el);
      if (!el.value.trim()) fail(el, 'This field is required.');
      else if (id === 'wp_email' && !el.checkValidity()) fail(el, 'Enter a valid email.');
      else if (id === 'wp_phone' && el.value.replace(/\D/g, '').length < 10) fail(el, 'Enter a 10-digit phone number.');
    });

    const pickup = form.querySelector('input[name="pickup"]:checked');
    const pickupError = document.getElementById('wp-pickup-error');
    if (pickupError) pickupError.textContent = '';
    form.querySelectorAll('input[name="pickup"]').forEach((el) => el.removeAttribute('aria-invalid'));
    if (!pickup) {
      if (pickupError) pickupError.textContent = 'Choose a pickup window.';
      const firstRadio = form.querySelector('input[name="pickup"]');
      if (firstRadio) {
        firstRadio.setAttribute('aria-invalid', 'true');
        if (!first) first = firstRadio;
      }
    }

    const captchaError = document.getElementById('wp-captcha-error');
    if (captchaError) captchaError.textContent = '';
    if (captcha.siteKey && !captcha.token) {
      if (captchaError) captchaError.textContent = 'Please complete the “I am human” check.';
      const wrap = document.getElementById('wp-captcha-wrap');
      if (!first) first = wrap;
    }

    if (first) {
      first.focus();
      return false;
    }
    return true;
  };

  const bindForm = () => {
    if (!form) return;
    form.querySelectorAll('[data-inc]').forEach((btn) => {
      btn.addEventListener('click', () => setQty(btn.dataset.inc, qtyOf(btn.dataset.inc) + 1));
    });
    form.querySelectorAll('[data-dec]').forEach((btn) => {
      btn.addEventListener('click', () => setQty(btn.dataset.dec, qtyOf(btn.dataset.dec) - 1));
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      pay();
    });
    ITEMS.forEach((item) => setQty(item.key, 0));
  };

  const apiBase = () => new URL('../bachata-bakery-bookings/', window.location.href).href.replace(/\/$/, '');

  const showStatus = (message, isError) => {
    formStatus.textContent = message || '';
    formStatus.classList.toggle('is-error', !!isError);
  };

  const orderPayload = () => {
    const singles = [];
    for (let i = 0; i < qtyOf('single'); i += 1) {
      const shape = form.querySelector(`input[name="single-shape-${i}"]:checked`);
      const name = form.querySelector(`#wp-single-name-${i}`);
      singles.push({ shape: shape ? shape.value : '', name: name ? name.value.trim() : '' });
    }
    const duos = [];
    for (let i = 0; i < qtyOf('duo'); i += 1) {
      const name = form.querySelector(`#wp-duo-name-${i}`);
      duos.push({ name: name ? name.value.trim() : '' });
    }
    return { singles, duos, mini: qtyOf('mini') };
  };

  const loadCaptcha = (siteKey) => {
    captcha.siteKey = siteKey;
    const wrap = document.getElementById('wp-captcha-wrap');
    if (wrap) wrap.hidden = false;
    window.wpCaptchaReady = () => {
      captcha.widgetId = window.hcaptcha.render('wp-captcha-container', {
        sitekey: siteKey,
        callback: (token) => {
          captcha.token = token;
          const error = document.getElementById('wp-captcha-error');
          if (error) error.textContent = '';
        },
        'expired-callback': () => { captcha.token = null; },
        'error-callback': () => { captcha.token = null; }
      });
    };
    const script = document.createElement('script');
    script.src = 'https://js.hcaptcha.com/1/api.js?render=explicit&onload=wpCaptchaReady&recaptchacompat=off';
    script.async = true;
    script.onerror = () => {
      const error = document.getElementById('wp-captcha-error');
      if (error) error.textContent = 'The “I am human” check couldn’t load. Please disable ad blockers for this page and refresh.';
    };
    document.head.appendChild(script);
  };

  const resetCaptcha = () => {
    captcha.token = null;
    if (window.hcaptcha && captcha.widgetId !== null) window.hcaptcha.reset(captcha.widgetId);
  };

  const loadSquare = (env) => new Promise((resolve, reject) => {
    if (window.Square) {
      resolve();
      return;
    }
    const script = document.createElement('script');
    script.src = env === 'production'
      ? 'https://web.squarecdn.com/v1/square.js'
      : 'https://sandbox.web.squarecdn.com/v1/square.js';
    script.onload = () => resolve();
    script.onerror = () => reject(new Error('Could not load Square'));
    document.head.appendChild(script);
  });

  const initPayments = async () => {
    let config;
    try {
      const res = await fetch(`${apiBase()}/api/config.php`, { headers: { Accept: 'application/json' } });
      if (!res.ok) throw new Error('config');
      config = await res.json();
    } catch (err) {
      if (cardSlot) cardSlot.textContent = 'Payment form unavailable. Please refresh the page.';
      return;
    }

    if (config.app_env !== 'production') {
      const banner = document.createElement('p');
      banner.className = 'no-status is-error';
      banner.textContent = 'Sandbox mode. Cards are not charged for real.';
      form.prepend(banner);
    }
    if (config.hcaptcha_site_key) loadCaptcha(config.hcaptcha_site_key);

    try {
      await loadSquare(config.app_env);
      payments = window.Square.payments(config.square_app_id, config.square_location_id);
      card = await payments.card({
        style: {
          '.input-container': { borderColor: '#D5BFA4', borderRadius: '8px' },
          '.input-container.is-focus': { borderColor: '#6A0513' },
          '.input-container.is-error': { borderColor: '#B3261E' },
          '.message-text': { color: '#5A3A2E' },
          '.message-icon': { color: '#6A0513' },
          input: { backgroundColor: '#FEF7E7', color: '#1F0D08' }
        }
      });
      cardSlot.textContent = '';
      await card.attach('#wp-card');
      cardReady = true;
      renderSummary();
    } catch (err) {
      cardReady = false;
      if (cardSlot) cardSlot.textContent = 'Payment form unavailable. Please refresh the page.';
    }
  };

  const showConfirmation = (data) => {
    const box = document.getElementById('wp-confirmation');
    document.getElementById('wp-confirm-name').textContent = document.getElementById('wp_first').value.trim();
    document.getElementById('wp-confirm-ref').textContent = data.reference_id;
    document.getElementById('wp-confirm-email').textContent = document.getElementById('wp_email').value.trim();
    document.getElementById('wp-confirm-total').textContent = money(data.total_cents);
    document.getElementById('wp-confirm-pickup').textContent = `${data.pickup.label} — ${data.pickup.date_label}, ${data.pickup.time_label}`;
    const list = document.getElementById('wp-confirm-lines');
    list.replaceChildren();
    (data.items || []).forEach((line) => {
      const li = document.createElement('li');
      const label = document.createElement('span');
      label.textContent = `${line.qty} × ${line.name}`;
      const amount = document.createElement('span');
      amount.textContent = money(line.line_cents);
      li.append(label, amount);
      list.append(li);
    });
    const receipt = document.getElementById('wp-confirm-receipt');
    if (data.receipt_url) {
      receipt.href = data.receipt_url;
      receipt.hidden = false;
    } else {
      receipt.hidden = true;
    }
    form.hidden = true;
    box.hidden = false;
    if (window.ScrollSmoother && window.ScrollSmoother.get()) {
      window.ScrollSmoother.get().scrollTo(box, true, 'top 120px');
    }
    box.focus();
  };

  const pay = async () => {
    if (submitting) return;
    showStatus('');
    if (!validate()) return;
    if (!card) {
      showStatus('Payment form is still loading. Please wait and try again.', true);
      return;
    }

    submitting = true;
    form.setAttribute('aria-busy', 'true');
    payBtn.disabled = true;
    payBtn.textContent = 'Processing…';
    let sent = false;
    try {
      const tokenResult = await card.tokenize();
      if (tokenResult.status !== 'OK') {
        const message = (tokenResult.errors || []).map((entry) => entry.message).join(' ');
        if (tokenResult.status !== 'Cancel') showStatus(message || 'Please check your card details and try again.', true);
        return;
      }
      const payload = orderPayload();
      const price = (key) => ITEMS.find((item) => item.key === key).price;
      const total = payload.singles.length * price('single') + payload.duos.length * price('duo') + payload.mini * price('mini');
      showStatus('Placing your order…');
      sent = true;
      const res = await fetch(`${apiBase()}/api/winter-checkout.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          token: tokenResult.token,
          idempotency_key: crypto.randomUUID(),
          captcha_token: captcha.token,
          contact: {
            first: document.getElementById('wp_first').value.trim(),
            last: document.getElementById('wp_last').value.trim(),
            email: document.getElementById('wp_email').value.trim(),
            phone: document.getElementById('wp_phone').value.trim()
          },
          pickup: form.querySelector('input[name="pickup"]:checked').value,
          singles: payload.singles,
          duos: payload.duos,
          mini: payload.mini,
          amount_cents: total
        })
      });
      const data = await res.json().catch(() => ({}));
      if (data.success) {
        showConfirmation(data);
        return;
      }
      showStatus(data.message || 'Something went wrong. You have not been charged.', true);
    } catch (err) {
      showStatus('We couldn’t reach the payment server. You have not been charged — please try again.', true);
    } finally {
      submitting = false;
      form.removeAttribute('aria-busy');
      const confirmed = document.getElementById('wp-confirmation') && !document.getElementById('wp-confirmation').hidden;
      if (!confirmed) {
        renderSummary();
        if (sent) resetCaptcha();
      }
    }
  };

  const previewThanks = () => {
    const host = window.location.hostname;
    const local = host === '127.0.0.1' || host === 'localhost';
    if (!local || new URLSearchParams(window.location.search).get('preview') !== 'thanks') return;
    document.getElementById('wp_first').value = 'Ana';
    document.getElementById('wp_email').value = 'ana@example.com';
    showConfirmation({
      reference_id: 'WP-20261130-4F2A',
      total_cents: 2900,
      receipt_url: 'https://squareup.com/receipt/preview',
      pickup: {
        label: 'Middletown, DE',
        date_label: 'Saturday, December 19',
        time_label: '9:00 AM – 11:00 AM'
      },
      items: [
        { qty: 1, name: 'Single — Snowman — Luis', line_cents: 700 },
        { qty: 1, name: 'Duo — Ana', line_cents: 1200 },
        { qty: 1, name: 'Mini cookie set', line_cents: 1000 }
      ]
    });
  };

  const orderingClosed = document.getElementById('order')?.dataset.presaleState === 'closed';
  if (!orderingClosed) {
    if (status) status.textContent = 'Preorders open now · Order by December 15';
    bindForm();
    initPayments();
    previewThanks();
  }

  document.querySelectorAll('[data-wp-item]').forEach((link) => {
    link.addEventListener('click', () => {
      if (!form || orderingClosed) return;
      const item = ITEMS.find((entry) => entry.card === link.dataset.wpItem);
      if (!item) return;
      if (qtyOf(item.key) === 0) setQty(item.key, 1);
      const row = form.querySelector(`.no-item[data-key="${item.key}"]`);
      if (row) window.setTimeout(() => row.scrollIntoView({ block: 'center' }), 0);
    });
  });

  const shareBtn = document.getElementById('wp-share-btn');
  if (shareBtn) {
    const url = shareBtn.dataset.shareUrl || window.location.href;
    shareBtn.addEventListener('click', () => {
      const label = shareBtn.textContent;
      const done = () => {
        shareBtn.textContent = 'Link copied';
        window.setTimeout(() => { shareBtn.textContent = label; }, 2000);
      };
      if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(url).then(done).catch(() => window.prompt('Copy this presale link:', url));
      } else {
        window.prompt('Copy this presale link:', url);
      }
    });
  }
})();
