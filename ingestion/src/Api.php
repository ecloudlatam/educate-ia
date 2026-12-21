<?php

namespace Ingestion;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\Factory;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class Api
{
    public function __construct(
        private ConnectionInterface $db,
        private Factory $http,
        private string $key,
        private string $storage,
        private ?PageInterpreter $interpreter = null,
        private string $mineruKey = '',
        private string $mineruBaseUrl = 'https://mineru.net/api/v4',
        private string $mineruServiceUrl = '',
        private string $mineruServiceToken = '',
    ) {}

    public function handle(string $operation, array $data, ?UploadedFile $file = null): array
    {
        $indexer = new BookIndexer($this->db, $this->interpreter ?? new PageInterpreter(
            $this->http, (string) getenv('GEMINI_API_KEY'), getenv('GEMINI_MODEL') ?: 'gemini-2.5-flash'
        ));
        $documents = new Documents(
            $this->db,
            $this->http,
            $this->key,
            $this->storage,
            $indexer,
            $this->mineruKey,
            $this->mineruBaseUrl,
            $this->mineruServiceUrl,
            $this->mineruServiceToken,
        );
        $id = (int) ($data['materialId'] ?? 0);
        $material = null;
        if ($operation !== 'upload' && ($operation !== 'result' || isset($data['materialId']))) {
            $material = $this->db->table('materials')->find($id);
            if (!$material || ($operation === 'result' && $material->parse_job !== ($data['job'] ?? null))) {
                throw new \InvalidArgumentException('Material o tarea incorrectos');
            }
        }
        if ($operation === 'upload' && (!$file || !$file->isValid() || $file->getSize() > 150 * 1024 * 1024
            || !in_array($file->getMimeType(), ['text/plain', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true))) {
            throw new \InvalidArgumentException('Archivo inválido');
        }

        // Manual refresh and the scheduler may poll the same book concurrently.
        $lock = $material && $this->db->getDriverName() === 'pgsql';
        if ($lock && !$this->db->selectOne('select pg_try_advisory_lock(?) as acquired', [$id])->acquired) {
            if ($operation === 'result') {
                return ['result' => null, 'usage' => null];
            }
            throw new \RuntimeException('Este documento ya se está procesando');
        }
        try {
            $result = match ($operation) {
                'upload' => $documents->upload($file, $data),
                'result' => $documents->result($data['job'], $material),
                'text' => $indexer->indexPlainText($id, $data['text']),
                'pages' => $indexer->indexPages($id, $data['pages']),
                'reindex' => $indexer->reindexFromStoredChunks($id),
                default => throw new \InvalidArgumentException('Acción inválida'),
            };
        } finally {
            if ($lock) {
                $this->db->selectOne('select pg_advisory_unlock(?)', [$id]);
            }
        }

        return ['result' => $result, 'usage' => $documents->usage];
    }
}
