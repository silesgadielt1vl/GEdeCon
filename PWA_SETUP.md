# PWA Setup Guide for GEdeCon

Progressive Web App (PWA) capabilities have been added to your GEdeCon application. This guide explains what was added and how to finalize the setup.

## Files Added

1. **manifest.json** - Web app manifest with metadata, icons, and display settings
2. **service-worker.js** - Service worker for offline support and caching strategies
3. **offline.html** - Offline fallback page
4. **ping.php** - Simple endpoint to check server connectivity
5. **js/pwa-register.js** - PWA registration and update handling script
6. **images/** - Directory for PWA icons (needs to be populated)

## Setup Steps

### 1. Generate PWA Icons

You need to create the following icons and place them in the `images/` directory:

- **icon-192x192.png** (192x192px)
- **icon-512x512.png** (512x512px)
- **icon-maskable-192x192.png** (192x192px, with padding for icon masking)
- **icon-maskable-512x512.png** (512x512px, with padding for icon masking)
- **icon-96x96.png** (96x96px, for shortcuts)
- **screenshot-540x720.png** (540x720px, for narrow screens)
- **screenshot-1280x720.png** (1280x720px, for wide screens)

**Quick Option:** Use an online tool to convert your logo:
- Resize your application logo to the required dimensions
- Use tools like [favicon-generator.org](https://www.favicon-generator.org/) or [pwabuilder.com](https://www.pwabuilder.com/)

**Manual Option:** Use ImageMagick or similar tools:
```bash
# Create 192x192 icon
convert your-logo.png -resize 192x192 images/icon-192x192.png

# Create 512x512 icon
convert your-logo.png -resize 512x512 images/icon-512x512.png
```

### 2. HTTPS Requirement (Production)

PWA features work best with HTTPS. For production deployment:
- Obtain an SSL certificate
- Update your server configuration to use HTTPS
- Update the manifest.json `start_url` if your app is in a subdirectory

For local development over HTTP:
- Service Worker registration will work on localhost
- Test using `http://localhost` for development purposes

### 3. Meta Tags

The following meta tags have been added to `index.php`:

- Theme color for browser UI
- Apple mobile web app capabilities
- Manifest link
- Icon links

These should also be added to all other main entry pages in your application:
- `admin/dashboard.php`
- `directivo/dashboard.php`
- `preceptor/dashboard.php`
- `tutor/dashboard.php`
- etc.

### 4. Service Worker Features

The service worker provides:

- **Offline Support**: Users can browse cached content when offline
- **Stale-While-Revalidate**: Serves cached content while fetching updates in background
- **Cache Management**: Automatically updates and manages cache
- **Offline Page**: Shows a friendly offline page when network is unavailable
- **Automatic Updates**: Checks for updates every 60 seconds

### 5. Installation Prompt

Users can install the app to their home screen:

**On Mobile:**
1. Open the app in mobile browser
2. Look for "Add to Home Screen" or similar option
3. The app will appear as a standalone app

**On Desktop (Chrome/Edge):**
1. Click the install icon in the address bar
2. Or go to Menu → Install app
3. The app will appear in your applications menu

## Testing PWA Features

### Test Offline Mode

1. Open your application in the browser
2. Open DevTools (F12)
3. Go to Application tab → Service Workers
4. Check "Offline" checkbox
5. The app should display cached content or the offline page

### Test Installation

1. On Chrome mobile: Look for the install prompt or use Menu → Install app
2. On iOS: Use Share → Add to Home Screen
3. On Desktop: Look for the install icon in the address bar

### Test Cache Updates

1. Open DevTools → Application → Cache Storage
2. The cache should contain static assets
3. Modify the service worker (change CACHE_NAME version)
4. Reload the page and an update notification should appear

## Browser Support

| Feature | Chrome | Firefox | Safari | Edge |
|---------|--------|---------|--------|------|
| Service Worker | ✓ | ✓ | ✓ (iOS 14.5+) | ✓ |
| Web App Manifest | ✓ | ✓ | ✗ (uses meta tags) | ✓ |
| Add to Home Screen | ✓ | ✓ | ✓ | ✓ |
| Offline Support | ✓ | ✓ | ✓ | ✓ |

## Important Notes

1. **All Dashboard Pages**: Remember to add the PWA meta tags to all dashboard files:
   - Copy the `<!-- PWA Meta Tags -->` section from `index.php` to:
     - `admin/dashboard.php`
     - `directivo/dashboard.php`
     - `preceptor/dashboard.php`
     - `tutor/dashboard.php`
   - Add `<script src="/js/pwa-register.js"></script>` before closing `</body>` tag

2. **CORS Headers**: Ensure your server allows CORS for cached resources if needed

3. **Cache Invalidation**: When updating your application, change the `CACHE_NAME` version in `service-worker.js`

4. **Security**: Service workers have access to sensitive resources. Only register from secure contexts (HTTPS in production)

## Customization

### Update App Name and Colors

Edit `manifest.json`:
```json
{
  "name": "Your App Name",
  "short_name": "Your Name",
  "theme_color": "#yourcolor",
  "background_color": "#ffffff"
}
```

### Update Caching Strategy

Edit `service-worker.js` to adjust:
- `STATIC_ASSETS` - Which assets to cache on install
- `DYNAMIC_CACHE_URLS` - File patterns to cache dynamically
- Caching strategy (currently stale-while-revalidate)

### Customize Offline Page

Edit `offline.html` to match your branding

## Troubleshooting

### Service Worker Not Registering
- Check browser console for errors
- Ensure you're on localhost or HTTPS
- Clear browser cache and try again

### Icons Not Showing
- Verify image files exist in the `images/` directory
- Check file paths in `manifest.json`
- Verify image formats are PNG
- Test in incognito mode

### Cache Issues
- Open DevTools → Application → Clear Storage
- Delete the cache manually from Application tab
- Increment CACHE_NAME version in service-worker.js

## Additional Resources

- [MDN Web App Manifest](https://developer.mozilla.org/en-US/docs/Web/Manifest)
- [MDN Service Workers](https://developer.mozilla.org/en-US/docs/Web/API/Service_Worker_API)
- [Google PWA Checklist](https://developers.google.com/web/progressive-web-apps/checklist)
- [Web.dev PWA Documentation](https://web.dev/progressive-web-apps/)

---

**Next Steps:**
1. Generate the required icon images
2. Place them in the `images/` directory
3. Add PWA meta tags to all dashboard files
4. Test offline functionality
5. Deploy with HTTPS for production
