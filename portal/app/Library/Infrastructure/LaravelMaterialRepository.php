<?php

namespace App\Library\Infrastructure;

use App\Library\Application\DeletionResult;
use App\Library\Application\MaterialRepository;
use App\Library\Domain\LibraryMaterial;
use App\Services\Practices;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final readonly class LaravelMaterialRepository implements MaterialRepository
{
    public function __construct(private Practices $library) {}

    public function transaction(Closure $operation): DeletionResult
    {
        return DB::transaction($operation);
    }

    public function findForUpdate(int $id, string $kind): ?LibraryMaterial
    {
        $row = $this->library->materials($kind)->where('id', $id)->lockForUpdate()->first(['id']);
        if (! $row) {
            return null;
        }

        return new LibraryMaterial($id, DB::table('study_plans')->where('material_id', $id)->exists());
    }

    public function delete(LibraryMaterial $material): void
    {
        $row = DB::table('materials')->where('id', $material->id);
        $options = json_decode((string) $row->value('parse_options'), true);
        $paths = DB::table('book_images')->where('material_id', $material->id)
            ->pluck('storage_path')->push($options['pending_path'] ?? null)->filter()->unique();

        // Foreign keys cascade to sections, chunks, images and page analyses.
        if ($row->delete() !== 1) {
            throw new RuntimeException('No se pudo eliminar el material.');
        }

        DB::afterCommit(static function () use ($paths): void {
            foreach ($paths as $path) {
                try {
                    if (! Storage::disk('local')->delete($path)) {
                        report(new RuntimeException('No se pudo limpiar un archivo del material eliminado.'));
                    }
                } catch (Throwable $error) {
                    report($error);
                }
            }
        });
    }
}
