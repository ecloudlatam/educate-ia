<x-filament-panels::page>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Llamadas registradas</div>
            <div class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ number_format((int) ($totals->calls_count ?? 0)) }}</div>
            <div class="mt-1 text-xs text-gray-500">Gemini + LlamaParse</div>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Tokens totales</div>
            <div class="mt-1 text-2xl font-bold text-teal-600 dark:text-teal-400">{{ number_format((int) ($totals->tokens_sum ?? 0)) }}</div>
            <div class="mt-1 text-xs text-gray-500">
                Entrada: {{ number_format((int) ($totals->prompt_sum ?? 0)) }} · Salida: {{ number_format((int) ($totals->completion_sum ?? 0)) }}
            </div>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Créditos LlamaParse</div>
            <div class="mt-1 text-2xl font-bold text-amber-600 dark:text-amber-400">{{ number_format((int) ($totals->credits_sum ?? 0)) }}</div>
            <div class="mt-1 text-xs text-gray-500">Extracción de páginas e imágenes</div>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Costo estimado (USD)</div>
            <div class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">${{ number_format((float) ($totals->cost_sum ?? 0), 4) }}</div>
            <div class="mt-1 text-xs text-gray-500">Acumulado según alcance actual</div>
        </div>
    </div>

    @if($perMember->isNotEmpty())
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Consumo individual por usuario y grupo</h3>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-gray-700 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pr-4">Usuario</th>
                            <th class="py-2 pr-4">Grupo</th>
                            <th class="py-2 pr-4 text-right">Operaciones</th>
                            <th class="py-2 pr-4 text-right">Tokens entrada</th>
                            <th class="py-2 pr-4 text-right">Tokens salida</th>
                            <th class="py-2 pr-4 text-right">Tokens totales</th>
                            <th class="py-2 pr-4 text-right">Créditos PDF</th>
                            <th class="py-2 text-right">Costo est.</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach($perMember as $row)
                            <tr>
                                <td class="py-2 pr-4 font-medium text-gray-900 dark:text-gray-100">{{ $row->member_name }}</td>
                                <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $row->member_group }}</td>
                                <td class="py-2 pr-4 text-right">{{ number_format((int) $row->calls_count) }}</td>
                                <td class="py-2 pr-4 text-right">{{ number_format((int) $row->prompt_sum) }}</td>
                                <td class="py-2 pr-4 text-right">{{ number_format((int) $row->completion_sum) }}</td>
                                <td class="py-2 pr-4 text-right font-semibold">{{ number_format((int) $row->tokens_sum) }}</td>
                                <td class="py-2 pr-4 text-right">{{ number_format((int) $row->credits_sum) }}</td>
                                <td class="py-2 text-right font-semibold">${{ number_format((float) $row->cost_sum, 4) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
