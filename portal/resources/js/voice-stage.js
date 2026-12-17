const phases = {
    ready: 'Listo para iniciar', connecting: 'Conectando…', speaking: 'Escucha la pregunta',
    answering: 'Tu turno', waiting: 'Turno en curso', error: 'Llamada interrumpida',
    finished: 'Completado', stopped: 'Ensayo detenido', changing: 'Cambiando de pregunta',
};

export function voiceStage(root, getSession) {
    const stage = root.querySelector('.voice-stage');
    const find = name => stage.querySelector('.voice-' + name);
    const canvas = stage.querySelector('.voice-dial canvas');
    const ctx = canvas.getContext('2d');
    const steps = [...find('steps').children];
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let phase, position = 0, frame, last = 0, energy = 0, color, seconds;

    function time(value) {
        const left = Math.max(0, Math.min(60, Math.ceil(value)));
        if (seconds === left) return;
        const previousUrgency = stage.dataset.urgent;
        seconds = left;
        find('clock').textContent = left === 60 ? '01:00' : '00:' + String(left).padStart(2, '0');
        find('remaining').style.strokeDashoffset = String(60 - left);
        stage.dataset.urgent = String(left <= 10 && left > 0);
        if (stage.dataset.urgent !== previousUrgency) refresh();
    }

    // Layered polar curves form a ribbon around the clock. Only the SDK's
    // existing audio levels are read. The visualizer never opens the microphone.
    function draw(ms) {
        if (!ctx) return;
        const animate = !motion.matches && ['connecting','speaking','answering'].includes(phase);
        if (animate) frame = requestAnimationFrame(draw);
        if (animate && ms && ms - last < 33) return;
        last = ms;
        const session = getSession();
        let level = 0;
        if (animate && session) {
            try {
                if (phase === 'speaking') level = session.getOutputVolume();
                if (phase === 'answering') level = session.getInputVolume();
            } catch { /* The audio context may already have closed. */ }
        }
        energy = animate ? energy * .72 + Math.min(1, (Number(level) || 0) * 4) * .28 : 0;
        const t = animate ? ms / 1000 : 0;
        ctx.clearRect(0, 0, 600, 600);
        const glow = ctx.createRadialGradient(300,300,134,300,300,268);
        glow.addColorStop(0,color+'00');
        glow.addColorStop(.62,color+'25');
        glow.addColorStop(1,color+'00');
        ctx.fillStyle = glow;
        ctx.fillRect(0,0,600,600);
        for (let layer = 0; layer < 16; layer++) {
            const offset = layer * .14;
            ctx.beginPath();
            for (let i = 0; i <= 144; i++) {
                const a = i * Math.PI / 72;
                const ripple = Math.sin(4*a + 1.7*t + offset) + .65*Math.sin(7*a - 1.3*t - offset)
                    + .36*Math.cos(10*a + 2*t + offset);
                const r = 211 + (layer-8)*1.1 + (11 + energy*13)*ripple;
                const x = 300 + r*Math.cos(a), y = 300 + r*Math.sin(a);
                if (i) ctx.lineTo(x,y); else ctx.moveTo(x,y);
            }
            ctx.closePath();
            ctx.lineWidth = 2.4;
            ctx.strokeStyle = layer % 4 === 0 ? '#ffffff9a' : color+'55';
            ctx.stroke();
        }
    }

    function refresh() {
        cancelAnimationFrame(frame);
        color = getComputedStyle(stage).getPropertyValue('--accent').trim() || '#71f2d5';
        draw(0);
    }

    function set(next, number = position) {
        phase = next;
        position = number;
        stage.dataset.phase = next;
        stage.dataset.urgent = String(seconds > 0 && seconds <= 10 && next !== 'finished');
        find('phase').textContent = phases[next];
        find('position').textContent = number ? 'Pregunta ' + number + ' de ' + steps.length
            : steps.length + (steps.length === 1 ? ' pregunta' : ' preguntas');
        steps.forEach((node, i) => {
            node.className = next === 'finished' || i+1 < number ? 'done' : i+1 === number ? 'current' : '';
        });
        const running = next === 'answering' || next === 'waiting';
        const ended = next === 'finished' || next === 'changing';
        if (ended) time(0);
        else if (!running && next !== 'error' && next !== 'stopped') time(60);
        find('caption').textContent = running ? 'Restante' : ended ? 'Tiempo' :
            (next === 'error' || next === 'stopped') ? 'Detenido' : 'Por pregunta';
        refresh();
    }

    motion.addEventListener('change', refresh);
    window.addEventListener('pagehide', () => cancelAnimationFrame(frame));
    set('ready');
    return {set, time};
}
