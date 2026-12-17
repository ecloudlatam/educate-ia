import { oralCall, prepareVoice } from './oral-call.js';
import { voiceStage } from './voice-stage.js';
import { Conversation } from '@elevenlabs/client';
import { FaceLivenessDetectorCore } from '@aws-amplify/ui-react-liveness';
import '@aws-amplify/ui-react/styles.css';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';

const WARNING_DETAILS = {
    movement: {
        short: 'Cambio de posición o alejamiento',
        message: 'Te estás alejando o cambiaste de posición. Mantente centrado frente a la cámara.',
    },
    out_of_frame: {
        short: 'Fuera de encuadre',
        message: 'Saliste del encuadre de la cámara. Vuelve a colocarte frente a ella de inmediato.',
    },
    multiple_people: {
        short: 'Otra persona detectada',
        message: 'Se detectó a otra persona en el encuadre. Debes rendir esta evaluación completamente solo.',
    },
    camera_off: {
        short: 'Cámara interrumpida',
        message: 'Se interrumpió la señal de la cámara. Mantén la cámara encendida en todo momento.',
    },
    cell_phone: {
        short: 'Teléfono detectado',
        message: 'No se permite el uso de teléfonos durante la evaluación. Retíralo de inmediato del encuadre.',
    },
    book: {
        short: 'Libro o apuntes detectados',
        message: 'No se permiten libros ni apuntes durante la evaluación. Retira el material del área.',
    },
    laptop: {
        short: 'Dispositivo adicional detectado',
        message: 'Se detectó otra laptop o pantalla en cámara. Usa únicamente el dispositivo de la evaluación.',
    },
    cap: {
        short: 'Gorra o sombrero detectado',
        message: 'No se permite usar gorra ni sombrero durante la evaluación. Retírala para continuar.',
    },
    sunglasses: {
        short: 'Gafas oscuras detectadas',
        message: 'No se permite usar gafas oscuras durante la evaluación. Retíralas para mantener visible tu mirada.',
    },
    headphones: {
        short: 'Auriculares detectados',
        message: 'No se permite usar auriculares ni audífonos durante la evaluación. Retíralos de inmediato.',
    },
    tab_switch: {
        short: 'Cambio de pestaña detectado',
        message: 'Saliste de la pestaña de la evaluación. Permanece siempre en esta pantalla.',
    },
    window_blur: {
        short: 'Salida de ventana detectada',
        message: 'Cambiaste de ventana o saliste del foco de la evaluación. Mantén esta ventana activa en todo momento.',
    },
};

