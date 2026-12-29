/*
 * DUALIZM — first-party analytics (LogsDash).
 * Maxfiylikka hurmatli: localStorage'da visitor_token, sessionStorage'da session_token.
 * Tashqi tracker yo'q, fingerprinting yo'q, IP brauzerda ko'rilmaydi. Coarse signallar.
 * Bloklamaydigan (defer), high-frequency hodisalar throttle/debounce qilinadi.
 */
(function () {
  'use strict';

  var ENDPOINT = '/analytics/event';
  var CONTEXT_API = '/analytics/campaign-context';
  var VISITOR_KEY = 'dn_visitor';
  var SESSION_KEY = 'dn_session';
  var MEMORY_KEY = 'dn_memory';

  /* ---------- xavfsiz storage ---------- */
  function ls(get, key, val) {
    try { return get ? localStorage.getItem(key) : (localStorage.setItem(key, val), null); } catch (e) { return null; }
  }
  function ss(get, key, val) {
    try { return get ? sessionStorage.getItem(key) : (sessionStorage.setItem(key, val), null); } catch (e) { return null; }
  }

  /* ---------- token: [A-Za-z0-9._-]{12,96} ---------- */
  function newToken() {
    try {
      if (crypto && crypto.randomUUID) return crypto.randomUUID();
    } catch (e) {}
    var s = '';
    var chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    for (var i = 0; i < 32; i++) s += chars[Math.floor(Math.random() * chars.length)];
    return s + '-' + Date.now().toString(36);
  }
  function validToken(t) { return typeof t === 'string' && /^[A-Za-z0-9._-]{12,96}$/.test(t); }

  var visitorToken = ls(true, VISITOR_KEY);
  if (!validToken(visitorToken)) { visitorToken = newToken(); ls(false, VISITOR_KEY, visitorToken); }
  var sessionToken = ss(true, SESSION_KEY);
  var idleLimit = 30 * 60 * 1000;
  var lastActive = Number(ss(true, 'dn_active')) || 0;
  function resetSession() {
    sessionToken = newToken();
    ss(false, SESSION_KEY, sessionToken);
    ss(false, 'dn_session_started', '');
    landing = location.pathname;
    ss(false, 'dn_landing', landing);
    lastActive = Date.now();
    ss(false, 'dn_active', String(lastActive));
  }
  if (!validToken(sessionToken) || Date.now() - lastActive >= idleLimit) resetSession();

  /* ---------- dn_memory (foydalanuvchi tomoni) ---------- */
  function defaultMemory() {
    return { seen_animations: [], seen_dialogs: [], campaign_history: [], last_pages: [], last_visit_at: null, content_preferences: {} };
  }
  function getMemory() {
    try {
      var m = JSON.parse(localStorage.getItem(MEMORY_KEY) || '{}');
      var d = defaultMemory();
      return {
        seen_animations: Array.isArray(m.seen_animations) ? m.seen_animations : d.seen_animations,
        seen_dialogs: Array.isArray(m.seen_dialogs) ? m.seen_dialogs : d.seen_dialogs,
        campaign_history: Array.isArray(m.campaign_history) ? m.campaign_history : d.campaign_history,
        last_pages: Array.isArray(m.last_pages) ? m.last_pages : d.last_pages,
        last_visit_at: m.last_visit_at || d.last_visit_at,
        content_preferences: (m.content_preferences && typeof m.content_preferences === 'object') ? m.content_preferences : d.content_preferences
      };
    } catch (e) { return defaultMemory(); }
  }
  function saveMemory(m) { try { localStorage.setItem(MEMORY_KEY, JSON.stringify(m)); } catch (e) {} }
  function pushUnique(arr, val, max) {
    if (arr.indexOf(val) === -1) arr.push(val);
    if (max && arr.length > max) arr.splice(0, arr.length - max);
    return arr;
  }

  /* ---------- payload sanitatsiya ---------- */
  function clean(v) {
    if (typeof v === 'string') return v.replace(/[<>]/g, '').slice(0, 200);
    if (typeof v === 'number' || typeof v === 'boolean' || v === null) return v;
    return String(v).slice(0, 200);
  }
  function cleanPath(p) {
    p = String(p || '/');
    if (p[0] !== '/' || p.slice(0, 2) === '//') p = '/';
    return p.slice(0, 500);
  }

  /* ---------- kontekst (faqat oq ro'yxat kalitlari) ---------- */
  var params = new URLSearchParams(location.search);
  var landing = ss(true, 'dn_landing');
  if (!landing) { landing = location.pathname; ss(false, 'dn_landing', landing); }

  function buildContext() {
    var ctx = {};
    if (document.referrer) ctx.referrer = clean(document.referrer);
    ctx.landing_page = cleanPath(landing);
    try { ctx.language = clean(navigator.language || ''); } catch (e) {}
    try { ctx.timezone = clean(Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch (e) {}
    ctx.screen_width = Math.max(0, Math.min(10000, window.screen ? screen.width : 0));
    ctx.screen_height = Math.max(0, Math.min(10000, window.screen ? screen.height : 0));
    ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'].forEach(function (k) {
      if (params.get(k)) ctx[k] = clean(params.get(k));
    });
    return ctx;
  }

  var ALLOWED = [
    'page_view', 'session_start', 'session_end', 'scroll_depth', 'click', 'outbound_click',
    'comment_open', 'comment_submit', 'coding_preview_open', 'blog_read', 'gallery_media_open',
    'gallery_like', 'gallery_dislike', 'time_on_page', 'visibility_change',
    'welcome_dialog_seen', 'welcome_dialog_click', 'animation_seen'
  ];

  /* ---------- yuborish ---------- */
  function send(type, opts, beacon) {
    if (ALLOWED.indexOf(type) === -1) return;
    opts = opts || {};
    var payload = {
      visitor_token: visitorToken,
      session_token: sessionToken,
      event_type: type,
      path: cleanPath(location.pathname),
      context: buildContext()
    };
    if (opts.target_type) payload.target_type = String(opts.target_type).slice(0, 60);
    if (opts.target_id !== undefined && opts.target_id !== null && /^\d+$/.test(String(opts.target_id))) {
      payload.target_id = String(opts.target_id);
    }
    if (opts.data && typeof opts.data === 'object') {
      var ed = {}, n = 0;
      for (var k in opts.data) {
        if (!Object.prototype.hasOwnProperty.call(opts.data, k)) continue;
        if (!/^[A-Za-z0-9_.-]{1,40}$/.test(k) || n >= 25) continue;
        ed[k] = clean(opts.data[k]); n++;
      }
      payload.event_data = ed;
    }

    var body = JSON.stringify(payload);
    if (beacon && navigator.sendBeacon) {
      try { if (navigator.sendBeacon(ENDPOINT, new Blob([body], { type: 'application/json' }))) return; } catch (e) {}
    }
    try {
      fetch(ENDPOINT, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: body,
        keepalive: true,
        credentials: 'same-origin'
      }).catch(function () {});
    } catch (e) {}
  }

  /* ---------- public API ---------- */
  window.DN = {
    track: send,
    getMemory: getMemory,
    hasSeenAnimation: function (name) { return getMemory().seen_animations.indexOf(name) !== -1; },
    markAnimationSeen: function (name) {
      var m = getMemory();
      pushUnique(m.seen_animations, name, 20);
      saveMemory(m);
      send('animation_seen', { data: { name: name } });
    }
  };

  /* ---------- sessiya boshlanishi + page_view ---------- */
  (function init() {
    var mem = getMemory();
    pushUnique(mem.last_pages, location.pathname, 10);
    mem.last_visit_at = new Date().toISOString();
    var camp = params.get('utm_campaign');
    if (camp) pushUnique(mem.campaign_history, clean(camp), 20);
    saveMemory(mem);

    if (!ss(true, 'dn_session_started')) {
      ss(false, 'dn_session_started', '1');
      send('session_start');
    }
    send('page_view');
  })();

  /* ---------- vaqt + ko'rinish ---------- */
  // Send only unsent foreground time. Stop counting after 90 seconds without input.
  var tick = Date.now();
  var pendingMs = 0;
  var running = !document.hidden;
  var closed = false;
  function account(now) {
    if (running) pendingMs += Math.max(0, Math.min(now, lastActive + 90000) - tick);
    tick = now;
  }
  function flush() {
    account(Date.now());
    var seconds = Math.floor(pendingMs / 1000);
    if (!seconds) return;
    pendingMs -= seconds * 1000;
    send('time_on_page', { data: { seconds: seconds, delta: true } }, true);
  }
  function activity() {
    if (document.hidden || closed) return;
    var now = Date.now();
    account(now);
    if (now - lastActive >= idleLimit) {
      flush();
      resetSession();
      ss(false, 'dn_session_started', '1');
      send('session_start');
      send('page_view');
    }
    if (now - lastActive >= 1000) ss(false, 'dn_active', String(now));
    lastActive = now;
    running = true;
  }
  activity();
  ['pointerdown','keydown','scroll','touchstart'].forEach(function (name) {
    window.addEventListener(name, activity, { passive: true, capture: true });
  });
  setInterval(function () { if (running) flush(); }, 15000);
  document.addEventListener('visibilitychange', function () {
    if (closed) return;
    if (document.hidden) {
      flush();
      running = false;
    } else activity();
    send('visibility_change', { data: { state: document.hidden ? 'hidden' : 'visible' } }, true);
  });
  window.addEventListener('pagehide', function () {
    if (closed) return;
    flush();
    running = false;
    closed = true;
    send('session_end', {}, true);
  });
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    closed = false;
    sessionToken = ss(true, SESSION_KEY) || sessionToken;
    lastActive = Number(ss(true, 'dn_active')) || lastActive;
    landing = ss(true, 'dn_landing') || location.pathname;
    var prior = sessionToken;
    activity();
    if (prior === sessionToken) send('page_view');
  });

  /* ---------- scroll depth (throttle + milestones) ---------- */
  var milestones = [25, 50, 75, 100];
  var hit = {};
  var ticking = false;
  function onScroll() {
    if (ticking) return;
    ticking = true;
    requestAnimationFrame(function () {
      ticking = false;
      var doc = document.documentElement;
      var full = Math.max(doc.scrollHeight, document.body.scrollHeight);
      if (full <= 0) return;
      var depth = Math.min(100, Math.round(((window.scrollY + window.innerHeight) / full) * 100));
      for (var i = 0; i < milestones.length; i++) {
        var m = milestones[i];
        if (depth >= m && !hit[m]) { hit[m] = true; send('scroll_depth', { data: { depth: m } }); }
      }
    });
  }
  window.addEventListener('scroll', onScroll, { passive: true });

  /* ---------- delegatsiyalangan kliklar ---------- */
  document.addEventListener('click', function (e) {
    var el = e.target && e.target.closest ? e.target.closest('a,button,[data-gallery-open],[data-dn-click]') : null;
    if (!el) return;

    // Gallery media ochildi
    var g = el.closest('[data-gallery-open]');
    if (g) { send('gallery_media_open', { target_type: 'gallery_media', target_id: g.getAttribute('data-gallery-open') }); return; }

    // Comment ochildi (zone topib)
    if (el.matches('[data-add],[data-seeall]')) {
      var zone = el.closest('[data-comments]');
      var t = zone ? { target_type: zone.getAttribute('data-type'), target_id: zone.getAttribute('data-id') } : {};
      lastCommentCtx = t;
      send('comment_open', t);
      return;
    }

    // Outbound link
    if (el.tagName === 'A' && el.href) {
      var sameHost;
      try { sameHost = new URL(el.href, location.href).hostname === location.hostname; } catch (err) { sameHost = true; }
      if (!sameHost && /^https?:/i.test(el.href)) {
        send('outbound_click', { data: { url: el.href } }, true);
        return;
      }
    }

    // Muhim ichki klik (tugma / .btn / belgilangan)
    if (el.matches('.btn,[data-dn-click]') || el.tagName === 'BUTTON') {
      var label = (el.getAttribute('data-dn-click') || el.textContent || el.getAttribute('aria-label') || '').trim();
      if (label) send('click', { data: { label: label } });
    }
  }, true);

  /* ---------- comment submit (dinamik formlar) ---------- */
  var lastCommentCtx = {};
  document.addEventListener('submit', function (e) {
    if (e.target && e.target.classList && e.target.classList.contains('comment-form')) {
      send('comment_submit', lastCommentCtx);
    }
  }, true);

  /* ---------- kontent avto-hodisalari (blog_read / coding_preview_open) ---------- */
  (function contentEvents() {
    var node = document.querySelector('[data-dn-content]');
    if (!node) return;
    var type = node.getAttribute('data-dn-content');
    if (ALLOWED.indexOf(type) === -1) return;
    var opts = {};
    var tt = node.getAttribute('data-dn-target-type');
    var ti = node.getAttribute('data-dn-target-id');
    if (tt) opts.target_type = tt;
    if (ti) opts.target_id = ti;
    send(type, opts);
  })();

  /* ---------- welcome dialog (campaign personalizatsiyasi) ---------- */
  (function welcome() {
    var url = CONTEXT_API + '?visitor_token=' + encodeURIComponent(visitorToken) + '&session_token=' + encodeURIComponent(sessionToken);
    fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res || !res.ok || !res.campaign || !res.campaign.welcome_enabled) return;
        var c = res.campaign;
        var key = 'campaign:' + c.id;
        var mem = getMemory();
        if (c.welcome_show_once && mem.seen_dialogs.indexOf(key) !== -1) return; // bu brauzer ko'rgan
        // A campaign's delay begins after the intro has completely left the DOM.
        return Promise.resolve(window.DNIntro && window.DNIntro.ready).then(function () {
          setTimeout(function () {
            if (c.welcome_show_once && getMemory().seen_dialogs.indexOf(key) !== -1) return;
            showWelcome(c, key);
          }, Math.max(0, Math.min(10000, c.welcome_delay_ms || 600)));
        });
      })
      .catch(function () {});
  })();

  function injectWelcomeStyles() {
    if (document.getElementById('dn-welcome-style')) return;
    var s = document.createElement('style');
    s.id = 'dn-welcome-style';
    s.textContent =
      '.dn-welcome-overlay{position:fixed;inset:0;background:rgba(10,12,20,.55);display:flex;align-items:center;justify-content:center;z-index:9999;padding:20px;animation:dnFade .2s ease}' +
      '.dn-welcome{background:#fff;color:#1f2937;max-width:440px;width:100%;border-radius:16px;padding:26px 24px;box-shadow:0 30px 80px rgba(0,0,0,.35);position:relative;animation:dnPop .25s ease}' +
      '[data-theme="dark"] .dn-welcome{background:#16181f;color:#e5e7eb}' +
      '.dn-welcome h3{margin:0 0 10px;font-size:1.25rem}' +
      '.dn-welcome-body{font-size:.96rem;line-height:1.6}' +
      '.dn-welcome-body img{max-width:100%;border-radius:8px}' +
      '.dn-welcome-actions{margin-top:18px;display:flex;gap:10px;flex-wrap:wrap}' +
      '.dn-welcome-btn{border:0;border-radius:8px;padding:10px 16px;font-weight:700;cursor:pointer;background:#1d4ed8;color:#fff;text-decoration:none;display:inline-block}' +
      '.dn-welcome-close{position:absolute;top:10px;right:12px;border:0;background:transparent;font-size:1.4rem;cursor:pointer;color:inherit;opacity:.6}' +
      '.dn-welcome-close:hover{opacity:1}' +
      '@keyframes dnFade{from{opacity:0}to{opacity:1}}@keyframes dnPop{from{transform:translateY(12px) scale(.98);opacity:0}to{transform:none;opacity:1}}';
    document.head.appendChild(s);
  }

  function showWelcome(c, key) {
    if (document.getElementById('ds-loader') || document.documentElement.hasAttribute('data-intro-pending') ||
        document.querySelector('dialog[open], .dn-welcome-overlay')) {
      setTimeout(function () { showWelcome(c, key); }, 200);
      return;
    }
    if (c.welcome_show_once && getMemory().seen_dialogs.indexOf(key) !== -1) return;
    injectWelcomeStyles();
    var overlay = document.createElement('div');
    overlay.className = 'dn-welcome-overlay';
    var box = document.createElement('div');
    box.className = 'dn-welcome';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');

    var html = '<button class="dn-welcome-close" aria-label="Yopish">&times;</button>';
    if (c.welcome_title) html += '<h3></h3>';
    html += '<div class="dn-welcome-body"></div>';
    box.innerHTML = html;
    if (c.welcome_title) box.querySelector('h3').textContent = c.welcome_title;
    // welcome_body_html serverda ContentRenderer orqali tayyorlangan (trusted admin).
    box.querySelector('.dn-welcome-body').innerHTML = c.welcome_body_html || '';

    var actions = document.createElement('div');
    actions.className = 'dn-welcome-actions';
    if (c.welcome_button_text && c.welcome_button_url) {
      var a = document.createElement('a');
      a.className = 'dn-welcome-btn';
      a.textContent = c.welcome_button_text;
      a.href = c.welcome_button_url;
      a.addEventListener('click', function () {
        send('welcome_dialog_click', { target_type: 'campaign', target_id: c.id });
      });
      actions.appendChild(a);
    }
    box.appendChild(actions);
    overlay.appendChild(box);

    function close() {
      send('welcome_dialog_click', { target_type: 'campaign', target_id: c.id, data: { action: 'dismiss' } });
      overlay.remove();
    }
    box.querySelector('.dn-welcome-close').addEventListener('click', close);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) overlay.remove(); });

    document.body.appendChild(overlay);

    // ko'rildi: localStorage memory + server event
    var mem = getMemory();
    pushUnique(mem.seen_dialogs, key, 30);
    saveMemory(mem);
    send('welcome_dialog_seen', { target_type: 'campaign', target_id: c.id });
  }
})();
