import { voiceStage } from './voice-stage.js';

export function mountRehearsal() {
    const root = document.querySelector('#rehearsal');
    const questions = JSON.parse(root.dataset.questions);
    const el = id => root.querySelector('#' + id);
    const demo = root.dataset.demo === '1';
    let voice = demo || location.hash === '#llamada';
    let index = 0;
    let generation = 0;
    let call, interval, timeout, pending;

    const stage = voiceStage(root, () => call);

    function menu(show) {
        el('intro').hidden = !show;
        el('start').hidden = !show;
        el('switchMode').hidden = demo || !show;
        el('turn').hidden = el('stop').hidden = show;
        el('skip').hidden = true;
        el('start').textContent = voice ? 'Iniciar llamada' : 'Iniciar vista previa';
        el('switchMode').textContent = voice ? 'Vista previa de preguntas' : 'Probar llamada';
        el('mode').textContent = demo
            ? 'Al iniciar, ElevenLabs leerá la pregunta y recibirá el audio de tu micrófono.'
            : voice
            ? 'ElevenLabs leerá las preguntas y recibirá el audio del micrófono. Cada respuesta dura hasta 60 segundos y puede consumir créditos.'
            : 'Lee las preguntas y practica a tu ritmo, hasta 60 segundos por respuesta. No se usa el micrófono.';
    }

    async function close() {
        generation++;
        clearInterval(interval);
        clearTimeout(timeout);
        pending?.abort();
        const active = call;
        call = undefined;
        if (active) await active.endSession().catch(() => {});
    }

    async function finish(message, phase = 'error') {
        stage.set(phase);
        const closing = close();
        menu(true);
        el('message').textContent = message;
        await closing;
    }

    function countdown(turn) {
        if (generation !== turn || interval !== undefined) return;
        clearTimeout(timeout);
        el('message').textContent = voice ? 'Responde en voz alta.' : 'Avanza cuando termines de responder.';
        el('skip').hidden = demo;
        el('skip').textContent = index + 1 === questions.length ? 'Completar ensayo' : 'Siguiente pregunta';
        const end = performance.now() + 60000;
        stage.set('answering', index + 1);
        interval = setInterval(() => {
            const left = Math.max(0, Math.ceil((end - performance.now()) / 1000));
            stage.time(left);
            if (!left) void advance();
        }, 200);
    }

    async function advance() {
        el('skip').hidden = true;
        stage.set('changing');
        const closing = close();
        const expected = generation;
        await closing;
        if (generation !== expected) return;
        if (++index >= questions.length) return finish(demo ? 'Prueba completada. Ya puedes volver a la evaluación.' : 'Ensayo completado. Puedes repetirlo o volver a tus evaluaciones.', 'finished');
        await play();
    }

    async function play() {
        const turn = ++generation;
        interval = undefined;
        menu(false);
        stage.set(voice ? 'connecting' : 'ready', index + 1);
        el('prompt').textContent = questions[index];
        if (!voice) return countdown(turn);
        el('message').textContent = 'Conectando con ElevenLabs…';
        pending = new AbortController();
        let spoke = false;
        try {
            const response = await fetch(root.dataset.voice, {
                method: 'POST', signal: pending.signal,
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            });
            if (turn !== generation) return;
            if (response.status === 410) return finish('El enlace ya no está activo. Consulta con tu docente.');
            if (response.status === 429) return finish('Espera un minuto antes de volver a probar.');
            if (!response.ok) throw new Error();
            const { signed_url, binding } = await response.json();
            const { Conversation } = await import('@elevenlabs/client');
            if (turn !== generation) return;
            timeout = setTimeout(() => {
                if (turn === generation) void finish('No se pudo escuchar la pregunta. Intenta de nuevo.');
            }, 45000);
            const session = await Conversation.startSession({
                signedUrl: signed_url, connectionType: 'websocket',
                dynamicVariables: { oral_binding: binding },
                overrides: { agent: { firstMessage: questions[index] } },
                onModeChange: ({ mode }) => {
                    if (turn !== generation) return;
                    if (mode === 'speaking' && !spoke) {
                        spoke = true;
                        stage.set('speaking');
                        el('message').textContent = 'El minuto empieza al terminar la lectura.';
                    }
                    if (spoke && mode === 'listening') countdown(turn);
                },
                onDisconnect: () => {
                    if (turn === generation) void finish('Se interrumpió la llamada. Puedes volver a intentarlo.');
                },
            });
            if (turn !== generation) return session.endSession();
            call = session;
        } catch (error) {
            if (turn === generation) await finish(error.name === 'NotAllowedError'
                ? 'Permite el uso del micrófono para probar la llamada.'
                : demo ? 'No se pudo iniciar la llamada. Revisa la conexión o consulta con tu docente.' : 'No se pudo iniciar la llamada. Revisa la configuración de ElevenLabs o elige Vista previa de preguntas.');
        }
    }

    el('switchMode').onclick = () => { voice = !voice; stage.set('ready', 0); el('message').textContent = ''; menu(true); };
    el('start').onclick = () => { index = 0; void play(); };
    el('skip').onclick = advance;
    el('stop').onclick = () => finish('Ensayo finalizado.', 'stopped');
    window.addEventListener('pagehide', close);
    menu(true);
}
