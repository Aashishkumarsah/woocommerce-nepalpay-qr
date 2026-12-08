/**
 * Frontend controller for NEPALPAY Dynamic QR checkout:
 * - Initiates dynamic QR via WordPress REST /initiate
 * - Renders qrImage or falls back to local SVG QR encoder
 * - Watches payment confirmation via Server-Sent Events (SSE) or server polling
 * - Never holds WebSocket credentials or connects directly from browser to NCHL
 */
(function (root) {
    'use strict';

    function classifyWsTxnRecord(record) {
        if (!record || typeof record !== 'object') {
            return { phase: 'unknown', isPaid: false };
        }
        var status = String(record.status || '').toUpperCase();
        var debitStatus = String(record.debit_status || '');
        if (status === 'COMPLETED' && debitStatus === '000') {
            return { phase: 'completed', isPaid: true, record: record };
        }
        if (status === 'FAILED') {
            return { phase: 'failed', isPaid: false, record: record };
        }
        if (status === 'PARSED') {
            return { phase: 'parsed', isPaid: false, record: record };
        }
        if (status === 'ENTR') {
            return { phase: 'entr', isPaid: false, record: record };
        }
        return { phase: 'pending', isPaid: false, record: record };
    }

    function formatCountdown(secondsLeft) {
        var s = Math.max(0, Math.floor(secondsLeft));
        var mins = Math.floor(s / 60);
        var secs = s % 60;
        return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
    }

    function isSafeAssetUrl(url) {
        if (!url || typeof url !== 'string') return false;
        var s = url.trim();
        return /^https?:\/\//i.test(s) || /^\/(?!\/)/.test(s);
    }

    function isSafeRedirectUrl(url) {
        if (!isSafeAssetUrl(url)) return false;
        var s = url.trim();
        try {
            if (root && root.location && root.location.origin && root.location.origin !== 'null' && typeof URL === 'function') {
                var resolved = new URL(s, root.location.origin);
                return resolved.origin === root.location.origin;
            }
        } catch (e) {
            return false;
        }
        return true;
    }

    function parsePopupHash(raw) {
        if (!raw || typeof raw !== 'string') return null;
        var idx = raw.indexOf('#nepalpay-qr-pay=');
        if (idx === -1) return null;
        var frag = raw.slice(idx);
        var m = /^#nepalpay-qr-pay=([1-9]\d*)\.([A-Za-z0-9_.-]{6,128})$/.exec(frag);
        if (!m) return null;
        return {
            orderId: parseInt(m[1], 10),
            orderKey: m[2]
        };
    }

    function shouldUsePopupMode(modalCfg, viewportWidth) {
        if (!modalCfg || typeof modalCfg !== 'object') return false;
        var mode = String(modalCfg.displayMode || 'dedicated_page');
        if (mode === 'popup_always') return true;
        if (mode === 'smart_auto') {
            var w = typeof viewportWidth === 'number'
                ? viewportWidth
                : (typeof root !== 'undefined' && root.innerWidth ? root.innerWidth : 1024);
            return w > 768;
        }
        return false;
    }

    function isIosDevice() {
        if (typeof navigator === 'undefined') return false;
        var ua = navigator.userAgent || '';
        return /iPad|iPhone|iPod/.test(ua)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }

    function canvasToPngBlob(canvas) {
        return new Promise(function (resolve, reject) {
            if (typeof canvas.toBlob === 'function') {
                canvas.toBlob(function (blob) {
                    if (blob) resolve(blob);
                    else reject(new Error('PNG encode failed'));
                }, 'image/png');
            } else {
                try {
                    var dataUrl = canvas.toDataURL('image/png');
                    var parts = dataUrl.split(',');
                    var bin = root.atob(parts[1]);
                    var arr = new Uint8Array(bin.length);
                    for (var i = 0; i < bin.length; i++) arr[i] = bin.charCodeAt(i);
                    resolve(new Blob([arr], { type: 'image/png' }));
                } catch (e) {
                    reject(e);
                }
            }
        });
    }

    function loadQrImageForCanvas(src, allowCors) {
        return new Promise(function (resolve) {
            if (!src || typeof Image === 'undefined') {
                resolve(null);
                return;
            }
            var img = new Image();
            if (allowCors) img.crossOrigin = 'anonymous';
            img.onload = function () { resolve(img); };
            img.onerror = function () { resolve(null); };
            img.src = src;
        });
    }

    function buildBrandedQrPngBlob(tx, widgetCfg) {
        if (typeof document === 'undefined' || !tx) {
            return Promise.reject(new Error('Document unavailable'));
        }
        var modalCfg = (typeof root !== 'undefined' && root.NepalpayQRModalConfig) ? root.NepalpayQRModalConfig : {};
        var logoSrc = widgetCfg.logoUrl || tx.logo_url || modalCfg.logoUrl || '';
        var merchantName = widgetCfg.merchantName || modalCfg.merchantName || '';
        var canEncodeMatrix = !!(tx.qr_string && root.NepalpayQREncoder && typeof root.NepalpayQREncoder.encodeMatrix === 'function');

        var logoPromise = logoSrc ? loadQrImageForCanvas(logoSrc, true) : Promise.resolve(null);
        var qrImgPromise = (!canEncodeMatrix && tx.qr_image && isSafeQrDataUri(tx.qr_image))
            ? loadQrImageForCanvas(tx.qr_image, false)
            : Promise.resolve(null);

        return Promise.all([logoPromise, qrImgPromise]).then(function (loaded) {
            var logoImg = loaded[0];
            var rawQrImg = loaded[1];

            if (!canEncodeMatrix && !rawQrImg) {
                return Promise.reject(new Error('QR image unavailable'));
            }

            function renderSlip(useLogo) {
                var canvas = document.createElement('canvas');
                canvas.width = 900;
                canvas.height = 1140;
                var ctx = canvas.getContext('2d');
                if (!ctx) {
                    return Promise.reject(new Error('Canvas context unavailable'));
                }

                ctx.fillStyle = '#ffffff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);

                ctx.strokeStyle = '#e2e8f0';
                ctx.lineWidth = 4;
                ctx.strokeRect(18, 18, canvas.width - 36, canvas.height - 36);

                var topY = 58;
                if (useLogo && logoImg && logoImg.naturalWidth > 0 && logoImg.naturalHeight > 0) {
                    var targetH = 88;
                    var targetW = Math.min(260, Math.round((logoImg.naturalWidth / logoImg.naturalHeight) * targetH));
                    ctx.drawImage(logoImg, (canvas.width - targetW) / 2, topY, targetW, targetH);
                    topY += targetH + 26;
                } else {
                    ctx.fillStyle = '#14539e';
                    ctx.font = 'bold 42px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
                    ctx.textAlign = 'center';
                    ctx.fillText('NEPALPAY QR', canvas.width / 2, topY + 42);
                    topY += 74;
                }

                ctx.textAlign = 'center';
                if (merchantName) {
                    ctx.fillStyle = '#0f172a';
                    ctx.font = 'bold 30px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
                    ctx.fillText(String(merchantName).slice(0, 42), canvas.width / 2, topY + 12);
                    topY += 46;
                }

                ctx.fillStyle = '#475569';
                ctx.font = '600 24px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
                var subLine = tx.order_number ? ('Order #' + tx.order_number) : 'Dynamic QR Payment';
                ctx.fillText(subLine, canvas.width / 2, topY + 6);
                topY += 38;

                ctx.fillStyle = '#0f172a';
                ctx.font = 'bold 46px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
                ctx.fillText('NPR ' + String(tx.amount || ''), canvas.width / 2, topY + 38);
                topY += 74;

                var qrSize = 600;
                var qrX = (canvas.width - qrSize) / 2;
                var qrY = topY;
                ctx.fillStyle = '#ffffff';
                ctx.fillRect(qrX, qrY, qrSize, qrSize);

                if (canEncodeMatrix) {
                    var encoded = root.NepalpayQREncoder.encodeMatrix(tx.qr_string);
                    var quiet = 8;
                    var totalMod = encoded.size + quiet * 2;
                    var cell = Math.floor(qrSize / totalMod);
                    var padOffset = Math.floor((qrSize - cell * encoded.size) / 2);
                    ctx.fillStyle = '#000000';
                    for (var r = 0; r < encoded.size; r++) {
                        for (var c = 0; c < encoded.size; c++) {
                            if (encoded.grid[r][c]) {
                                ctx.fillRect(qrX + padOffset + c * cell, qrY + padOffset + r * cell, cell, cell);
                            }
                        }
                    }
                } else if (rawQrImg) {
                    var padPx = 40;
                    ctx.drawImage(rawQrImg, qrX + padPx, qrY + padPx, qrSize - padPx * 2, qrSize - padPx * 2);
                }

                var footerY = qrY + qrSize + 44;
                ctx.fillStyle = '#334155';
                ctx.font = '600 23px monospace';
                ctx.fillText('Ref: ' + String(tx.bill_number || ''), canvas.width / 2, footerY);

                ctx.fillStyle = '#b45309';
                ctx.font = 'bold 21px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
                ctx.fillText('Single-use QR — do not pay twice', canvas.width / 2, footerY + 42);

                return canvasToPngBlob(canvas);
            }

            return renderSlip(true).catch(function (err) {
                if (logoImg) {
                    return renderSlip(false);
                }
                throw err;
            });
        });
    }

    function isSafeQrDataUri(uri) {
        if (!uri || typeof uri !== 'string') return false;
        return /^data:image\/(png|jpeg|jpg|webp);base64,[A-Za-z0-9+\/=]+$/i.test(uri.trim());
    }

    function parseJsonLenient(txt) {
        if (!txt || typeof txt !== 'string') return {};
        var trimmed = txt.trim();
        if (!trimmed) return {};
        try {
            var direct = JSON.parse(trimmed);
            return (direct && typeof direct === 'object') ? direct : {};
        } catch (e) {}
        var end = trimmed.lastIndexOf('}');
        if (end === -1) return {};
        var pos = trimmed.indexOf('{');
        while (pos !== -1 && pos < end) {
            try {
                var candidate = JSON.parse(trimmed.slice(pos, end + 1));
                if (candidate && typeof candidate === 'object' && !Array.isArray(candidate)) {
                    return candidate;
                }
            } catch (e2) {}
            pos = trimmed.indexOf('{', pos + 1);
        }
        return {};
    }

    function parseJsonResponse(resp) {
        return resp.text().then(function (txt) {
            return { ok: resp.ok, status: resp.status, body: parseJsonLenient(txt) };
        });
    }

    function initWidget(container, lifecycleHooks) {
        if (!container || container.getAttribute('data-nepalpay-bound') === '1') return null;
        var rawCfg = container.getAttribute('data-nepalpay-config');
        if (!rawCfg) return null;
        var cfg;
        try {
            cfg = JSON.parse(rawCfg);
        } catch (e) {
            return null;
        }
        container.setAttribute('data-nepalpay-bound', '1');
        var hooks = (lifecycleHooks && typeof lifecycleHooks === 'object') ? lifecycleHooks : {};

        var formEl = container.querySelector('.nepalpay-qr-form');
        var stage = container.querySelector('.nepalpay-qr-stage');
        var qrBox = container.querySelector('.nepalpay-qr-box');
        var descEl = container.querySelector('.nepalpay-qr-desc');
        var amountEl = container.querySelector('.nepalpay-display-amount');
        var refEl = container.querySelector('.nepalpay-display-ref');
        var statusBanner = container.querySelector('.nepalpay-status-banner');
        var statusText = container.querySelector('.nepalpay-status-text');
        var countdownEl = container.querySelector('.nepalpay-countdown');
        var checkBtn = container.querySelector('.nepalpay-check-status-btn');
        var regenBtn = container.querySelector('.nepalpay-regen-btn');
        var saveBtn = container.querySelector('.nepalpay-save-qr-btn');
        var savePreview = container.querySelector('.nepalpay-save-preview');
        var returnHintEl = container.querySelector('.nepalpay-return-hint');
        var startBtn = container.querySelector('.nepalpay-start-btn');
        var amountInput = container.querySelector('.nepalpay-amount-input');
        var errBox = container.querySelector('.nepalpay-error-box');

        var currentTx = null;
        var activeSse = null;
        var pollTimer = null;
        var countdownTimer = null;
        var redirectTimer = null;
        var deadlineMs = 0;
        var isInitiating = false;
        var sseTimedOut = false;
        var isDestroyed = false;
        var hasSavedQr = false;
        var wasHidden = false;
        var lastWakeCheckMs = 0;
        var lastStatusKind = 'waiting';
        var lastStatusMsg = 'Waiting for bank confirmation...';

        function cleanupWatchers() {
            if (activeSse) {
                try { activeSse.close(); } catch (e) {}
                activeSse = null;
            }
            if (pollTimer) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
            if (countdownTimer) {
                clearInterval(countdownTimer);
                countdownTimer = null;
            }
            if (redirectTimer) {
                clearTimeout(redirectTimer);
                redirectTimer = null;
            }
            sseTimedOut = false;
        }

        function onVisibilityWake() {
            if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
                wasHidden = true;
                return;
            }
            handleForegroundReturn();
        }

        function onWindowReturn() {
            if (wasHidden) {
                handleForegroundReturn();
            }
        }

        function destroyWidget() {
            isDestroyed = true;
            isInitiating = false;
            cleanupWatchers();
            if (typeof document !== 'undefined' && document.removeEventListener) {
                document.removeEventListener('visibilitychange', onVisibilityWake);
            }
            if (root && typeof root.removeEventListener === 'function') {
                root.removeEventListener('pageshow', onWindowReturn);
                root.removeEventListener('focus', onWindowReturn);
            }
        }

        function showError(msg) {
            if (!errBox) return;
            errBox.textContent = msg;
            errBox.style.display = 'block';
        }

        function clearError() {
            if (!errBox) return;
            errBox.textContent = '';
            errBox.style.display = 'none';
        }

        function setStatus(kind, message, skipRemember) {
            if (!statusBanner || !statusText) return;
            statusBanner.className = 'nepalpay-status-banner nepalpay-status-' + kind;
            statusText.textContent = message;
            if (!skipRemember) {
                lastStatusKind = kind;
                lastStatusMsg = message;
            }
        }

        function loadSavedFlag(billNumber) {
            hasSavedQr = false;
            if (!billNumber) return;
            try {
                if (root.sessionStorage && root.sessionStorage.getItem('nepalpay_qr_saved_' + billNumber) === '1') {
                    hasSavedQr = true;
                }
            } catch (e) {}
        }

        function markQrSaved() {
            hasSavedQr = true;
            if (!currentTx || !currentTx.bill_number) return;
            try {
                if (root.sessionStorage) {
                    root.sessionStorage.setItem('nepalpay_qr_saved_' + currentTx.bill_number, '1');
                }
            } catch (e) {}
        }

        function setSaveBtnLabel(label) {
            if (!saveBtn) return;
            var sp = saveBtn.querySelector('span');
            if (sp) sp.textContent = label;
            else saveBtn.textContent = label;
        }

        function triggerBlobDownload(blob, filename) {
            var url = root.URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = filename;
            a.style.display = 'none';
            document.body.appendChild(a);
            a.click();
            setTimeout(function () {
                if (a.parentNode) a.parentNode.removeChild(a);
                try { root.URL.revokeObjectURL(url); } catch (e) {}
            }, 1500);
        }

        function showInlineSaveFallback(blob) {
            if (!savePreview) return;
            var reader = new FileReader();
            reader.onload = function () {
                savePreview.textContent = '';
                var img = document.createElement('img');
                img.src = reader.result;
                img.alt = 'Saved NEPALPAY QR';
                var note = document.createElement('p');
                note.className = 'nepalpay-save-preview-note';
                note.textContent = 'Long-press the image above -> Save to Photos';
                savePreview.appendChild(img);
                savePreview.appendChild(note);
                savePreview.style.display = 'block';
            };
            reader.readAsDataURL(blob);
        }

        function handleSaveQr() {
            if (isDestroyed || !currentTx) return;
            if (saveBtn) saveBtn.disabled = true;
            setSaveBtnLabel('Preparing QR image...');
            var filename = 'nepalpay-' + (currentTx.order_number ? ('order-' + String(currentTx.order_number).replace(/[^A-Za-z0-9_-]/g, '')) : currentTx.bill_number) + '.png';

            buildBrandedQrPngBlob(currentTx, cfg).then(function (blob) {
                if (isDestroyed) return;
                markQrSaved();
                if (isIosDevice() && typeof navigator !== 'undefined' && typeof navigator.share === 'function' && typeof File === 'function') {
                    var shareFile = new File([blob], filename, { type: 'image/png' });
                    if (typeof navigator.canShare === 'function' && navigator.canShare({ files: [shareFile] })) {
                        return navigator.share({ files: [shareFile], title: 'NEPALPAY QR' }).then(function () {
                            setSaveBtnLabel('QR saved — open bank app');
                        }).catch(function (err) {
                            if (err && err.name === 'AbortError') {
                                setSaveBtnLabel('Save QR image');
                                return;
                            }
                            showInlineSaveFallback(blob);
                            setSaveBtnLabel('Save QR image');
                        });
                    }
                    showInlineSaveFallback(blob);
                    setSaveBtnLabel('Long-press QR below to save');
                    return;
                }

                try {
                    triggerBlobDownload(blob, filename);
                    setSaveBtnLabel('QR saved — open bank app');
                } catch (e) {
                    showInlineSaveFallback(blob);
                    setSaveBtnLabel('Save QR image');
                }
            }).catch(function () {
                setSaveBtnLabel('Save QR image');
                showError('Could not prepare QR image. Please take a screenshot cleanly.');
            }).finally(function () {
                if (!isDestroyed && !isInitiating && saveBtn && currentTx && currentTx.status !== 'completed' && currentTx.status !== 'failed') {
                    saveBtn.disabled = false;
                }
            });
        }

        function handleForegroundReturn() {
            if (isDestroyed || !currentTx || currentTx.status === 'completed' || currentTx.status === 'failed') {
                wasHidden = false;
                return;
            }
            var now = Date.now();
            if (now - lastWakeCheckMs < 1500) {
                return;
            }
            wasHidden = false;
            lastWakeCheckMs = now;

            if (deadlineMs > 0 && countdownEl) {
                var rem = Math.max(0, Math.ceil((deadlineMs - now) / 1000));
                countdownEl.textContent = formatCountdown(rem);
            }

            setStatus('entr', 'Welcome back — checking your payment...', true);
            if (hasSavedQr) {
                if (qrBox) qrBox.classList.add('nepalpay-qr-box--checking');
                if (returnHintEl) {
                    returnHintEl.textContent = 'Same QR kept — do not pay again while confirming.';
                    returnHintEl.style.display = 'block';
                }
            }

            verifyServer().then(function (body) {
                if (isDestroyed) return;
                if (qrBox && qrBox.classList) qrBox.classList.remove('nepalpay-qr-box--checking');
                if (returnHintEl) returnHintEl.style.display = 'none';
                if (body && (body.status === 'completed' || body.status === 'failed')) {
                    return;
                }
                if (deadlineMs > 0 && Date.now() >= deadlineMs) {
                    cleanupWatchers();
                    if (countdownEl) countdownEl.textContent = '00:00';
                    setStatus('expired', 'Live confirmation window ended (~3 min). If you already paid, click I\'ve paid — Check status.');
                    if (regenBtn) regenBtn.style.display = 'inline-block';
                    return;
                }
                if (!body || !body.status || (body.status !== 'parsed' && body.status !== 'entr')) {
                    setStatus(lastStatusKind, lastStatusMsg, true);
                }
                if (currentTx && currentTx.watch_mode === 'server_sse' && currentTx.sse_url && !activeSse && deadlineMs > Date.now()) {
                    startSseWatch(currentTx.sse_url);
                }
            });
        }

        function renderQr(data) {
            if (!qrBox) return;
            if (data.qr_image && isSafeQrDataUri(data.qr_image)) {
                var img = document.createElement('img');
                img.src = data.qr_image;
                img.alt = 'NEPALPAY Dynamic QR';
                img.className = 'nepalpay-qr-img';
                qrBox.innerHTML = '';
                qrBox.appendChild(img);
            } else if (data.qr_string && root.NepalpayQREncoder) {
                try {
                    qrBox.innerHTML = root.NepalpayQREncoder.toSvg(data.qr_string, 4);
                } catch (e) {
                    qrBox.innerHTML = '<div class="nepalpay-qr-loading">Unable to render QR matrix locally.</div>';
                }
            } else {
                qrBox.innerHTML = '<div class="nepalpay-qr-loading">QR payload missing.</div>';
            }
        }

        function clearTransientSaveUi() {
            if (saveBtn) saveBtn.disabled = true;
            if (qrBox && qrBox.classList) qrBox.classList.remove('nepalpay-qr-box--checking');
            if (returnHintEl) returnHintEl.style.display = 'none';
            if (savePreview) {
                savePreview.style.display = 'none';
                savePreview.textContent = '';
            }
        }

        function handleVerifiedState(resData) {
            if (isDestroyed) return true;
            if (!resData) return false;
            if (currentTx && resData.status) {
                currentTx.status = resData.status;
            }
            if (resData.status === 'completed') {
                cleanupWatchers();
                clearTransientSaveUi();
                if (typeof hooks.onCompleted === 'function') {
                    hooks.onCompleted();
                }
                setStatus('completed', 'Payment completed. Confirming order...');
                if (countdownEl) countdownEl.textContent = '';
                if (checkBtn) checkBtn.disabled = true;
                if (regenBtn) regenBtn.style.display = 'none';
                if (resData.redirect_url && isSafeRedirectUrl(resData.redirect_url)) {
                    redirectTimer = setTimeout(function () {
                        redirectTimer = null;
                        if (!isDestroyed && root && root.location) {
                            root.location.href = resData.redirect_url;
                        }
                    }, 900);
                }
                return true;
            }
            if (resData.status === 'parsed') {
                setStatus('entr', 'QR scanned — confirm payment in your banking app...');
                return false;
            }
            if (resData.status === 'entr') {
                setStatus('waiting', 'Scan QR with your banking app — live confirmation active...');
                return false;
            }
            if (resData.status === 'failed') {
                cleanupWatchers();
                clearTransientSaveUi();
                setStatus('failed', 'Payment failed or cancelled. You can generate a fresh QR.');
                if (regenBtn) regenBtn.style.display = 'inline-block';
                return true;
            }
            return false;
        }

        function verifyServer() {
            if (isDestroyed || !currentTx) return Promise.resolve(null);
            return fetch(currentTx.verify_url || cfg.verifyUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    bill_number: currentTx.bill_number,
                    tx_token: currentTx.tx_token
                })
            })
            .then(parseJsonResponse)
            .then(function (res) {
                if (isDestroyed) return null;
                handleVerifiedState(res.body);
                return res.body;
            })
            .catch(function () {
                return null;
            });
        }

        function startPollFallback() {
            if (isDestroyed) return;
            if (!pollTimer) {
                pollTimer = setInterval(function () { verifyServer(); }, 5000);
            }
        }

        function startCountdown(seconds) {
            if (isDestroyed) return;
            deadlineMs = Date.now() + (seconds * 1000);
            if (countdownEl) countdownEl.textContent = formatCountdown(seconds);
            countdownTimer = setInterval(function () {
                if (isDestroyed) {
                    clearInterval(countdownTimer);
                    countdownTimer = null;
                    return;
                }
                var remaining = Math.max(0, Math.ceil((deadlineMs - Date.now()) / 1000));
                if (remaining <= 0) {
                    clearInterval(countdownTimer);
                    countdownTimer = null;
                    if (activeSse) {
                        try { activeSse.close(); } catch (e) {}
                        activeSse = null;
                    }
                    if (pollTimer) {
                        clearInterval(pollTimer);
                        pollTimer = null;
                    }
                    if (countdownEl) countdownEl.textContent = '00:00';
                    setStatus('expired', 'Live confirmation window ended (~3 min). If you already paid, click I\'ve paid — Check status.');
                    if (regenBtn) regenBtn.style.display = 'inline-block';
                    return;
                }
                if (countdownEl) countdownEl.textContent = formatCountdown(remaining);
            }, 1000);
        }

        function startSseWatch(sseUrl) {
            if (isDestroyed) return;
            if (typeof EventSource === 'undefined') {
                startPollFallback();
                return;
            }
            var es = new EventSource(sseUrl);
            activeSse = es;
            es.onmessage = function (evt) {
                if (isDestroyed) return;
                try {
                    var data = JSON.parse(evt.data);
                    handleVerifiedState(data);
                } catch (e) {}
            };
            es.addEventListener('timeout', function () {
                if (isDestroyed) return;
                sseTimedOut = true;
                cleanupWatchers();
                if (countdownEl) countdownEl.textContent = '00:00';
                setStatus('expired', 'Live confirmation window ended (~3 min). If you already paid, click I\'ve paid — Check status.');
                if (regenBtn) regenBtn.style.display = 'inline-block';
            });
            es.addEventListener('fallback', function () {
                es.close();
                if (activeSse === es) activeSse = null;
                if (!isDestroyed && !sseTimedOut && currentTx && currentTx.status !== 'completed' && currentTx.status !== 'failed' && deadlineMs > Date.now()) {
                    startPollFallback();
                }
            });
            es.onerror = function () {
                es.close();
                if (activeSse === es) activeSse = null;
                if (!isDestroyed && !sseTimedOut && currentTx && currentTx.status !== 'completed' && currentTx.status !== 'failed' && deadlineMs > Date.now()) {
                    startPollFallback();
                }
            };
        }

        function initiate(regenerate) {
            if (isDestroyed || isInitiating) return;
            clearError();

            var isWcOrder = !!(cfg.orderId && parseInt(cfg.orderId, 10) > 0);
            var amtVal = cfg.amount;
            if (!isWcOrder) {
                if (!cfg.fixedAmount && amountInput) {
                    amtVal = amountInput.value;
                }
                if (!amtVal || parseFloat(amtVal) <= 0) {
                    showError('Please enter a valid NPR amount.');
                    return;
                }
            }

            isInitiating = true;
            cleanupWatchers();
            if (startBtn) startBtn.disabled = true;
            if (stage) stage.style.display = 'block';
            if (regenBtn) {
                regenBtn.disabled = true;
                regenBtn.style.display = 'none';
            }
            if (saveBtn) saveBtn.disabled = true;
            if (savePreview) {
                savePreview.style.display = 'none';
                savePreview.textContent = '';
            }
            if (returnHintEl) returnHintEl.style.display = 'none';
            if (checkBtn) checkBtn.disabled = true;
            setStatus('waiting', 'Generating NEPALPAY Dynamic QR...');

            fetch(cfg.initiateUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    order_id: cfg.orderId,
                    order_key: cfg.orderKey,
                    amount: amtVal,
                    fixed_amount: cfg.fixedAmount,
                    reference: cfg.reference,
                    form_token: cfg.formToken,
                    regenerate: !!regenerate
                })
            })
            .then(parseJsonResponse)
            .then(function (res) {
                isInitiating = false;
                if (isDestroyed) return;
                if (!res.ok || res.body.error || !res.body.bill_number) {
                    var fallbackErr = (!res.ok && res.status)
                        ? ('Unable to generate NEPALPAY QR (HTTP ' + res.status + ').')
                        : 'Unable to generate NEPALPAY QR.';
                    showError((res.body && res.body.error) ? res.body.error : fallbackErr);
                    setStatus('failed', 'QR generation failed.');
                    if (qrBox) {
                        qrBox.textContent = '';
                        qrBox.appendChild(el('div', 'nepalpay-qr-loading', 'Unable to load QR.'));
                    }
                    if (startBtn) startBtn.disabled = false;
                    if (saveBtn) saveBtn.disabled = true;
                    if (regenBtn) {
                        regenBtn.disabled = false;
                        regenBtn.style.display = 'inline-block';
                    }
                    return;
                }

                currentTx = res.body;
                loadSavedFlag(currentTx.bill_number);
                setSaveBtnLabel(hasSavedQr ? 'QR saved — open bank app' : 'Save QR image');
                if (formEl) formEl.style.display = 'none';
                if (regenBtn) regenBtn.disabled = false;
                if (descEl && currentTx.order_number) {
                    descEl.textContent = 'Order #' + String(currentTx.order_number);
                }
                if (typeof hooks.onOrderMeta === 'function') {
                    hooks.onOrderMeta(currentTx);
                }
                if (amountEl) amountEl.textContent = 'NPR ' + currentTx.amount;
                if (refEl) refEl.textContent = currentTx.bill_number;
                renderQr(currentTx);

                if (handleVerifiedState(currentTx)) {
                    if (saveBtn) saveBtn.disabled = true;
                    return;
                }

                if (saveBtn) saveBtn.disabled = false;
                if (checkBtn) checkBtn.disabled = false;
                if (currentTx.status !== 'parsed' && currentTx.status !== 'entr') {
                    setStatus('waiting', 'Waiting for bank confirmation...');
                }
                startCountdown(currentTx.ws_window_seconds || cfg.wsWindowSec || 180);

                if (currentTx.watch_mode === 'server_sse' && currentTx.sse_url) {
                    startSseWatch(currentTx.sse_url);
                } else {
                    startPollFallback();
                }
            })
            .catch(function () {
                isInitiating = false;
                if (isDestroyed) return;
                showError('Network error while connecting to WordPress payment endpoint.');
                setStatus('failed', 'Connection error. Please try again.');
                if (qrBox) {
                    qrBox.textContent = '';
                    qrBox.appendChild(el('div', 'nepalpay-qr-loading', 'Connection error.'));
                }
                if (startBtn) startBtn.disabled = false;
                if (saveBtn) saveBtn.disabled = true;
                if (regenBtn) {
                    regenBtn.disabled = false;
                    regenBtn.style.display = 'inline-block';
                }
            });
        }

        if (startBtn) {
            startBtn.addEventListener('click', function () { initiate(false); });
        }
        if (checkBtn) {
            checkBtn.addEventListener('click', function () {
                checkBtn.disabled = true;
                verifyServer().finally(function () {
                    if (!isDestroyed && (!currentTx || currentTx.status !== 'completed')) {
                        checkBtn.disabled = false;
                    }
                });
            });
        }
        if (regenBtn) {
            regenBtn.addEventListener('click', function () {
                if (hasSavedQr && typeof root.confirm === 'function') {
                    var ok = root.confirm('You already saved this QR image. If you paid with it, click Cancel and tap "I\'ve paid — Check status" instead of generating a new QR.');
                    if (!ok) return;
                }
                initiate(true);
            });
        }
        if (saveBtn) {
            saveBtn.addEventListener('click', handleSaveQr);
        }
        if (typeof document !== 'undefined' && document.addEventListener) {
            document.addEventListener('visibilitychange', onVisibilityWake);
        }
        if (root && typeof root.addEventListener === 'function') {
            root.addEventListener('pageshow', onWindowReturn);
            root.addEventListener('focus', onWindowReturn);
        }

        if (cfg.autoStart) {
            initiate(false);
        }

        return {
            destroy: destroyWidget,
            getStatus: function () { return currentTx ? currentTx.status : 'idle'; }
        };
    }

    var activeModalBackdrop = null;
    var activeModalWidget = null;
    var activeModalOrderId = 0;
    var activeModalOrderNumber = '';
    var activeModalLocked = false;
    var activeKeydownHandler = null;
    var activeResumeBar = null;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function unblockClassicCheckoutForm() {
        var jq = root.jQuery || root.$;
        if (typeof jq !== 'function') return;
        try {
            var forms = jq('form.checkout, .woocommerce-checkout');
            forms.removeClass('processing');
            if (typeof forms.unblock === 'function') {
                forms.unblock();
            }
        } catch (e) {}
    }

    function hideResumeBar() {
        if (activeResumeBar && activeResumeBar.parentNode) {
            activeResumeBar.parentNode.removeChild(activeResumeBar);
        }
        activeResumeBar = null;
    }

    function showResumeBar(orderId, orderKey, orderLabel) {
        if (typeof document === 'undefined' || !document.body) return;
        hideResumeBar();
        var bar = el('div', 'nepalpay-resume-bar');
        bar.id = 'nepalpay-qr-resume-bar';
        var label = el('span', 'nepalpay-resume-text', orderLabel ? ('Order #' + orderLabel) : 'NEPALPAY QR pending');
        var resumeBtn = el('button', 'nepalpay-resume-btn', 'Resume QR Payment');
        resumeBtn.type = 'button';
        resumeBtn.addEventListener('click', function () {
            openOrderModal(orderId, orderKey);
        });
        var dismissBtn = el('button', 'nepalpay-resume-dismiss', '×');
        dismissBtn.type = 'button';
        dismissBtn.setAttribute('aria-label', 'Dismiss payment bar');
        dismissBtn.addEventListener('click', hideResumeBar);

        bar.appendChild(label);
        bar.appendChild(resumeBtn);
        bar.appendChild(dismissBtn);
        document.body.appendChild(bar);
        activeResumeBar = bar;
    }

    function closeActiveModal(preserveResume, savedOrderId, savedOrderKey) {
        if (activeModalWidget && typeof activeModalWidget.destroy === 'function') {
            activeModalWidget.destroy();
        }
        activeModalWidget = null;

        if (activeKeydownHandler && typeof document !== 'undefined') {
            document.removeEventListener('keydown', activeKeydownHandler);
            activeKeydownHandler = null;
        }

        if (activeModalBackdrop && activeModalBackdrop.parentNode) {
            activeModalBackdrop.parentNode.removeChild(activeModalBackdrop);
        }
        activeModalBackdrop = null;

        if (typeof document !== 'undefined' && document.body) {
            document.body.classList.remove('nepalpay-modal-open');
        }

        var prevOrderId = savedOrderId || activeModalOrderId;
        var prevOrderNum = activeModalOrderNumber;
        activeModalOrderId = 0;
        activeModalOrderNumber = '';
        activeModalLocked = false;
        unblockClassicCheckoutForm();

        if (preserveResume && prevOrderId && savedOrderKey) {
            showResumeBar(prevOrderId, savedOrderKey, prevOrderNum);
        }
    }

    function openOrderModal(orderId, orderKey) {
        if (typeof document === 'undefined' || !document.body) return false;
        var modalCfg = root.NepalpayQRModalConfig;
        if (!modalCfg || typeof modalCfg !== 'object' || !modalCfg.initiateUrl || !modalCfg.verifyUrl) {
            return false;
        }
        var oid = parseInt(orderId, 10);
        if (!oid || oid <= 0 || !orderKey || typeof orderKey !== 'string') {
            return false;
        }
        if (activeModalBackdrop && activeModalOrderId === oid) {
            return true;
        }

        hideResumeBar();
        closeActiveModal(false);

        var widgetId = 'nepalpay-qr-modal-' + oid;
        var backdrop = el('div', 'nepalpay-modal-backdrop');
        backdrop.id = 'nepalpay-qr-modal-backdrop';
        backdrop.setAttribute('role', 'dialog');
        backdrop.setAttribute('aria-modal', 'true');
        backdrop.setAttribute('aria-labelledby', widgetId + '-title');

        var dialog = el('div', 'nepalpay-modal-dialog');
        dialog.tabIndex = -1;
        var closeBtn = el('button', 'nepalpay-modal-close', '×');
        closeBtn.type = 'button';
        closeBtn.setAttribute('aria-label', 'Close payment popup');

        var card = el('div', 'nepalpay-qr-card nepalpay-qr-card--modal');
        card.id = widgetId;
        card.appendChild(closeBtn);

        var header = el('div', 'nepalpay-qr-header');
        if (modalCfg.logoUrl && isSafeAssetUrl(modalCfg.logoUrl)) {
            var logo = document.createElement('img');
            logo.className = 'nepalpay-qr-logo';
            logo.src = modalCfg.logoUrl;
            logo.alt = 'NEPALPAY QR';
            header.appendChild(logo);
        }
        var titleWrap = el('div', 'nepalpay-qr-title-wrap');
        var title = el('h3', 'nepalpay-qr-title', 'Scan to pay with NEPALPAY QR');
        title.id = widgetId + '-title';
        var desc = el('p', 'nepalpay-qr-desc', 'Preparing secure QR...');
        titleWrap.appendChild(title);
        titleWrap.appendChild(desc);
        header.appendChild(titleWrap);
        card.appendChild(header);

        var stage = el('div', 'nepalpay-qr-stage');
        var meta = el('div', 'nepalpay-qr-meta');
        var amtItem = el('div', 'nepalpay-meta-item');
        amtItem.appendChild(el('span', '', 'Amount'));
        amtItem.appendChild(el('strong', 'nepalpay-display-amount', '—'));
        var refItem = el('div', 'nepalpay-meta-item');
        refItem.appendChild(el('span', '', 'Reference'));
        refItem.appendChild(el('code', 'nepalpay-display-ref', '—'));
        meta.appendChild(amtItem);
        meta.appendChild(refItem);
        stage.appendChild(meta);

        var visual = el('div', 'nepalpay-qr-visual');
        var qrBox = el('div', 'nepalpay-qr-box');
        qrBox.appendChild(el('div', 'nepalpay-qr-loading', 'Generating NEPALPAY QR...'));
        visual.appendChild(qrBox);
        stage.appendChild(visual);

        var saveWrap = el('div', 'nepalpay-save-wrap');
        var modalSaveBtn = el('button', 'nepalpay-btn nepalpay-btn-outline nepalpay-save-qr-btn');
        modalSaveBtn.type = 'button';
        modalSaveBtn.disabled = true;
        if (typeof document.createElementNS === 'function') {
            var dlIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            dlIcon.setAttribute('width', '16');
            dlIcon.setAttribute('height', '16');
            dlIcon.setAttribute('viewBox', '0 0 24 24');
            dlIcon.setAttribute('fill', 'none');
            dlIcon.setAttribute('stroke', 'currentColor');
            dlIcon.setAttribute('stroke-width', '2');
            dlIcon.setAttribute('stroke-linecap', 'round');
            dlIcon.setAttribute('stroke-linejoin', 'round');
            dlIcon.setAttribute('aria-hidden', 'true');
            var dlPath = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            dlPath.setAttribute('d', 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4');
            var dlPoly = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
            dlPoly.setAttribute('points', '7 10 12 15 17 10');
            var dlLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
            dlLine.setAttribute('x1', '12');
            dlLine.setAttribute('y1', '15');
            dlLine.setAttribute('x2', '12');
            dlLine.setAttribute('y2', '3');
            dlIcon.appendChild(dlPath);
            dlIcon.appendChild(dlPoly);
            dlIcon.appendChild(dlLine);
            modalSaveBtn.appendChild(dlIcon);
        }
        modalSaveBtn.appendChild(el('span', '', 'Save QR image'));
        var modalSaveHint = el('p', 'nepalpay-save-hint', 'Paying from this phone? Save the QR, then open it from your banking app\'s gallery.');
        var modalSavePreview = el('div', 'nepalpay-save-preview');
        modalSavePreview.style.display = 'none';
        saveWrap.appendChild(modalSaveBtn);
        saveWrap.appendChild(modalSaveHint);
        saveWrap.appendChild(modalSavePreview);
        stage.appendChild(saveWrap);

        var modalReturnHint = el('p', 'nepalpay-return-hint');
        modalReturnHint.style.display = 'none';
        stage.appendChild(modalReturnHint);

        var statusBanner = el('div', 'nepalpay-status-banner nepalpay-status-waiting');
        statusBanner.setAttribute('role', 'status');
        statusBanner.setAttribute('aria-live', 'polite');
        statusBanner.appendChild(el('span', 'nepalpay-status-dot'));
        statusBanner.appendChild(el('span', 'nepalpay-status-text', 'Waiting for bank confirmation...'));
        statusBanner.appendChild(el('span', 'nepalpay-countdown'));
        stage.appendChild(statusBanner);

        stage.appendChild(el('p', 'nepalpay-guidance-note', 'Keep this popup open while paying. Auto-confirmation listens for ~3 minutes; the QR remains valid for ~1 day. If you paid after the 3-minute timer ends, click I\'ve paid — Check status instead of regenerating.'));

        var actions = el('div', 'nepalpay-qr-actions');
        var checkBtn = el('button', 'nepalpay-btn nepalpay-btn-secondary nepalpay-check-status-btn', 'I\'ve paid — Check status');
        checkBtn.type = 'button';
        checkBtn.disabled = true;
        var regenBtn = el('button', 'nepalpay-btn nepalpay-btn-ghost nepalpay-regen-btn', 'Generate fresh QR');
        regenBtn.type = 'button';
        regenBtn.style.display = 'none';
        actions.appendChild(checkBtn);
        actions.appendChild(regenBtn);
        stage.appendChild(actions);
        card.appendChild(stage);

        var errBox = el('div', 'nepalpay-error-box');
        errBox.style.display = 'none';
        errBox.setAttribute('role', 'alert');
        card.appendChild(errBox);

        card.setAttribute('data-nepalpay-config', JSON.stringify({
            widgetId: widgetId,
            autoStart: true,
            initiateUrl: modalCfg.initiateUrl,
            verifyUrl: modalCfg.verifyUrl,
            orderId: oid,
            orderKey: orderKey,
            amount: '',
            fixedAmount: true,
            reference: '#' + String(oid),
            formToken: '',
            wsWindowSec: modalCfg.wsWindowSec || 180,
            watchMode: modalCfg.watchMode || 'server_sse',
            merchantName: modalCfg.merchantName || '',
            logoUrl: modalCfg.logoUrl || ''
        }));

        dialog.appendChild(card);
        backdrop.appendChild(dialog);
        document.body.appendChild(backdrop);
        document.body.classList.add('nepalpay-modal-open');

        activeModalBackdrop = backdrop;
        activeModalOrderId = oid;
        activeModalOrderNumber = '';
        activeModalLocked = false;
        unblockClassicCheckoutForm();

        function requestDismiss() {
            if (activeModalLocked) return;
            closeActiveModal(true, oid, orderKey);
        }

        closeBtn.addEventListener('click', requestDismiss);
        backdrop.addEventListener('click', function (evt) {
            if (evt.target === backdrop) {
                requestDismiss();
            }
        });
        activeKeydownHandler = function (evt) {
            if (evt.key === 'Escape') {
                requestDismiss();
            }
        };
        document.addEventListener('keydown', activeKeydownHandler);

        activeModalWidget = initWidget(card, {
            onOrderMeta: function (tx) {
                if (tx && tx.order_number) {
                    activeModalOrderNumber = String(tx.order_number);
                }
            },
            onCompleted: function () {
                activeModalLocked = true;
                closeBtn.disabled = true;
                hideResumeBar();
            }
        });

        try { dialog.focus({ preventScroll: true }); } catch (e) { try { dialog.focus(); } catch (e2) {} }
        return true;
    }

    function ensureClassicPopupField() {
        if (typeof document === 'undefined' || !root.NepalpayQRModalConfig) return;
        var vw = root.innerWidth || 1024;
        var usePopup = shouldUsePopupMode(root.NepalpayQRModalConfig, vw);
        var isMob = vw <= 768;
        var forms = document.querySelectorAll('form.checkout');
        forms.forEach(function (form) {
            var pInput = form.querySelector('input[name="nepalpay_qr_popup"]');
            if (!pInput) {
                pInput = document.createElement('input');
                pInput.type = 'hidden';
                pInput.name = 'nepalpay_qr_popup';
                form.appendChild(pInput);
            }
            pInput.value = usePopup ? '1' : '0';

            var mInput = form.querySelector('input[name="nepalpay_qr_mobile"]');
            if (!mInput) {
                mInput = document.createElement('input');
                mInput.type = 'hidden';
                mInput.name = 'nepalpay_qr_mobile';
                form.appendChild(mInput);
            }
            mInput.value = isMob ? '1' : '0';
        });
    }

    function clearPopupHash() {
        try {
            if (root.history && typeof root.history.replaceState === 'function' && root.location) {
                root.history.replaceState(null, '', (root.location.pathname || '') + (root.location.search || ''));
            }
        } catch (e) {}
    }

    function checkPopupHash() {
        if (!root.location || !root.location.hash) return;
        var parsed = parsePopupHash(root.location.hash);
        if (!parsed) return;
        clearPopupHash();
        openOrderModal(parsed.orderId, parsed.orderKey);
    }

    function bootAll() {
        var widgets = document.querySelectorAll('.nepalpay-qr-card[data-nepalpay-config]');
        widgets.forEach(function (w) { initWidget(w); });

        if (root.NepalpayQRModalConfig) {
            ensureClassicPopupField();
            checkPopupHash();
        }
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', bootAll);
        } else {
            bootAll();
        }
        if (root.addEventListener) {
            root.addEventListener('hashchange', checkPopupHash);
        }
        var jq = root.jQuery || root.$;
        if (typeof jq === 'function') {
            jq(document.body).on('updated_checkout', ensureClassicPopupField);
        }
    }

    var exportsObj = {
        classifyWsTxnRecord: classifyWsTxnRecord,
        formatCountdown: formatCountdown,
        isSafeRedirectUrl: isSafeRedirectUrl,
        isSafeQrDataUri: isSafeQrDataUri,
        parseJsonLenient: parseJsonLenient,
        parsePopupHash: parsePopupHash,
        shouldUsePopupMode: shouldUsePopupMode,
        initWidget: initWidget,
        openOrderModal: openOrderModal,
        closeActiveModal: function () { closeActiveModal(false); }
    };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = exportsObj;
    } else {
        root.NepalpayQRCheckout = exportsObj;
    }
})(typeof window !== 'undefined' ? window : globalThis);
