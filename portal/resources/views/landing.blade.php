@extends('layout')
@section('title', 'Educa IA · Evaluaciones orales')
@section('assets')
<style>
    .site-header{padding-bottom:1.5rem;border-bottom:1px solid #cfdbe1}
    .site-header strong{font-size:1.4rem}
    .site-header a,.hero a{display:inline-block;text-decoration:none;font-weight:650}
    .hero{margin:0;padding:clamp(3rem,9vw,7.5rem) 0 3rem;background:transparent;border:0}
    .hero h1{max-width:14ch;font-size:clamp(2.8rem,8vw,5.25rem);line-height:1.02;letter-spacing:-.045em;margin:0}
    .hero p{max-width:48ch;font-size:1.2rem;margin:1.5rem 0}
    .hero a{padding:.65rem 1rem;border-radius:.5rem;background:#125346;color:white}
    .features article h2{margin-top:0;font-size:1.2rem}
</style>
@endsection
@section('content')
<header class="site-header">
    <strong>Educa IA</strong>
    <x-filament::button tag="a" :href="route('filament.superuser.auth.login')" color="gray">Acceso al portal</x-filament::button>
</header>
<section class="hero" aria-labelledby="headline">
    <h1 id="headline">Evaluaciones orales para tu institución</h1>
    <p>Prepara preguntas y rúbricas, invita a tus estudiantes y revisa sus respuestas desde el portal docente.</p>
    <x-filament::button tag="a" :href="route('filament.superuser.auth.login')">Entrar al portal</x-filament::button>
</section>
<div class="grid features">
    <article><h2>Diseña la evaluación</h2><p>Define el temario, el escenario y los criterios de calificación.</p></article>
    <article><h2>Comparte la invitación</h2><p>Copia un enlace general con vencimiento para que el grupo responda por voz sin crear cuentas.</p></article>
    <article><h2>Revisa las respuestas</h2><p>Consulta la transcripción y registra la nota con tu rúbrica.</p></article>
</div>
@endsection
