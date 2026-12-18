<?php

namespace App\Filament\Academic;

use App\Filament\Pages\AcademicPage;
use App\Models\Group;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class Groups extends AcademicPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Grupos';

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.groups';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user && in_array($user->role, ['representative', 'teacher'], true)
            && $user->mayUseWorkspace($user->role);
    }

    private function canManageGroups(): bool
    {
        $user = auth()->user();

        return $user && $user->role === 'representative' && $user->can('teachers.manage');
    }

    private function institutionProfessionals(): array
    {
        $user = auth()->user();

        return User::query()
            ->where('institution_id', $user->institution_id)
            ->where('role', 'teacher')
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(fn (User $member) => [$member->id => $member->name.' · '.$member->email])
            ->all();
    }

    private function syncGroupMembers(Group $group, array $memberIds): void
    {
        $validIds = User::query()
            ->where('institution_id', $group->institution_id)
            ->where('role', 'teacher')
            ->whereIn('id', array_map('intval', $memberIds))
            ->pluck('id')
            ->all();

        $previousIds = $group->users()->pluck('users.id')->all();
        $group->users()->sync($validIds);

        $affectedIds = array_unique([...$previousIds, ...$validIds]);
        if ($affectedIds !== []) {
            $users = User::query()->whereIn('id', $affectedIds)->get();
            foreach ($users as $member) {
                $label = DB::table('group_user')
                    ->join('groups', 'groups.id', '=', 'group_user.group_id')
                    ->where('group_user.user_id', $member->id)
                    ->where('groups.institution_id', $member->institution_id)
                    ->orderBy('groups.name')
                    ->pluck('groups.name')
                    ->implode(', ');
                $member->forceFill(['teacher_group' => $label !== '' ? mb_substr($label, 0, 80) : null])->save();
            }
        }
    }

    private function tableQuery(): Builder
    {
        /** @var User $user */
        $user = auth()->user();

        $query = Group::query()
            ->where('groups.institution_id', $user->institution_id)
            ->select([
                'groups.*',
                DB::raw('(select count(*) from group_user where group_user.group_id = groups.id) as members_count'),
                DB::raw('(select count(*) from exams where exams.group_id = groups.id) as exams_count'),
                DB::raw('(select count(*) from attempts join exams on attempts.exam_id = exams.id where exams.group_id = groups.id) as attempts_count'),
            ]);

        if ($user->role === 'teacher') {
            $ids = $user->groupIds();
            if ($ids === []) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereIn('groups.id', $ids);
        }

        return $query;
    }

    public function table(Table $table): Table
    {
        $canManage = $this->canManageGroups();

        return $table
            ->heading($canManage ? 'Grupos de la institución' : 'Mis grupos asignados')
            ->description($canManage
                ? 'Crea grupos, asigna profesionales y otorga visibilidad global sobre todas las evaluaciones, materiales e intentos de cada grupo.'
                : 'Todos los miembros de cada grupo pueden crear y ver las evaluaciones, materiales e intentos de su grupo.')
            ->query(fn (): Builder => $this->tableQuery())
            ->defaultSort('groups.name', 'asc')
            ->searchable()
            ->searchPlaceholder('Buscar grupo o descripción…')
            ->columns([
                TextColumn::make('name')
                    ->label('Grupo')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q
                        ->orWhereRaw('lower(groups.name) like ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw('lower(coalesce(groups.description, \'\')) like ?', ['%'.mb_strtolower($search).'%']))
                    ->description(fn (Group $record) => $record->description ?: 'Sin descripción'),

                TextColumn::make('members_list')
                    ->label('Profesionales')
                    ->badge()
                    ->color('primary')
                    ->state(fn (Group $record): string => ((int) $record->members_count).' '.((int) $record->members_count === 1 ? 'profesional' : 'profesionales'))
                    ->description(function (Group $record): string {
                        $names = $record->users()->orderBy('users.name')->pluck('users.name')->all();

                        return $names !== [] ? implode(', ', $names) : 'Sin profesionales asignados';
                    }),

                TextColumn::make('exams_count')
                    ->label('Evaluaciones')
                    ->badge()
                    ->color('success')
                    ->formatStateUsing(fn ($state) => ((int) $state).' '.((int) $state === 1 ? 'evaluación' : 'evaluaciones')),

                TextColumn::make('attempts_count')
                    ->label('Intentos')
                    ->badge()
                    ->color('gray'),
            ])
            ->actions([
                Tables\Actions\Action::make('edit')
                    ->label('Editar / Miembros')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn () => $canManage)
                    ->fillForm(fn (Group $record): array => [
                        'name' => $record->name,
                        'description' => $record->description,
                        'members' => $record->users()->pluck('users.id')->all(),
                    ])
                    ->form(fn (Group $record): array => [
                        TextInput::make('name')
                            ->label('Nombre del grupo')
                            ->required()
                            ->maxLength(120)
                            ->rule(Rule::unique('groups', 'name')->where('institution_id', auth()->user()->institution_id)->ignore($record->id)),
                        Textarea::make('description')
                            ->label('Descripción opcional')
                            ->rows(2)
                            ->maxLength(500),
                        Select::make('members')
                            ->label('Profesionales / docentes del grupo')
                            ->multiple()
                            ->searchable()
                            ->options(fn () => $this->institutionProfessionals())
                            ->helperText('Los miembros seleccionados verán y podrán gestionar todas las evaluaciones de este grupo.'),
                    ])
                    ->action(function (Group $record, array $data): void {
                        abort_unless($this->canManageGroups() && $record->institution_id === auth()->user()->institution_id, 403);
                        $record->update([
                            'name' => trim($data['name']),
                            'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
                        ]);
                        $this->syncGroupMembers($record, $data['members'] ?? []);
                        Notification::make()->success()->title('Grupo actualizado.')->send();
                    }),

                Tables\Actions\Action::make('delete')
                    ->label('Eliminar')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn () => $canManage)
                    ->requiresConfirmation()
                    ->modalDescription('Se desvincularán los profesionales del grupo. Las evaluaciones e intentos históricos se conservan.')
                    ->action(function (Group $record): void {
                        abort_unless($this->canManageGroups() && $record->institution_id === auth()->user()->institution_id, 403);
                        $this->syncGroupMembers($record, []);
                        $record->delete();
                        Notification::make()->success()->title('Grupo eliminado.')->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading($canManage ? 'Aún no hay grupos creados' : 'Aún no perteneces a ningún grupo')
            ->emptyStateDescription($canManage
                ? 'Crea el primer grupo para organizar profesionales y compartir evaluaciones por área.'
                : 'Cuando el representante te asigne a un grupo aparecerá aquí.');
    }

    protected function getHeaderActions(): array
    {
        if (! $this->canManageGroups()) {
            return [];
        }

        return [
            Action::make('createGroup')
                ->label('Crear grupo')
                ->icon('heroicon-o-plus')
                ->modalSubmitActionLabel('Guardar grupo')
                ->form([
                    TextInput::make('name')
                        ->label('Nombre del grupo')
                        ->placeholder('Ingeniería · Backend')
                        ->required()
                        ->maxLength(120)
                        ->rule(Rule::unique('groups', 'name')->where('institution_id', auth()->user()->institution_id)),
                    Textarea::make('description')
                        ->label('Descripción opcional')
                        ->placeholder('Evaluaciones técnicas y defensas orales del equipo.')
                        ->rows(2)
                        ->maxLength(500),
                    Select::make('members')
                        ->label('Profesionales / docentes asignados')
                        ->multiple()
                        ->searchable()
                        ->options(fn () => $this->institutionProfessionals())
                        ->helperText('Todos los miembros de este grupo tendrán visibilidad global de sus evaluaciones e intentos.'),
                ])
                ->action(function (array $data): void {
                    abort_unless($this->canManageGroups(), 403);
                    $group = Group::query()->create([
                        'institution_id' => auth()->user()->institution_id,
                        'name' => trim($data['name']),
                        'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
                    ]);
                    $this->syncGroupMembers($group, $data['members'] ?? []);
                    Notification::make()->success()->title('Grupo creado.')->send();
                }),
        ];
    }
}
