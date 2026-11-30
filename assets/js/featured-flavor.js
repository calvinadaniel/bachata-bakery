/**
 * Bachata Bakery — scheduled featured flavor
 *
 * Swaps the "new flavor" name in [data-featured-flavor] elements once SWITCH_AT
 * passes, and the aria-label of [data-featured-flavor-label] elements to the
 * value of that attribute. The static HTML keeps the previous flavor so crawlers
 * and no-JS visitors still see valid copy; bake the new flavor into the HTML
 * after the switch and clear SWITCH_AT.
 *
 * Used on:
 *   - homepage hero copy
 *   - order page marquee banner
 */
(function () {
  'use strict';

  /** Set to null to disable, e.g. new Date('2026-10-04T00:00:00-04:00'). */
  var SWITCH_AT = null;
  var NEXT_FLAVOR = '';

  function apply() {
    document.querySelectorAll('[data-featured-flavor]').forEach(function (el) {
      el.textContent = NEXT_FLAVOR;
    });
    document.querySelectorAll('[data-featured-flavor-label]').forEach(function (el) {
      el.setAttribute('aria-label', el.getAttribute('data-featured-flavor-label'));
    });
  }

  function init() {
    if (!SWITCH_AT) return;
    var wait = SWITCH_AT.getTime() - Date.now();
    if (wait <= 0) {
      apply();
    } else if (wait < 2147483647) {
      setTimeout(apply, wait);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
