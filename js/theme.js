/**
 * Modo claro / oscuro + barra superior estilo TuTienda para GEdeCon.
 * Persiste en localStorage bajo la clave "gedecon_theme" sin parpadeo al recargar.
 */
(function () {
  var KEY = 'gedecon_theme';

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

  // Aplicar de inmediato antes del primer pintado para evitar parpadeo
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
    var sectionTitle = activeLink ? activeLink.textContent.replace(/\d+\+?$/, '').trim() : roleText;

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
        '<div class="ged-user-chip">' +
          '<span class="ged-user-avatar" aria-hidden="true">' + escapeHtml(initial) + '</span>' +
          '<div class="ged-user-meta">' +
            '<span class="ged-user-name">' + escapeHtml(userName || roleText) + '</span>' +
            '<span class="ged-user-role">' + escapeHtml(roleText) + '</span>' +
          '</div>' +
        '</div>' +
      '</div>';

    main.insertBefore(topbar, main.firstChild);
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
