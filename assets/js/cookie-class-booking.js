/**
 * Bachata Bakery — native cookie-class booking (Square)
 *
 * Talks to bachata-bakery-bookings/api:
 *   GET  classes.php
 *   GET  config.php
 *   POST class-checkout.php
 *
 * Optional: window.BACHATA_API_BASE
 */
(function () {
  'use strict';

  var PHONE_DIGITS = /^1?\d{10}$/;
  var EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

  var state = {
    classes: [],
    selectedId: null,
    seats: {},
    addons: {},
    payments: null,
    card: null,
    paymentRequest: null,
    ach: null,
    walletsReady: false,
    submitting: false,
    captcha: { siteKey: '', widgetId: null, token: null },
    config: null,
  };

  function $(id) {
    return document.getElementById(id);
  }

  function apiBase() {
    if (typeof window.BACHATA_API_BASE === 'string' && window.BACHATA_API_BASE) {
      return window.BACHATA_API_BASE.replace(/\/$/, '');
    }
    var match = (window.location.pathname || '/').match(/^(\/bachata-bakery(?=\/|$))/);
    return (match ? match[1] : '') + '/bachata-bakery-bookings';
  }

  function dollars(cents) {
    return '$' + (cents / 100).toFixed(2);
  }

  function uuid() {
    if (window.crypto && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    var b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    var h = Array.prototype.map.call(b, function (x) { return (x + 0x100).toString(16).slice(1); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }

  async function getJson(path) {
    var res = await fetch(apiBase() + path, { cache: 'no-store', credentials: 'same-origin' });
    if (!res.ok) throw new Error(path + ' → HTTP ' + res.status);
    return res.json();
  }

  function selectedClass() {
    return state.classes.find(function (c) { return c.id === state.selectedId; }) || null;
  }

  function seatsTotal() {
    var n = 0;
    Object.keys(state.seats).forEach(function (k) { n += state.seats[k] || 0; });
    return n;
  }

  function totalCents() {
    var cls = selectedClass();
    if (!cls) return 0;
    var total = 0;
    (cls.tiers || []).forEach(function (t) {
      total += (state.seats[t.code] || 0) * t.price_cents;
    });
    (cls.addons || []).forEach(function (a) {
      total += (state.addons[a.code] || 0) * a.price_cents;
    });
    return total;
  }

  function renderClassPicker() {
    var wrap = $('cc-class-options');
    wrap.textContent = '';
    var groups = [];
    var byVenue = {};
    state.classes.forEach(function (c) {
      var venue = c.venue || 'Location';
      if (!byVenue[venue]) {
        byVenue[venue] = [];
        groups.push(venue);
      }
      byVenue[venue].push(c);
    });
    groups.forEach(function (venue) {
      var set = document.createElement('fieldset');
      set.className = 'cc-venue';
      var legend = document.createElement('legend');
      legend.textContent = venue;
      set.appendChild(legend);
      byVenue[venue].forEach(function (c) {
        set.appendChild(classOption(c));
      });
      wrap.appendChild(set);
    });
  }

  function classOption(c) {
      var item = document.createElement('div');
      item.className = 'radio-card';
      var input = document.createElement('input');
      input.type = 'radio';
      input.name = 'cc_class';
      input.id = 'cc-class-' + c.id;
      input.value = String(c.id);
      input.disabled = c.status !== 'open';
      if (c.id === state.selectedId) input.checked = true;
      input.addEventListener('change', function () {
        state.selectedId = c.id;
        state.seats = {};
        state.addons = {};
        (c.tiers || []).forEach(function (t) { state.seats[t.code] = 0; });
        (c.addons || []).forEach(function (a) { state.addons[a.code] = 0; });
        renderTickets();
        renderSummary();
      });
      var label = document.createElement('label');
      label.setAttribute('for', input.id);
      label.innerHTML = '<strong>' + escapeHtml(c.title) + '</strong> — '
        + escapeHtml(c.date_label) + ' · ' + escapeHtml(c.time_label)
        + (c.status === 'sold_out' ? ' · Sold out' : '');
      item.appendChild(input);
      item.appendChild(label);
      return item;
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (ch) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
    });
  }

  function stepper(code, label, price, qty, max, onChange) {
    var row = document.createElement('div');
    row.className = 'cc-stepper-row';
    row.innerHTML = '<div class="cc-stepper-meta"><strong>' + escapeHtml(label) + '</strong>'
      + '<span class="muted">' + dollars(price) + '</span></div>';
    var controls = document.createElement('div');
    controls.className = 'cc-stepper-controls';
    var minus = document.createElement('button');
    minus.type = 'button';
    minus.className = 'btn btn-line';
    minus.textContent = '−';
    minus.setAttribute('aria-label', 'Decrease ' + label);
    var count = document.createElement('span');
    count.textContent = String(qty);
    count.setAttribute('aria-live', 'polite');
    var plus = document.createElement('button');
    plus.type = 'button';
    plus.className = 'btn btn-line';
    plus.textContent = '+';
    plus.setAttribute('aria-label', 'Increase ' + label);
    minus.addEventListener('click', function () { onChange(Math.max(0, qty - 1)); });
    plus.addEventListener('click', function () { onChange(Math.min(max, qty + 1)); });
    plus.disabled = qty >= max;
    minus.disabled = qty <= 0;
    controls.appendChild(minus);
    controls.appendChild(count);
    controls.appendChild(plus);
    row.appendChild(controls);
    return row;
  }

  function renderTickets() {
    var cls = selectedClass();
    var seatsWrap = $('cc-seats');
    var addonsWrap = $('cc-addons');
    seatsWrap.textContent = '';
    addonsWrap.textContent = '';
    if (!cls) {
      seatsWrap.innerHTML = '<p class="body-md muted">Choose a class first.</p>';
      return;
    }
    var remaining = cls.seats_remaining;
    var used = seatsTotal();
    (cls.tiers || []).forEach(function (t) {
      var qty = state.seats[t.code] || 0;
      var maxForTier = remaining - used + qty;
      seatsWrap.appendChild(stepper(t.code, t.label, t.price_cents, qty, maxForTier, function (next) {
        state.seats[t.code] = next;
        renderTickets();
        renderSummary();
      }));
    });
    if ((cls.addons || []).length) {
      $('cc-addons-section').hidden = false;
      (cls.addons || []).forEach(function (a) {
        var qty = state.addons[a.code] || 0;
        addonsWrap.appendChild(stepper(a.code, a.label, a.price_cents, qty, a.max_qty, function (next) {
          state.addons[a.code] = next;
          renderTickets();
          renderSummary();
        }));
      });
    } else {
      $('cc-addons-section').hidden = true;
    }
  }

  function renderSummary() {
    var lines = $('cc-summary-lines');
    var total = totalCents();
    lines.textContent = '';
    var cls = selectedClass();
    if (!cls || seatsTotal() === 0) {
      lines.innerHTML = '<li class="no-summary-empty">No seats selected yet.</li>';
    } else {
      (cls.tiers || []).forEach(function (t) {
        var qty = state.seats[t.code] || 0;
        if (!qty) return;
        var li = document.createElement('li');
        li.textContent = qty + '× ' + t.label + ' — ' + dollars(qty * t.price_cents);
        lines.appendChild(li);
      });
      (cls.addons || []).forEach(function (a) {
        var qty = state.addons[a.code] || 0;
        if (!qty) return;
        var li = document.createElement('li');
        li.textContent = qty + '× ' + a.label + ' — ' + dollars(qty * a.price_cents);
        lines.appendChild(li);
      });
    }
    $('cc-summary-total').textContent = dollars(total);
    var btn = $('cc-pay-btn');
    btn.disabled = state.submitting || total <= 0 || !state.card;
    btn.textContent = state.submitting ? 'Processing…' : ('Pay ' + dollars(total));
    if (state.paymentRequest && total > 0) {
      try {
        state.paymentRequest.update({ total: { amount: (total / 100).toFixed(2), label: 'Total' } });
      } catch (e) { /* ignore */ }
    }
  }

  function showStatus(msg, isError) {
    var s = $('cc-form-status');
    s.textContent = msg || '';
    s.classList.toggle('is-error', !!isError);
  }

  function setError(el, id, msg) {
    var node = $(id);
    if (node) node.textContent = msg || '';
    if (el) el.setAttribute('aria-invalid', msg ? 'true' : 'false');
  }

  function validate() {
    var firstInvalid = null;
    function fail(el, errId, msg) {
      setError(el, errId, msg);
      if (!firstInvalid && el) firstInvalid = el;
    }
    ['cc_first', 'cc_last', 'cc_email', 'cc_phone'].forEach(function (id) {
      setError($(id), id + '-error', '');
    });
    setError(null, 'cc-seats-error', '');
    setError(null, 'cc-captcha-error', '');
    setError($('cc_agree'), 'cc_agree-error', '');

    if (!selectedClass() || selectedClass().status !== 'open') {
      fail(null, 'cc-seats-error', 'Please choose an open class.');
    }
    if (seatsTotal() < 1) {
      fail(null, 'cc-seats-error', 'Select at least one seat.');
    }

    var first = $('cc_first');
    var last = $('cc_last');
    var email = $('cc_email');
    var phone = $('cc_phone');
    if (!first.value.trim()) fail(first, 'cc_first-error', 'First name is required.');
    if (!last.value.trim()) fail(last, 'cc_last-error', 'Last name is required.');
    if (!EMAIL.test(email.value.trim())) fail(email, 'cc_email-error', 'Enter a valid email.');
    var digits = phone.value.replace(/\D+/g, '');
    if (!PHONE_DIGITS.test(digits)) fail(phone, 'cc_phone-error', 'Enter a 10-digit US phone number.');

    var agree = $('cc_agree');
    if (agree && !agree.checked) fail(agree, 'cc_agree-error', 'Please check I agree before you pay.');

    if (state.captcha.siteKey && !state.captcha.token) {
      fail(null, 'cc-captcha-error', 'Please complete the “I am human” check.');
    }
    return firstInvalid;
  }

  function loadCaptcha(siteKey) {
    if (!siteKey) return;
    state.captcha.siteKey = siteKey;
    $('cc-captcha-wrap').hidden = false;
    window.bbClassCaptchaReady = function () {
      state.captcha.widgetId = window.hcaptcha.render('cc-captcha-container', {
        sitekey: siteKey,
        callback: function (token) {
          state.captcha.token = token;
          setError(null, 'cc-captcha-error', '');
        },
        'expired-callback': function () { state.captcha.token = null; },
        'error-callback': function () { state.captcha.token = null; },
      });
    };
    var s = document.createElement('script');
    s.src = 'https://js.hcaptcha.com/1/api.js?render=explicit&onload=bbClassCaptchaReady&recaptchacompat=off';
    s.async = true;
    document.head.appendChild(s);
  }

  function resetCaptcha() {
    state.captcha.token = null;
    if (window.hcaptcha && state.captcha.widgetId !== null) window.hcaptcha.reset(state.captcha.widgetId);
  }

  function loadSdk(env) {
    return new Promise(function (resolve, reject) {
      if (window.Square) return resolve();
      var s = document.createElement('script');
      s.src = env === 'production'
        ? 'https://web.squarecdn.com/v1/square.js'
        : 'https://sandbox.web.squarecdn.com/v1/square.js';
      s.onload = resolve;
      s.onerror = function () { reject(new Error('Could not load Square')); };
      document.head.appendChild(s);
    });
  }

  async function initSquare(config) {
    await loadSdk(config.app_env);
    state.payments = window.Square.payments(config.square_app_id, config.square_location_id);
    state.card = await state.payments.card({
      style: {
        '.input-container': { borderColor: '#D5BFA4', borderRadius: '0px' },
        '.input-container.is-focus': { borderColor: '#6A0513' },
        input: { backgroundColor: '#FEF7E7', color: '#1F0D08' },
      },
    });
    $('cc-card-container').textContent = '';
    await state.card.attach('#cc-card-container');
    renderSummary();
  }

  async function initWallets() {
    if (state.walletsReady || !state.payments) return;
    state.walletsReady = true;
    var total = Math.max(totalCents(), 100);
    state.paymentRequest = state.payments.paymentRequest({
      countryCode: 'US',
      currencyCode: 'USD',
      total: { amount: (total / 100).toFixed(2), label: 'Total' },
    });
    var shown = 0;
    try {
      var applePay = await state.payments.applePay(state.paymentRequest);
      var appleBtn = $('cc-apple-pay');
      appleBtn.hidden = false;
      appleBtn.addEventListener('click', function (e) {
        e.preventDefault();
        pay(function () { return tokenize(applePay); });
      });
      shown++;
    } catch (e) { /* unavailable */ }
    try {
      var googlePay = await state.payments.googlePay(state.paymentRequest);
      $('cc-google-pay').hidden = false;
      await googlePay.attach('#cc-google-pay', { buttonColor: 'black', buttonSizeMode: 'fill', buttonType: 'long' });
      $('cc-google-pay').addEventListener('click', function (e) {
        e.preventDefault();
        pay(function () { return tokenize(googlePay); });
      });
      shown++;
    } catch (e) {
      $('cc-google-pay').hidden = true;
    }
    try {
      var redirectURL = window.location.origin + window.location.pathname + window.location.search;
      var cashAppPay = await state.payments.cashAppPay(state.paymentRequest, {
        redirectURL: redirectURL,
        referenceId: 'bb-cookie-class',
      });
      $('cc-cash-app-pay').hidden = false;
      await cashAppPay.attach('#cc-cash-app-pay', { shape: 'semiround', width: 'full' });
      cashAppPay.addEventListener('ontokenization', function (event) {
        var detail = event.detail || {};
        var tokenResult = detail.tokenResult || {};
        if (detail.error || tokenResult.status !== 'OK') {
          if (tokenResult.status !== 'Cancel') {
            showStatus('Cash App Pay was cancelled or failed. Please try again.', true);
          }
          return;
        }
        pay(function () { return Promise.resolve(tokenResult.token); });
      });
      shown++;
    } catch (e) {
      $('cc-cash-app-pay').hidden = true;
    }
    try {
      state.ach = await state.payments.ach({ transactionId: uuid() });
      var achBtn = $('cc-ach');
      achBtn.hidden = false;
      state.ach.addEventListener('ontokenization', function (event) {
        var detail = event.detail || {};
        var tokenResult = detail.tokenResult || {};
        if (detail.error || tokenResult.status !== 'OK') {
          if (tokenResult.status !== 'Cancel') {
            showStatus('Bank transfer was cancelled or failed. Please try again.', true);
          }
          return;
        }
        pay(function () { return Promise.resolve(tokenResult.token); });
      });
      achBtn.addEventListener('click', function (e) {
        e.preventDefault();
        startAch();
      });
      shown++;
    } catch (e) {
      $('cc-ach').hidden = true;
    }
    $('cc-wallets').hidden = shown === 0;
  }

  async function startAch() {
    if (state.submitting || !state.ach) return;
    var invalid = validate();
    if (invalid) {
      invalid.focus();
      showStatus('Please fix the highlighted fields.', true);
      return;
    }
    var total = totalCents();
    if (total <= 0) {
      showStatus('Select at least one seat.', true);
      return;
    }
    showStatus('');
    try {
      await state.ach.tokenize({
        intent: 'CHARGE',
        accountHolderName: ($('cc_first').value.trim() + ' ' + $('cc_last').value.trim()).trim(),
        amount: (total / 100).toFixed(2),
        currency: 'USD',
      });
    } catch (err) {
      showStatus('Bank transfer could not start. Please try again.', true);
    }
  }

  async function tokenize(method) {
    var result = await method.tokenize();
    if (result.status === 'OK') return result.token;
    if (result.status !== 'Cancel') {
      showStatus(((result.errors || []).map(function (e) { return e.message; }).join(' ')) || 'Check your payment details.', true);
    }
    return null;
  }

  async function pay(getToken) {
    if (state.submitting) return;
    showStatus('');
    var invalid = validate();
    if (invalid) {
      invalid.focus();
      showStatus('Please fix the highlighted fields.', true);
      return;
    }
    state.submitting = true;
    renderSummary();
    try {
      var token = await getToken();
      if (!token) return;
      showStatus('Booking your seat…');
      var cls = selectedClass();
      var seats = {};
      Object.keys(state.seats).forEach(function (k) {
        if (state.seats[k] > 0) seats[k] = state.seats[k];
      });
      var addons = {};
      Object.keys(state.addons).forEach(function (k) {
        if (state.addons[k] > 0) addons[k] = state.addons[k];
      });
      var body = {
        token: token,
        idempotency_key: uuid(),
        captcha_token: state.captcha.token || '',
        class_id: cls.id,
        contact: {
          first: $('cc_first').value.trim(),
          last: $('cc_last').value.trim(),
          email: $('cc_email').value.trim(),
          phone: $('cc_phone').value.trim(),
        },
        seats: seats,
        addons: addons,
        amount_cents: totalCents(),
        notes: ($('cc_notes') && $('cc_notes').value.trim()) || '',
        agreed: true,
      };
      var res = await fetch(apiBase() + '/api/class-checkout.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(body),
      });
      var data = await res.json();
      if (!data.success) {
        showStatus(data.message || 'Booking failed. Please try again.', true);
        resetCaptcha();
        return;
      }
      showConfirmation(data, body.contact);
    } catch (err) {
      showStatus('Something went wrong. You have not been charged — please try again.', true);
      resetCaptcha();
    } finally {
      state.submitting = false;
      renderSummary();
    }
  }

  function showConfirmation(data, contact) {
    $('cc-booking-form').hidden = true;
    var box = $('cc-confirmation');
    box.hidden = false;
    $('cc-confirm-name').textContent = contact.first;
    $('cc-confirm-ref').textContent = data.reference_id;
    $('cc-confirm-email').textContent = contact.email;
    var pending = data.payment_status === 'pending';
    $('cc-confirm-state').textContent = pending ? 'is reserved' : 'is paid';
    $('cc-confirm-pending').hidden = !pending;
    $('cc-confirm-total-label').textContent = pending ? 'Total' : 'Total paid';
    $('cc-confirm-class').textContent = data.class.title + ' · ' + data.class.date_label + ' · ' + data.class.time_label;
    $('cc-confirm-venue').textContent = data.class.venue;
    $('cc-confirm-total').textContent = dollars(data.total_cents);
    var lines = $('cc-confirm-lines');
    lines.textContent = '';
    (data.items || []).forEach(function (it) {
      var li = document.createElement('li');
      li.textContent = it.qty + '× ' + it.name + ' — ' + dollars(it.line_cents);
      lines.appendChild(li);
    });
    var receipt = $('cc-confirm-receipt');
    if (data.receipt_url) {
      receipt.href = data.receipt_url;
      receipt.hidden = false;
    } else {
      receipt.hidden = true;
    }
    box.focus();
  }

  function preferSlugFromUrl() {
    var params = new URLSearchParams(window.location.search);
    return params.get('class') || '';
  }

  async function boot() {
    try {
      var catalog = await getJson('/api/classes.php');
      state.classes = catalog.classes || [];
      if (!state.classes.length) {
        $('cc-empty').hidden = false;
        $('cc-booking-form').hidden = true;
        return;
      }
      var slug = preferSlugFromUrl();
      var preferred = state.classes.find(function (c) { return c.slug === slug && c.status === 'open'; })
        || state.classes.find(function (c) { return c.status === 'open'; });
      if (preferred) {
        state.selectedId = preferred.id;
        (preferred.tiers || []).forEach(function (t) { state.seats[t.code] = 0; });
        (preferred.addons || []).forEach(function (a) { state.addons[a.code] = 0; });
      }
      renderClassPicker();
      renderTickets();
      renderSummary();

      state.config = await getJson('/api/config.php');
      if (state.config.app_env !== 'production') {
        var banner = $('cc-sandbox-banner');
        if (banner) banner.hidden = false;
      }
      loadCaptcha(state.config.hcaptcha_site_key || '');
      await initSquare(state.config);
      await initWallets();
    } catch (err) {
      $('cc-load-error').hidden = false;
      $('cc-load-error').textContent = 'Booking is temporarily unavailable. Please refresh or use Contact in the footer.';
      $('cc-booking-form').hidden = true;
    }
  }

  function start() {
    var form = $('cc-booking-form');
    if (!form) return;
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      pay(function () { return tokenize(state.card); });
    });
    document.querySelectorAll('[data-class-slug]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var slug = btn.getAttribute('data-class-slug');
        var match = state.classes.find(function (c) { return c.slug === slug; });
        if (match && match.status === 'open') {
          state.selectedId = match.id;
          state.seats = {};
          state.addons = {};
          (match.tiers || []).forEach(function (t) { state.seats[t.code] = 0; });
          (match.addons || []).forEach(function (a) { state.addons[a.code] = 0; });
          renderClassPicker();
          renderTickets();
          renderSummary();
        }
      });
    });
    boot();
  }

  // The page injects this file after parse, so DOMContentLoaded has often
  // already fired. Run immediately in that case.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
