// Camera QR Scanner Component using HTML5 MediaDevices + jsQR + Capacitor Camera fallback
document.addEventListener('DOMContentLoaded', () => {
    const video = document.getElementById('qrVideo');
    const startBtn = document.getElementById('startScanBtn');
    const stopBtn = document.getElementById('stopScanBtn');
    const scanStatus = document.getElementById('scanStatus');
    const manualInput = document.getElementById('manualTokenInput');
    const manualBtn = document.getElementById('manualSubmitBtn');

    let stream = null;
    let scanning = false;
    let rafId = null;
    let lastScanAt = 0;
    let lastToken = '';
    let lastScanTs = 0;

    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d', { willReadFrequently: true });

    function setStatus(text) {
        if (scanStatus) {
            scanStatus.innerText = text;
        }
    }

    function stopCameraStream() {
        scanning = false;
        if (rafId) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        if (stream) {
            stream.getTracks().forEach((track) => track.stop());
            stream = null;
        }
        if (video) {
            video.srcObject = null;
        }
        if (startBtn) startBtn.style.display = 'inline-flex';
        if (stopBtn) stopBtn.style.display = 'none';
    }

    function decodeFrameLoop(now) {
        if (!scanning || !video) {
            return;
        }

        if (now - lastScanAt >= 120 && video.readyState >= 2 && video.videoWidth > 0 && typeof window.jsQR === 'function') {
            lastScanAt = now;
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
            const code = window.jsQR(imgData.data, imgData.width, imgData.height, {
                inversionAttempts: 'dontInvert'
            });

            if (code && code.data) {
                const token = String(code.data).trim();
                const currentTime = Date.now();
                if (token && (token !== lastToken || (currentTime - lastScanTs) > 3500)) {
                    lastToken = token;
                    lastScanTs = currentTime;
                    if (navigator.vibrate) {
                        navigator.vibrate(60);
                    }
                    processScannedToken(token);
                }
            }
        }

        rafId = requestAnimationFrame(decodeFrameLoop);
    }

    async function ensureNativeCameraPermission() {
        const cap = window.DeaconsMobile;
        if (!cap || !cap.isNative || !cap.plugins || !cap.plugins.Camera) {
            return true;
        }
        try {
            const status = await cap.plugins.Camera.checkPermissions();
            if (status.camera === 'granted') {
                return true;
            }
            const req = await cap.plugins.Camera.requestPermissions({ permissions: ['camera'] });
            return req.camera === 'granted';
        } catch (err) {
            return true;
        }
    }

    async function scanViaNativeSnapshot() {
        if (!window.DeaconsMobile || !window.DeaconsMobile.capturePhoto) {
            return;
        }
        try {
            setStatus('جاري فتح كاميرا الهاتف لالتقاط رمز QR...');
            const result = await window.DeaconsMobile.capturePhoto('CAMERA');
            if (!result || !result.previewUrl) {
                return;
            }
            const img = new Image();
            img.onload = () => {
                if (typeof window.jsQR !== 'function') {
                    setStatus('مكتبة فك التشفير غير محملة.');
                    return;
                }
                canvas.width = img.width;
                canvas.height = img.height;
                ctx.drawImage(img, 0, 0);
                const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
                const decoded = window.jsQR(imgData.data, imgData.width, imgData.height, {
                    inversionAttempts: 'attemptBoth'
                });
                if (decoded && decoded.data) {
                    processScannedToken(String(decoded.data).trim());
                } else {
                    alert('لم يتم العثور على رمز QR واضح في الصورة الملتقطة. يرجى التقريب والمحاولة مجدداً.');
                    setStatus('تعذر قراءة الكود من الصورة');
                }
            };
            img.src = result.previewUrl;
        } catch (err) {
            alert(err && err.message ? err.message : 'تم إلغاء التصوير أو تعذر الوصول للكاميرا.');
            setStatus('الكاميرا متوقفة');
        }
    }

    // Inject native snapshot QR button when running inside Capacitor
    if (startBtn && startBtn.parentElement && window.DeaconsMobile && window.DeaconsMobile.isNative) {
        const snapBtn = document.createElement('button');
        snapBtn.type = 'button';
        snapBtn.className = 'btn btn-secondary btn-sm';
        snapBtn.style.marginInlineStart = '0.35rem';
        snapBtn.innerHTML = '📸 التقاط صورة للكود';
        snapBtn.addEventListener('click', scanViaNativeSnapshot);
        startBtn.parentElement.appendChild(snapBtn);
    }

    if (startBtn && video) {
        startBtn.addEventListener('click', async () => {
            try {
                const allowed = await ensureNativeCameraPermission();
                if (!allowed) {
                    alert('يرجى السماح بصلاحية الكاميرا من إعدادات الهاتف لتفعيل قارئ الـ QR.');
                    setStatus('تم رفض صلاحية الكاميرا');
                    return;
                }

                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    if (window.DeaconsMobile && window.DeaconsMobile.isNative) {
                        await scanViaNativeSnapshot();
                        return;
                    }
                    throw new Error('المتصفح لا يدعم بث الكاميرا المباشر.');
                }

                stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: { ideal: 'environment' },
                        width: { ideal: 1280 },
                        height: { ideal: 720 }
                    },
                    audio: false
                });
                video.srcObject = stream;
                video.setAttribute('playsinline', 'true');
                video.muted = true;
                await video.play();
                scanning = true;
                setStatus('الكاميرا تعمل... وجّه كود الشماس داخل الإطار');
                startBtn.style.display = 'none';
                if (stopBtn) stopBtn.style.display = 'inline-flex';
                rafId = requestAnimationFrame(decodeFrameLoop);
            } catch (err) {
                setStatus('تعذر فتح البث المباشر للكاميرا');
                alert('لم يتم التمكن من الوصول لكاميرا الجهاز المباشرة. يرجى إعطاء صلاحية الكاميرا أو استخدام الإدخال اليدوي / التقاط صورة.');
            }
        });
    }

    if (stopBtn) {
        stopBtn.addEventListener('click', () => {
            stopCameraStream();
            setStatus('تم إيقاف الكاميرا');
        });
    }

    if (manualBtn && manualInput) {
        manualBtn.addEventListener('click', () => {
            const val = manualInput.value.trim();
            if (val) {
                processScannedToken(val);
            } else {
                alert('يرجى كتابة كود الـ QR أولاً');
            }
        });
    }

    window.addEventListener('beforeunload', stopCameraStream);
});

