/**
 * Modo claro / oscuro + barra superior estilo TuTienda + campanita de notificaciones para GEdeCon.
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
      return v === 'dark' ? 'dark' : 'light';
    } catch (e) {
      return 'light';
    }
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

  function renderNotificacionesList(data) {
    var badge = document.getElementById('ged-bell-badge');
    var list = document.getElementById('ged-notif-list');
    if (!badge || !list) return;

    var count = parseInt(data.notificaciones_no_leidas || 0, 10) || 0;
    badge.textContent = count > 99 ? '99+' : String(count);
    badge.style.display = count > 0 ? 'inline-flex' : 'none';

    var items = Array.isArray(data.notificaciones) ? data.notificaciones : [];
    if (items.length === 0) {
      list.innerHTML = '<div class="ged-notif-empty">No tenés notificaciones nuevas.</div>';
      return;
    }

    var html = '';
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
    list.innerHTML = html;
  }

  function fetchNotificaciones() {
    if (document.hidden || !document.getElementById('ged-bell-btn')) return;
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
        '<span class="ged-topbar-kicker">GEdeCon</span>' +
        '<span class="ged-topbar-sep">/</span>' +
        '<span class="ged-topbar-section">' + escapeHtml(sectionTitle) + '</span>' +
      '</div>' +
      '<div class="ged-topbar-right">' +
        window.gedeconThemeToggleHtml() +
        '<div class="ged-bell-wrap">' +
          '<button type="button" id="ged-bell-btn" class="ged-bell-btn" aria-label="Notificaciones" title="Notificaciones">' +
            BELL_ICON_HTML +
            '<span id="ged-bell-badge" class="ged-bell-badge" style="display:none;">0</span>' +
          '</button>' +
          '<div id="ged-notif-dropdown" class="ged-notif-dropdown">' +
            '<div class="ged-notif-head">' +
              '<strong>Notificaciones</strong>' +
              '<button type="button" id="ged-notif-readall" class="ged-notif-readall">Marcar leídas</button>' +
            '</div>' +
            '<div id="ged-notif-list" class="ged-notif-list"><div class="ged-notif-empty">Cargando...</div></div>' +
          '</div>' +
        '</div>' +
        '<div class="ged-user-chip">' +
          '<span class="ged-user-avatar" aria-hidden="true">' + escapeHtml(initial) + '</span>' +
          '<div class="ged-user-meta">' +
            '<span class="ged-user-name">' + escapeHtml(userName || roleText) + '</span>' +
            '<span class="ged-user-role">' + escapeHtml(roleText) + '</span>' +
          '</div>' +
        '</div>' +
      '</div>';

    main.insertBefore(topbar, main.firstChild);

    var bellBtn = document.getElementById('ged-bell-btn');
    var dropdown = document.getElementById('ged-notif-dropdown');
    var readAllBtn = document.getElementById('ged-notif-readall');

    if (bellBtn && dropdown) {
      bellBtn.addEventListener('click', function (ev) {
        ev.stopPropagation();
        var isOpen = dropdown.classList.toggle('open');
        if (isOpen) fetchNotificaciones();
      });

      document.addEventListener('click', function (ev) {
        if (!dropdown.contains(ev.target) && ev.target !== bellBtn) {
          dropdown.classList.remove('open');
        }
      });
    }

    if (readAllBtn) {
      readAllBtn.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('accion', 'marcar_leidas');
        fetch(appBaseUrl + 'api/notificaciones.php', {
          method: 'POST',
          credentials: 'same-origin',
          body: fd
        })
          .then(function () { fetchNotificaciones(); })
          .catch(function () {});
      });
    }

    fetchNotificaciones();
    setInterval(fetchNotificaciones, 15000);
  }

  document.addEventListener('DOMContentLoaded', function () {
    injectDesktopTopbar();
    applyTheme(getSaved(), false);

    document.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('.theme-toggle-btn') : null;
      if (!btn) return;
      window.toggleTheme();
    });
  });
})();
