@php
    $reverbKey = config('broadcasting.connections.reverb.key');
    $reverbActive = config('broadcasting.default') === 'reverb' && filled($reverbKey);
@endphp

@if ($reverbActive)
    @php
        $rawHost = config('broadcasting.connections.reverb.client.host')
            ?: config('broadcasting.connections.reverb.options.host');
        $host = in_array($rawHost, [null, '', '0.0.0.0', '127.0.0.1'], true)
            ? request()->getHost()
            : $rawHost;
        $scheme = config('broadcasting.connections.reverb.client.scheme')
            ?: config('broadcasting.connections.reverb.options.scheme')
            ?: request()->getScheme();
        $rawPort = config('broadcasting.connections.reverb.client.port')
            ?: config('broadcasting.connections.reverb.options.port');
        $port = $rawPort ? (int) $rawPort : ($scheme === 'https' ? 443 : 80);
    @endphp
    <script>
        window.__REVERB__ = @js([
            'key' => $reverbKey,
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
        ]);
    </script>
    @vite('resources/js/echo.js')
@endif
