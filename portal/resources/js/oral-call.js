// One transport per attempt. The shared state machine also drives private rehearsals.
export function oralCall({connect, stage, describe, message, start, advance, finish, fail, canSpeak = () => true}) {
    let active, turn, reading, timer, watchdog, began;
    let phase = 'idle';
    const sentence = () => 'Pregunta ' + (turn.position + 1) + '. ' + turn.question;

    async function close() {
        phase = 'closed';
        clearInterval(timer);
        clearTimeout(watchdog);
        const previous = active;
        active = null;
        if (previous) await previous.endSession().catch(() => {});
    }

    function interrupt(error) {
        if (phase === 'closed') return;
        void close();
        fail(error);
    }

    function prepare(next) {
        turn = next;
        phase = 'reading';
        reading = false;
        active?.setMicMuted(true);
        describe(turn);
        stage.set('connecting', turn.position + 1);
        message('El minuto comienza cuando termine la lectura.');
        watchdog = setTimeout(() => interrupt(new Error('No se pudo escuchar la pregunta. Vuelve a conectar.')), 55000);
    }

    async function move(reason, number) {
        if (phase !== 'answering' || number !== turn.position + 1) return 'Turno ya cerrado. Espera.';
        phase = 'changing';
        clearInterval(timer);
        stage.set('changing');
        try {
            active.setMicMuted(true);
            const next = await advance(turn, reason, active.getId());
            if (phase === 'closed') return 'Sesión cerrada.';
            if (next.finished) {
                await close();
                finish(next);
                return 'Evaluación terminada.';
            }
            if (next.position === turn.position && next.deadline) {
                count(next);
                return 'El turno sigue abierto.';
            }
            prepare(next);
            const command = '[PORTAL] Lee literalmente, sin añadir nada: ' + sentence();
            // Tool results trigger a reply themselves. A timeout needs a user_message.
            if (reason !== 'confirmed') active.sendUserMessage(command);
            return command;
        } catch (error) {
            interrupt(error);
            return 'No avances. Se interrumpió la conexión.';
        }
    }

    function count(current) {
        turn = current;
        phase = 'answering';
        stage.set('answering', turn.position + 1);
        active.setMicMuted(!canSpeak());
        message('Responde en voz alta. Confirma tu respuesta cuando te lo pregunte.');
        const end = performance.now() + (turn.deadline - turn.serverTime) * 1000;
        const tick = () => {
            const seconds = Math.max(0, Math.ceil((end - performance.now()) / 1000));
            stage.time(seconds);
            if (!seconds) void move('timeout', turn.position + 1);
        };
        timer = setInterval(tick, 200);
        tick();
    }

    async function heard() {
        phase = 'starting';
        clearTimeout(watchdog);
        try {
            const current = await start(turn, active.getId(), Math.round((performance.now()-began)/1000));
            if (phase === 'closed') return;
            if (!current.deadline || current.position !== turn.position) throw new Error('El turno cambió. Vuelve a conectar.');
            count(current);
        } catch (error) { interrupt(error); }
    }

    function modeChanged({mode}) {
        if (phase !== 'reading') return;
        if (mode === 'speaking') {
            reading = true;
            stage.set('speaking', turn.position + 1);
        } else if (mode === 'listening' && reading && active) void heard();
    }

    async function open(first, credentials) {
        if (phase === 'closed') return;
        began = performance.now();
        prepare(first);
        try {
            const session = await connect({
                signedUrl: credentials.signed_url, connectionType: 'websocket',
                dynamicVariables: { oral_binding: credentials.binding },
                overrides: { agent: { firstMessage: sentence() } },
                clientTools: { confirmar_respuesta: ({numero}) => move('confirmed', Number(numero)) },
                onModeChange: modeChanged,
                onDisconnect: () => interrupt(new Error('Se interrumpió la llamada. Vuelve a conectar.')),
            });
            if (phase === 'closed') return session.endSession();
            active = session;
            active.setMicMuted(true);
        } catch (error) { interrupt(error); }
    }

    return {open, close, session: () => active, skip: () => move('skip', turn.position + 1),
        mute: muted => active?.setMicMuted(muted || phase !== 'answering')};
}

export async function prepareVoice(request, message, cancelled) {
    for (let attempt = 0; attempt < 12 && !cancelled(); attempt++) {
        const credentials = await request();
        if (!credentials.pending) return credentials;
        message('Preparando el documento en ElevenLabs…');
        await new Promise(resolve => setTimeout(resolve, 5000));
    }
    throw new Error('El documento sigue en proceso. Vuelve a intentarlo en unos minutos.');
}
