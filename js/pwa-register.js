// Registro de Service Worker PWA (compatible con subcarpetas, XAMPP y hosting),
// menú móvil responsive y notificaciones en tiempo real de mensajes no leídos.

(function () {
  const currentScript = document.currentScript ||
    Array.from(document.getElementsByTagName('script')).find(
      (s) => s.src && s.src.indexOf('pwa-register.js') !== -1
    );

  let appBaseUrl = './';
  if (currentScript && currentScript.src) {
    const scriptUrl = new URL(currentScript.src, window.location.href);
    appBaseUrl = scriptUrl.pathname.replace(/js\/pwa-register\.js.*$/i, '');
  }

  // 1. Service Worker PWA
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      const swUrl = appBaseUrl + 'service-worker.js';
      navigator.serviceWorker
        .register(swUrl, { scope: appBaseUrl })
        .then((registration) => {
          setInterval(() => {
            registration.update().catch(() => {});
          }, 60000);
        })
        .catch((error) => {
          console.warn('Service Worker no registrado:', error);
        });
    });
  }

  // 2. Botón de instalación PWA
  let deferredPrompt = null;
  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    deferredPrompt = e;
    const installBtn = document.getElementById('pwa-install-button');
    if (installBtn) {
      installBtn.style.display = 'inline-block';
      installBtn.addEventListener('click', async () => {
        if (!deferredPrompt) return;
        deferredPrompt.prompt();
        await deferredPrompt.userChoice;
        deferredPrompt = null;
        installBtn.style.display = 'none';
      });
    }
  });

  // 3. Menú lateral móvil + Polling en vivo de mensajes sin leer
  document.addEventListener('DOMContentLoaded', () => {
    const sidebar = document.querySelector('.sidebar');
    if (sidebar && !document.querySelector('.mobile-topbar')) {
      const themeBtnHtml = typeof window.gedeconThemeToggleHtml === 'function'
        ? window.gedeconThemeToggleHtml()
        : '';
      const bellBtnHtml = typeof window.gedeconBellHtml === 'function'
        ? window.gedeconBellHtml()
        : '';
      const backBtnHtml = typeof window.gedeconBackButtonHtml === 'function'
        ? window.gedeconBackButtonHtml('ged-back-btn-mobile')
        : '';
      const topbar = document.createElement('div');
      topbar.className = 'mobile-topbar';
      topbar.innerHTML =
        '<div class="mobile-topbar-left">' +
          '<button type="button" class="mobile-menu-btn" aria-label="Abrir menú">' +
            '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>' +
          '</button>' +
          backBtnHtml +
          '<span class="mobile-topbar-title">GEdeCon</span>' +
        '</div>' +
        '<div class="mobile-topbar-right">' +
          bellBtnHtml +
          themeBtnHtml +
        '</div>';
      document.body.insertBefore(topbar, document.body.firstChild);
      if (typeof window.gedeconSyncNotifsUI === 'function') {
        window.gedeconSyncNotifsUI();
      }

      const overlay = document.createElement('div');
      overlay.className = 'sidebar-backdrop';
      document.body.appendChild(overlay);

      const btn = topbar.querySelector('.mobile-menu-btn');
      const setOpen = (open) => {
        sidebar.classList.toggle('open', open);
        overlay.classList.toggle('active', open);
        document.body.classList.toggle('ged-menu-open', open);
      };
      const toggle = () => setOpen(!sidebar.classList.contains('open'));
      btn.addEventListener('click', toggle);
      overlay.addEventListener('click', () => setOpen(false));
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && sidebar.classList.contains('open')) setOpen(false);
      });
      sidebar.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', () => setOpen(false));
      });
    }

    const badges = document.querySelectorAll('[data-unread-messages-badge]');
    const links = document.querySelectorAll('[data-unread-messages-link]');
    if (badges.length === 0) return;

    const baseTitle = document.title.replace(/^\(\d+\+?\)\s*/, '');

    function applyUnreadCount(count) {
      const n = Math.max(0, parseInt(count, 10) || 0);
      const label = n > 99 ? '99+' : String(n);

      badges.forEach((b) => {
        b.textContent = label;
        b.classList.toggle('hidden-badge', n === 0);
      });

      links.forEach((a) => {
        a.classList.toggle('has-unread', n > 0);
      });

      document.title = n > 0 ? `(${label}) ${baseTitle}` : baseTitle;
    }

    window.gedeconApplyUnreadMessages = applyUnreadCount;

    // Aplicar título inicial según el valor renderizado por servidor (actualizaciones en vivo via theme.js)
    const initialCount = parseInt(badges[0].textContent, 10) || 0;
    if (initialCount > 0) {
      applyUnreadCount(initialCount);
    }
  });

  // 4. Indicador de conexión en tiempo real (PWA Online / Offline)
  document.addEventListener('DOMContentLoaded', () => {
    const banner = document.createElement('div');
    banner.id = 'ged-offline-banner';
    banner.className = 'ged-offline-banner hide-on-print';
    banner.setAttribute('role', 'status');
    banner.textContent = 'Sin conexión a la red — Verificá tu Wi-Fi antes de guardar cambios.';
    document.body.appendChild(banner);

    function syncOnlineState() {
      const offline = !navigator.onLine;
      banner.classList.toggle('visible', offline);
      document.body.classList.toggle('ged-is-offline', offline);
    }

    window.addEventListener('online', syncOnlineState);
    window.addEventListener('offline', syncOnlineState);
    syncOnlineState();
  });

  // 5. Resguardo global de fechas: evita años fuera de rango o de más de 4 dígitos (ej. 1000000)
  document.addEventListener('DOMContentLoaded', () => {
    const maxYear = new Date().getFullYear() + 4;
    const defaultDateMin = '2020-01-01';
    const defaultDateMax = `${maxYear}-12-31`;
    const defaultDtMin = '2020-01-01T00:00';
    const defaultDtMax = `${maxYear}-12-31T23:59`;

    document.querySelectorAll('input[type="date"], input[type="datetime-local"]').forEach((inp) => {
      const isDateTime = inp.type === 'datetime-local';
      if (!inp.getAttribute('min')) {
        inp.setAttribute('min', isDateTime ? defaultDtMin : defaultDateMin);
      }
      if (!inp.getAttribute('max')) {
        inp.setAttribute('max', isDateTime ? defaultDtMax : defaultDateMax);
      }

      const validarFechaInput = () => {
        const val = (inp.value || '').trim();
        if (!val) {
          if (inp.dataset.gedDateErr === '1') {
            inp.setCustomValidity('');
            delete inp.dataset.gedDateErr;
          }
          return;
        }
        const match = val.match(/^(\d+)-(\d{2})-(\d{2})/);
        if (!match || match[1].length !== 4) {
          inp.dataset.gedDateErr = '1';
          inp.setCustomValidity('Ingresá un año válido de 4 dígitos.');
          return;
        }
        const minAttr = inp.getAttribute('min') || '';
        const maxAttr = inp.getAttribute('max') || '';
        if ((minAttr && val < minAttr) || (maxAttr && val > maxAttr)) {
          inp.dataset.gedDateErr = '1';
          inp.setCustomValidity('La fecha debe estar dentro del rango permitido.');
          return;
        }
        if (inp.dataset.gedDateErr === '1') {
          inp.setCustomValidity('');
          delete inp.dataset.gedDateErr;
        }
      };

      inp.addEventListener('input', validarFechaInput);
      inp.addEventListener('change', validarFechaInput);
    });
  });

  // 6. Resguardo global de campos numéricos (DNI), teléfonos y nombres (compatible con teclados móviles/IME)
  document.addEventListener('DOMContentLoaded', () => {
    const soloDigitosSelector = 'input[data-only-digits="1"], input[name="dni"], input[name="dni_tutor"]';
    document.querySelectorAll(soloDigitosSelector).forEach((inp) => {
      if (inp.matches('input[data-phone="1"], input[name="telefono"]')) return;
      inp.setAttribute('inputmode', 'numeric');
      inp.addEventListener('input', () => {
        const maxLen = parseInt(inp.getAttribute('maxlength') || '0', 10);
        let cleaned = inp.value.replace(/\D+/g, '');
        if (maxLen > 0 && cleaned.length > maxLen) {
          cleaned = cleaned.slice(0, maxLen);
        }
        if (inp.value !== cleaned) {
          inp.value = cleaned;
        }
      });
    });

    const telefonoSelector = 'input[data-phone="1"], input[name="telefono"]';
    document.querySelectorAll(telefonoSelector).forEach((inp) => {
      inp.setAttribute('inputmode', 'tel');
      inp.addEventListener('input', () => {
        const maxLen = parseInt(inp.getAttribute('maxlength') || '25', 10);
        let cleaned = inp.value.replace(/[^0-9+\-\s()]+/g, '');
        if (maxLen > 0 && cleaned.length > maxLen) {
          cleaned = cleaned.slice(0, maxLen);
        }
        if (inp.value !== cleaned) {
          inp.value = cleaned;
        }
      });
    });

    const sinNumerosSelector = 'input[data-no-digits="1"]';
    document.querySelectorAll(sinNumerosSelector).forEach((inp) => {
      inp.addEventListener('input', () => {
        const cleaned = inp.value.replace(/\d+/g, '');
        if (inp.value !== cleaned) {
          inp.value = cleaned;
        }
      });
    });

    // Impedir espacios en campos de usuario (username) sin romper IME móvil
    document.querySelectorAll('input[data-username="1"]').forEach((inp) => {
      inp.addEventListener('input', () => {
        const cleaned = inp.value.replace(/[^A-Za-z0-9._-]+/g, '');
        if (inp.value !== cleaned) {
          inp.value = cleaned;
        }
      });
    });

    // Impedir signos negativos o notación científica en inputs numéricos con min >= 0
    document.querySelectorAll('input[type="number"]').forEach((inp) => {
      const minVal = parseFloat(inp.getAttribute('min'));
      if (!isNaN(minVal) && minVal >= 0) {
        inp.addEventListener('keydown', (e) => {
          if (e.isComposing || e.key === 'Unidentified') return;
          if (['-', '+', 'e', 'E'].includes(e.key)) {
            e.preventDefault();
          }
        });
      }
    });

    // 7. Bloqueo global anti doble-clic en envíos POST (preservando name/value del botón)
    document.addEventListener('submit', (e) => {
      const form = e.target;
      if (!form || form.tagName !== 'FORM') return;
      if ((form.getAttribute('method') || 'GET').toUpperCase() !== 'POST') return;
      if (e.defaultPrevented) return;
      if (form.dataset.gedSubmitting === '1') {
        e.preventDefault();
        return;
      }
      form.dataset.gedSubmitting = '1';
      const submitter = e.submitter;
      if (submitter && submitter.name) {
        let hidden = form.querySelector('input[type="hidden"][data-ged-submitter="1"]');
        if (!hidden) {
          hidden = document.createElement('input');
          hidden.type = 'hidden';
          hidden.setAttribute('data-ged-submitter', '1');
          form.appendChild(hidden);
        }
        hidden.name = submitter.name;
        hidden.value = submitter.value || '1';
      }
      const botones = form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');
      botones.forEach((btn) => {
        if (!btn.disabled) {
          btn.dataset.gedWasEnabled = '1';
          btn.disabled = true;
          btn.style.opacity = '0.72';
          btn.style.cursor = 'wait';
        }
      });
      setTimeout(() => {
        delete form.dataset.gedSubmitting;
        botones.forEach((btn) => {
          if (btn.dataset.gedWasEnabled === '1') {
            btn.disabled = false;
            btn.style.opacity = '';
            btn.style.cursor = '';
            delete btn.dataset.gedWasEnabled;
          }
        });
      }, 10000);
    });
  });
})();
