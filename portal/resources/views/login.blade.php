@extends('layout')
@section('title', 'Acceso docente · Educa IA')
@section('content')
<h1>Acceso docente</h1>
<section>
<form method="post" action="{{ route('login') }}">
    @csrf
    <label>Correo <input type="email" name="email" autocomplete="username" required value="{{ old('email') }}"></label>
    <label>Contraseña <input type="password" name="password" autocomplete="current-password" required></label>
    <button>Ingresar</button>
</form>
</section>
@endsection