function processScannedToken(token) {
    const baseUrl = document.querySelector('meta[name="base-url"]')?.getAttribute('content') || '../';
    const scanStatus = document.getElementById('scanStatus');
    if (scanStatus) scanStatus.innerText = 'جاري التحقق من كود الشماس...';

    const checkLesson = document.getElementById('scanCheckLesson')?.checked ?? true;
    const checkPamphlet = document.getElementById('scanCheckPamphlet')?.checked ?? false;
    const checkLiturgy = document.getElementById('scanCheckLiturgy')?.checked ?? false;

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const requestFn = (window.DeaconsMobile && typeof window.DeaconsMobile.apiFetch === 'function')
        ? (url, opts) => window.DeaconsMobile.apiFetch('/api/scan_attendance.php', opts)
        : (url, opts) => fetch(url, opts);

    requestFn(baseUrl + 'api/scan_attendance.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken
        },
        body: JSON.stringify({
            csrf_token: csrfToken,
            qr_token: token,
            attended_lesson: checkLesson,
            attended_pamphlet: checkPamphlet,
            attended_liturgy: checkLiturgy
        })
    })
        .then((res) => res.json())
        .then((data) => {
            if (data.status === 'success' || data.status === 'warning') {
                const stu = data.student;
                showScanResultModal(data.message, stu, data.scanned_at, data.status, data.points_awarded);
                if (scanStatus) scanStatus.innerText = data.message;
            } else {
                alert(data.message || 'كود QR غير صحيح');
                if (scanStatus) scanStatus.innerText = 'فشل التعرف على الكود';
            }
        })
        .catch((err) => {
            console.error('Scan process error:', err);
            alert('حدث خطأ في الاتصال بالسيرفر');
        });
}

function showScanResultModal(message, student, timeStr, statusType, pointsAwarded) {
    let resultModal = document.getElementById('scanResultModal');
    if (!resultModal) {
        resultModal = document.createElement('div');
        resultModal.id = 'scanResultModal';
        resultModal.className = 'glass-card';
        resultModal.style.position = 'fixed';
        resultModal.style.top = '50%';
        resultModal.style.left = '50%';
        resultModal.style.transform = 'translate(-50%, -50%)';
        resultModal.style.zIndex = '9999';
        resultModal.style.maxWidth = '420px';
        resultModal.style.width = '90%';
        resultModal.style.textAlign = 'center';
        resultModal.style.boxShadow = '0 20px 50px rgba(0,0,0,0.5)';
        resultModal.style.border = '2px solid var(--gold)';
        document.body.appendChild(resultModal);
    }

    const badgeClass = (statusType === 'success') ? 'badge-success' : 'badge-warning';
    const pointsBadge = (pointsAwarded !== undefined && pointsAwarded > 0)
        ? `<div style="margin:0.8rem 0;"><span class="badge badge-gold" style="font-size:1.1rem; padding:0.4rem 1rem;">🪙 +${pointsAwarded} طايو مكتسب!</span></div>`
        : '';

    resultModal.innerHTML = `
        <div style="padding: 1.5rem;">
            <span class="badge ${badgeClass}" style="margin-bottom: 0.8rem; font-size: 0.95rem; display:block; white-space:normal; line-height:1.5;">${message}</span>
            ${pointsBadge}
            <h3 style="margin-top:0.5rem; color:var(--royal-blue); font-weight:800;">${student.full_name}</h3>
            <p style="color:var(--text-muted); font-size:0.9rem; margin-bottom:1.2rem;">وقت المسح: ${timeStr || ''}</p>
            <button type="button" class="btn btn-primary" onclick="document.getElementById('scanResultModal').remove()">حسناً</button>
        </div>
    `;
}
