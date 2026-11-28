(function () {
    'use strict';

    async function compressFileIfLarge(file) {
        if (!file || !file.type || !file.type.startsWith('image/')) {
            return { file, previewUrl: '' };
        }
        return new Promise((resolve) => {
            const reader = new FileReader();
            reader.onload = () => {
                const rawUrl = String(reader.result || '');
                if (file.size <= 900 * 1024) {
                    resolve({ file, previewUrl: rawUrl });
                    return;
                }
                const img = new Image();
                img.onload = () => {
                    const maxDim = 1400;
                    let w = img.width;
                    let h = img.height;
                    if (w > maxDim || h > maxDim) {
                        const r = Math.min(maxDim / w, maxDim / h);
                        w = Math.round(w * r);
                        h = Math.round(h * r);
                    }
                    const canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    canvas.getContext('2d').drawImage(img, 0, 0, w, h);
                    canvas.toBlob(
                        (blob) => {
                            if (!blob) {
                                resolve({ file, previewUrl: rawUrl });
                                return;
                            }
                            const compressed = new File(
                                [blob],
                                file.name.replace(/\.[^.]+$/, '') + '.jpg',
                                { type: 'image/jpeg' }
                            );
                            resolve({ file: compressed, previewUrl: canvas.toDataURL('image/jpeg', 0.82) });
                        },
                        'image/jpeg',
                        0.82
                    );
                };
                img.onerror = () => resolve({ file, previewUrl: rawUrl });
                img.src = rawUrl;
            };
            reader.readAsDataURL(file);
        });
    }

    function assignFileToInput(input, file) {
        if (typeof DataTransfer === 'undefined') {
            return;
        }
        const dt = new DataTransfer();
        dt.items.add(file);
        input.files = dt.files;
    }

    function enhanceImageInput(input) {
        if (input.dataset.cameraEnhanced === '1') {
            return;
        }
        input.dataset.cameraEnhanced = '1';

        const container = document.createElement('div');
        container.className = 'deacons-camera-helper';
        container.style.cssText = 'margin-top:0.5rem; display:flex; flex-direction:column; gap:0.5rem;';

        const actions = document.createElement('div');
        actions.style.cssText = 'display:flex; gap:0.45rem; flex-wrap:wrap;';

        const previewWrap = document.createElement('div');
        previewWrap.style.cssText = 'display:none; align-items:center; gap:0.65rem; padding:0.45rem; border:1px solid var(--border-color); border-radius:var(--radius-sm); background:var(--bg-primary);';

        const previewImg = document.createElement('img');
        previewImg.alt = 'معاينة الصورة المختارة';
        previewImg.style.cssText = 'width:56px; height:56px; object-fit:cover; border-radius:8px; border:1px solid var(--gold);';

        const previewMeta = document.createElement('small');
        previewMeta.style.cssText = 'color:var(--text-secondary); font-size:0.8rem; flex:1;';

        const clearBtn = document.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'btn btn-secondary btn-sm';
        clearBtn.textContent = 'حذف';
        clearBtn.addEventListener('click', () => {
            input.value = '';
            previewWrap.style.display = 'none';
            previewImg.src = '';
        });

        previewWrap.appendChild(previewImg);
        previewWrap.appendChild(previewMeta);
        previewWrap.appendChild(clearBtn);

        function showPreview(file, previewUrl) {
            if (!previewUrl) {
                return;
            }
            const kb = Math.round(file.size / 1024);
            previewImg.src = previewUrl;
            previewMeta.textContent = `${file.name} (${kb} كيلوبايت — جاهزة للرفع)`;
            previewWrap.style.display = 'flex';
        }

        input.addEventListener('change', async () => {
            if (!input.files || !input.files[0]) {
                previewWrap.style.display = 'none';
                return;
            }
            const original = input.files[0];
            const { file, previewUrl } = await compressFileIfLarge(original);
            if (file !== original) {
                assignFileToInput(input, file);
            }
            showPreview(file, previewUrl);
        });

        if (window.DeaconsMobile && window.DeaconsMobile.isNative && window.DeaconsMobile.capturePhoto) {
            const camBtn = document.createElement('button');
            camBtn.type = 'button';
            camBtn.className = 'btn btn-secondary btn-sm';
            camBtn.textContent = '📷 التقاط بالكاميرا';
            camBtn.addEventListener('click', async () => {
                try {
                    const captured = await window.DeaconsMobile.capturePhoto('CAMERA');
                    if (captured && captured.file) {
                        assignFileToInput(input, captured.file);
                        showPreview(captured.file, captured.previewUrl);
                    }
                } catch (err) {
                    alert(err && err.message ? err.message : 'تعذر التقاط الصورة بالكاميرا.');
                }
            });

            const galleryBtn = document.createElement('button');
            galleryBtn.type = 'button';
            galleryBtn.className = 'btn btn-secondary btn-sm';
            galleryBtn.textContent = '🖼️ اختيار من المعرض';
            galleryBtn.addEventListener('click', async () => {
                try {
                    const picked = await window.DeaconsMobile.capturePhoto('PHOTOS');
                    if (picked && picked.file) {
                        assignFileToInput(input, picked.file);
                        showPreview(picked.file, picked.previewUrl);
                    }
                } catch (err) {
                    alert(err && err.message ? err.message : 'تعذر اختيار الصورة من المعرض.');
                }
            });

            actions.appendChild(camBtn);
            actions.appendChild(galleryBtn);
            container.appendChild(actions);
        }

        container.appendChild(previewWrap);
        input.insertAdjacentElement('afterend', container);
    }

    function wireGpsButtons() {
        document.querySelectorAll('[data-gps-capture="true"]').forEach((btn) => {
            if (btn.dataset.gpsWired === '1') {
                return;
            }
            btn.dataset.gpsWired = '1';

            btn.addEventListener('click', async () => {
                const form = btn.closest('form');
                const statusEl = form ? form.querySelector('[data-gps-status]') : null;
                const latInput = form ? form.querySelector('input[name="latitude"]') : null;
                const lngInput = form ? form.querySelector('input[name="longitude"]') : null;
                const accInput = form ? form.querySelector('input[name="location_accuracy"]') : null;

                btn.disabled = true;
                if (statusEl) {
                    statusEl.textContent = 'جاري تحديد الموقع عبر GPS...';
                    statusEl.style.color = 'var(--royal-blue)';
                }

                try {
                    const loc = await (window.DeaconsMobile
                        ? window.DeaconsMobile.getCurrentLocation()
                        : new Promise((resolve, reject) => {
                            if (!navigator.geolocation) {
                                reject(new Error('المتصفح لا يدعم تحديد الموقع.'));
                                return;
                            }
                            navigator.geolocation.getCurrentPosition(
                                (p) => resolve({
                                    latitude: p.coords.latitude,
                                    longitude: p.coords.longitude,
                                    accuracy: p.coords.accuracy
                                }),
                                () => reject(new Error('تعذر الحصول على الموقع أو تم رفض الإذن.')),
                                { enableHighAccuracy: true, timeout: 12000 }
                            );
                        }));

                    if (latInput) latInput.value = loc.latitude.toFixed(7);
                    if (lngInput) lngInput.value = loc.longitude.toFixed(7);
                    if (accInput) accInput.value = Math.round(loc.accuracy || 0);

                    if (statusEl) {
                        statusEl.textContent = `✅ تم تحديد الموقع (${loc.latitude.toFixed(5)}, ${loc.longitude.toFixed(5)}) — الدقة ±${Math.round(loc.accuracy || 0)} م`;
                        statusEl.style.color = '#059669';
                    }
                } catch (err) {
                    if (statusEl) {
                        statusEl.textContent = `⚠️ ${err && err.message ? err.message : 'تعذر الوصول للموقع الجغرافي.'}`;
                        statusEl.style.color = '#dc2626';
                    }
                } finally {
                    btn.disabled = false;
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('input[type="file"][accept*="image"]').forEach(enhanceImageInput);
        wireGpsButtons();
    });
})();
