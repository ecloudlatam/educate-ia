<?php

namespace Tests\Feature;

use App\Filament\Academic\Documents;
use App\Filament\Academic\Evaluations;
use App\Filament\Academic\Rubrics;
use App\Filament\Academic\Scenarios;
use App\Models\User;
use App\Services\TeachingExamples;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class RehearsalTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $role, int $tenant): User
    {
        $user = User::factory()->create(['institution_id' => $tenant, 'role' => $role]);
        $user->assignRole($role);

        return $user;
    }

    public function test_example_selection_populates_editable_fields_and_preserves_structured_data(): void
    {
        $tenant = DB::table('institutions')->insertGetId(['name' => 'Colegio']);
        $this->actingAs($this->actor('representative', $tenant));
        Filament::setCurrentPanel(Filament::getPanel('representative'));
        foreach ([Scenarios::class => 'scenario', Rubrics::class => 'rubric', Documents::class => 'questions'] as $class => $kind) {
            $data = TeachingExamples::fields($kind, 'math');
            Livewire::test($class)->mountAction('create')->assertSee('Crear desde cero')
                ->set('mountedActionsData.0.example', 'math')->assertSet('mountedActionsData.0.body', $data['body'])
                ->set('mountedActionsData.0.title', 'Mi material')->callMountedAction()->assertHasNoActionErrors();
            $record = DB::table('materials')->where('kind', $kind)->sole();
            $this->assertSame('Mi material', $record->title);
            $this->assertSame(TeachingExamples::content($data), $record->body);
            Livewire::test($class)->mountAction('edit', ['id' => $record->id])->assertSet('mountedActionsData.0.body', $data['body'])->callMountedAction()->assertHasNoActionErrors();
        }
        Livewire::test(Rubrics::class)->mountAction('create')->set('mountedActionsData.0.example', 'water')
            ->set('mountedActionsData.0.criteria.0.points', 1)->callMountedAction()->assertHasActionErrors(['criteria']);
        Livewire::test(Evaluations::class)->mountAction('createExam')
            ->set('mountedActionsData.0.example', 'service')->assertSet('mountedActionsData.0.title', 'Atención al cliente · Pedido retrasado')
            ->set('mountedActionsData.0.example', 'blank')->assertSet('mountedActionsData.0.title', '')->assertSet('mountedActionsData.0.questions', '')
            ->set('mountedActionsData.0.example', 'water')->callMountedAction()->assertHasNoActionErrors();
        $exam = DB::table('exams')->sole();
        $this->assertCount(3, json_decode($exam->questions, true));
        $this->assertStringContainsString('45 puntos', $exam->rubric);
    }

    public function test_rehearsal_is_private_and_never_creates_participants_or_attempts(): void
    {
        $tenant = DB::table('institutions')->insertGetId(['name' => 'Colegio']);
        $teacher = $this->actor('teacher', $tenant);
        $id = DB::table('exams')->insertGetId(['institution_id' => $tenant, 'user_id' => $teacher->id, 'title' => 'Ejemplo', 'scenario' => 'Escenario', 'syllabus' => 'Tema', 'rubric' => 'Rúbrica', 'questions' => '["Pregunta"]']);
        $url = route('rehearsal.show', $id);
        $this->withoutVite()->get($url)->assertRedirect();
        $this->actingAs($this->actor('teacher', $tenant))->get($url)->assertNotFound();
        $this->postJson($url.'/voz')->assertNotFound();
        $this->actingAs($this->actor('representative', $tenant))->get($url)->assertOk()->assertSee('Ensayo privado');
        $this->actingAs($teacher)->get('/docente')->assertSee('Probar llamada')->assertSee('Simular evaluación');
        $this->get($url)->assertOk()->assertSee('Pregunta');
        config(['exam.internal_token' => 'test']);
        Http::fake(['*/session' => Http::sequence()->push([], 503)->push(['signed_url' => 'wss://test'])]);
        $this->postJson($url.'/voz')->assertStatus(503);
        $this->postJson($url.'/voz')->assertOk()->assertJsonPath('signed_url', 'wss://test');
        foreach (['practice_links', 'students', 'attempts', 'answers'] as $table) {
            $this->assertDatabaseCount($table,0);
        }
    }
}
