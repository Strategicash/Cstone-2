/**
 * FitX lightweight live polling helper.
 *
 * Any element marked with data-live="unique-key" is refreshed from the same
 * page URL every few seconds. Only the marked container's inner HTML is
 * replaced, so filters, search boxes, forms, modals, and page layout stay
 * untouched. Polling is automatically paused while the browser tab is hidden,
 * while a dialog is open, while the user is typing/selecting in a form
 * control, while a non-GET form has unsaved changes, and briefly after any
 * scroll/interaction.
 *
 * Optional attributes:
 *   data-live-mode="text"      compare/update textContent only
 *   data-live-scroll="bottom" auto-stick to bottom when already near bottom
 *   data-live-pause            interaction with this element pauses polling
 */
(function () {
  'use strict';

  if (window.FitXLive && window.FitXLive.__loaded) {
    return;
  }

  var VERSION = '1.0.0';
  var DEFAULT_INTERVAL = 4000;
  var MIN_INTERVAL = 3000;
  var MAX_INTERVAL = 5000;
  var ACTIVITY_GRACE = 6000;
  var SCROLL_GRACE = 2000;
  var FETCH_TIMEOUT = 20000;
  var BOTTOM_THRESHOLD = 56;

  var lastActivity = 0;
  var lastScroll = 0;
  var timer = null;
  var inFlight = null;
  var paused = false;
  var started = false;

  function now() {
    return Date.now();
  }

  function normalizeText(value) {
    return String(value == null ? '' : value).replace(/\s+/g, ' ').trim();
  }

  function hashString(value) {
    var hash = 5381;
    for (var i = 0; i < value.length; i++) {
      hash = ((hash << 5) + hash + value.charCodeAt(i)) | 0;
    }
    return String(hash);
  }

  function isVisible(el) {
    if (!el) {
      return false;
    }
    var style = window.getComputedStyle(el);
    return style.display !== 'none' && style.visibility !== 'hidden' && style.opacity !== '0';
  }

  function hasOpenDialog() {
    var selectors = [
      'dialog[open]',
      '[role="dialog"][aria-modal="true"]',
      '[aria-modal="true"]',
      '.modal.show',
      '.modal.open',
      '.modal.active',
      '.overlay.show',
      '.overlay.open',
      '.modal-backdrop.show',
      '.modal[style*="display: block"]',
      '.modal[style*="display:block"]',
      '.modal[style*="display: flex"]',
      '.modal[style*="display:flex"]',
      '.overlay[style*="display: block"]',
      '.overlay[style*="display:block"]',
      '.overlay[style*="display: flex"]',
      '.overlay[style*="display:flex"]'
    ];
    var nodes = document.querySelectorAll(selectors.join(','));
    for (var i = 0; i < nodes.length; i++) {
      if (!nodes[i].hidden && isVisible(nodes[i])) {
        return true;
      }
    }
    return false;
  }

  function isFormControl(el) {
    if (!el || !el.tagName) {
      return false;
    }
    var tag = el.tagName.toLowerCase();
    if (tag === 'input' && String(el.type).toLowerCase() === 'hidden') {
      return false;
    }
    return tag === 'input' || tag === 'select' || tag === 'textarea' || el.isContentEditable === true;
  }

  function hasDirtyForm() {
    var forms = document.getElementsByTagName('form');
    for (var i = 0; i < forms.length; i++) {
      var form = forms[i];
      if (form.hasAttribute('data-live-ignore-dirty')) {
        continue;
      }
      var method = String(form.getAttribute('method') || 'get').toLowerCase();
      if (method === 'get') {
        continue;
      }
      var elements = form.elements;
      for (var j = 0; j < elements.length; j++) {
        var el = elements[j];
        if (!el.name || el.disabled) {
          continue;
        }
        if (String(el.type).toLowerCase() === 'hidden') {
          continue;
        }
        if (el.type === 'checkbox' || el.type === 'radio') {
          if (el.checked !== el.defaultChecked) {
            return true;
          }
        } else if (el.tagName === 'SELECT') {
          for (var k = 0; k < el.options.length; k++) {
            if (el.options[k].selected !== el.options[k].defaultSelected) {
              return true;
            }
          }
        } else if (el.value !== el.defaultValue) {
          return true;
        }
      }
    }
    return false;
  }

  function shouldPause() {
    if (document.hidden || paused) {
      return true;
    }
    if (hasOpenDialog()) {
      return true;
    }
    if (now() - lastActivity < ACTIVITY_GRACE) {
      return true;
    }
    if (now() - lastScroll < SCROLL_GRACE) {
      return true;
    }
    if (isFormControl(document.activeElement)) {
      return true;
    }
    if (hasDirtyForm()) {
      return true;
    }
    return false;
  }

  function markActivity(event) {
    var target = event.target;
    if (!target || !target.closest) {
      return;
    }
    if (target.closest('input, select, textarea, button, [contenteditable], form, .tabs, .pagination, .overlay, .modal, [role="dialog"], [data-live-pause]')) {
      lastActivity = now();
    }
  }

  function markScroll() {
    lastScroll = now();
  }

  function collectByKey(root) {
    var map = {};
    var nodes = root.querySelectorAll('[data-live]');
    for (var i = 0; i < nodes.length; i++) {
      var el = nodes[i];
      var key = el.getAttribute('data-live');
      if (!key) {
        continue;
      }
      var nested = false;
      for (var parent = el.parentElement; parent; parent = parent.parentElement) {
        if (parent.hasAttribute && parent.hasAttribute('data-live')) {
          nested = true;
          break;
        }
      }
      if (nested) {
        continue;
      }
      if (!map[key]) {
        map[key] = [];
      }
      map[key].push(el);
    }
    return map;
  }

  function fingerprint(el, mode) {
    if (mode === 'text') {
      return hashString(normalizeText(el.textContent));
    }
    var clone = el.cloneNode(true);
    var controls = clone.querySelectorAll('input, textarea, select');
    for (var i = 0; i < controls.length; i++) {
      controls[i].removeAttribute('value');
      controls[i].removeAttribute('checked');
      controls[i].removeAttribute('selected');
    }
    var scripts = clone.querySelectorAll('script, noscript');
    for (var j = 0; j < scripts.length; j++) {
      if (scripts[j].parentNode) {
        scripts[j].parentNode.removeChild(scripts[j]);
      }
    }
    return hashString(clone.innerHTML);
  }

  function isNearBottom(el) {
    return (el.scrollHeight - el.scrollTop - el.clientHeight) < BOTTOM_THRESHOLD;
  }

  function applySnapshot(html, startX, startY) {
    if (!html || shouldPause()) {
      return;
    }
    if (Math.abs(window.scrollY - startY) > 8) {
      return;
    }

    var currentMap = collectByKey(document);
    var nextMap = collectByKey(new DOMParser().parseFromString(html, 'text/html'));
    var keys = Object.keys(currentMap);
    var changed = false;

    for (var i = 0; i < keys.length; i++) {
      var key = keys[i];
      var currentNodes = currentMap[key];
      var nextNodes = nextMap[key] || [];
      var count = Math.min(currentNodes.length, nextNodes.length);

      for (var j = 0; j < count; j++) {
        var el = currentNodes[j];
        var nextEl = nextNodes[j];
        if (!el.isConnected && el.parentNode === null) {
          continue;
        }
        if (el.contains(document.activeElement) && document.activeElement !== document.body) {
          continue;
        }

        var mode = el.getAttribute('data-live-mode') === 'text' ? 'text' : 'html';
        if (fingerprint(el, mode) === fingerprint(nextEl, mode)) {
          continue;
        }

        var wasNearBottom = isNearBottom(el);
        var previousTop = el.scrollTop;
        var previousLeft = el.scrollLeft;

        if (mode === 'text') {
          el.textContent = nextEl.textContent;
        } else {
          el.innerHTML = nextEl.innerHTML;
        }

        if (el.getAttribute('data-live-scroll') === 'bottom' && wasNearBottom) {
          el.scrollTop = el.scrollHeight;
        } else {
          el.scrollTop = previousTop;
          el.scrollLeft = previousLeft;
        }

        changed = true;
        document.dispatchEvent(new CustomEvent('fitx:live-updated', {
          detail: { key: key, element: el, page: pageId() },
          bubbles: true
        }));
      }
    }

    if (changed && Math.abs(window.scrollY - startY) > 8) {
      window.scrollTo(startX, startY);
    }
  }

  function pageId() {
    var parts = window.location.pathname.split('/').filter(Boolean);
    var base = parts.length ? parts[parts.length - 1] : '';
    var parent = parts.length > 1 ? parts[parts.length - 2] : '';
    return parent === 'staff' ? 'staff/' + base : base;
  }

  function poll() {
    if (inFlight || shouldPause()) {
      return;
    }
    if (!document.querySelector('[data-live]')) {
      return;
    }

    var startX = window.scrollX;
    var startY = window.scrollY;
    var controller = null;
    var timeout = null;

    try {
      controller = new AbortController();
    } catch (e) {
      controller = null;
    }

    if (controller) {
      timeout = window.setTimeout(function () {
        try {
          controller.abort();
        } catch (e) {}
      }, FETCH_TIMEOUT);
    }

    var options = {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'X-FitX-Live-Poll': '1',
        'X-Requested-With': 'XMLHttpRequest'
      }
    };
    if (controller) {
      options.signal = controller.signal;
    }

    inFlight = window.fetch(window.location.pathname + window.location.search, options)
      .then(function (response) {
        if (!response || !response.ok || response.redirected) {
          return '';
        }
        var contentType = response.headers.get('content-type') || '';
        if (contentType && contentType.indexOf('text/html') === -1 && contentType.indexOf('text/plain') === -1) {
          return '';
        }
        return response.text();
      })
      .then(function (html) {
        if (timeout) {
          window.clearTimeout(timeout);
        }
        applySnapshot(html, startX, startY);
      })
      .catch(function () {
        if (timeout) {
          window.clearTimeout(timeout);
        }
      })
      .then(function () {
        inFlight = null;
      });
  }

  function intervalValue() {
    var value = Number(window.FITX_LIVE_INTERVAL || 0);
    if (!value) {
      value = Number(document.documentElement.getAttribute('data-live-interval') || 0);
    }
    if (!value) {
      value = DEFAULT_INTERVAL;
    }
    return Math.max(MIN_INTERVAL, Math.min(MAX_INTERVAL, value));
  }

  function schedule() {
    if (timer) {
      window.clearTimeout(timer);
    }
    var jitter = Math.floor(Math.random() * 700) - 350;
    var delay = Math.max(MIN_INTERVAL, intervalValue() + jitter);
    timer = window.setTimeout(function () {
      poll();
      schedule();
    }, delay);
  }

  function start() {
    if (started) {
      return;
    }
    started = true;
    if (!document.querySelector('[data-live]')) {
      return;
    }
    document.addEventListener('input', markActivity, true);
    document.addEventListener('change', markActivity, true);
    document.addEventListener('keydown', markActivity, true);
    document.addEventListener('pointerdown', markActivity, true);
    document.addEventListener('focusin', markActivity, true);
    document.addEventListener('scroll', markScroll, true);
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) {
        window.setTimeout(poll, 600);
      }
    });
    schedule();
  }

  window.FitXLive = {
    __loaded: true,
    version: VERSION,
    pause: function () {
      paused = true;
    },
    resume: function () {
      paused = false;
      window.setTimeout(poll, 300);
    },
    refresh: poll,
    setInterval: function (ms) {
      window.FITX_LIVE_INTERVAL = Number(ms) || DEFAULT_INTERVAL;
      schedule();
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
