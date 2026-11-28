(function () {
    'use strict';

    const cap = window.Capacitor || null;
    const isNative = Boolean(cap && typeof cap.isNativePlatform === 'function' && cap.isNativePlatform());
    const platform = isNative && typeof cap.getPlatform === 'function' ? cap.getPlatform() : 'web';
    const plugins = (cap && cap.Plugins) ? cap.Plugins : {};

    document.documentElement.dataset.platform = platform;
    if (isNative) {
        document.documentElement.classList.add('is-native-app', `platform-${platform}`);
    }

    function getMeta(name) {
        const el = document.querySelector(`meta[name="${name}"]`);
        return el ? el.getAttribute('content') : null;
    }

    function getBaseUrl() {
        return (getMeta('base-url') || '/').replace(/\/$/, '');
    }

    function getCsrfToken() {
        return getMeta('csrf-token') || '';
    }

    function getUserId() {
        const id = parseInt(getMeta('auth-user-id') || '0', 10);
        return Number.isFinite(id) && id > 0 ? id : 0;
    }

    async function syncStatusBarTheme() {
        if (!isNative || !plugins.StatusBar) {
            return;
        }
        const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        try {
            await plugins.StatusBar.setStyle({ style: 'DARK' });
            if (platform === 'android') {
                await plugins.StatusBar.setBackgroundColor({ color: isDark ? '#0b1120' : '#1e3a8a' });
            }
        } catch (err) {
            // StatusBar customization optional on unsupported OS versions
        }
    }

    async function getNativeToken() {
        if (!isNative || !plugins.Preferences) {
            return null;
        }
        try {
            const res = await plugins.Preferences.get({ key: 'deacons_sanctum_token' });
            return res && res.value ? res.value : null;
        } catch (err) {
            return null;
        }
    }

    async function setNativeToken(token) {
        if (!isNative || !plugins.Preferences) {
            return;
        }
        try {
            if (token) {
                await plugins.Preferences.set({ key: 'deacons_sanctum_token', value: token });
            } else {
                await plugins.Preferences.remove({ key: 'deacons_sanctum_token' });
            }
        } catch (err) {
            // Ignore Preferences failure
        }
    }

    async function syncSanctumBridgeSession() {
        if (!isNative) {
            return;
        }
        const userId = getUserId();
        const shouldClear = getMeta('mobile-clear-cache') === '1'
            || new URLSearchParams(window.location.search).has('logged_out');

        if (shouldClear || userId === 0) {
            await setNativeToken(null);
            return;
        }

        const existing = await getNativeToken();
        if (existing) {
            return;
        }

        try {
            const res = await fetch(`${getBaseUrl()}/api/v1/auth/bridge-token`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken()
                },
                credentials: 'same-origin',
                body: JSON.stringify({ device_name: `capacitor-${platform}` })
            });
            if (res.ok) {
                const payload = await res.json();
                if (payload && payload.token) {
                    await setNativeToken(payload.token);
                }
            }
        } catch (err) {
            // Non-blocking fallback; session cookie remains active
        }
    }

    async function apiFetch(path, options = {}) {
        const headers = new Headers(options.headers || {});
        headers.set('Accept', 'application/json');
        const csrf = getCsrfToken();
        if (csrf && !headers.has('X-CSRF-TOKEN')) {
            headers.set('X-CSRF-TOKEN', csrf);
        }
        if (isNative) {
            const token = await getNativeToken();
            if (token && !headers.has('Authorization')) {
                headers.set('Authorization', `Bearer ${token}`);
            }
        }
        const url = /^https?:\/\//i.test(path) ? path : `${getBaseUrl()}${path.startsWith('/') ? path : '/' + path}`;
        return fetch(url, {
            ...options,
            headers,
            credentials: 'same-origin'
        });
    }

    async function openExternalUrl(url) {
        if (!url) {
            return;
        }
        if (isNative && plugins.Browser && typeof plugins.Browser.open === 'function') {
            try {
                await plugins.Browser.open({ url });
                return;
            } catch (err) {
                // Fallback below
            }
        }
        window.open(url, '_blank', 'noopener,noreferrer');
    }

    function showUpdateNotice(info) {
        if (!info || !info.update_available || !info.latest_release) {
            return;
        }
        const release = info.latest_release;
        const mandatory = Boolean(info.is_mandatory);
        const existing = document.getElementById('deaconsAppUpdateModal');
        if (existing) {
            return;
        }

        const overlay = document.createElement('div');
        overlay.id = 'deaconsAppUpdateModal';
        overlay.style.cssText = [
            'position:fixed',
            'inset:0',
            'z-index:10050',
            'background:rgba(11,15,25,0.78)',
            'backdrop-filter:blur(6px)',
            'display:flex',
            'align-items:center',
            'justify-content:center',
            'padding:1.25rem'
        ].join(';');

        overlay.innerHTML = `
            <div class="glass-card" style="width:100%; max-width:440px; border-top:4px solid var(--gold); text-align:center;">
                <div style="font-size:2rem; margin-bottom:0.5rem;">${mandatory ? '⚠️' : '🚀'}</div>
                <h3 style="margin:0 0 0.5rem; color:var(--royal-blue); font-weight:900;">
                    ${mandatory ? 'تحديث إجباري مطلوب للتطبيق' : 'يتوفر إصدار جديد من التطبيق'}
                </h3>
                <p style="color:var(--text-secondary); font-size:0.92rem; margin-bottom:0.85rem;">
                    الإصدار الجديد <strong>v${release.version_name}</strong> متاح الآن للتحميل المباشر (${release.file_size_formatted || ''}).
                </p>
                <div style="text-align:right; background:var(--bg-primary); border:1px solid var(--border-color); border-radius:var(--radius-sm); padding:0.75rem; font-size:0.85rem; color:var(--text-secondary); margin-bottom:1rem; white-space:pre-line;"></div>
                <div style="display:flex; gap:0.65rem; flex-wrap:wrap; justify-content:center;">
                    <button type="button" id="deaconsUpdateNowBtn" class="btn btn-primary" style="flex:1; min-width:150px; font-weight:800;">
                        ⬇️ تحميل التحديث الآن
                    </button>
                    ${mandatory ? '' : '<button type="button" id="deaconsUpdateLaterBtn" class="btn btn-secondary">لاحقاً</button>'}
                </div>
            </div>
        `;
        overlay.querySelector('div[style*="white-space:pre-line"]').textContent = release.changelog || '';
        document.body.appendChild(overlay);

        overlay.querySelector('#deaconsUpdateNowBtn').addEventListener('click', () => {
            openExternalUrl(release.download_url || info.download_page_url);
        });

        const laterBtn = overlay.querySelector('#deaconsUpdateLaterBtn');
        if (laterBtn) {
            laterBtn.addEventListener('click', () => overlay.remove());
        }
    }

    async function checkAppUpdate(force = false) {
        if (!isNative || !plugins.App) {
            return null;
        }
        try {
            const lastChecked = parseInt(sessionStorage.getItem('deacons_update_checked_at') || '0', 10);
            if (!force && lastChecked && (Date.now() - lastChecked) < 6 * 60 * 60 * 1000) {
                return null;
            }
            const appInfo = await plugins.App.getInfo();
            const versionCode = parseInt(appInfo.build || '0', 10) || 1;
            const versionName = appInfo.version || '1.0.0';
            const res = await apiFetch(
                `/api/v1/app/version-check?platform=${encodeURIComponent(platform)}&version_code=${versionCode}&version_name=${encodeURIComponent(versionName)}`
            );
            sessionStorage.setItem('deacons_update_checked_at', String(Date.now()));
            if (res.ok) {
                const json = await res.json();
                if (json && json.data && json.data.update_available) {
                    showUpdateNotice(json.data);
                }
                return json ? json.data : null;
            }
        } catch (err) {
            // Silent fail when offline
        }
        return null;
    }

    function wireExternalLinks() {
        if (!isNative) {
            return;
        }
        const currentHost = window.location.hostname;
        document.addEventListener('click', (event) => {
            const anchor = event.target && event.target.closest ? event.target.closest('a[href]') : null;
            if (!anchor) {
                return;
            }
            const href = anchor.getAttribute('href') || '';
            if (!href || href.startsWith('#') || href.startsWith('javascript:')) {
                return;
            }
            if (href.includes('logout.php')) {
                setNativeToken(null);
                if (window.DeaconsOffline) {
                    window.DeaconsOffline.clearAllPrivateSnapshots();
                }
                return;
            }
            let parsed;
            try {
                parsed = new URL(href, window.location.origin);
            } catch (err) {
                return;
            }
            const isExternal = parsed.hostname !== currentHost;
            const isDownloadBinary = parsed.pathname.startsWith('/app/download/');
            if (isExternal || anchor.target === '_blank' || isDownloadBinary) {
                event.preventDefault();
                openExternalUrl(parsed.toString());
            }
        });
    }

    function wireNativeBackButton() {
        if (!isNative || platform !== 'android' || !plugins.App) {
            return;
        }
        let lastBackAttempt = 0;
        plugins.App.addListener('backButton', ({ canGoBack }) => {
            const openModal = document.querySelector('.modal.open, .modal.show, #deaconsAppUpdateModal:not([data-mandatory="1"])');
            if (openModal) {
                openModal.classList.remove('open', 'show');
                if (openModal.id === 'deaconsAppUpdateModal') {
                    openModal.remove();
                }
                return;
            }
            const sidebar = document.querySelector('.sidebar.active');
            const overlay = document.getElementById('sidebarOverlay');
            if (sidebar) {
                sidebar.classList.remove('active');
                if (overlay) {
                    overlay.classList.remove('active');
                }
                return;
            }
            if (canGoBack && window.history.length > 1) {
                window.history.back();
                return;
            }
            const now = Date.now();
            if (now - lastBackAttempt < 2000) {
                plugins.App.exitApp();
                return;
            }
            lastBackAttempt = now;
            const toast = document.getElementById('deaconsOfflineBanner');
            if (toast) {
                toast.textContent = 'اضغط رجوع مرة أخرى للخروج من التطبيق';
                toast.style.background = '#1e293b';
                toast.style.display = 'block';
                setTimeout(() => {
                    if (navigator.onLine) {
                        toast.style.display = 'none';
                    }
                }, 1800);
            }
        });
    }

    function wireNativeLifecycle() {
        if (!isNative) {
            return;
        }
        if (plugins.SplashScreen && typeof plugins.SplashScreen.hide === 'function') {
            plugins.SplashScreen.hide().catch(() => {});
        }
        if (plugins.App && typeof plugins.App.addListener === 'function') {
            plugins.App.addListener('appStateChange', ({ isActive }) => {
                if (isActive && window.DeaconsOffline) {
                    window.DeaconsOffline.refreshSync('native-foreground');
                    checkAppUpdate(false);
                }
            });
        }
        if (plugins.Network && typeof plugins.Network.addListener === 'function') {
            plugins.Network.addListener('networkStatusChange', (status) => {
                if (status && status.connected && window.DeaconsOffline) {
                    window.DeaconsOffline.refreshSync('native-online');
                }
            });
        }
    }

    async function dataUrlToCompressedFile(dataUrl, filename = 'capture.jpg') {
        return new Promise((resolve, reject) => {
            const img = new Image();
            img.onload = () => {
                const maxDim = 1400;
                let width = img.width;
                let height = img.height;
                if (width > maxDim || height > maxDim) {
                    const ratio = Math.min(maxDim / width, maxDim / height);
                    width = Math.round(width * ratio);
                    height = Math.round(height * ratio);
                }
                const canvas = document.createElement('canvas');
                canvas.width = width;
                canvas.height = height;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(img, 0, 0, width, height);
                canvas.toBlob(
                    (blob) => {
                        if (!blob) {
                            reject(new Error('تعذر ضغط الصورة'));
                            return;
                        }
                        resolve(new File([blob], filename, { type: 'image/jpeg' }));
                    },
                    'image/jpeg',
                    0.82
                );
            };
            img.onerror = () => reject(new Error('تعذر قراءة الصورة الملتقطة'));
            img.src = dataUrl;
        });
    }

    async function capturePhoto(sourceMode = 'PROMPT') {
        if (!isNative || !plugins.Camera) {
            return null;
        }
        const photo = await plugins.Camera.getPhoto({
            quality: 82,
            allowEditing: false,
            resultType: 'dataUrl',
            source: sourceMode,
            width: 1400,
            correctOrientation: true
        });
        if (!photo || !photo.dataUrl) {
            throw new Error('لم يتم اختيار أي صورة');
        }
        const file = await dataUrlToCompressedFile(photo.dataUrl, `photo-${Date.now()}.jpg`);
        return { file, previewUrl: photo.dataUrl };
    }

    async function getCurrentLocation() {
        if (isNative && plugins.Geolocation) {
            const perm = await plugins.Geolocation.checkPermissions();
            if (perm.location !== 'granted' && perm.coarseLocation !== 'granted') {
                const req = await plugins.Geolocation.requestPermissions();
                if (req.location !== 'granted' && req.coarseLocation !== 'granted') {
                    throw new Error('تم رفض صلاحية الموقع الجغرافي (GPS)');
                }
            }
            const pos = await plugins.Geolocation.getCurrentPosition({
                enableHighAccuracy: true,
                timeout: 12000
            });
            return {
                latitude: pos.coords.latitude,
                longitude: pos.coords.longitude,
                accuracy: pos.coords.accuracy
            };
        }

        if (!navigator.geolocation) {
            throw new Error('المتصفح الحالي لا يدعم خدمة تحديد الموقع');
        }

        return new Promise((resolve, reject) => {
            navigator.geolocation.getCurrentPosition(
                (pos) => resolve({
                    latitude: pos.coords.latitude,
                    longitude: pos.coords.longitude,
                    accuracy: pos.coords.accuracy
                }),
                (err) => {
                    if (err.code === 1) {
                        reject(new Error('تم رفض إذن الموقع الجغرافي.'));
                    } else if (err.code === 2) {
                        reject(new Error('تعذر تحديد الموقع؛ تأكد من تفعيل الـ GPS.'));
                    } else {
                        reject(new Error('انتهى وقت البحث عن إشارة الـ GPS.'));
                    }
                },
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 15000 }
            );
        });
    }

    function showRealtimeToast(title, body, targetUrl = '/') {
        const toast = document.createElement('div');
        toast.style.cssText = [
            'position:fixed',
            'top:max(1rem, env(safe-area-inset-top))',
            'left:50%',
            'transform:translateX(-50%)',
            'z-index:10040',
            'width:min(92vw, 420px)',
            'background:var(--bg-surface, #0f172a)',
            'color:var(--text-primary, #ffffff)',
            'border:1px solid var(--gold, #d4af37)',
            'border-right:4px solid var(--gold, #d4af37)',
            'border-radius:12px',
            'padding:0.85rem 1rem',
            'box-shadow:0 15px 35px rgba(0,0,0,0.35)',
            'cursor:pointer',
            'text-align:right'
        ].join(';');
        const heading = document.createElement('div');
        heading.style.cssText = 'font-weight:800; color:var(--royal-blue); font-size:0.95rem; margin-bottom:0.2rem;';
        heading.textContent = title;
        const desc = document.createElement('div');
        desc.style.cssText = 'font-size:0.83rem; color:var(--text-secondary); line-height:1.45;';
        desc.textContent = body;
        toast.appendChild(heading);
        toast.appendChild(desc);
        toast.addEventListener('click', () => {
            toast.remove();
            if (targetUrl) {
                window.location.href = targetUrl;
            }
        });
        document.body.appendChild(toast);
        setTimeout(() => toast.remove(), 5500);
    }

    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const raw = window.atob(base64);
        const output = new Uint8Array(raw.length);
        for (let i = 0; i < raw.length; i++) {
            output[i] = raw.charCodeAt(i);
        }
        return output;
    }

    let registeredPushToken = null;

    async function registerNativePushNotifications() {
        if (!isNative || !plugins.PushNotifications || getUserId() <= 0) {
            return;
        }
        try {
            let perm = await plugins.PushNotifications.checkPermissions();
            if (perm.receive === 'prompt') {
                perm = await plugins.PushNotifications.requestPermissions();
            }
            if (perm.receive !== 'granted') {
                return;
            }

            plugins.PushNotifications.addListener('registration', async (token) => {
                if (!token || !token.value) {
                    return;
                }
                registeredPushToken = token.value;
                try {
                    const info = plugins.App ? await plugins.App.getInfo() : {};
                    await apiFetch('/api/v1/devices/push-token', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            token: token.value,
                            platform,
                            device_name: navigator.userAgent.slice(0, 120),
                            app_version: info.version || '1.0.0'
                        })
                    });
                } catch (err) {
                    // Silent fallback
                }
            });

            plugins.PushNotifications.addListener('pushNotificationReceived', (notification) => {
                const title = notification.title || 'إشعار جديد';
                const body = notification.body || '';
                const url = (notification.data && notification.data.url) || '/';
                showRealtimeToast(title, body, url);
                if (window.DeaconsOffline) {
                    window.DeaconsOffline.refreshSync('push-foreground');
                }
            });

            plugins.PushNotifications.addListener('pushNotificationActionPerformed', (action) => {
                const data = action && action.notification ? action.notification.data : null;
                if (data && data.url) {
                    window.location.href = data.url;
                }
            });

            await plugins.PushNotifications.register();
        } catch (err) {
            // Optional push registration when FCM/APNs isn't provisioned yet
        }
    }

    async function enableWebPush() {
        if (isNative) {
            await registerNativePushNotifications();
            return { ok: true, message: 'تم تفعيل إشعارات التطبيق.' };
        }

        const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
        if (isIos && !isStandalone) {
            return {
                ok: false,
                message: 'على هواتف iPhone، يجب أولاً إضافة الموقع إلى الشاشة الرئيسية (Add to Home Screen) من Safari ثم فتحه من الأيقونة لتفعيل إشعارات Web Push.'
            };
        }

        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            return { ok: false, message: 'هذا المتصفح لا يدعم إشعارات الويب.' };
        }

        const perm = await Notification.requestPermission();
        if (perm !== 'granted') {
            return { ok: false, message: 'تم رفض صلاحية الإشعارات من المتصفح.' };
        }

        const keyRes = await apiFetch('/api/v1/web-push/vapid-public-key');
        if (!keyRes.ok) {
            return { ok: false, message: 'خدمة إشعارات الويب غير مفعلة على الخادم حالياً.' };
        }
        const keyData = await keyRes.json();
        if (!keyData || !keyData.enabled || !keyData.public_key) {
            return { ok: false, message: 'مفاتيح VAPID غير مهيأة بعد على الخادم.' };
        }

        const registration = await navigator.serviceWorker.ready;
        const subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(keyData.public_key)
        });

        const subJson = subscription.toJSON();
        const saveRes = await apiFetch('/api/v1/web-push/subscribe', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                endpoint: subJson.endpoint,
                keys: subJson.keys,
                content_encoding: 'aes128gcm'
            })
        });

        if (!saveRes.ok) {
            return { ok: false, message: 'تعذر حفظ اشتراك الإشعارات، يرجى تسجيل الدخول أولاً.' };
        }

        return { ok: true, message: '✅ تم تفعيل الإشعارات الفورية على هذا الجهاز بنجاح!' };
    }

    async function initRealtimeEcho() {
        const reverbKey = getMeta('reverb-key');
        const userId = getUserId();
        if (!reverbKey || userId <= 0 || typeof window.Echo !== 'function' || typeof window.Pusher !== 'function') {
            return;
        }

        try {
            const wsHost = getMeta('reverb-host') || window.location.hostname;
            const wsPort = parseInt(getMeta('reverb-port') || '8080', 10) || 8080;
            const scheme = getMeta('reverb-scheme') || 'https';
            const nativeToken = await getNativeToken();

            window.Pusher = window.Pusher;
            const echo = new window.Echo({
                broadcaster: 'reverb',
                key: reverbKey,
                wsHost,
                wsPort,
                wssPort: wsPort,
                forceTLS: scheme === 'https',
                enabledTransports: ['ws', 'wss'],
                authEndpoint: `${getBaseUrl()}/broadcasting/auth`,
                auth: {
                    headers: {
                        'X-CSRF-TOKEN': getCsrfToken(),
                        ...(nativeToken ? { Authorization: `Bearer ${nativeToken}` } : {})
                    }
                }
            });

            echo.private(`user.${userId}`)
                .listen('.notification.created', (e) => {
                    showRealtimeToast(e.title || 'إشعار جديد', e.message || '', e.url || '/student/notifications.php');
                    if (window.DeaconsOffline) {
                        window.DeaconsOffline.refreshSync('reverb-notification');
                    }
                })
                .listen('.attendance.recorded', (e) => {
                    showRealtimeToast('تم تسجيل الحضور ✅', e.message || '', '/student/attendance.php');
                    if (window.DeaconsOffline) {
                        window.DeaconsOffline.refreshSync('reverb-attendance');
                    }
                });

            echo.private('school.announcements')
                .listen('.announcement.published', (e) => {
                    showRealtimeToast(e.title || 'تنبيه إداري جديد', e.message || '', '/');
                    if (window.DeaconsOffline) {
                        window.DeaconsOffline.refreshSync('reverb-announcement');
                    }
                });

            echo.channel('app-releases')
                .listen('.release.published', (e) => {
                    showRealtimeToast('تحديث جديد للتطبيق 📱', `الإصدار v${e.versionName || ''} متاح الآن للتحميل.`, '/download-app');
                });

            window.DeaconsEcho = echo;
        } catch (err) {
            // Non-blocking fallback when Reverb socket is offline
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        syncStatusBarTheme();
        const themeBtn = document.getElementById('themeToggle');
        if (themeBtn) {
            themeBtn.addEventListener('click', () => setTimeout(syncStatusBarTheme, 60));
        }

        document.querySelectorAll('a[href*="logout.php"]').forEach((link) => {
            link.addEventListener('click', () => {
                if (registeredPushToken) {
                    apiFetch('/api/v1/devices/push-token', {
                        method: 'DELETE',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ token: registeredPushToken })
                    }).catch(() => {});
                }
            });
        });

        document.querySelectorAll('[data-enable-webpush="true"]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const statusEl = document.getElementById('webPushStatus');
                btn.disabled = true;
                try {
                    const result = await enableWebPush();
                    if (statusEl) {
                        statusEl.textContent = result.message;
                        statusEl.style.color = result.ok ? '#059669' : '#d97706';
                    }
                } finally {
                    btn.disabled = false;
                }
            });
        });

        wireExternalLinks();
        wireNativeBackButton();
        wireNativeLifecycle();
        syncSanctumBridgeSession();
        checkAppUpdate(false);
        registerNativePushNotifications();
        initRealtimeEcho();
    });

    window.DeaconsMobile = {
        isNative,
        platform,
        plugins,
        apiFetch,
        openExternalUrl,
        getNativeToken,
        setNativeToken,
        capturePhoto,
        getCurrentLocation,
        checkAppUpdate,
        enableWebPush
    };
})();
