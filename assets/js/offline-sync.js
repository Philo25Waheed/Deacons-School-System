(function () {
    'use strict';

    const USER_PREFIX = 'deacons_offline_v1_u';
    const PUBLIC_PREFIX = 'deacons_public_v1_';
    const DEFAULT_USER_TTL_MS = 12 * 60 * 60 * 1000;
    const DEFAULT_PUBLIC_TTL_MS = 24 * 60 * 60 * 1000;
    const FORBIDDEN_KEYS = /(password|token|secret|csrf|authorization|cookie|payment|exam_answers)/i;

    function getMetaContent(name) {
        const el = document.querySelector(`meta[name="${name}"]`);
        return el ? el.getAttribute('content') : null;
    }

    function getCurrentUserId() {
        const raw = getMetaContent('auth-user-id');
        const id = parseInt(raw || '0', 10);
        return Number.isFinite(id) && id > 0 ? id : 0;
    }

    function clearAllPrivateSnapshots() {
        try {
            const keysToRemove = [];
            for (let i = 0; i < localStorage.length; i++) {
                const key = localStorage.key(i);
                if (key && key.startsWith(USER_PREFIX)) {
                    keysToRemove.push(key);
                }
            }
            keysToRemove.forEach((key) => localStorage.removeItem(key));
        } catch (err) {
            // Storage quota / privacy mode fallback
        }

        if (navigator.serviceWorker && navigator.serviceWorker.controller) {
            navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_PRIVATE_CACHE' });
        }
    }

    function purgeOtherUsers(activeUserId) {
        try {
            const activePrefix = activeUserId > 0 ? `${USER_PREFIX}${activeUserId}_` : '__none__';
            const keysToRemove = [];
            for (let i = 0; i < localStorage.length; i++) {
                const key = localStorage.key(i);
                if (key && key.startsWith(USER_PREFIX) && !key.startsWith(activePrefix)) {
                    keysToRemove.push(key);
                }
            }
            keysToRemove.forEach((key) => localStorage.removeItem(key));
        } catch (err) {
            // Ignore storage errors
        }
    }

    function sanitizeDataForStorage(data) {
        if (data === null || data === undefined) {
            return null;
        }
        if (Array.isArray(data)) {
            return data.map(sanitizeDataForStorage);
        }
        if (typeof data === 'object') {
            const clean = {};
            Object.keys(data).forEach((key) => {
                if (!FORBIDDEN_KEYS.test(key)) {
                    clean[key] = sanitizeDataForStorage(data[key]);
                }
            });
            return clean;
        }
        return data;
    }

    function saveUserSnapshot(snapshotKey, payload, ttlMs = DEFAULT_USER_TTL_MS) {
        const userId = getCurrentUserId();
        if (userId <= 0) {
            return false;
        }
        try {
            const record = {
                user_id: userId,
                saved_at: Date.now(),
                expires_at: Date.now() + ttlMs,
                data: sanitizeDataForStorage(payload)
            };
            localStorage.setItem(`${USER_PREFIX}${userId}_${snapshotKey}`, JSON.stringify(record));
            return true;
        } catch (err) {
            return false;
        }
    }

    function loadUserSnapshot(snapshotKey) {
        const userId = getCurrentUserId();
        if (userId <= 0) {
            return null;
        }
        const storageKey = `${USER_PREFIX}${userId}_${snapshotKey}`;
        try {
            const raw = localStorage.getItem(storageKey);
            if (!raw) {
                return null;
            }
            const parsed = JSON.parse(raw);
            if (!parsed || parsed.user_id !== userId || Date.now() > (parsed.expires_at || 0)) {
                localStorage.removeItem(storageKey);
                return null;
            }
            return parsed;
        } catch (err) {
            return null;
        }
    }

    function savePublicSnapshot(snapshotKey, payload, ttlMs = DEFAULT_PUBLIC_TTL_MS) {
        try {
            const record = {
                saved_at: Date.now(),
                expires_at: Date.now() + ttlMs,
                data: sanitizeDataForStorage(payload)
            };
            localStorage.setItem(`${PUBLIC_PREFIX}${snapshotKey}`, JSON.stringify(record));
            return true;
        } catch (err) {
            return false;
        }
    }

    function loadPublicSnapshot(snapshotKey) {
        const storageKey = `${PUBLIC_PREFIX}${snapshotKey}`;
        try {
            const raw = localStorage.getItem(storageKey);
            if (!raw) {
                return null;
            }
            const parsed = JSON.parse(raw);
            if (!parsed || Date.now() > (parsed.expires_at || 0)) {
                localStorage.removeItem(storageKey);
                return null;
            }
            return parsed;
        } catch (err) {
            return null;
        }
    }

    function ensureOfflineBanner() {
        let banner = document.getElementById('deaconsOfflineBanner');
        if (banner) {
            return banner;
        }
        banner = document.createElement('div');
        banner.id = 'deaconsOfflineBanner';
        banner.setAttribute('role', 'status');
        banner.style.cssText = [
            'display:none',
            'position:fixed',
            'bottom:max(1rem, env(safe-area-inset-bottom))',
            'left:50%',
            'transform:translateX(-50%)',
            'z-index:9999',
            'background:#0f172a',
            'color:#ffffff',
            'border:1px solid rgba(212,175,55,0.55)',
            'border-radius:999px',
            'padding:0.55rem 1.15rem',
            'font-family:Cairo,sans-serif',
            'font-size:0.85rem',
            'font-weight:700',
            'box-shadow:0 10px 25px rgba(0,0,0,0.35)',
            'max-width:92vw',
            'text-align:center'
        ].join(';');
        document.body.appendChild(banner);
        return banner;
    }

    function updateConnectivityUI() {
        const banner = ensureOfflineBanner();
        if (!navigator.onLine) {
            banner.innerHTML = '📡 وضع عدم الاتصال (للقراءة فقط) — بعض الميزات تتطلب إنترنت';
            banner.style.background = '#0f172a';
            banner.style.display = 'block';
        } else {
            banner.style.display = 'none';
        }
    }

    let lastSyncRunAt = 0;
    async function refreshSync(reason = 'manual') {
        if (!navigator.onLine) {
            updateConnectivityUI();
            return;
        }
        const now = Date.now();
        if (now - lastSyncRunAt < 5000 && reason !== 'online') {
            return;
        }
        lastSyncRunAt = now;

        const baseUrl = (getMetaContent('base-url') || '/').replace(/\/$/, '');

        // Refresh public liturgical summary silently
        try {
            const res = await fetch(`${baseUrl}/api/liturgical/today`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin'
            });
            if (res.ok) {
                const payload = await res.json();
                if (payload && payload.data) {
                    savePublicSnapshot('liturgical_today', payload.data);
                }
            }
        } catch (err) {
            // Silent fallback when endpoint is unreachable
        }

        // Refresh user-scoped read-only snapshot if authenticated
        const userId = getCurrentUserId();
        if (userId > 0) {
            try {
                const existing = loadUserSnapshot('sync_state');
                const sinceParam = existing && existing.data && existing.data.synced_at
                    ? `?since=${encodeURIComponent(existing.data.synced_at)}`
                    : '';
                const endpoint = sinceParam ? '/api/v1/sync/changes' + sinceParam : '/api/v1/sync/bootstrap';
                const syncRes = (window.DeaconsMobile && typeof window.DeaconsMobile.apiFetch === 'function')
                    ? await window.DeaconsMobile.apiFetch(endpoint)
                    : await fetch(`${baseUrl}${endpoint}`, {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin'
                    });

                if (syncRes.ok) {
                    const syncPayload = await syncRes.json();
                    if (syncPayload && syncPayload.status === 'success') {
                        saveUserSnapshot('sync_state', syncPayload);
                        window.dispatchEvent(new CustomEvent('deacons:sync-completed', {
                            detail: syncPayload
                        }));
                    }
                }
            } catch (err) {
                // Keep previously saved snapshot in offline mode
            }
        }

        window.dispatchEvent(new CustomEvent('deacons:sync-requested', {
            detail: { reason, userId, timestamp: now }
        }));
    }

    document.addEventListener('DOMContentLoaded', () => {
        const shouldClear = getMetaContent('mobile-clear-cache') === '1'
            || new URLSearchParams(window.location.search).has('logged_out');
        const userId = getCurrentUserId();

        if (shouldClear || userId === 0) {
            clearAllPrivateSnapshots();
        } else {
            purgeOtherUsers(userId);
        }

        // Proactively scrub user snapshots right when user clicks any logout link
        document.querySelectorAll('a[href*="logout.php"]').forEach((link) => {
            link.addEventListener('click', () => {
                clearAllPrivateSnapshots();
            });
        });

        updateConnectivityUI();
        refreshSync('boot');
    });

    window.addEventListener('online', () => {
        updateConnectivityUI();
        const banner = ensureOfflineBanner();
        banner.textContent = '✅ عاد الاتصال بالإنترنت — جاري تحديث البيانات تلقائياً...';
        banner.style.background = '#065f46';
        banner.style.display = 'block';
        setTimeout(() => {
            if (navigator.onLine) {
                banner.style.display = 'none';
            }
        }, 2800);
        refreshSync('online');
    });

    window.addEventListener('offline', updateConnectivityUI);

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && navigator.onLine) {
            refreshSync('foreground');
        }
    });

    window.DeaconsOffline = {
        getCurrentUserId,
        saveUserSnapshot,
        loadUserSnapshot,
        savePublicSnapshot,
        loadPublicSnapshot,
        clearAllPrivateSnapshots,
        refreshSync
    };
})();
