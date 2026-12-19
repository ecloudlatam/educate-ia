<?php

namespace App\Filament\Academic;

use App\Filament\Pages\Workspace;
use App\Models\StudentGroup;
use App\Models\User;
use App\Services\ModulePermissions;
use App\Services\Practices;
use App\Services\StudentRosterImporter;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;

class StudentGroups extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Grupos de estudiantes';

    protected static ?string $navigationLabel = 'Grupos de estudiantes';

    protected static ?string $navigationGroup = 'Evaluaciones';

    protected static ?string $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.student-groups';

    public static function getRoutePath(): string
    {
        return '/grupos-estudiantes';
    }

    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        return Workspace::canAccess()
            && $user !== null
            && in_array($user->role, ['representative', 'teacher'], true)
            && $user->can(ModulePermissions::STUDENT_GROUPS);
    }

    private function tableQuery(): Builder
    {
        /** @var User $user */
        $user = auth()->user();

        $query = StudentGroup::query()
            ->leftJoin('groups', 'groups.id', '=', 'student_groups.group_id')
            ->join('users', 'users.id', '=', 'student_groups.user_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'student_groups'))
            ->select([
                'student_groups.*',
                'groups.name as team_group_name',
                'users.name as author_name',
                DB::raw('(select count(*) from student_group_members where student_group_members.student_group_id = student_groups.id) as members_count'),
            ]);

        return $query;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Cursos y padrones de estudiantes')
            ->description('Crea listas de estudiantes por número de identificación (manual o desde archivo CSV, Excel o PDF) para restringir enlaces de evaluación a cada curso.')
            ->query(fn (): Builder => $this->tableQuery())
            ->defaultSort('student_groups.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar curso, descripción o académico…')
            ->columns([
                TextColumn::make('name')
                    ->label('Grupo de estudiantes')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q
                        ->orWhereRaw('lower(student_groups.name) like ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw('lower(coalesce(student_groups.description, \'\')) like ?', ['%'.mb_strtolower($search).'%']))
                    ->description(fn (StudentGroup $record) => $record->description ?: 'Sin descripción'),

                TextColumn::make('members_count')
                    ->label('Estudiantes')
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(fn ($state) => ((int) $state).' '.((int) $state === 1 ? 'estudiante' : 'estudiantes')),

                TextColumn::make('team_group_name')
                    ->label('Equipo')
                    ->badge()
                    ->color('info')
                    ->placeholder('Personal'),

                TextColumn::make('author_name')
                    ->label('Académico')
                    ->sortable(),
            ])
            ->actions([
                Tables\Actions\Action::make('viewRoster')
                    ->label('Ver padrón')
                    ->icon('heroicon-o-users')
                    ->color('gray')
                    ->modalWidth('3xl')
                    ->modalHeading(fn (StudentGroup $record) => 'Padrón · '.$record->name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (StudentGroup $record): HtmlString {
                        $members = DB::table('student_group_members')
                            ->where('student_group_id', $record->id)
                            ->orderBy('identification')
                            ->get();

                        if ($members->isEmpty()) {
                            return new HtmlString('<p class="text-sm text-gray-500">Este grupo aún no tiene estudiantes cargados. Usa «Cargar nómina» para agregar cédulas manualmente o desde archivo.</p>');
                        }

                        $rows = '';
                        foreach ($members as $idx => $m) {
                            $n = $idx + 1;
                            $id = e($m->identification);
                            $name = e($m->name ?: '—');
                            $email = e($m->email ?: '—');
                            $rows .= "<tr class=\"border-t border-gray-200 dark:border-gray-700\"><td class=\"py-2 pr-3 text-gray-400\">{$n}</td><td class=\"py-2 pr-3 font-mono font-semibold\">{$id}</td><td class=\"py-2 pr-3\">{$name}</td><td class=\"py-2 text-gray-500\">{$email}</td></tr>";
                        }

                        return new HtmlString(
                            '<div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-xs uppercase text-gray-500"><th class="pb-2 pr-3">#</th><th class="pb-2 pr-3">Identificación / Cédula</th><th class="pb-2 pr-3">Nombre</th><th class="pb-2">Correo</th></tr></thead><tbody>'.$rows.'</tbody></table></div>'
                        );
                    }),

                Tables\Actions\Action::make('importRoster')
                    ->label('Cargar nómina')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('primary')
                    ->modalHeading(fn (StudentGroup $record) => 'Cargar estudiantes a '.$record->name)
                    ->modalDescription('Pega las cédulas una por línea (ej. 0912345678 o 0912345678, María Pérez) o sube un archivo CSV, Excel (.xlsx) o PDF.')
                    ->modalSubmitActionLabel('Importar estudiantes')
                    ->form([
                        Textarea::make('manual_list')
                            ->label('Lista manual de cédulas / identificaciones')
                            ->placeholder("0912345678\n0923456789, Ana Torres\n0934567890; Carlos Ruiz; carlos@ejemplo.com")
                            ->rows(5),
                        FileUpload::make('roster_file')
                            ->label('Archivo de nómina (CSV, TXT, XLSX o PDF)')
                            ->helperText('CSV, TXT y Excel se procesan al instante (0 créditos). PDF se extrae automáticamente con IA.')
                            ->acceptedFileTypes([
                                'text/csv',
                                'text/plain',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/pdf',
                            ])
                            ->maxSize(15360)
                            ->storeFiles(false),
                    ])
                    ->action(function (StudentGroup $record, array $data): void {
                        abort_unless(static::canAccess() && $this->tableQuery()->where('student_groups.id', $record->id)->exists(), 403);
                        $importer = app(StudentRosterImporter::class);
                        $entries = [];
                        if (filled($data['manual_list'] ?? null)) {
                            $entries = [...$entries, ...$importer->parseText((string) $data['manual_list'])];
                        }
                        if (! empty($data['roster_file'])) {
                            $fileEntries = $importer->parseFile(
                                $data['roster_file'],
                                institutionId: (int) auth()->user()->institution_id,
                                groupId: $record->group_id ? (int) $record->group_id : null,
                                userId: (int) auth()->id(),
                            );
                            $entries = [...$entries, ...$fileEntries];
                        }

                        if ($entries === []) {
                            Notification::make()->warning()->title('No se detectaron números de identificación válidos.')->send();

                            return;
                        }

                        $stats = $importer->syncEntries($record, $entries);
                        Notification::make()
                            ->success()
                            ->title("Nómina actualizada: {$stats['inserted']} nuevo(s), {$stats['updated']} actualizado(s).")
                            ->send();
                    }),

                Tables\Actions\Action::make('delete')
                    ->label('Eliminar')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Se eliminará este grupo de estudiantes y su nómina. Los intentos históricos se conservan.')
                    ->action(function (StudentGroup $record): void {
                        abort_unless(static::canAccess() && $this->tableQuery()->where('student_groups.id', $record->id)->exists(), 403);
                        $record->delete();
                        Notification::make()->success()->title('Grupo de estudiantes eliminado.')->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aún no hay grupos de estudiantes')
            ->emptyStateDescription('Crea un curso o cohorte para cargar las cédulas habilitadas y vincularlas a tus enlaces de evaluación.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createStudentGroup')
                ->label('Nuevo grupo de estudiantes')
                ->icon('heroicon-o-plus-circle')
                ->modalSubmitActionLabel('Crear grupo')
                ->form([
                    TextInput::make('name')
                        ->label('Nombre del curso o cohorte')
                        ->placeholder('Ej. 10mo A · Matutina')
                        ->required()
                        ->maxLength(120)
                        ->rule(Rule::unique('student_groups', 'name')
                            ->where('institution_id', auth()->user()->institution_id)
                            ->where('user_id', auth()->id())),
                    Textarea::make('description')
                        ->label('Descripción opcional')
                        ->rows(2)
                        ->maxLength(500),
                    Textarea::make('initial_list')
                        ->label('Cédulas iniciales (opcional, una por línea)')
                        ->placeholder("0912345678\n0923456789, María Pérez")
                        ->rows(4),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $practices = new Practices(auth()->user());
                    $group = StudentGroup::query()->create([
                        'institution_id' => auth()->user()->institution_id,
                        'group_id' => $practices->resolveGroupId(null),
                        'user_id' => auth()->id(),
                        'name' => trim($data['name']),
                        'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
                    ]);

                    if (filled($data['initial_list'] ?? null)) {
                        $importer = app(StudentRosterImporter::class);
                        $entries = $importer->parseText((string) $data['initial_list']);
                        if ($entries !== []) {
                            $importer->syncEntries($group, $entries);
                        }
                    }

                    Notification::make()->success()->title('Grupo de estudiantes creado.')->send();
                }),
        ];
    }
}
