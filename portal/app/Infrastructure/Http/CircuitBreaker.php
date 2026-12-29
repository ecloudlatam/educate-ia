<?php

namespace App\Infrastructure\Http;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException as SaloonException;
use Saloon\Http\Response;
use Throwable;

final class CircuitBreaker
{
    /**
     * @template T
     *
     * @param  Closure(bool): T  $call  Receives true when only one probe is permitted.
     * @return T
     */
    public function execute(string $provider, Closure $call): mixed
    {
        $cache = Cache::store(config('circuits.store'));
        $key = 'circuit:'.$provider;
        $settings = config('circuits.providers.'.$provider, []) + config('circuits');
        $cooldown = max(1, $settings['cooldown']);
        $ttl = max(1, $settings['failure_ttl']);
        $lease = $settings['probe_ttl'] ?? 360;
        $lock = static function (Closure $work) use ($cache, $key, $provider) {
            try {
                return $cache->lock($key.':lock', 5)->block(2, $work);
            } catch (CircuitOpen $open) {
                throw $open;
            } catch (\Exception $error) {
                Log::warning('circuit.cache_unavailable', ['provider' => $provider, 'error' => $error::class]);

                return null;
            }
        };

        // Only state changes take the lock. Network calls run outside it.
        $permit = $lock(function () use ($cache, $key, $provider, $lease, $ttl) {
            $state = $cache->get($key);
            if (! $state) {
                $state = ['generation' => bin2hex(random_bytes(12)), 'failures' => 0];
                $cache->put($key, $state, $ttl);
            }
            if (! isset($state['until'])) {
                return [$state['generation'], false];
            }
            if ($state['until'] > now()->timestamp) {
                throw new CircuitOpen('Servicio temporalmente no disponible.');
            }
            $state['generation'] = bin2hex(random_bytes(12));
            $state['until'] = now()->timestamp + $lease;
            $cache->put($key, $state, $lease + $ttl);
            Log::info('circuit.half_open', ['provider' => $provider]);

            return [$state['generation'], true];
        });

        // Degrade to the provider timeout if cache is down. Never replay a completed request.
        if ($permit === null) {
            return $call(false);
        }
        [$generation, $probe] = $permit;
        $failed = false;
        try {
            $result = $call($probe);
            foreach (is_array($result) ? $result : [$result] as $response) {
                if ($this->failed($response)) {
                    $failed = true;
                    break;
                }
            }

            return $result;
        } catch (Throwable $error) {
            $failed = $this->failed($error);
            throw $error;
        } finally {
            $lock(function () use ($cache, $key, $generation, $probe, $provider, $failed, $settings, $cooldown, $ttl) {
                $state = $cache->get($key);
                // Late responses from calls started before the trip cannot reset the circuit.
                if (($state['generation'] ?? null) !== $generation) {
                    return;
                }
                $state['failures'] = $failed ? $state['failures'] + 1 : 0;
                unset($state['until']);
                if ($failed && ($probe || $state['failures'] >= $settings['threshold'])) {
                    $state['generation'] = bin2hex(random_bytes(12));
                    $state['until'] = now()->timestamp + $cooldown;
                    $cache->put($key, $state, $cooldown + $ttl);
                    Log::warning('circuit.open', ['provider' => $provider, 'failures' => $state['failures'], 'seconds' => $cooldown]);

                    return;
                }
                $cache->put($key, $state, $ttl);
                if ($probe) {
                    Log::info('circuit.closed', ['provider' => $provider]);
                }
            });
        }
    }

    private function failed(mixed $result): bool
    {
        if ($result instanceof ConnectionException || $result instanceof FatalRequestException) {
            return true;
        }
        if ($result instanceof RequestException) {
            $result = $result->response;
        } elseif ($result instanceof SaloonException) {
            $result = $result->getResponse();
        }
        if ($result instanceof \Illuminate\Http\Client\Response || $result instanceof Response) {
            $code = $result->status();

            return $code >= 500 || in_array($code, [408, 429], true);
        }

        return false;
    }
}
