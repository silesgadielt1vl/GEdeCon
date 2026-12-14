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

          registration.addEventListener('updatefound', () => {
            const newWorker = registration.installing;
            if (!newWorker) return;
            newWorker.addEventListener('statechange', () => {
              if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                showUpdateNotification(registration);
              }
            });
          });
        })
        .catch((error) => {
          console.warn('Service Worker no registrado:', error);
        });
    });
  }

  function showUpdateNotification(registration) {
    if (document.getElementById('pwa-update-notification')) return;
    const notification = document.createElement('div');
    notification.id = 'pwa-update-notification';
    notification.style.cssText =
      'position:fixed;bottom:20px;right:20px;background:#4F46E5;color:#fff;padding:16px 20px;border-radius:14px;box-shadow:0 12px 28px rgba(15,23,42,0.28);z-index:10000;max-width:360px;';

    notification.innerHTML =
      '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">' +
      '<strong>Actualización disponible</strong>' +
      '<button type="button" id="pwa-close-btn" style="background:none;border:none;color:#fff;font-size:16px;cursor:pointer;width:auto;padding:0 4px;">✕</button>' +
      '</div>' +
      '<p style="margin:0 0 12px 0;font-size:13px;opacity:0.95;">Hay una nueva versión de GEdeCon lista para usar.</p>' +
      '<button type="button" id="pwa-reload-btn" style="background:#fff;color:#4F46E5;border:none;border-radius:9px;padding:8px 14px;font-weight:600;cursor:pointer;width:100%;">Actualizar ahora</button>';

    document.body.appendChild(notification);

    document.getElementById('pwa-close-btn').addEventListener('click', () => {
      notification.remove();
    });

    document.getElementById('pwa-reload-btn').addEventListener('click', () => {
      if (registration && registration.waiting) {
        registration.waiting.postMessage({ type: 'SKIP_WAITING' });
      } else if (navigator.serviceWorker.controller) {
        navigator.serviceWorker.controller.postMessage({ type: 'SKIP_WAITING' });
      }
      navigator.serviceWorker.addEventListener('controllerchange', () => {
        window.location.reload();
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
        themeBtnHtml;
      document.body.insertBefore(topbar, document.body.firstChild);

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

    // Aplicar título inicial según el valor renderizado por servidor
    const initialCount = parseInt(badges[0].textContent, 10) || 0;
    if (initialCount > 0) {
      applyUnreadCount(initialCount);
    }

    async function fetchUnreadCount() {
      if (document.hidden) return;
      try {
        const res = await fetch(appBaseUrl + 'api/notificaciones.php', {
          method: 'GET',
          credentials: 'same-origin',
          cache: 'no-store'
        });
        if (!res.ok) return;
        const data = await res.json();
        if (typeof data.mensajes_no_leidos === 'number') {
          applyUnreadCount(data.mensajes_no_leidos);
        }
      } catch (_) {
        // Silencioso si está offline
      }
    }

    setInterval(fetchUnreadCount, 10000);
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) {
        fetchUnreadCount();
      }
    });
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
      banner.classList.toggle('visible', !navigator.onLine);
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
          inp.setCustomValidity('');
          return;
        }
        const match = val.match(/^(\d+)-(\d{2})-(\d{2})/);
        if (!match || match[1].length !== 4) {
          inp.setCustomValidity('Ingresá un año válido de 4 dígitos.');
          return;
        }
        const minAttr = inp.getAttribute('min') || '';
        const maxAttr = inp.getAttribute('max') || '';
        if ((minAttr && val < minAttr) || (maxAttr && val > maxAttr)) {
          inp.setCustomValidity('La fecha debe estar dentro del rango permitido.');
          return;
        }
        inp.setCustomValidity('');
      };

      inp.addEventListener('input', validarFechaInput);
      inp.addEventListener('change', validarFechaInput);
    });
  });

  // 6. Resguardo global de campos numéricos (DNI / teléfono) y nombres (sin números)
  document.addEventListener('DOMContentLoaded', () => {
    const soloDigitosSelector = 'input[data-only-digits="1"], input[name="dni"], input[name="dni_tutor"], input[name="telefono"]';
    document.querySelectorAll(soloDigitosSelector).forEach((inp) => {
      inp.setAttribute('inputmode', 'numeric');
      inp.addEventListener('keydown', (e) => {
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        const allowed = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'Home', 'End'];
        if (allowed.includes(e.key)) return;
        if (!/^\d$/.test(e.key)) {
          e.preventDefault();
        }
      });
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

    const sinNumerosSelector = 'input[data-no-digits="1"], input[name="nombre"], input[name="apellido"], input[name="nombre_tutor"], input[name="apellido_tutor"]';
    document.querySelectorAll(sinNumerosSelector).forEach((inp) => {
      inp.addEventListener('keydown', (e) => {
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        if (/^\d$/.test(e.key)) {
          e.preventDefault();
        }
      });
      inp.addEventListener('input', () => {
        const cleaned = inp.value.replace(/\d+/g, '');
        if (inp.value !== cleaned) {
          inp.value = cleaned;
        }
      });
    });

    // Impedir espacios en campos de usuario (username)
    document.querySelectorAll('input[data-username="1"]').forEach((inp) => {
      inp.addEventListener('keydown', (e) => {
        if (e.key === ' ') e.preventDefault();
      });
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
          if (['-', '+', 'e', 'E'].includes(e.key)) {
            e.preventDefault();
          }
        });
      }
    });
  });
})();
