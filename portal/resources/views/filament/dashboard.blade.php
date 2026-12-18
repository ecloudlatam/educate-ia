<p class="text-sm text-gray-600 dark:text-gray-400">{{ $institution->name }} · 60 segundos por pregunta</p>
@can('exams.manage')
    @livewire('exams-table', key('exams-table-'.$examsVersion))
@endcan
@can('attempts.review')
    {{ $this->table }}
@endcan
