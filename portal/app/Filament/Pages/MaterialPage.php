<?php

namespace App\Filament\Pages;

use App\Services\Questionnaire;
use App\Services\TeachingExamples;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
        return [Action::make('create')->label(static::LABEL)->modalSubmitActionLabel('Guardar')->form([TeachingExamples::selector(static::KIND), ...$this->fields()])->action(fn (array $data) => $this->saveMaterial($this->prepare($data))),
            Action::make('upload')->label('Extraer de documento')->visible(static::KIND === 'questions')->form([
                TextInput::make('title')->label('Nombre del cuestionario')->helperText('Usa un nombre que puedas reconocer cuando elijas las preguntas de una evaluación.')->required()->maxLength(150),
                FileUpload::make('file')->label('TXT, PDF o DOCX')->helperText('Los PDF y DOCX se procesan en LlamaCloud. El texto se conserva como fuente para el agente. Revisa las preguntas y soluciones antes de publicar.')->acceptedFileTypes(['text/plain', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->required()->maxSize(10240)->storeFiles(false),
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
        [$noun,$help,$hint] = match (static::KIND) {
            'scenario' => ['del escenario', 'Describe la situación, el rol del participante y el problema que deberá resolver. Este texto se muestra al iniciar la práctica.', 'Trabajas en soporte y recibes una llamada por un pedido retrasado.'],
            'rubric' => ['de la rúbrica', 'Explica qué evidencia debe buscar quien califica. Puedes escribir toda la guía aquí o desglosar los puntos debajo.', 'Valora la precisión del procedimiento y la claridad de la respuesta.'],
            'questions' => ['del cuestionario', 'Escribe una pregunta por línea, en el orden de la llamada. Cada turno dura 60 segundos. Omite las respuestas.', '¿Cómo verificarías el resultado?'],
        };
        $fields = [TextInput::make('title')->label('Nombre '.$noun)->helperText('Este nombre aparece en la biblioteca al preparar una evaluación. Incluye la materia y el tema.')->placeholder('Matemáticas · Descuentos')->required()->maxLength(150),
            Textarea::make('body')->label(static::FIELD)->helperText($help)->placeholder($hint)->required()->rows(5)->maxLength(static::KIND === 'scenario' ? 3400 : 16000)];
        if (static::KIND === 'questions') {
            $fields[] = Textarea::make('expected')->label('Respuestas esperadas')->helperText('Una por línea, en el mismo orden. Usa un guion si falta la solución. La guía solo se utiliza al calificar.')->rows(6)->maxLength(30000);
            $fields[] = Textarea::make('document')->label('Documento de referencia')->helperText('Texto para la base de conocimiento de ElevenLabs. Revisa y retira datos personales o soluciones que no deba consultar el agente.')->rows(7);
        }
        if (static::KIND === 'scenario') {
            $fields[] = Textarea::make('goal')->label('Objetivo de la práctica')->helperText('Indica qué debe demostrar la persona al terminar. El objetivo se muestra junto al contexto.')->placeholder('Calcular el precio final y explicar cada paso.')->rows(2)->maxLength(500);
        }
        if (static::KIND === 'rubric') {
            $fields[] = Repeater::make('criteria')->label('Distribución de puntos')->defaultItems(0)->maxItems(15)
                ->helperText('Si desglosas la nota, los criterios deben sumar 100 puntos.')->addActionLabel('Añadir criterio')->columns(3)
                ->schema([
                    Textarea::make('description')->label('Criterio observable')->helperText('Describe qué debe incluir la respuesta para obtener el puntaje completo.')->placeholder('Justifica el descuento aplicado.')->columnSpan(2)->required()->maxLength(500)->rows(2),
                    TextInput::make('points')->label('Puntos')->helperText('Máximo para este criterio sobre 100.')->integer()->minValue(1)->maxValue(100)->required(),
                ]);
        }

        return $fields;
    }

    private function prepare(array $data): array
    {
        if (! empty($data['criteria']) && collect($data['criteria'])->sum('points') != 100) {
            throw ValidationException::withMessages(['mountedActionsData.0.criteria' => 'Ajusta los puntos para que sumen 100.']);
        }
        $extra = [];
        if (static::KIND === 'questions') {
            Questionnaire::checkExpected($data['body'], $data['expected'] ?? null);
            $extra = ['document' => $data['document'] ?? null, 'expected' => $data['expected'] ?? null];
            unset($data['document'],$data['expected']);
        }
        $body = TeachingExamples::content($data);
        if (mb_strlen($body) > 16000) {
            throw ValidationException::withMessages(['mountedActionsData.0.body' => 'Reduce el contenido total a 16 000 caracteres.']);
        }

        return [...$extra, 'title' => $data['title'], 'body' => $body, 'details' => json_encode($data, JSON_THROW_ON_ERROR)];
    }

    private function saveMaterial(array $data): void
    {
        $this->library();
        DB::table('materials')->insert([...$data, 'institution_id' => auth()->user()->institution_id, 'user_id' => auth()->id(), 'kind' => static::KIND, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function editAction(): Action
    {
        return Action::make('edit')->label('Editar')->form($this->fields())
            ->fillForm(function (array $arguments) {
                $row = $this->records()->where('id', $arguments['id'])->firstOrFail();

                return ['document' => $row->document, 'expected' => $row->expected, ...($row->details ? json_decode($row->details, true) : ['title' => $row->title, 'body' => $row->body])];
            })
            ->action(fn (array $arguments, array $data) => $this->records()->where('id', $arguments['id'])->update([...$this->prepare($data), 'parse_job' => null, 'updated_at' => now()]));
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
        $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update([...$result, 'parse_job' => null, 'updated_at' => now()]);
    }
}
