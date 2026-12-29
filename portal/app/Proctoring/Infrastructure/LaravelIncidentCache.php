<?php

namespace App\Proctoring\Infrastructure;

use App\Proctoring\Application\Ports\IncidentCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class LaravelIncidentCache implements IncidentCache
{
    private function store(): Repository
    {
        $configured = config('exam.proctoring_store');
        if ($configured) {
            try {
                return Cache::store($configured);
            } catch (Throwable) {
                // Fallback to default cache store when Redis is unavailable locally.
            }
        }

        return Cache::store(config('cache.default'));
    }

    public function read(string $key, mixed $default = null): mixed
    {
        try {
            return $this->store()->get($key, $default);
        } catch (Throwable) {
            return Cache::store('array')->get($key, $default);
        }
    }

    public function write(string $key, mixed $value, int $ttlSeconds): void
    {
        $ttl = max(300, $ttlSeconds);
        try {
            $this->store()->put($key, $value, $ttl);
        } catch (Throwable) {
            Cache::store('array')->put($key, $value, $ttl);
        }
    }
}
