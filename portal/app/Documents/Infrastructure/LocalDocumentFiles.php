<?php

namespace App\Documents\Infrastructure;

use App\Documents\Application\Ports\DocumentFiles;
use App\Documents\Application\Ports\IncomingFile;
use App\Documents\Domain\DocumentUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class LocalDocumentFiles implements DocumentFiles
{
    public function discard(string $path): void
    {
        Storage::disk('local')->delete($path);
    }

    public function signedSource(int $id, string $filename): ?string
    {
        $options = DB::table('materials')->where('id', $id)->value('parse_options');
        $path = 'pending-uploads/'.$filename;
        if ((json_decode((string) $options, true)['pending_path'] ?? null) !== $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return Storage::disk('local')->path($path);
    }

    public function stage(IncomingFile $file, array $options = []): array
    {
        DocumentUpload::validate($file->valid(), $file->size(), $file->mime());

        if ($file->mime() === 'text/plain') {
            return [
                'body' => '',
                'document' => (string) $file->contents(),
                'parse_job' => null,
                'parse_options' => json_encode([
                    'tier' => 'local_txt',
                    'extract_images' => false,
                    'original_name' => $file->name(),
                ], JSON_THROW_ON_ERROR),
            ];
        }

        $modelVersion = strtolower((string) ($options['tier'] ?? config('exam.mineru_model', 'vlm'))) === 'pipeline' ? 'pipeline' : 'vlm';
        $extractImages = (bool) ($options['extract_images'] ?? true);
        $ext = strtolower(pathinfo($file->name(), PATHINFO_EXTENSION));
        $ext = in_array($ext, ['pdf', 'docx'], true) ? $ext : 'pdf';
        $pendingPath = 'pending-uploads/'.Str::uuid().'.'.$ext;

        $stream = $file->stream();
        try {
            $ok = is_resource($stream)
                ? Storage::disk('local')->writeStream($pendingPath, $stream)
                : Storage::disk('local')->put($pendingPath, $file->contents());
            if (! $ok) {
                throw new \RuntimeException('No se pudo almacenar el archivo.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [
            'body' => '',
            'parse_job' => DocumentUpload::QUEUED,
            'pending_path' => $pendingPath,
            'original_name' => $file->name(),
            'tier' => $modelVersion,
            'extract_images' => $extractImages,
            'parse_options' => json_encode([
                'provider' => 'mineru',
                'tier' => $modelVersion,
                'extract_images' => $extractImages,
                'original_name' => $file->name(),
                'pending_path' => $pendingPath,
            ], JSON_THROW_ON_ERROR),
        ];
    }
}
