import { voiceStage } from './voice-stage.js';
import { Conversation } from '@elevenlabs/client';
import { FaceLivenessDetectorCore } from '@aws-amplify/ui-react-liveness';
import '@aws-amplify/ui-react/styles.css';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';

export function mountExam() {
    const exam = document.querySelector('#oral');
    const verify = exam.querySelector('#verify');
    const next = exam.querySelector('#next');
    const status = exam.querySelector('#status');
    const question = exam.querySelector('#question');
    const warning = exam.querySelector('#warning');
    const video = exam.querySelector('video');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    let verified = exam.dataset.verified === 'yes';
    let stream;
    let conversation;
    let presenceTimer;
    let countdown;
    let state;
    let completed = false;
    const stage = voiceStage(exam, () => conversation);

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

    function stopCamera() {
        completed = true;
        clearTimeout(presenceTimer);
        stream?.getTracks().forEach((track) => track.stop());
        video.srcObject = null;
        video.classList.remove('live');
    }

    function cameraLost() {
        if (completed || !stream) return;
        stream.getTracks().forEach(track => track.stop());
        stream = undefined;
        warning.textContent = 'Se interrumpió la cámara. Reactívala para continuar. El reloj sigue corriendo.';
        verify.hidden = false;
        verify.textContent = 'Reactivar cámara';
        next.disabled = true;
        conversation?.setMicMuted(true);
        void api('camera-off', {}).catch(showError);
    }

    const frame = document.createElement('canvas');
    frame.width = 416;
    async function checkPresence() {
        if (completed) return;
        try {
            if (stream?.active && video.readyState >= 2) {
                frame.height = Math.round(frame.width * video.videoHeight / video.videoWidth);
                frame.getContext('2d').drawImage(video, 0, 0, frame.width, frame.height);
                const image = await new Promise((resolve) => frame.toBlob(resolve, 'image/jpeg', 0.7));
                if (image) {
                    const data = new FormData();
                    data.append('frame', image, 'frame.jpg');
                    const { warning: kind } = await api('presence', data);
                    if (!stream?.active) return;
                    warning.textContent = {
                        movement: 'Cambiaste de posición. Mantente en el centro de la cámara.',
                        out_of_frame: 'Vuelve a colocarte frente a la cámara.',
                        multiple_people: 'Se detectó otra persona en el encuadre.',
                    }[kind] || '';
                }
            }
        } catch {
            warning.textContent = 'La supervisión por cámara está temporalmente indisponible.';
        } finally {
            if (!completed) presenceTimer = setTimeout(checkPresence, 2000);
        }
    }

    function renderState(updated) {
        state = updated;
        if (state.finished) {
            question.textContent = 'Examen finalizado';
            next.hidden = true;
            stage.set('finished', Number(exam.querySelector('.voice-stage').dataset.total));
            stopCamera();
            return;
        }
        stage.set(state.deadline ? 'waiting' : 'ready', state.position + 1);
        question.textContent = state.deadline ? state.question : '¿Listo para escuchar la pregunta?';
        next.textContent = 'Escuchar pregunta';
        next.hidden = Boolean(state.deadline);
        next.disabled = false;
    }

    async function openCamera() {
        const current = await api('state');
        if (current.finished) {
            exam.querySelector('#intro').hidden = verify.hidden = true;
            exam.querySelector('#session').hidden = false;
            renderState(current);
            return;
        }
        stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
        const track = stream.getVideoTracks()[0];
        track.onended = cameraLost;
        track.onmute = () => setTimeout(() => {
            if (track.muted && stream?.getVideoTracks()[0] === track) cameraLost();
        }, 1500);
        video.srcObject = stream;
        video.classList.add('live');
        exam.querySelector('#intro').hidden = true;
        exam.querySelector('#session').hidden = false;
        renderState(current);
        warning.textContent = '';
        if (!presenceTimer) presenceTimer = setTimeout(checkPresence, 1000);
        verify.hidden = true;
        status.textContent = '';
        if (current.deadline) {
            if (conversation) {
                conversation.setMicMuted(false);
                question.textContent = current.question;
                status.textContent = 'Responde en voz alta.';
            } else status.textContent = 'La pregunta está en curso. Espera al siguiente turno.';
            runClock(current);
        }
    }

    verify.onclick = async () => {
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

    function runClock(current) {
        clearInterval(countdown);
        stage.set(conversation ? 'answering' : 'waiting', current.position + 1);
        const end = performance.now() + Math.max(0, current.deadline - current.serverTime) * 1000;
        const tick = async () => {
            const remaining = Math.max(0, Math.ceil((end - performance.now()) / 1000));
            stage.time(remaining);
            if (remaining > 0) return;
            clearInterval(countdown);
            stage.set('changing');
            const active = conversation;
            conversation = undefined;
            active?.setMicMuted(true);
            try {
                if (active) await active.endSession();
                renderState(await api('state'));
                status.textContent = '';
                if (state.deadline && !state.finished) runClock(state);
                else if (!state.finished) next.click();
            } catch (error) {
                showError(error);
                verify.hidden = false;
                verify.textContent = 'Recargar estado';
            }
        };
        countdown = setInterval(tick, 200);
        void tick();
    }

    next.onclick = async () => {
        if (!stream?.active) return;
        next.disabled = true;
        stage.set('connecting', state.position + 1);
        status.textContent = 'Conectando con el agente…';
        let spoke = false;
        let ended = false;
        let started = false;
        let resolvePlayback;
        const playback = new Promise((resolve) => { resolvePlayback = resolve; });
        const position = state.position;
        try {
            const { signed_url: signedUrl, binding } = await api('voice', {});
            conversation = await Conversation.startSession({
                signedUrl,
                connectionType: 'websocket',
                dynamicVariables: { oral_binding: binding },
                overrides: { agent: { firstMessage: state.question } },
                onModeChange: ({ mode }) => {
                    if (mode === 'speaking' && !spoke) {
                        spoke = true;
                        stage.set('speaking');
                        question.textContent = state.question;
                        status.textContent = 'El minuto empieza al terminar la lectura.';
                    }
                    if (spoke && mode === 'listening') resolvePlayback(true);
                },
                onDisconnect: () => {
                    ended = true;
                    resolvePlayback(false);
                    if (started && conversation && state.position === position) {
                        stage.set('waiting');
                        status.textContent = 'La llamada se desconectó. El turno conserva su plazo.';
                    }
                },
            });
            conversation.setMicMuted(true);
            const timeout = setTimeout(() => resolvePlayback(false), 45000);
            const played = await playback;
            clearTimeout(timeout);
            if (!played || ended) throw new Error('No se pudo reproducir la pregunta.');
            if (!stream?.active) throw new Error('Reactiva la cámara.');
            const current = await api('start', { position, conversationId: conversation.getId() });
            if (!current.deadline || current.position !== position) throw new Error('El turno ya cambió.');
            started = true;
            status.textContent = 'Responde en voz alta.';
            next.hidden = true;
            question.textContent = state.question;
            conversation.setMicMuted(!stream?.active);
            runClock(current);
        } catch (error) {
            if (conversation) await conversation.endSession().catch(() => {});
            conversation = undefined;
            stage.set('error');
            showError(error);
            next.disabled = false;
        }
    };

    window.addEventListener('pagehide', () => {
        stopCamera();
        conversation?.endSession();
    });
}
