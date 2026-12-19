<p class="text-sm text-gray-600 dark:text-gray-400">{{ $institution->name }} · 60 segundos por pregunta</p>
@can('exams.manage')
    @livewire('exams-table', key('exams-table-'.$examsVersion))
@endcan
@if (\App\Filament\Academic\Results::canAccess())
    <x-filament::link :href="\App\Filament\Academic\Results::getUrl()" icon="heroicon-o-chart-bar">
        Ver resultados de las llamadas
    </x-filament::link>
@endif
