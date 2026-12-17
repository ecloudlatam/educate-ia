export function mountRehearsal() {
    const root = document.querySelector('#rehearsal');
    const questions = JSON.parse(root.dataset.questions);
    const el = id => root.querySelector('#' + id);
    let voice = location.hash === '#llamada';
    let index = 0;
    let generation = 0;
    let call, interval, timeout, pending;

    function menu(show) {
        el('start').hidden = el('switchMode').hidden = !show;
        el('turn').hidden = el('stop').hidden = show;
        el('skip').hidden = true;
        el('start').textContent = voice ? 'Iniciar llamada' : 'Iniciar simulación';
        el('switchMode').textContent = voice ? 'Simular en pantalla' : 'Probar llamada';
        el('mode').textContent = voice
            ? 'ElevenLabs leerá las preguntas y recibirá el audio del micrófono. Cada respuesta dura hasta 60 segundos y puede consumir créditos.'
            : 'Simulación en pantalla · 60 segundos por pregunta. Funciona sin micrófono ni créditos.';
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

    async function finish(message) {
        const closing = close();
        menu(true);
        el('message').textContent = message;
        await closing;
    }

    function countdown(turn) {
        if (generation !== turn || interval !== undefined) return;
        clearTimeout(timeout);
        el('message').textContent = 'Responde en voz alta.';
        el('skip').hidden = false;
        el('skip').textContent = index + 1 === questions.length ? 'Completar ensayo' : 'Siguiente pregunta';
        const end = performance.now() + 60000;
        el('clock').textContent = '60 s';
        interval = setInterval(() => {
            const left = Math.max(0, Math.ceil((end - performance.now()) / 1000));
            el('clock').textContent = left + ' s';
            if (!left) void advance();
        }, 200);
    }

    async function advance() {
        el('skip').hidden = true;
        const closing = close();
        const expected = generation;
        await closing;
        if (generation !== expected) return;
        if (++index >= questions.length) return finish('Ensayo completado. Puedes repetirlo o volver a tus evaluaciones.');
        await play();
    }

    async function play() {
        const turn = ++generation;
        interval = undefined;
        menu(false);
        el('clock').textContent = '';
        el('progress').textContent = 'Pregunta ' + (index + 1) + ' de ' + questions.length;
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
                    if (mode === 'speaking') spoke = true;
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
                : 'No se pudo iniciar la llamada. Revisa la configuración de ElevenLabs o elige Simular en pantalla.');
        }
    }

    el('switchMode').onclick = () => { voice = !voice; el('message').textContent = ''; menu(true); };
    el('start').onclick = () => { index = 0; void play(); };
    el('skip').onclick = advance;
    el('stop').onclick = () => finish('Ensayo finalizado.');
    window.addEventListener('pagehide', close);
    menu(true);
}
