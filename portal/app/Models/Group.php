<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Group extends Model
{
    protected $table = 'groups';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_general' => 'boolean',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'group_user')->withTimestamps();
    }

    public static function ensureGeneralForInstitution(int $institutionId): int
    {
        $existing = DB::table('groups')
            ->where('institution_id', $institutionId)
            ->where('is_general', true)
            ->value('id');

        if ($existing) {
            return (int) $existing;
        }

        $byName = DB::table('groups')
            ->where('institution_id', $institutionId)
            ->whereRaw('lower(name) = ?', ['general'])
            ->value('id');

        if ($byName) {
            DB::table('groups')->where('id', $byName)->update([
                'is_general' => true,
                'updated_at' => now(),
            ]);

            return (int) $byName;
        }

        return (int) DB::table('groups')->insertGetId([
            'institution_id' => $institutionId,
            'name' => 'General',
            'description' => 'Grupo principal de la institución. Todo lo creado aquí es visible para toda la compañía.',
            'is_general' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function generalIdForInstitution(?int $institutionId): ?int
    {
        if (! $institutionId) {
            return null;
        }

        $id = DB::table('groups')
            ->where('institution_id', $institutionId)
            ->where('is_general', true)
            ->value('id');

        return $id ? (int) $id : null;
    }
}
