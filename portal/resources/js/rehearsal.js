import { oralCall, prepareVoice } from './oral-call.js';
import { voiceStage } from './voice-stage.js';

export function mountRehearsal() {
    const root = document.querySelector('#rehearsal');
    const questions = JSON.parse(root.dataset.questions);
    const el = id => root.querySelector('#' + id);
    const demo = root.dataset.demo === '1';
    let voice = demo || location.hash === '#llamada';
    let index = 0;
    let generation = 0;
    let call, interval, pending;

    const stage = voiceStage(root, () => call?.session());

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
        pending?.abort();
        const active = call;
        call = undefined;
        if (active) await active.close();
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
        const message = text => { el('message').textContent = text; };
        const item = position => position >= questions.length ? {finished:true} : {position, question:questions[position]};
        const request = async () => {
            const response = await fetch(root.dataset.voice, {
                method: 'POST', signal: pending.signal,
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            });
            if (response.status === 410) throw new Error('El enlace ya no está activo.');
            if (response.status === 429) throw new Error('Espera un minuto para volver a probar.');
            if (!response.ok) throw new Error('No se pudo preparar la llamada. Consulta con el administrador.');
            return response.json();
        };
        try {
            const credentials = await prepareVoice(request, message, () => turn !== generation);
            const { Conversation } = await import('@elevenlabs/client');
            if (turn !== generation) return;
            call = oralCall({
                connect: options => Conversation.startSession(options), stage, message,
                describe: current => {
                    index = current.position;
                    el('skip').hidden = true;
                    el('prompt').textContent = current.question;
                },
                start: current => {
                    el('skip').hidden = demo;
                    el('skip').textContent = index + 1 === questions.length ? 'Completar ensayo' : 'Siguiente pregunta';
                    return {...current, deadline:60, serverTime:0};
                },
                advance: current => item(current.position + 1),
                finish: () => finish(demo ? 'Prueba completada. Ya puedes volver a la evaluación.' : 'Ensayo completado.', 'finished'),
                fail: error => finish(error.name === 'NotAllowedError' ? 'Permite el uso del micrófono.' : error.message),
            });
            await call.open(item(0), credentials);
        } catch (error) {
            if (turn === generation) await finish(error.message);
        }
    }

    el('switchMode').onclick = () => { voice = !voice; stage.set('ready', 0); el('message').textContent = ''; menu(true); };
    el('start').onclick = () => { index = 0; void play(); };
    el('skip').onclick = () => voice ? call?.skip() : advance();
    el('stop').onclick = () => finish('Ensayo finalizado.', 'stopped');
    window.addEventListener('pagehide', close);
    menu(true);
}
