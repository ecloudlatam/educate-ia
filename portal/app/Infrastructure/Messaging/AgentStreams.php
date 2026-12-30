<?php

namespace App\Infrastructure\Messaging;

use Predis\Client;

abstract class AgentStreams
{
    protected const COMMANDS = 'educate:questions:v1:commands';

    protected const RESULTS = 'educate:questions:v1:results';

    private const GROUP = 'portal';

    private const MAX_PAYLOAD_BYTES = 4194304;

    private Client $redis;

    private string $consumer;

    public function __construct()
    {
        $this->redis = new Client(config('exam.question_bus_url'));
        $this->consumer = gethostname() ?: 'portal';
    }

    public function publish(string $id, array $payload, int $expires): void
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            throw new \RuntimeException('La orden supera el tamaño máximo permitido para el bus.');
        }

        $this->redis->executeRaw(['XADD', static::COMMANDS, '*', 'id', $id, 'expires', (string) $expires, 'payload', $encoded], $error);
        if ($error) {
            throw new \RuntimeException('Redis rechazó la orden.');
        }
    }

    public function receive(): iterable
    {
        $reply = $this->redis->executeRaw(['XGROUP', 'CREATE', static::RESULTS, self::GROUP, '0', 'MKSTREAM'], $error);
        if ($error && ! str_contains((string) $reply, 'BUSYGROUP')) {
            throw new \RuntimeException('No se pudo preparar el grupo de resultados.');
        }
        $pending = $this->command(['XAUTOCLAIM', static::RESULTS, self::GROUP, $this->consumer, '60000', '0-0', 'COUNT', '20']);
        $new = $this->command(['XREADGROUP', 'GROUP', self::GROUP, $this->consumer, 'COUNT', '20', 'STREAMS', static::RESULTS, '>']);
        foreach (array_merge($pending[1] ?? [], $new[0][1] ?? []) as [$key,$fields]) {
            $message = [];
            for ($i = 0; $i < count($fields); $i += 2) {
                $message[$fields[$i]] = $fields[$i + 1];
            }
            yield $key => $message;
        }
    }

    public function acknowledge(string $key): void
    {
        $this->command(['MULTI']);
        $this->command(['XACK', static::RESULTS, self::GROUP, $key]);
        $this->command(['XDEL', static::RESULTS, $key]);
        $this->command(['EXEC']);
    }

    private function command(array $args): mixed
    {
        $result = $this->redis->executeRaw($args, $error);
        if ($error) {
            throw new \RuntimeException('Falló la operación Redis '.$args[0]);
        }

        return $result;
    }
}
