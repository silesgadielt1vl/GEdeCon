# PWA Quick Reference

## 🚀 Quick Start (5 minutes)

```bash
# 1. Generate placeholder icons
php generate-icons.php

# 2. Test in browser
# Open: http://localhost/
# Press F12 → Application tab
# Check "Service Workers" shows a registered worker

# 3. Test offline
# In DevTools Application tab
# Check the "Offline" checkbox
# Page should still load from cache or show offline page
```

## 📁 New Files Added

```
manifest.json           ← App configuration
service-worker.js       ← Offline & caching logic
offline.html            ← Offline fallback page
ping.php               ← Connection checker
generate-icons.php     ← Icon generator
js/pwa-register.js     ← Registration script
includes/pwa-meta.php  ← Reusable meta tags
PWA_README.md          ← This documentation
PWA_SETUP.md           ← Detailed setup guide
PWA_CHECKLIST.md       ← Implementation checklist
```

## ✏️ How to Add PWA to Other Pages

Add this to your page's `<head>`:
```php
<?php include('../includes/pwa-meta.php'); ?>
```

Or copy and paste before `</head>`:
```html
<!-- PWA Meta Tags -->
<meta name="theme-color" content="#1976d2">
<meta name="description" content="Sistema de Gestión Educativa Conectado">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="GEdeCon">
<link rel="apple-touch-icon" href="/images/icon-192x192.png">
<link rel="icon" type="image/png" href="/images/icon-192x192.png">
<link rel="manifest" href="/manifest.json">
```

Add this before `</body>`:
```html
<script src="/js/pwa-register.js"></script>
```

## 📋 Pages to Update

- [ ] admin/dashboard.php
- [ ] directivo/dashboard.php
- [ ] preceptor/dashboard.php
- [ ] tutor/dashboard.php
- [ ] Any other main pages

## 🔄 Update Process

When deploying updates:
1. Make your changes
2. In `service-worker.js`, change version:
   ```javascript
   const CACHE_NAME = 'gedecon-v2';  // was v1
   ```
3. Deploy changes
4. Users see update notification → click to update

## 🧪 Testing Commands

```bash
# Clear all caches (for testing)
# DevTools → Application → Cache Storage → delete all

# Check manifest
# DevTools → Application → Manifest (should show app info)

# Check service worker
# DevTools → Application → Service Workers (should show registered)

# Test offline mode
# DevTools → Service Workers → check "Offline" box
```

## 🎨 Customize Colors

Edit `manifest.json`:
```json
{
  "theme_color": "#YOUR_COLOR",
  "background_color": "#YOUR_COLOR"
}
```

Edit `js/pwa-register.js` (search for `#667eea` and `#764ba2`):
```javascript
background: linear-gradient(135deg, #YOUR_COLOR_1 0%, #YOUR_COLOR_2 100%);
```

## 🖼️ Replace Icons

1. Generate your own PNG icons (recommended sizes):
   - 192x192px (icon-192x192.png)
   - 512x512px (icon-512x512.png)
   - 96x96px (icon-96x96.png)

2. Place in `/images/` directory

3. Update any custom sizes in `manifest.json`

## 🌍 Deploy to Production

1. Ensure HTTPS is enabled
2. Upload all files including:
   - manifest.json
   - service-worker.js
   - offline.html
   - All images/
3. Test at: https://yourdomain.com/

## 📱 User Installation

**Mobile (Chrome/Firefox):**
1. Open app
2. Look for "Install app" or menu option
3. Tap "Install"
4. App appears on home screen

**Mobile (Safari/iOS):**
1. Open app
2. Tap Share
3. Tap "Add to Home Screen"
4. App appears on home screen

**Desktop (Chrome/Edge):**
1. Open app
2. Click install icon in address bar
3. Or: Menu → More tools → "Create shortcut"
4. App appears in programs menu

## 🆘 Troubleshooting

| Problem | Solution |
|---------|----------|
| Service Worker not showing | Clear cache, refresh, check console for errors |
| Icons not showing | Run `php generate-icons.php` or upload PNGs to `/images/` |
| Offline doesn't work | Check DevTools → Service Workers is showing |
| Updates not appearing | Increment CACHE_NAME version in service-worker.js |
| Still using old cache | Clear Application → Cache Storage in DevTools |

## ✅ Success Indicators

- ✓ Service Worker registered (DevTools → Application)
- ✓ Manifest valid (DevTools → Application → Manifest)
- ✓ Cache populated (DevTools → Application → Cache Storage)
- ✓ Icons showing in /images/ directory
- ✓ Offline mode works (toggle in DevTools)
- ✓ App can be installed (mobile/desktop)
- ✓ Update notification works (increment cache version)

## 📚 Learn More

- [PWA_README.md](PWA_README.md) - Full documentation
- [PWA_SETUP.md](PWA_SETUP.md) - Detailed setup guide
- [PWA_CHECKLIST.md](PWA_CHECKLIST.md) - Complete checklist
- [MDN PWA Docs](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps)
- [Google PWA Guide](https://developers.google.com/web/progressive-web-apps)

## 🎯 What You Can Do Now

✅ Users can use the app offline
✅ Users can install to home screen
✅ App works in standalone mode
✅ Automatic updates with notifications
✅ Smart caching for fast loads
✅ Works on mobile and desktop

---

**Next Step:** Run `php generate-icons.php` to create icons and get started!
