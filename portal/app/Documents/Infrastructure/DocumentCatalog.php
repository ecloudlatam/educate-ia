<?php

namespace App\Documents\Infrastructure;

use App\Models\Material;
use App\Models\User;
use App\Services\Practices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Scoped read model for the Filament table. */
final class DocumentCatalog
{
    public function table(User $user): Builder
    {
        $query = Material::query()
            ->join('users', 'users.id', '=', 'materials.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'materials.group_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'materials'))
            ->where('materials.kind', 'questions')
            ->select(['materials.*', 'users.name as author_name', 'groups.name as group_name']);

        $query->where(function (Builder $sub): void {
            $sub->where('materials.usage_mode', 'source_document')
                ->orWhere(function (Builder $legacy): void {
                    $legacy->whereNull('materials.usage_mode')
                        ->where(function (Builder $doc): void {
                            $doc->whereNotNull('materials.parse_job')
                                ->orWhere('materials.body', '')
                                ->orWhereNull('materials.body');
                        });
                });
        });

        return $query->selectSub(DB::table('book_page_analyses')->selectRaw('count(*)')
            ->whereColumn('material_id', 'materials.id'), 'analyzed_pages');
    }
}
