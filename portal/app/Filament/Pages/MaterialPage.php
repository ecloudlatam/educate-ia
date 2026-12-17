<?php

namespace App\Filament\Pages;

use App\Services\Questionnaire;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

abstract class MaterialPage extends AcademicPage
{
    protected static string $view = 'filament.materials';

    protected function records()
    {
        return $this->library()->materials(static::KIND);
    }

    protected function getViewData(): array
    {
        return ['documents' => static::KIND === 'questions', 'items' => $this->records()->join('users', 'users.id', '=', 'materials.user_id')->latest('materials.id')->get(['materials.*', 'users.name'])];
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('create')->label(static::LABEL)->form($this->fields())->action(fn (array $data) => $this->saveMaterial($data)),
            Action::make('upload')->label('Extraer de documento')->visible(static::KIND === 'questions')->form([
                TextInput::make('title')->label('Nombre del cuestionario')->required()->maxLength(150),
                FileUpload::make('file')->label('TXT, PDF o DOCX')->helperText('Los PDF y DOCX se procesan en LlamaCloud. Solo conservamos las preguntas extraídas en el portal.')->acceptedFileTypes(['text/plain', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->required()->maxSize(10240)->storeFiles(false),
            ])->action(function (array $data) {
                abort_unless(static::KIND === 'questions', 403);
                $this->library();
                try {
                    $result = app(Questionnaire::class)->upload($data['file']);
                } catch (\Throwable) {
                    Notification::make()->danger()->title('No se pudo procesar el archivo. Comprueba el formato y la configuración de LlamaCloud.')->send();

                    return;
                }
                $this->saveMaterial(['title' => $data['title'], ...$result]);
            })];
    }

    private function fields(): array
    {
        return [TextInput::make('title')->label('Título')->required()->maxLength(150),
            Textarea::make('body')->label(static::FIELD)->required()->rows(10)->maxLength(16000)];
    }

    private function saveMaterial(array $data): void
    {
        $this->library();
        DB::table('materials')->insert([...$data, 'institution_id' => auth()->user()->institution_id, 'user_id' => auth()->id(), 'kind' => static::KIND, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function editAction(): Action
    {
        return Action::make('edit')->label('Editar')->form($this->fields())
            ->fillForm(fn (array $arguments) => (array) $this->records()->where('id', $arguments['id'])->firstOrFail(['title', 'body']))
            ->action(fn (array $arguments, array $data) => $this->records()->where('id', $arguments['id'])->update([...$data, 'parse_job' => null, 'updated_at' => now()]));
    }

    public function refreshDocument(int $id): void
    {
        abort_unless(static::KIND === 'questions', 403);
        $record = $this->records()->whereNotNull('parse_job')->where('id', $id)->firstOrFail();
        try {
            $result = app(Questionnaire::class)->result($record->parse_job);
        } catch (\Throwable) {
            $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update(['updated_at' => now()]);
            Notification::make()->danger()->title('Extracción fallida. Reintenta o edita las preguntas manualmente.')->send();

            return;
        }
        if ($result === null) {
            return;
        }
        $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update(['body' => $result, 'parse_job' => null, 'updated_at' => now()]);
    }
}
