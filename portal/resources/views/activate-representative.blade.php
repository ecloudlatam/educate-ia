@extends('layout')
@section('title', 'Activa tu cuenta · Educa IA')
@section('content')
<h1>Activa tu cuenta de representante</h1>
<p>{{ $user->name }} · {{ $user->email }}</p>
<x-filament::section>
    <form method="post" action="{{ route('representatives.activate', [$user, $token]) }}">
        @csrf
        <label>Contraseña nueva <x-filament::input.wrapper><x-filament::input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required /></x-filament::input.wrapper></label>
        <label>Confirma tu contraseña <x-filament::input.wrapper><x-filament::input type="password" name="password_confirmation" autocomplete="new-password" minlength="12" maxlength="72" required /></x-filament::input.wrapper></label>
        <x-filament::button type="submit">Activar cuenta</x-filament::button>
    </form>
</x-filament::section>
@endsection
