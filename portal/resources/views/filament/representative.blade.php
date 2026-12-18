@if(isset($institution))
    <p class="text-sm text-gray-600 dark:text-gray-400">{{ $institution->name }}</p>
@endif
{{ $this->table }}
