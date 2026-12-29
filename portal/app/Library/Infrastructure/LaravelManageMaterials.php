<?php

namespace App\Library\Infrastructure;

use App\Documents\Domain\DocumentUpload;
use App\Documents\Infrastructure\DocumentCatalog;
use App\Library\Application\Ports\ManageMaterialsStore;
use App\Models\Material;
use App\Services\Practices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class LaravelManageMaterials implements ManageMaterialsStore
{
    private function records(string $kind): object
    {
        return (new Practices(auth()->user()))->materials($kind);
    }

    private function sources(string $kind): object
    {
        return $this->records($kind)->whereNull('parse_job')
            ->where(fn ($query) => $query->where('usage_mode', 'source_document')
                ->orWhere(fn ($legacy) => $legacy->whereNull('usage_mode')->whereNotNull('document')));
    }

    public function table(string $kind, string $mode): object
    {
        $user = auth()->user();
        if ($mode === 'documents') {
            return app(DocumentCatalog::class)->table($user);
        }

        $query = Material::query()
            ->join('users', 'users.id', '=', 'materials.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'materials.group_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'materials'))
            ->where('materials.kind', $kind)
            ->select(['materials.*', 'users.name as author_name', 'groups.name as group_name']);

        if ($mode === 'generator') {
            $query->where(function (Builder $sub): void {
                $sub->whereIn('materials.usage_mode', ['virtual_exam', 'physical_exam'])
                    ->orWhere(function (Builder $legacy): void {
                        $legacy->whereNull('materials.usage_mode')
                            ->whereNull('materials.parse_job')
                            ->where('materials.body', '!=', '');
                    });
            });
        }

        return $query;
    }

    public function sourcesList(string $kind): array
    {
        return $this->sources($kind)->orderByDesc('id')->pluck('title', 'id')->all();
    }

    public function hasSource(string $kind, int $id): bool
    {
        return $this->sources($kind)->where('materials.id', $id)->exists();
    }

    public function pending(string $kind): bool
    {
        return $this->table($kind, 'documents')->whereNotNull('materials.parse_job')->exists();
    }

    public function processing(string $kind, int $id): object
    {
        return $this->table($kind, 'documents')->whereNotNull('materials.parse_job')
            ->where('materials.parse_job', '!=', DocumentUpload::QUEUED)
            ->where('materials.id', $id)->firstOrFail();

    }

    public function find(string $kind, int $id): object
    {
        return $this->records($kind)->where('id', $id)->firstOrFail();
    }

    public function update(string $kind, int $id, array $data): int
    {
        return $this->records($kind)->where('id', $id)->update([...$data, 'parse_job' => null, 'updated_at' => now()]);
    }

    public function create(string $kind, array $data): int
    {
        $library = new Practices(auth()->user());
        $groupId = array_key_exists('group_id', $data) ? $data['group_id'] : $library->resolveGroupId(null);

        return (int) DB::table('materials')->insertGetId([
            ...$data,
            'group_id' => $groupId,
            'institution_id' => auth()->user()->institution_id,
            'user_id' => auth()->id(),
            'kind' => $kind,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function filterUsage(object $query, array $data): object
    {
        return filled($data['value'] ?? null)
                            ? $query->where('materials.usage_mode', $data['value'])
                            : $query;
    }

    public function filterGroup(object $query, array $data): object
    {
        return filled($data['value'] ?? null)
                            ? $query->where('materials.group_id', (int) $data['value'])
                            : $query;
    }

    public function searchAuthor(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchGroup(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(coalesce(groups.name, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchTitle(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(materials.title) like ?', ['%'.mb_strtolower($search).'%']);
    }
}
