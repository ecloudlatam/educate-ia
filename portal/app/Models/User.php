<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected $attributes = ['role' => 'teacher'];

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->mayUseWorkspace($panel->getId());
    }

    public function mayUseWorkspace(string $role): bool
    {
        return ! $this->pending_activation && $this->role === $role
            && ($role === 'superuser' || $this->institution_id !== null)
            && $this->can('workspace.'.$role);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'group_user')->withTimestamps();
    }

    /**
     * @return list<int>
     */
    public function groupIds(): array
    {
        if (! $this->institution_id) {
            return [];
        }

        return DB::table('group_user')
            ->join('groups', 'groups.id', '=', 'group_user.group_id')
            ->where('group_user.user_id', $this->id)
            ->where('groups.institution_id', $this->institution_id)
            ->pluck('groups.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, int|string>  $groupIds
     */
    public function syncInstitutionGroups(array $groupIds): void
    {
        if (! $this->institution_id) {
            return;
        }
        $valid = DB::table('groups')
            ->where('institution_id', $this->institution_id)
            ->whereIn('id', array_map('intval', $groupIds))
            ->orderBy('name')
            ->get(['id', 'name']);

        $this->groups()->sync($valid->pluck('id')->all());
        $label = $valid->pluck('name')->implode(', ');
        $this->forceFill(['teacher_group' => $label !== '' ? mb_substr($label, 0, 80) : null])->save();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'pending_activation' => 'boolean',
            'password' => 'hashed',
        ];
    }
}