export function mountExam() {
    const exam = document.querySelector('#oral');
    const stageEl = exam.querySelector('.voice-stage');
    const verify = exam.querySelector('#verify');
    const next = exam.querySelector('#next');
    const status = exam.querySelector('#status');
    const question = exam.querySelector('#question');
    const warning = exam.querySelector('#warning');
    const video = exam.querySelector('video');
    const overlay = exam.querySelector('#camera-overlay');
    const cameraCard = exam.querySelector('#camera-card');
    const detectionText = exam.querySelector('#camera-detection-text');
    const peoplePill = exam.querySelector('#camera-people-pill');
    const cameraStrikesText = exam.querySelector('#camera-strikes-text');
    const cameraStateOverlay = exam.querySelector('#camera-state-overlay');
    const cameraStateTitle = exam.querySelector('#camera-state-title');
    const cameraStateMessage = exam.querySelector('#camera-state-message');
    const banner = exam.querySelector('#proctoring-banner');
    const bannerTitle = exam.querySelector('#proctoring-banner-title');
    const bannerText = exam.querySelector('#proctoring-banner-text');
    const bannerStrikesLabel = exam.querySelector('#proctoring-strikes-label');
    const bannerDots = [...exam.querySelectorAll('#proctoring-strikes-dots .strike-dot')];
    const headerStrikesPill = exam.querySelector('#header-strikes-pill');
    const headerStrikesCount = exam.querySelector('#header-strikes-count');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;

    let verified = exam.dataset.verified === 'yes';
    let strikes = Number(exam.dataset.strikes || 0);
    let maxStrikes = Number(exam.dataset.maxStrikes || 3);
    let suspended = exam.dataset.suspended === 'yes';
    let stream;
    let call;
    let presenceTimer;
    let countdown;
    let state;
    let completed = suspended;
    let latestDetections = [];
    let latestPeople = null;
    let latestWarning = '';
    let focusArmed = false;
    let awaitingPermission = false;
    let lastFocusReport = 0;
    let blurTimer;
    const stage = voiceStage(exam, () => call?.session());

    if (suspended) {
        stage.set('error');
    }

    async function api(path, data) {
        const response = await fetch(exam.dataset.base + '/' + path, {
            method: data === undefined ? 'GET' : 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf,
                ...(data instanceof FormData || data === undefined ? {} : { 'Content-Type': 'application/json' }),
            },
            body: data instanceof FormData || data === undefined ? data : JSON.stringify(data),
            cache: 'no-store',
        });
        const result = await response.json();
        if (!response.ok) {
            throw new Error(response.status >= 500 ? 'Un servicio del examen no está disponible. Intenta otra vez.' : result.message);
        }
        return result;
    }

    function showError(error) {
        status.textContent = error.message || 'No se pudo completar esta acción.';
    }

    function updateStrikeIndicators(count, limit, isSuspended) {
        strikes = Number(count ?? strikes);
        maxStrikes = Number(limit ?? maxStrikes);
        if (headerStrikesCount) headerStrikesCount.textContent = `${strikes}/${maxStrikes}`;
        if (headerStrikesPill) {
            headerStrikesPill.dataset.level = isSuspended ? 'suspended' : strikes > 0 ? 'warn' : 'ok';
        }
        if (cameraStrikesText) {
            cameraStrikesText.textContent = isSuspended
                ? `Suspendido (${strikes}/${maxStrikes})`
                : `Avisos: ${strikes}/${maxStrikes}`;
        }
        if (bannerStrikesLabel) bannerStrikesLabel.textContent = `${strikes}/${maxStrikes}`;
        bannerDots.forEach((dot, idx) => {
            dot.classList.toggle('is-active', idx < strikes);
        });
    }

    function showTopAlert(kind, count, limit, isSuspended) {
        updateStrikeIndicators(count, limit, isSuspended);
        if (!banner) return;
        const info = WARNING_DETAILS[kind] || {
            short: 'Infracción de supervisión',
            message: 'Se detectó una condición fuera de las reglas de la evaluación.',
        };
        banner.hidden = false;

        if (isSuspended) {
            banner.dataset.level = 'suspended';
            bannerTitle.textContent = `Examen suspendido automáticamente (${strikes} de ${maxStrikes} advertencias)`;
            bannerText.textContent = `${info.message} Se alcanzó el límite permitido y este enlace quedó suspendido para tu cédula.`;
            return;
        }

        const remaining = Math.max(0, maxStrikes - strikes);
        banner.dataset.level = remaining <= 1 ? 'danger' : 'warn';
        bannerTitle.textContent = remaining <= 1
            ? `Última advertencia (${strikes} de ${maxStrikes}) · ${info.short}`
            : `Advertencia ${strikes} de ${maxStrikes} · ${info.short}`;
        bannerText.textContent = remaining <= 1
            ? `${info.message} No debe repetirse: una infracción más suspenderá automáticamente tu evaluación.`
            : `${info.message} No debe repetirse o suspenderemos esta evaluación.`;
    }

    function clearOverlay() {
        if (!overlay) return;
        const ctx = overlay.getContext('2d');
        if (ctx) ctx.clearRect(0, 0, overlay.width, overlay.height);
    }

    function drawTrackingOverlay(detections = [], people = null, kind = '') {
        if (!overlay || !video || !video.videoWidth || !video.videoHeight) return;
        const cw = overlay.clientWidth;
        const ch = overlay.clientHeight;
        if (!cw || !ch) return;

        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const targetW = Math.round(cw * dpr);
        const targetH = Math.round(ch * dpr);
        if (overlay.width !== targetW || overlay.height !== targetH) {
            overlay.width = targetW;
            overlay.height = targetH;
        }

        const ctx = overlay.getContext('2d');
        if (!ctx) return;
        ctx.save();
        ctx.scale(dpr, dpr);
        ctx.clearRect(0, 0, cw, ch);

        // Compute exact object-fit: cover projection from raw video to rendered box
        const vw = video.videoWidth;
        const vh = video.videoHeight;
        const scale = Math.max(cw / vw, ch / vh);
        const renderedW = vw * scale;
        const renderedH = vh * scale;
        const offsetX = (cw - renderedW) / 2;
        const offsetY = (ch - renderedH) / 2;

        if (people === 0 || (Array.isArray(detections) && detections.length === 0 && kind === 'out_of_frame')) {
            // Subtle center guide when no person is detected
            ctx.strokeStyle = 'rgba(251, 191, 36, 0.72)';
            ctx.lineWidth = 2;
            ctx.setLineDash([7, 6]);
            const gx = cw * 0.28;
            const gy = ch * 0.16;
            const gw = cw * 0.44;
            const gh = ch * 0.72;
            ctx.beginPath();
            ctx.roundRect(gx, gy, gw, gh, 16);
            ctx.stroke();
            ctx.setLineDash([]);

            const guideLabel = 'Ubícate dentro del encuadre';
            ctx.font = '600 12px system-ui, -apple-system, sans-serif';
            const textW = ctx.measureText(guideLabel).width;
            const pillW = textW + 18;
            const pillX = (cw - pillW) / 2;
            const pillY = Math.max(54, gy - 30);
            ctx.fillStyle = 'rgba(120, 53, 15, 0.88)';
            ctx.beginPath();
            ctx.roundRect(pillX, pillY, pillW, 24, 999);
            ctx.fill();
            ctx.fillStyle = '#fef3c7';
            ctx.fillText(guideLabel, pillX + 9, pillY + 16);
            ctx.restore();
            return;
        }

        if (!Array.isArray(detections) || detections.length === 0) {
            ctx.restore();
            return;
        }

        const personDetections = detections.filter(det => !det.prohibited);
        const isMultiple = personDetections.length > 1 || kind === 'multiple_people';
        const isMovement = kind === 'movement';
        let personIdx = 0;

        detections.forEach((det) => {
            if (!Array.isArray(det.box) || det.box.length !== 4) return;
            const isProhibited = Boolean(det.prohibited);
            const strokeColor = isProhibited ? '#ef4444' : isMultiple ? '#f87171' : isMovement ? '#fbbf24' : '#71f2d5';
            const fillColor = isProhibited ? 'rgba(239, 68, 68, 0.18)' : isMultiple ? 'rgba(248, 113, 113, 0.14)' : isMovement ? 'rgba(251, 191, 36, 0.12)' : 'rgba(113, 242, 213, 0.10)';
            const pillBg = isProhibited ? 'rgba(185, 28, 28, 0.94)' : isMultiple ? 'rgba(153, 27, 27, 0.92)' : isMovement ? 'rgba(146, 64, 14, 0.92)' : 'rgba(8, 37, 43, 0.88)';
            const pillFg = isProhibited || isMultiple ? '#fee2e2' : isMovement ? '#fef3c7' : '#a7f9e5';

            const [x1, y1, x2, y2] = det.box;
            // Mirror X to match video's scaleX(-1)
            const mx1 = 1 - x2;
            const mx2 = 1 - x1;
            const px = Math.max(4, offsetX + mx1 * renderedW);
            const py = Math.max(4, offsetY + y1 * renderedH);
            const pw = Math.min(cw - px - 4, (mx2 - mx1) * renderedW);
            const ph = Math.min(ch - py - 4, (y2 - y1) * renderedH);
            if (pw < 12 || ph < 12) return;

            // Translucent fill + crisp bounding box
            ctx.fillStyle = fillColor;
            ctx.strokeStyle = strokeColor;
            ctx.lineWidth = isProhibited ? 2.6 : 2;
            ctx.beginPath();
            ctx.roundRect(px, py, pw, ph, 10);
            ctx.fill();
            ctx.stroke();

            // Corner ticks for crisp computer-vision feel
            const tick = Math.min(16, pw * 0.22, ph * 0.22);
            ctx.lineWidth = 3.2;
            ctx.beginPath();
            // top-left
            ctx.moveTo(px, py + tick); ctx.lineTo(px, py); ctx.lineTo(px + tick, py);
            // top-right
            ctx.moveTo(px + pw - tick, py); ctx.lineTo(px + pw, py); ctx.lineTo(px + pw, py + tick);
            // bottom-left
            ctx.moveTo(px, py + ph - tick); ctx.lineTo(px, py + ph); ctx.lineTo(px + tick, py + ph);
            // bottom-right
            ctx.moveTo(px + pw - tick, py + ph); ctx.lineTo(px + pw, py + ph); ctx.lineTo(px + pw, py + ph - tick);
            ctx.stroke();

            // Label pill (reads left-to-right!)
            const baseName = det.label || 'Persona';
            let tagName = baseName;
            if (!isProhibited) {
                personIdx += 1;
                tagName = personDetections.length > 1 ? `${baseName} ${personIdx}` : baseName;
            } else {
                tagName = `⚠ ${baseName}`;
            }
            const pct = typeof det.confidence === 'number' ? ` · ${Math.round(det.confidence * 100)}%` : '';
            const label = `${tagName}${pct}`;

            ctx.font = '650 12px system-ui, -apple-system, sans-serif';
            const textWidth = ctx.measureText(label).width;
            const badgeW = textWidth + 18;
            const badgeH = 24;
            const badgeX = Math.min(Math.max(8, px), cw - badgeW - 8);
            const badgeY = py > 56 ? py - badgeH - 6 : py + 8;

            ctx.fillStyle = pillBg;
            ctx.beginPath();
            ctx.roundRect(badgeX, badgeY, badgeW, badgeH, 8);
            ctx.fill();
            ctx.strokeStyle = strokeColor;
            ctx.lineWidth = 1;
            ctx.stroke();

            ctx.fillStyle = pillFg;
            ctx.fillText(label, badgeX + 9, badgeY + 16);
        });

        ctx.restore();
    }

    function updateCameraHud({ people = null, kind = '', lost = false, isSuspended = false }) {
        if (!cameraCard) return;
        if (isSuspended) {
            cameraCard.dataset.detection = 'danger';
            if (detectionText) detectionText.textContent = 'Evaluación suspendida';
            if (peoplePill) peoplePill.textContent = `${strikes}/${maxStrikes} avisos`;
            if (cameraStateOverlay) {
                cameraStateOverlay.hidden = false;
                cameraStateTitle.textContent = 'Evaluación suspendida';
                cameraStateMessage.textContent = 'Se superó el límite de advertencias de supervisión.';
            }
            return;
        }
        if (lost) {
            cameraCard.dataset.detection = 'lost';
            if (detectionText) detectionText.textContent = 'Cámara interrumpida';
            if (peoplePill) peoplePill.textContent = 'Sin señal';
            if (cameraStateOverlay) {
                cameraStateOverlay.hidden = false;
                cameraStateTitle.textContent = 'Cámara interrumpida';
                cameraStateMessage.textContent = 'Reactiva tu cámara para continuar. El reloj sigue corriendo.';
            }
            return;
        }
        if (cameraStateOverlay) cameraStateOverlay.hidden = true;

        if (['cell_phone', 'book', 'laptop', 'cap', 'sunglasses', 'headphones'].includes(kind)) {
            cameraCard.dataset.detection = 'danger';
            if (detectionText) detectionText.textContent = WARNING_DETAILS[kind]?.short || 'Elemento prohibido';
            if (peoplePill) peoplePill.textContent = 'Elemento no permitido';
        } else if (kind === 'multiple_people' || (people !== null && people > 1)) {
            cameraCard.dataset.detection = 'danger';
            if (detectionText) detectionText.textContent = 'Otra persona detectada';
            if (peoplePill) peoplePill.textContent = `${people ?? 2} personas`;
        } else if (kind === 'out_of_frame' || people === 0) {
            cameraCard.dataset.detection = 'warning';
            if (detectionText) detectionText.textContent = 'Sin persona en encuadre';
            if (peoplePill) peoplePill.textContent = '0 personas';
        } else if (kind === 'movement') {
            cameraCard.dataset.detection = 'warning';
            if (detectionText) detectionText.textContent = 'Ajusta tu posición';
            if (peoplePill) peoplePill.textContent = '1 persona · Movimiento';
        } else if (people === 1) {
            cameraCard.dataset.detection = 'ok';
            if (detectionText) detectionText.textContent = 'Encuadre correcto';
            if (peoplePill) peoplePill.textContent = 'Persona · 1';
        } else {
            cameraCard.dataset.detection = 'idle';
            if (detectionText) detectionText.textContent = 'Supervisión activa';
            if (peoplePill) peoplePill.textContent = 'Analizando…';
        }
    }

    function stopCamera() {
        completed = true;
        focusArmed = false;
        clearTimeout(blurTimer);
        clearTimeout(presenceTimer);
        clearInterval(countdown);
        stream?.getTracks().forEach((track) => track.stop());
        stream = undefined;
        video.srcObject = null;
        video.classList.remove('live');
        clearOverlay();
    }

    async function reportFocusInfraction(kind) {
        if (!focusArmed || awaitingPermission || completed || suspended) return;
        const now = Date.now();
        if (now - lastFocusReport < 5000) return;
        lastFocusReport = now;
        try {
            const res = await api('infraction', { kind });
            if (completed || suspended) return;
            if (res.suspended) {
                suspendExam(res.suspensionReason || kind, res.strikes, res.maxStrikes);
                return;
            }
            if (res.strikes) {
                showTopAlert(kind, res.strikes, res.maxStrikes, false);
                warning.textContent = WARNING_DETAILS[kind]?.message || '';
            }
        } catch {
            // Keep evaluation running if focus telemetry fails transiently.
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden && focusArmed && !awaitingPermission && !completed && !suspended) {
            clearTimeout(blurTimer);
            void reportFocusInfraction('tab_switch');
        }
    });

    window.addEventListener('blur', () => {
        if (!focusArmed || awaitingPermission || completed || suspended) return;
        clearTimeout(blurTimer);
        blurTimer = setTimeout(() => {
            if (!document.hasFocus() && !document.hidden && focusArmed && !awaitingPermission && !completed && !suspended) {
                void reportFocusInfraction('window_blur');
            }
        }, 1500);
    });

    window.addEventListener('focus', () => {
        clearTimeout(blurTimer);
    });

    function suspendExam(reason, count = maxStrikes, limit = maxStrikes) {
        suspended = true;
        completed = true;
        void call?.close();
        stopCamera();
        stageEl.dataset.camera = 'lost';
        stage.set('error');
        exam.querySelector('#intro').hidden = true;
        exam.querySelector('#session').hidden = false;
        question.textContent = 'Evaluación suspendida';
        verify.hidden = true;
        next.hidden = true;
        showTopAlert(reason, count, limit, true);
        updateCameraHud({ isSuspended: true });
        warning.textContent = 'Esta evaluación fue suspendida automáticamente al alcanzar 3 advertencias de supervisión.';
        status.textContent = 'El intento quedó cerrado y registrado con tu cédula.';
    }

    function cameraLost() {
        if (completed || !stream) return;
        stream.getTracks().forEach(track => track.stop());
        stream = undefined;
        video.srcObject = null;
        video.classList.remove('live');
        clearOverlay();
        stageEl.dataset.camera = 'lost';
        updateCameraHud({ lost: true });
        warning.textContent = 'Se interrumpió la cámara. Reactívala para continuar. El reloj sigue corriendo.';
        verify.hidden = false;
        verify.disabled = false;
        verify.textContent = 'Reactivar cámara';
        next.disabled = true;
        call?.mute(true);
        void api('camera-off', {}).then((res) => {
            if (res.suspended) {
                suspendExam(res.suspensionReason || 'camera_off', res.strikes, res.maxStrikes);
                return;
            }
            if (res.strikes) {
                showTopAlert('camera_off', res.strikes, res.maxStrikes, false);
            }
        }).catch(showError);
    }

    const frame = document.createElement('canvas');
    frame.width = 416;
    async function checkPresence() {
        if (completed) return;
        try {
            if (stream?.active && video.readyState >= 2 && video.videoWidth > 0) {
                frame.height = Math.round(frame.width * video.videoHeight / video.videoWidth);
                frame.getContext('2d').drawImage(video, 0, 0, frame.width, frame.height);
                const image = await new Promise((resolve) => frame.toBlob(resolve, 'image/jpeg', 0.7));
                if (image) {
                    const data = new FormData();
                    data.append('frame', image, 'frame.jpg');
                    const res = await api('presence', data);
                    if (!stream?.active || completed) return;

                    const kind = res.warning || '';
                    latestDetections = Array.isArray(res.detections) ? res.detections : [];
                    latestPeople = typeof res.people === 'number' ? res.people : null;
                    latestWarning = kind;

                    if (res.suspended) {
                        suspendExam(res.suspensionReason || kind, res.strikes, res.maxStrikes);
                        return;
                    }

                    updateStrikeIndicators(res.strikes, res.maxStrikes, false);
                    updateCameraHud({ people: latestPeople, kind });
                    drawTrackingOverlay(latestDetections, latestPeople, kind);

                    if (kind) {
                        showTopAlert(kind, res.strikes, res.maxStrikes, false);
                        warning.textContent = WARNING_DETAILS[kind]?.message || '';
                    } else {
                        warning.textContent = '';
                    }
                }
            }
        } catch {
            warning.textContent = 'La supervisión por cámara está temporalmente indisponible.';
        } finally {
            if (!completed) presenceTimer = setTimeout(checkPresence, 2000);
        }
    }

    window.addEventListener('resize', () => {
        if (stream?.active && !completed) {
            drawTrackingOverlay(latestDetections, latestPeople, latestWarning);
        }
    });

    function renderState(updated) {
        state = updated;
        if (state.suspended) {
            suspendExam(state.suspensionReason, state.strikes, state.maxStrikes);
            return;
        }
        if (state.finished) {
            question.textContent = 'Examen finalizado';
            next.hidden = true;
            stage.set('finished', Number(stageEl.dataset.total));
            stopCamera();
            stageEl.dataset.camera = 'idle';
            return;
        }
        stage.set(state.deadline ? 'waiting' : 'ready', state.position + 1);
        question.textContent = state.deadline ? state.question : '¿Listo para escuchar la pregunta?';
        next.textContent = 'Escuchar pregunta';
        next.hidden = Boolean(state.deadline);
        next.disabled = false;
    }

    async function openCamera() {
        if (suspended) return;
        const current = await api('state');
        if (current.suspended) {
            suspendExam(current.suspensionReason, current.strikes, current.maxStrikes);
            return;
        }
        if (current.finished) {
            exam.querySelector('#intro').hidden = verify.hidden = true;
            exam.querySelector('#session').hidden = false;
            renderState(current);
            return;
        }
        awaitingPermission = true;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 960 }, height: { ideal: 720 } }, audio: false });
        } finally {
            awaitingPermission = false;
        }
        const track = stream.getVideoTracks()[0];
        track.onended = cameraLost;
        track.onmute = () => setTimeout(() => {
            if (track.muted && stream?.getVideoTracks()[0] === track) cameraLost();
        }, 1500);
        video.srcObject = stream;
        video.classList.add('live');
        focusArmed = true;
        stageEl.dataset.camera = 'live';
        updateCameraHud({ people: null, kind: '' });
        exam.querySelector('#intro').hidden = true;
        exam.querySelector('#session').hidden = false;
        renderState(current);
        warning.textContent = '';
        if (!presenceTimer) presenceTimer = setTimeout(checkPresence, 900);
        verify.hidden = true;
        status.textContent = '';
        if (current.deadline && call?.session()) {
            call.mute(false);
            stage.set('answering', current.position + 1);
            status.textContent = 'Responde en voz alta.';
        } else if (current.deadline) waitForDeadline(current);
    }

    verify.onclick = async () => {
        if (suspended) return;
        verify.disabled = true;
        status.textContent = '';
        let root;
        try {
            if (verified) {
                await openCamera();
                return;
            }
            const session = await api('identity', {});
            root = createRoot(exam.querySelector('#liveness'));
            root.render(createElement(FaceLivenessDetectorCore, {
                sessionId: session.sessionId,
                region: session.region,
                disableStartScreen: false,
                config: { credentialProvider: async () => ({
                    ...session.credentials, expiration: new Date(session.credentials.expiration),
                }) },
                onAnalysisComplete: async () => {
                    root.unmount();
                    try {
                        await api('verify', {});
                        verified = true;
                        await openCamera();
                    } catch (error) {
                        showError(error);
                        verify.disabled = false;
                    }
                },
                onError: () => {
                    root.unmount();
                    status.textContent = 'No se pudo completar la prueba de vida. Inténtalo de nuevo.';
                    verify.disabled = false;
                },
            }));
        } catch (error) {
            showError(error);
        } finally {
            if (!root) verify.disabled = false;
        }
    };

    // Reloading or losing the transport cannot restart an active minute.
    function waitForDeadline(current) {
        clearInterval(countdown);
        stage.set('waiting', current.position + 1);
        status.textContent = 'Turno en curso. Podrás reconectar en la siguiente pregunta.';
        const end = performance.now() + (current.deadline - current.serverTime) * 1000;
        countdown = setInterval(async () => {
            stage.time((end - performance.now()) / 1000);
            if (performance.now() < end) return;
            clearInterval(countdown);
            try {
                const updated = await api('state');
                renderState(updated);
                if (updated.deadline) waitForDeadline(updated);
                else if (!updated.suspended) status.textContent = '';
            } catch (error) { showError(error); }
        }, 200);
    }

    const message = text => { status.textContent = text; };
    async function interrupted(error) {
        if (suspended) return;
        stage.set('error');
        showError(error);
        next.hidden = true;
        try {
            const updated = await api('state');
            if (updated.suspended) return suspendExam(updated.suspensionReason, updated.strikes, updated.maxStrikes);
            if (updated.finished) return renderState(updated);
            state = updated;
            if (state.deadline) return waitForDeadline(state);
            next.textContent = 'Reconectar';
            next.disabled = next.hidden = false;
        } catch { message('Recarga la página para recuperar el estado.'); }
    }

    next.onclick = async () => {
        if (!stream?.active || completed || suspended || next.disabled) return;
        next.disabled = true;
        stage.set('connecting', state.position + 1);
        message('Conectando con el evaluador…');
        awaitingPermission = true;
        try {
            const credentials = await prepareVoice(() => api('voice', {}), message, () => completed || suspended);
            if (!stream?.active || suspended) throw new Error('Reactiva la cámara.');
            next.hidden = true;
            call = oralCall({
                connect: options => Conversation.startSession(options), stage, message, canSpeak: () => Boolean(stream?.active && !suspended),
                describe: turn => { state = turn; question.textContent = turn.question; },
                start: (turn, conversationId, elapsed) => api('start', {position: turn.position, conversationId, elapsed}),
                advance: (turn, reason, conversationId) => reason === 'confirmed'
                    ? api('confirm', {position: turn.position, conversationId}) : api('state'),
                finish: final => {
                    renderState(final);
                    if (!final.suspended) message('Tus respuestas se enviaron para revisión.');
                },
                fail: interrupted,
            });
            await call.open(state, credentials);
        } catch (error) { await interrupted(error); }
        finally { awaitingPermission = false; }
    };

    window.addEventListener('pagehide', () => {
        stopCamera();
        void call?.close();
    });
}
