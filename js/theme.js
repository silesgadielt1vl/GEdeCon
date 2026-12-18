/**
 * Modo claro / oscuro + barra superior institucional + campanita de notificaciones para GEdeCon.
 * Persiste en localStorage bajo la clave "gedecon_theme" sin parpadeo al recargar.
 */
(function () {
  var KEY = 'gedecon_theme';

  var currentScript = document.currentScript ||
    Array.from(document.getElementsByTagName('script')).find(function (s) {
      return s.src && s.src.indexOf('theme.js') !== -1;
    });
  var appBaseUrl = './';
  if (currentScript && currentScript.src) {
    try {
      var u = new URL(currentScript.src, window.location.href);
      appBaseUrl = u.pathname.replace(/js\/theme\.js.*$/i, '');
    } catch (e) {}
  }

  var TOGGLE_ICONS_HTML =
    '<svg class="icon-moon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>' +
    '</svg>' +
    '<svg class="icon-sun" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      '<circle cx="12" cy="12" r="5"></circle>' +
      '<line x1="12" y1="1" x2="12" y2="3"></line>' +
      '<line x1="12" y1="21" x2="12" y2="23"></line>' +
      '<line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>' +
      '<line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>' +
      '<line x1="1" y1="12" x2="3" y2="12"></line>' +
      '<line x1="21" y1="12" x2="23" y2="12"></line>' +
      '<line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>' +
      '<line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>' +
    '</svg>';

  var BELL_ICON_HTML =
    '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>' +
      '<path d="M13.73 21a2 2 0 0 1-3.46 0"></path>' +
    '</svg>';

  function getSaved() {
    try {
      var v = localStorage.getItem(KEY);
      if (v === 'dark' || v === 'light') return v;
    } catch (e) {}
    if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
      return 'dark';
    }
    return 'light';
  }

  function updateThemeColorMeta(isDark) {
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) {
      meta.setAttribute('content', isDark ? '#0B1120' : '#4F46E5');
    }
  }

  function syncButtons(isDark) {
    var btns = document.querySelectorAll('.theme-toggle-btn');
    for (var i = 0; i < btns.length; i++) {
      btns[i].setAttribute('aria-pressed', isDark ? 'true' : 'false');
      btns[i].setAttribute('title', isDark ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro');
      btns[i].setAttribute('aria-label', isDark ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro');
    }
  }

  function applyTheme(theme, persist) {
    var isDark = theme === 'dark';
    document.documentElement.setAttribute('data-theme', isDark ? 'dark' : 'light');
    if (persist) {
      try {
        localStorage.setItem(KEY, isDark ? 'dark' : 'light');
      } catch (e) {}
    }
    updateThemeColorMeta(isDark);
    syncButtons(isDark);
  }

  applyTheme(getSaved(), false);

  var BACK_ICON_HTML =
    '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      '<line x1="19" y1="12" x2="5" y2="12"></line>' +
      '<polyline points="12 19 5 12 12 5"></polyline>' +
    '</svg>';

  function isDashboardPage() {
    var p = (window.location.pathname || '').toLowerCase();
    return /\/dashboard\.php$/i.test(p) || /\/index\.php$/i.test(p) || p === '/';
  }

  function getDashboardFallbackUrl() {
    var dashLink = document.querySelector('.sidebar a[href*="dashboard.php"]');
    if (dashLink && dashLink.getAttribute('href')) {
      return dashLink.getAttribute('href');
    }
    return 'dashboard.php';
  }

  window.gedeconGoBack = function () {
    window.location.href = getDashboardFallbackUrl();
  };

  window.gedeconBackButtonHtml = function (extraClass) {
    if (isDashboardPage()) return '';
    var cls = 'ged-back-btn' + (extraClass ? ' ' + extraClass : '');
    return (
      '<button type="button" class="' + cls + '" aria-label="Volver al inicio" title="Volver al inicio">' +
        BACK_ICON_HTML +
        '<span>Volver</span>' +
      '</button>'
    );
  };

  window.gedeconThemeToggleHtml = function () {
    return (
      '<button type="button" class="theme-toggle-btn" aria-label="Cambiar modo claro u oscuro" title="Cambiar modo claro u oscuro">' +
        TOGGLE_ICONS_HTML +
      '</button>'
    );
  };

  window.toggleTheme = function () {
    var current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    applyTheme(current === 'dark' ? 'light' : 'dark', true);
  };

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  window.gedeconBellHtml = function () {
    return (
      '<div class="ged-bell-wrap" data-ged-bell-wrap="1">' +
        '<button type="button" class="ged-bell-btn" data-ged-bell-btn="1" aria-label="Notificaciones" title="Notificaciones">' +
          BELL_ICON_HTML +
          '<span class="ged-bell-badge" data-ged-bell-badge="1" style="display:none;">0</span>' +
        '</button>' +
        '<div class="ged-notif-dropdown" data-ged-notif-dropdown="1">' +
          '<div class="ged-notif-head">' +
            '<strong>Notificaciones</strong>' +
            '<button type="button" class="ged-notif-readall" data-ged-notif-readall="1">Marcar leídas</button>' +
          '</div>' +
          '<div class="ged-notif-list" data-ged-notif-list="1"><div class="ged-notif-empty">Cargando...</div></div>' +
        '</div>' +
      '</div>'
    );
  };

  function getCsrfMetaToken() {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? (m.getAttribute('content') || '') : '';
  }

  var ultimoNotifData = null;

  function renderNotificacionesList(data) {
    ultimoNotifData = data;
    var badges = document.querySelectorAll('[data-ged-bell-badge]');
    var lists = document.querySelectorAll('[data-ged-notif-list]');
    var count = parseInt(data.notificaciones_no_leidas || 0, 10) || 0;
    var badgeText = count > 99 ? '99+' : String(count);

    for (var b = 0; b < badges.length; b++) {
      badges[b].textContent = badgeText;
      badges[b].style.display = count > 0 ? 'inline-flex' : 'none';
    }

    var items = Array.isArray(data.notificaciones) ? data.notificaciones : [];
    var html = '';
    if (items.length === 0) {
      html = '<div class="ged-notif-empty">No tenés notificaciones nuevas.</div>';
    } else {
      for (var i = 0; i < items.length; i++) {
        var n = items[i];
        var isUnread = String(n.leida) === '0' || n.leida === 0;
        var href = n.url ? escapeHtml(n.url) : '#';
        var fechaStr = n.creada_at ? String(n.creada_at).slice(0, 16) : '';
        html +=
          '<a class="ged-notif-item ' + (isUnread ? 'unread' : '') + '" href="' + href + '">' +
            '<div class="ged-notif-title">' + escapeHtml(n.titulo) + '</div>' +
            '<div class="ged-notif-msg">' + escapeHtml(n.mensaje) + '</div>' +
            '<div class="ged-notif-date">' + escapeHtml(fechaStr) + '</div>' +
          '</a>';
      }
    }
    for (var l = 0; l < lists.length; l++) {
      lists[l].innerHTML = html;
    }

    if (typeof data.mensajes_no_leidos === 'number' && typeof window.gedeconApplyUnreadMessages === 'function') {
      window.gedeconApplyUnreadMessages(data.mensajes_no_leidos);
    }
  }

  function fetchNotificaciones() {
    if (document.hidden || !document.querySelector('[data-ged-bell-btn]')) return;
    fetch(appBaseUrl + 'api/notificaciones.php', {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store'
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (data && !data.error) {
          renderNotificacionesList(data);
        }
      })
      .catch(function () {});
  }

  window.gedeconFetchNotificaciones = fetchNotificaciones;
  window.gedeconSyncNotifsUI = function () {
    bindNotifDelegation();
    if (ultimoNotifData) {
      renderNotificacionesList(ultimoNotifData);
    }
  };

  var notifEventsBound = false;
  function bindNotifDelegation() {
    if (notifEventsBound) return;
    notifEventsBound = true;

    document.addEventListener('click', function (ev) {
      var readAll = ev.target && ev.target.closest ? ev.target.closest('[data-ged-notif-readall]') : null;
      if (readAll) {
        ev.preventDefault();
        ev.stopPropagation();
        var fd = new FormData();
        fd.append('accion', 'marcar_leidas');
        var tok = getCsrfMetaToken();
        if (tok) fd.append('csrf_token', tok);
        fetch(appBaseUrl + 'api/notificaciones.php', {
          method: 'POST',
          credentials: 'same-origin',
          body: fd
        })
          .then(function () { fetchNotificaciones(); })
          .catch(function () {});
        return;
      }

      var bellBtn = ev.target && ev.target.closest ? ev.target.closest('[data-ged-bell-btn]') : null;
      if (bellBtn) {
        ev.stopPropagation();
        var wrap = bellBtn.closest('[data-ged-bell-wrap]');
        var dd = wrap ? wrap.querySelector('[data-ged-notif-dropdown]') : null;
        if (!dd) return;
        var willOpen = !dd.classList.contains('open');
        var allDd = document.querySelectorAll('[data-ged-notif-dropdown].open');
        for (var d = 0; d < allDd.length; d++) {
          allDd[d].classList.remove('open');
        }
        if (willOpen) {
          dd.classList.add('open');
          fetchNotificaciones();
        }
        return;
      }

      if (!ev.target || !ev.target.closest || !ev.target.closest('[data-ged-notif-dropdown]')) {
        var openDd = document.querySelectorAll('[data-ged-notif-dropdown].open');
        for (var k = 0; k < openDd.length; k++) {
          openDd[k].classList.remove('open');
        }
      }
    });

    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) {
        fetchNotificaciones();
      }
    });
  }

  function injectDesktopTopbar() {
    var sidebar = document.querySelector('.sidebar');
    var main = document.querySelector('.main');
    if (!sidebar || !main || document.querySelector('.ged-topbar')) return;

    var roleEl = sidebar.querySelector('.logo-role');
    var roleText = sidebar.getAttribute('data-user-role') || (roleEl ? roleEl.textContent.trim() : 'Panel');
    var userName = sidebar.getAttribute('data-user-name') || '';
    if (!userName) {
      var sideUser = sidebar.querySelector('.sidebar-user');
      if (sideUser) userName = sideUser.textContent.trim();
    }
    var activeLink = sidebar.querySelector('a.active');
    var sectionTitle = activeLink
      ? activeLink.textContent.replace(/\s+/g, ' ').trim().replace(/\s+\d+\+?$/, '').trim()
      : roleText;
    var initial = (userName || roleText || 'G').trim().charAt(0).toUpperCase() || 'G';

    var topbar = document.createElement('header');
    topbar.className = 'ged-topbar hide-on-print';
    topbar.innerHTML =
      '<div class="ged-topbar-left">' +
        window.gedeconBackButtonHtml('ged-back-btn-desktop') +
        '<span class="ged-topbar-kicker">GEdeCon</span>' +
        '<span class="ged-topbar-sep">/</span>' +
        '<span class="ged-topbar-section">' + escapeHtml(sectionTitle) + '</span>' +
      '</div>' +
      '<div class="ged-topbar-right">' +
        window.gedeconThemeToggleHtml() +
        window.gedeconBellHtml() +
        '<div class="ged-user-chip">' +
          '<span class="ged-user-avatar" aria-hidden="true">' + escapeHtml(initial) + '</span>' +
          '<div class="ged-user-meta">' +
            '<span class="ged-user-name">' + escapeHtml(userName || roleText) + '</span>' +
            '<span class="ged-user-role">' + escapeHtml(roleText) + '</span>' +
          '</div>' +
        '</div>' +
      '</div>';

    main.insertBefore(topbar, main.firstChild);

    bindNotifDelegation();
    fetchNotificaciones();
    setInterval(fetchNotificaciones, 15000);
  }

  function enhanceResponsiveTables(root) {
    var scope = root && root.querySelectorAll ? root : document;
    var tables = scope.querySelectorAll('table');
    for (var t = 0; t < tables.length; t++) {
      var table = tables[t];
      if (table.classList.contains('no-mobile-cards') || table.closest('.asist-responsive-table')) continue;

      var headerRow = table.querySelector('thead tr:last-child') || table.querySelector('tr');
      if (!headerRow) continue;

      var ths = headerRow.querySelectorAll('th');
      if (ths.length < 2) continue;

      var headers = [];
      for (var h = 0; h < ths.length; h++) {
        headers.push(ths[h].textContent.replace(/\s+/g, ' ').trim());
      }

      table.classList.add('ged-responsive-table');

      var rows = table.querySelectorAll('tbody tr');
      if (rows.length === 0) {
        var allRows = table.querySelectorAll('tr');
        rows = [];
        for (var ar = 0; ar < allRows.length; ar++) {
          if (allRows[ar] !== headerRow) rows.push(allRows[ar]);
        }
      }

      for (var r = 0; r < rows.length; r++) {
        var cells = rows[r].children;
        for (var c = 0; c < cells.length; c++) {
          var cell = cells[c];
          if (!cell || cell.tagName !== 'TD') continue;

          if (cell.hasAttribute('colspan') && parseInt(cell.getAttribute('colspan'), 10) > 1) {
            cell.classList.add('ged-empty-row');
            continue;
          }

          var label = headers[c] || '';
          if (label && !cell.hasAttribute('data-label')) {
            cell.setAttribute('data-label', label);
          }

          var lowerLabel = label.toLowerCase();
          if (
            lowerLabel === 'acciones' ||
            lowerLabel === 'acción' ||
            lowerLabel === 'accion' ||
            cell.querySelector('.acciones-wrap')
          ) {
            cell.classList.add('ged-td-actions');
          }

          if (cell.querySelector('select, textarea, input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"])')) {
            cell.classList.add('ged-td-control');
          }

          if (!cell.querySelector(':scope > .ged-td-val')) {
            var wrap = document.createElement('div');
            wrap.className = 'ged-td-val';
            while (cell.firstChild) {
              wrap.appendChild(cell.firstChild);
            }
            cell.appendChild(wrap);
          }
        }
      }
    }
  }

  window.gedeconEnhanceResponsiveTables = enhanceResponsiveTables;

  var EYE_ICONS_HTML =
    '<svg class="icon-eye" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>' +
      '<circle cx="12" cy="12" r="3"></circle>' +
    '</svg>' +
    '<svg class="icon-eye-off" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>' +
      '<line x1="1" y1="1" x2="23" y2="23"></line>' +
    '</svg>';

  function enhancePasswordInputs(root) {
    var scope = root || document;
    var inputs = scope.querySelectorAll ? scope.querySelectorAll('input[type="password"]') : [];
    for (var i = 0; i < inputs.length; i++) {
      var inp = inputs[i];
      if (!inp.parentNode || inp.closest('.password-field-wrap')) continue;
      var wrap = document.createElement('div');
      wrap.className = 'password-field-wrap';
      inp.parentNode.insertBefore(wrap, inp);
      wrap.appendChild(inp);

      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'password-toggle-btn';
      btn.setAttribute('aria-label', 'Mostrar contraseña');
      btn.setAttribute('title', 'Mostrar contraseña');
      btn.setAttribute('aria-pressed', 'false');
      btn.innerHTML = EYE_ICONS_HTML;
      wrap.appendChild(btn);
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    injectDesktopTopbar();
    applyTheme(getSaved(), false);
    enhancePasswordInputs(document);
    enhanceResponsiveTables(document);

    var mainScope = document.querySelector('.main') || document.body;
    if (typeof MutationObserver !== 'undefined' && mainScope) {
      var tableEnhanceTimer = null;
      var observer = new MutationObserver(function (mutations) {
        var necesita = false;
        for (var m = 0; m < mutations.length; m++) {
          var added = mutations[m].addedNodes;
          for (var n = 0; n < added.length; n++) {
            var nd = added[n];
            if (nd.nodeType !== 1) continue;
            if (
              nd.tagName === 'TABLE' ||
              nd.tagName === 'TR' ||
              (nd.tagName === 'INPUT' && nd.type === 'password') ||
              (nd.querySelector && (nd.querySelector('table, input[type="password"]')))
            ) {
              necesita = true;
              break;
            }
          }
          if (necesita) break;
        }
        if (!necesita) return;
        if (tableEnhanceTimer) clearTimeout(tableEnhanceTimer);
        tableEnhanceTimer = setTimeout(function () {
          enhancePasswordInputs(mainScope);
          enhanceResponsiveTables(mainScope);
        }, 120);
      });
      observer.observe(mainScope, { childList: true, subtree: true });
    }

    document.addEventListener('click', function (ev) {
      var pwBtn = ev.target && ev.target.closest ? ev.target.closest('.password-toggle-btn') : null;
      if (pwBtn) {
        ev.preventDefault();
        var wrap = pwBtn.closest('.password-field-wrap');
        var inp = wrap ? wrap.querySelector('input') : null;
        if (!inp) return;
        var showing = inp.type === 'text';
        inp.type = showing ? 'password' : 'text';
        pwBtn.setAttribute('aria-pressed', showing ? 'false' : 'true');
        pwBtn.setAttribute('aria-label', showing ? 'Mostrar contraseña' : 'Ocultar contraseña');
        pwBtn.setAttribute('title', showing ? 'Mostrar contraseña' : 'Ocultar contraseña');
        return;
      }
      var backBtn = ev.target && ev.target.closest ? ev.target.closest('.ged-back-btn') : null;
      if (backBtn) {
        ev.preventDefault();
        window.gedeconGoBack();
        return;
      }
      var btn = ev.target && ev.target.closest ? ev.target.closest('.theme-toggle-btn') : null;
      if (!btn) return;
      window.toggleTheme();
    });
  });
})();
