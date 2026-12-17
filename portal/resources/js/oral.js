import { oralCall, prepareVoice } from './oral-call.js';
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
    let call;
    let presenceTimer;
    let countdown;
    let state;
    let completed = false;
    const stage = voiceStage(exam, () => call?.session());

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
        clearInterval(countdown);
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
        call?.mute(true);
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
        if (current.deadline && call?.session()) {
            call.mute(false);
            stage.set('answering',current.position+1);
            status.textContent = 'Responde en voz alta.';
        } else if (current.deadline) waitForDeadline(current);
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
                else status.textContent = '';
            } catch (error) { showError(error); }
        }, 200);
    }

    const message = text => { status.textContent = text; };
    async function interrupted(error) {
        stage.set('error');
        showError(error);
        next.hidden = true;
        try {
            const updated = await api('state');
            if (updated.finished) return renderState(updated);
            state = updated;
            if (state.deadline) return waitForDeadline(state);
            next.textContent = 'Reconectar';
            next.disabled = next.hidden = false;
        } catch { message('Recarga la página para recuperar el estado.'); }
    }

    next.onclick = async () => {
        if (!stream?.active || completed || next.disabled) return;
        next.disabled = true;
        stage.set('connecting', state.position + 1);
        message('Conectando con el agente…');
        try {
            const credentials = await prepareVoice(() => api('voice', {}), message, () => completed);
            if (!stream?.active) throw new Error('Reactiva la cámara.');
            next.hidden = true;
            call = oralCall({
                connect: options => Conversation.startSession(options), stage, message, canSpeak: () => Boolean(stream?.active),
                describe: turn => { state = turn; question.textContent = turn.question; },
                start: (turn, conversationId, elapsed) => api('start', {position: turn.position, conversationId, elapsed}),
                advance: (turn, reason, conversationId) => reason === 'confirmed'
                    ? api('confirm', {position: turn.position, conversationId}) : api('state'),
                finish: final => {
                    renderState(final);
                    message('Tus respuestas se enviaron para revisión.');

                },
                fail: interrupted,
            });
            await call.open(state, credentials);
        } catch (error) { await interrupted(error); }
    };

    window.addEventListener('pagehide', () => {
        stopCamera();
        void call?.close();
    });
}
