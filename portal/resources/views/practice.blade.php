@extends('layout')
@section('title', $exam->title.' · Evaluación oral')
@section('assets')
<style>
    body {
        background:
            radial-gradient(ellipse 80% 50% at 15% -10%, rgba(18, 83, 70, 0.11), transparent 60%),
            radial-gradient(ellipse 60% 45% at 95% 10%, rgba(113, 242, 213, 0.12), transparent 55%),
            #eef4f6;
        color: #0f2730;
    }
    main:has(.practice-shell) {
        max-width: 1080px;
        padding: clamp(1.25rem, 3vw, 2.5rem) 1.25rem 3.5rem;
    }
    main:has(.practice-shell) > ul[role="alert"] {
        list-style: none;
        margin: 0 0 1.25rem;
        padding: 1rem 1.2rem;
        background: #fef2f2;
        border: 1px solid #fca5a5;
        border-left: 4px solid #dc2626;
        border-radius: 14px;
        color: #991b1b;
        font-weight: 550;
        box-shadow: 0 8px 20px rgba(153, 27, 27, 0.08);
    }
    main:has(.practice-shell) > ul[role="alert"] li {
        margin: 0;
    }
    .practice-shell {
        display: grid;
        gap: 1.5rem;
    }
    .practice-topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: .75rem;
    }
    .practice-brand {
        display: inline-flex;
        align-items: center;
        gap: .6rem;
        font-weight: 700;
        font-size: 1.05rem;
        letter-spacing: -.02em;
        color: #0b2630;
    }
    .practice-brand-dot {
        width: 11px;
        height: 11px;
        border-radius: 999px;
        background: linear-gradient(135deg, #125346, #3ad2b1);
        box-shadow: 0 0 0 4px rgba(58, 210, 177, 0.22);
    }
    .practice-deadline-pill {
        display: inline-flex;
        align-items: center;
        gap: .45rem;
        padding: .42rem .85rem;
        border-radius: 999px;
        background: #ffffff;
        border: 1px solid #cfe0e6;
        color: #294c57;
        font-size: .84rem;
        font-weight: 550;
    }
    .practice-hero {
        position: relative;
        overflow: hidden;
        padding: clamp(1.5rem, 3.5vw, 2.35rem);
        border-radius: 24px;
        background:
            radial-gradient(circle at 88% 18%, rgba(113, 242, 213, 0.22), transparent 44%),
            radial-gradient(circle at 8% 92%, rgba(18, 83, 70, 0.55), transparent 52%),
            #08161e;
        color: #f2fafc;
        border: 1px solid #1d3944;
        box-shadow: 0 20px 44px rgba(8, 22, 30, 0.16);
    }
    .practice-eyebrow {
        display: inline-flex;
        align-items: center;
        gap: .5rem;
        font-size: .78rem;
        font-weight: 650;
        letter-spacing: .08em;
        text-transform: uppercase;
        color: #71f2d5;
        margin-bottom: .75rem;
    }
    .practice-eyebrow::before {
        content: "";
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #71f2d5;
        box-shadow: 0 0 10px #71f2d5;
    }
    .practice-hero h1 {
        margin: 0;
        font-size: clamp(1.65rem, 3.6vw, 2.45rem);
        line-height: 1.12;
        letter-spacing: -.03em;
        font-weight: 700;
        color: #ffffff;
    }
    .practice-meta {
        display: flex;
        flex-wrap: wrap;
        gap: .6rem;
        margin-top: 1.25rem;
    }
    .practice-chip {
        display: inline-flex;
        align-items: center;
        gap: .45rem;
        padding: .45rem .8rem;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(178, 201, 208, 0.2);
        color: #d9edf2;
        font-size: .84rem;
        font-weight: 500;
    }
    .practice-chip svg {
        width: 15px;
        height: 15px;
        color: #71f2d5;
        flex-shrink: 0;
    }
    .practice-grid {
        display: grid;
        grid-template-columns: minmax(0, 1.08fr) minmax(0, .92fr);
        gap: 1.5rem;
        align-items: start;
    }
    .practice-card {
        background: #ffffff;
        border: 1px solid #d5e2e7;
        border-radius: 22px;
        padding: clamp(1.35rem, 3vw, 2rem);
        box-shadow: 0 12px 30px rgba(16, 42, 52, 0.06);
        margin: 0;
    }
    .practice-card-header {
        margin-bottom: 1.35rem;
    }
    .practice-card-header h2 {
        margin: 0 0 .35rem;
        font-size: 1.3rem;
        letter-spacing: -.02em;
        color: #0b242d;
    }
    .practice-card-header p {
        margin: 0;
        color: #4f6c76;
        font-size: .94rem;
    }
    .practice-form {
        display: grid;
        gap: 1.2rem;
    }
    .practice-field {
        margin: 0;
    }
    .practice-field-label {
        display: flex;
        justify-content: space-between;
        align-items: baseline;
        font-size: .9rem;
        font-weight: 650;
        color: #102a34;
        margin-bottom: .5rem;
    }
    .practice-field-hint {
        font-size: .78rem;
        font-weight: 500;
        color: #5d7a84;
    }
    .practice-cedula-input {
        width: 100%;
        padding: .85rem 1rem;
        font-size: 1.15rem;
        font-weight: 600;
        letter-spacing: .1em;
        font-variant-numeric: tabular-nums;
        border: 1.5px solid #bdd0d8;
        border-radius: 12px;
        background: #f9fcfd;
        color: #0b242d;
        transition: border-color .18s ease, box-shadow .18s ease, background .18s ease;
    }
    .practice-cedula-input::placeholder {
        letter-spacing: .06em;
        font-weight: 450;
        color: #93aab3;
    }
    .practice-cedula-input:focus {
        outline: none;
        background: #ffffff;
        border-color: #125346;
        box-shadow: 0 0 0 4px rgba(18, 83, 70, 0.14);
    }
    .practice-consent {
        display: flex;
        align-items: flex-start;
        gap: .75rem;
        margin: 0;
        padding: .95rem 1rem;
        border-radius: 14px;
        background: #f5f9fa;
        border: 1px solid #d9e6eb;
        cursor: pointer;
        font-size: .92rem;
        line-height: 1.45;
        color: #1c3a44;
        transition: border-color .15s ease, background .15s ease;
    }
    .practice-consent:hover {
        border-color: #9ec4bc;
        background: #eef7f5;
    }
    .practice-consent input[type="checkbox"] {
        width: 18px;
        height: 18px;
        margin-top: .15rem;
        flex-shrink: 0;
        accent-color: #125346;
        cursor: pointer;
    }
    .practice-submit {
        width: 100%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: .55rem;
        padding: .92rem 1.35rem;
        border-radius: 13px;
        background: linear-gradient(135deg, #125346, #0d3f36);
        color: #ffffff;
        font-weight: 650;
        font-size: 1rem;
        border: 0;
        cursor: pointer;
        box-shadow: 0 10px 22px rgba(18, 83, 70, 0.22);
        transition: transform .15s ease, filter .15s ease, box-shadow .15s ease;
    }
    .practice-submit:hover {
        filter: brightness(1.07);
        transform: translateY(-1px);
        box-shadow: 0 12px 26px rgba(18, 83, 70, 0.28);
    }
    .practice-submit:focus-visible {
        outline: 3px solid #71f2d5;
        outline-offset: 3px;
    }
    .practice-demo {
        margin-top: 1.35rem;
        padding: 1.1rem 1.15rem;
        border-radius: 16px;
        background: #edf8f5;
        border: 1px solid #bfe4da;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        flex-wrap: wrap;
    }
    .practice-demo-copy {
        flex: 1 1 220px;
    }
    .practice-demo-copy strong {
        display: block;
        color: #0c3b32;
        font-size: .95rem;
        margin-bottom: .2rem;
    }
    .practice-demo-copy p {
        margin: 0;
        font-size: .85rem;
        color: #2f5b52;
        line-height: 1.4;
    }
    .practice-demo-btn {
        display: inline-flex;
        align-items: center;
        gap: .45rem;
        padding: .62rem 1rem;
        border-radius: 10px;
        background: #ffffff;
        border: 1px solid #8cc7b8;
        color: #0e4a3e;
        text-decoration: none;
        font-weight: 650;
        font-size: .88rem;
        white-space: nowrap;
        transition: background .15s ease, border-color .15s ease;
    }
    .practice-demo-btn:hover {
        background: #dff3ee;
        border-color: #125346;
    }
    .practice-rules-list {
        list-style: none;
        padding: 0;
        margin: 0;
        display: grid;
        gap: .9rem;
    }
    .practice-rule {
        display: flex;
        align-items: flex-start;
        gap: .85rem;
        margin: 0;
        padding: .9rem 1rem;
        border-radius: 14px;
        background: #f7fafb;
        border: 1px solid #e1ecef;
    }
    .practice-rule-icon {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        background: #e3f4ef;
        color: #125346;
        display: grid;
        place-items: center;
        flex-shrink: 0;
    }
    .practice-rule-icon svg {
        width: 18px;
        height: 18px;
    }
    .practice-rule strong {
        display: block;
        font-size: .93rem;
        color: #0e2831;
        margin-bottom: .15rem;
    }
    .practice-rule span {
        display: block;
        font-size: .85rem;
        color: #4f6b75;
        line-height: 1.42;
    }
    .practice-warning-box {
        margin-top: 1.15rem;
        padding: 1rem 1.1rem;
        border-radius: 16px;
        background: linear-gradient(180deg, #fffbeb, #fef3c7);
        border: 1px solid #f59e0b;
        color: #78350f;
    }
    .practice-warning-head {
        display: flex;
        align-items: center;
        gap: .5rem;
        font-size: .92rem;
        font-weight: 700;
        margin-bottom: .35rem;
        color: #92400e;
    }
    .practice-warning-head svg {
        width: 18px;
        height: 18px;
        flex-shrink: 0;
        color: #d97706;
    }
    .practice-warning-box p {
        margin: 0;
        font-size: .85rem;
        line-height: 1.48;
    }
    .practice-strikes-preview {
        display: flex;
        align-items: center;
        gap: .45rem;
        margin-top: .7rem;
        font-size: .78rem;
        font-weight: 650;
        color: #92400e;
    }
    .practice-strike-dot {
        width: 9px;
        height: 9px;
        border-radius: 50%;
        background: #f59e0b;
    }
    .practice-strike-dot--final {
        background: #dc2626;
    }
    @media (max-width: 820px) {
        .practice-grid {
            grid-template-columns: minmax(0, 1fr);
        }
    }
</style>
@endsection
@section('content')
<div class="practice-shell">
    <div class="practice-topbar">
        <div class="practice-brand">
            <span class="practice-brand-dot" aria-hidden="true"></span>
            <span>Educa IA</span>
        </div>
        <div class="practice-deadline-pill">
            Disponible hasta {{ now()->setTimestamp($link->expires_at)->timezone('America/Guayaquil')->format('d/m/Y H:i') }} (Ecuador)
        </div>
    </div>

    <header class="practice-hero">
        <div class="practice-eyebrow">Evaluación oral supervisada</div>
        <h1>{{ $exam->title }}</h1>
        <div class="practice-meta">
            <span class="practice-chip">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                60 segundos por pregunta
            </span>
            <span class="practice-chip">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M23 7l-7 5 7 5V7z"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg>
                Cámara y micrófono obligatorios
            </span>
            <span class="practice-chip">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                Suspensión automática al 3.er aviso
            </span>
        </div>
    </header>

    <div class="practice-grid">
        <section class="practice-card" aria-labelledby="official-heading">
            <div class="practice-card-header">
                <h2 id="official-heading">Evaluación oficial</h2>
                <p>Ingresa tu número de cédula para registrar tu intento e iniciar la evaluación.</p>
            </div>

            <form method="post" class="practice-form">
                @csrf
                <div class="practice-field">
                    <label for="cedula" class="practice-field-label">
                        <span>Cédula ecuatoriana</span>
                        <span class="practice-field-hint">10 dígitos sin guiones</span>
                    </label>
                    <input
                        id="cedula"
                        class="practice-cedula-input"
                        name="cedula"
                        type="text"
                        value="{{ old('cedula') }}"
                        placeholder="0102030405"
                        inputmode="numeric"
                        autocomplete="off"
                        pattern="[0-9]{10}"
                        maxlength="10"
                        required
                    />
                </div>

                <label class="practice-consent">
                    <input type="checkbox" required name="consent" value="1" @checked(old('consent'))>
                    <span>Acepto los términos, condiciones y reglas de supervisión para rendir esta evaluación.</span>
                </label>

                <button type="submit" class="practice-submit">
                    <span>Ingresar a la evaluación</span>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg>
                </button>
            </form>

            <div class="practice-demo">
                <div class="practice-demo-copy">
                    <strong>Antes de empezar</strong>
                    <p>Prueba tu micrófono y el temporizador con una pregunta de ejemplo. No cuenta como intento ni tiene nota.</p>
                </div>
                <a class="practice-demo-btn" href="{{ route('practice.demo', $token) }}">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/></svg>
                    Probar llamada
                </a>
            </div>
        </section>

        <aside class="practice-card" aria-labelledby="conditions-heading">
            <div class="practice-card-header">
                <h2 id="conditions-heading">Condiciones de la evaluación</h2>
                <p>Revisa estas reglas antes de ingresar para evitar advertencias.</p>
            </div>

            <ul class="practice-rules-list">
                <li class="practice-rule">
                    <div class="practice-rule-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </div>
                    <div>
                        <strong>Un lugar vacío y tú solo</strong>
                        <span>Debes estar en un espacio tranquilo, bien iluminado y sin otras personas alrededor ni detrás de ti.</span>
                    </div>
                </li>
                <li class="practice-rule">
                    <div class="practice-rule-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="3"/><circle cx="12" cy="12" r="3"/></svg>
                    </div>
                    <div>
                        <strong>Mantente en encuadre y sin accesorios</strong>
                        <span>Permanece centrado frente a la cámara sin gorra, gafas oscuras ni auriculares, y no cambies de pestaña ni de ventana.</span>
                    </div>
                </li>
                <li class="practice-rule">
                    <div class="practice-rule-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/></svg>
                    </div>
                    <div>
                        <strong>Responde de forma clara</strong>
                        <span>Escucha cada pregunta, habla con claridad y confirma tu respuesta dentro de los 60 segundos disponibles.</span>
                    </div>
                </li>
            </ul>

            <div class="practice-warning-box" role="note">
                <div class="practice-warning-head">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span>Advertencias y suspensión automática</span>
                </div>
                <p>Si el sistema detecta teléfonos, libros, otra laptop, gorra, gafas oscuras, auriculares, otra persona, salida de encuadre, cambio de pestaña/ventana o cámara apagada, recibirás una advertencia registrada con tu cédula. Al acumular <strong>3 advertencias</strong>, el examen se suspende automáticamente y no podrás reingresar con este enlace.</p>
                <div class="practice-strikes-preview" aria-hidden="true">
                    <span class="practice-strike-dot"></span>
                    <span>Aviso 1</span>
                    <span>→</span>
                    <span class="practice-strike-dot"></span>
                    <span>Aviso 2</span>
                    <span>→</span>
                    <span class="practice-strike-dot practice-strike-dot--final"></span>
                    <span>Aviso 3: Suspensión</span>
                </div>
            </div>
        </aside>
    </div>
</div>
@endsection
