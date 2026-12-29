<?php

namespace Tests\Feature;

use App\Filament\Pages\Workspace;
use Filament\Facades\Filament;

use App\Filament\Pages\ActivateRepresentative;
use App\Filament\Pages\PortalLogin;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Resend\Client;
use Resend\Contracts\Transporter;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExamFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_invitation_and_grades_are_isolated_by_tenant(): void
    {
        [$teacher, $student, $exam] = $this->fixtures();
        $otherId = DB::table('institutions')->insertGetId(['name' => 'Otra institución']);
        $other = User::factory()->create(['institution_id' => $otherId]);
        $other->assignRole('teacher');

        $this->actingAs($other)->post(route('exams.invite', $exam), ['student' => $student])->assertNotFound();
        $this->actingAs($teacher)->get('/docente')->assertOk()->assertSee('Examen de prueba');
        $this->post(route('exams.invite', $exam), ['student' => $student])->assertRedirect()->assertSessionHas('invite');
        $attempt = DB::table('attempts')->sole();
        $this->actingAs($other)->get(route('attempts.review', $attempt->id))->assertNotFound();
        $this->actingAs($teacher)->get(route('attempts.review', $attempt->id))->assertOk();
        $this->post(route('attempts.grade', $attempt->id), ['grade' => 80])->assertConflict();
        DB::table('attempts')->where('id', $attempt->id)->update(['finished_at' => now()->timestamp]);
        $this->post(route('attempts.grade', $attempt->id), ['grade' => 80])->assertRedirect();
        $this->assertDatabaseHas('attempts', ['id' => $attempt->id, 'grade' => 80]);
    }

    public function test_face_verification_is_required_once_and_every_turn_has_a_fixed_deadline(): void
    {
        [, $student, $exam] = $this->fixtures();
        config(['exam.internal_token' => 'test-token']);
        Storage::fake('local')->put('reference.jpg', 'reference');
        Http::preventStrayRequests();
        Http::fake([
            '127.0.0.1:8002/identity/session' => Http::response(['sessionId' => 'liveness-session']),
            '127.0.0.1:8002/identity/verify' => Http::sequence()
                ->push(['verified' => false])->push(['verified' => true]),
            '127.0.0.1:8001/session' => Http::response(['signed_url' => 'wss://test']),
        ]);
        $attempt = DB::table('attempts')->insertGetId([
            'exam_id' => $exam, 'student_id' => $student,
            'token_hash' => hash('sha256', 'fixture-token'), 'expires_at' => now()->addDays(2)->timestamp,
        ]);
        $this->freezeTime();
        $base = '/oral/fixture-token';

        $this->getJson($base.'/state')->assertForbidden();
        $this->postJson($base.'/voice')->assertForbidden();
        $this->postJson($base.'/identity')->assertOk();
        $this->postJson($base.'/verify')->assertUnprocessable();
        $this->getJson($base.'/state')->assertForbidden();
        $this->postJson($base.'/verify')->assertOk();
        $this->postJson($base.'/identity')->assertConflict();

        $this->postJson($base.'/voice')->assertOk();
        $turn = ['position' => 0, 'conversationId' => 'conv_first'];
        $this->postJson($base.'/start', $turn)->assertOk()->assertJsonPath('deadline', $deadline = now()->timestamp + 60);
        $this->travel(30)->seconds();
        $this->postJson($base.'/start', $turn)->assertOk()->assertJsonPath('deadline', $deadline);
        $this->getJson($base.'/state')->assertOk()->assertJsonPath('deadline', $deadline);
        $this->travel(30)->seconds();
        $this->getJson($base.'/state')->assertOk()->assertJsonPath('position', 1)->assertJsonPath('deadline', null);
        $this->postJson($base.'/start', $turn)->assertConflict();
        $this->postJson($base.'/voice')->assertOk();
        $this->postJson($base.'/start', ['position' => 1, 'conversationId' => 'conv_second'])->assertOk();
        $this->travel(60)->seconds();
        $this->getJson($base.'/state')->assertExactJson(['finished' => true]);
        $this->assertDatabaseHas('attempts', ['id' => $attempt, 'finished_at' => now()->timestamp]);
    }

    public function test_superuser_creates_an_institution_and_its_representative_creates_its_teacher(): void
    {
        $this->artisan('educa:superuser', ['name' => 'Admin', 'email' => 'admin@example.test'])
            ->expectsQuestion('Contraseña del superusuario', 'super-long-password')
            ->assertSuccessful();

        $admin = User::query()->where('email', 'admin@example.test')->sole();
        $data = [
            'institution' => 'Colegio Central',
            'name' => 'Representante',
            'email' => 'representative@example.test',
        ];
        config([
            'services.resend.key' => 'test-resend-key',
            'services.resend.from' => 'Educa IA <exams@example.test>',
        ]);
        $links = [];
        $transport = Mockery::mock(Transporter::class);
        $transport->shouldReceive('request')->times(3)->andReturnUsing(function ($payload) use (&$links) {
            $request = $payload->toRequest(BaseUri::from('api.resend.com'), new Headers([]));
            $data = json_decode((string) $request->getBody(), true);
            $this->assertSame([count($links) < 2 ? 'representative@example.test' : 'teacher@example.test'], $data['to']);
            $links[] = trim(substr($data['text'], strrpos($data['text'], "\n")));

            return ['id' => 'test-email'];
        });
        $this->instance(Client::class, new Client($transport));

        $this->actingAs($admin)->get(route('dashboard'))->assertRedirect('/admin');
        $this->get('/admin')->assertOk();
        $this->get('/docente')->assertForbidden();
        $this->get('/admin/shield/roles')->assertOk();
        $teacherRole = Role::findByName('teacher');
        $adminRole = Role::findByName('superuser');
        $this->get('/admin/shield/roles/'.$teacherRole->id.'/edit')->assertOk()->assertSee('Crear evaluaciones');
        $this->get('/admin/shield/roles/'.$adminRole->id.'/edit')->assertForbidden();
        Filament::setCurrentPanel(Filament::getPanel('superuser'));
        Livewire::test(Workspace::class)->callAction('createInstitution', $data)->assertHasNoActionErrors();

        $representative = User::query()->where('email', $data['email'])->sole();
        $this->assertSame('representative', $representative->role);
        $this->assertTrue($representative->pending_activation);
        $this->assertFalse($representative->mayUseWorkspace('representative'));
        Livewire::test(Workspace::class)->callTableAction('resend', $representative->institution_id)->assertHasNoTableActionErrors();
        $this->assertCount(1, $links);
        $this->travel(61)->seconds();
        Livewire::test(Workspace::class)->callTableAction('resend', $representative->institution_id)->assertHasNoTableActionErrors();
        $this->assertCount(2, $links);
        Auth::logout();
        $this->flushSession();
        $this->get($links[0])->assertGone();
        $this->travel(61)->minutes();
        $this->get($links[1])->assertOk()->assertSee('Activa tu cuenta de representante');
        $token = basename(parse_url($links[1], PHP_URL_PATH));
        $this->get('/representantes/'.$representative->id.'/activar/'.$token)->assertRedirect($links[1]);
        Livewire::test(ActivateRepresentative::class, [
            'user' => (string) $representative->id, 'token' => $token,
        ])->fillForm(['password' => 'clave123', 'passwordConfirmation' => 'clave123'])
            ->call('resetPassword')->assertRedirect('/admin/login');
        $this->get($links[1])->assertGone();
        $representative->refresh();
        $this->assertFalse($representative->pending_activation);
        $this->assertTrue(Hash::check('clave123', $representative->password));
        Livewire::test(PortalLogin::class)
            ->fillForm(['email' => $representative->email, 'password' => 'clave123'])
            ->call('authenticate')->assertRedirect(route('dashboard'));
        $this->flushSession();
        $this->actingAs($representative)->get(route('dashboard'))->assertRedirect('/representante');
        $this->get('/representante')->assertSee('Colegio Central');
        $this->get('/admin')->assertForbidden();
        Filament::setCurrentPanel(Filament::getPanel('representative'));
        $group = DB::table('groups')->insertGetId(['institution_id'=>$representative->institution_id, 'name'=>'Ciencias']);
        Livewire::test(Workspace::class)->assertActionDoesNotExist('createInstitution')
            ->callAction('inviteTeacher', [
                'name'=>'Docente', 'email'=>'teacher@example.test', 'institution_id'=>9000, 'role'=>'superuser',
                'group_ids'=>[$group],
            ])->assertHasNoActionErrors();

        $teacher = User::query()->where('email', 'teacher@example.test')->sole();
        $this->assertSame($representative->institution_id, $teacher->institution_id);
        $this->assertSame('teacher', $teacher->role);
        $this->assertTrue($teacher->pending_activation);
        $this->assertSame('Ciencias', $teacher->teacher_group);
        Auth::logout();
        $this->flushSession();
        $this->get($links[2])->assertOk()->assertSee('Activa tu cuenta de docente');
        Livewire::test(ActivateRepresentative::class, ['user' => (string) $teacher->id, 'token' => basename($links[2])])
            ->fillForm(['password' => 'clave123', 'passwordConfirmation' => 'clave123'])->call('resetPassword')->assertRedirect('/admin/login');
        $teacher->refresh();
        $this->assertFalse($teacher->pending_activation);
        $this->flushSession();
        $this->actingAs($teacher)->get(route('dashboard'))->assertRedirect('/docente');
        $this->get('/docente')->assertOk();
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        Livewire::test(Workspace::class)->assertActionDoesNotExist('inviteTeacher');
    }

    public function test_superuser_can_restrict_teacher_actions_from_shield(): void
    {
        [$teacher] = $this->fixtures();
        $admin = User::factory()->create(['role' => 'superuser']);
        $admin->assignRole('superuser');
        $role = Role::findByName('teacher');

        $this->actingAs($admin)->get('/admin/shield/roles/'.$role->id.'/edit')->assertOk();
        Livewire::test(EditRole::class, ['record' => $role->id])
            ->fillForm(['permissions' => ['workspace.teacher']])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(['workspace.teacher'], $role->permissions()->pluck('name')->all());
        $this->flushSession();
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        Livewire::actingAs($teacher)->test(Workspace::class)->assertActionDoesNotExist('createExam');
    }

    public function test_teacher_can_send_a_student_invitation_with_resend(): void
    {
        [$teacher, $student, $exam] = $this->fixtures();
        config([
            'services.resend.key' => 'test-resend-key',
            'services.resend.from' => 'Educa IA <exams@example.test>',
        ]);
        $transport = Mockery::mock(Transporter::class);
        $transport->shouldReceive('request')->once()->withArgs(function ($payload) {
            $request = $payload->toRequest(
                BaseUri::from('api.resend.com'),
                new Headers([]),
            );
            $data = json_decode((string) $request->getBody(), true);

            $url = trim(substr($data['text'], strrpos($data['text'], "\n")));
            $attempt = DB::table('attempts')->sole();
            $this->assertSame($attempt->token_hash, hash('sha256', basename($url)));
            $this->assertSame(48 * 3600, $attempt->expires_at - $attempt->created_at);

            return $request->getMethod() === 'POST' && $request->getUri()->getPath() === '/emails'
                && $data['to'] === ['student@example.test'] && str_contains($data['text'], '/oral/');
        })->andReturn(['id' => 'sent-email']);
        $client = new Client($transport);
        $this->instance(Client::class, $client);

        $this->actingAs($teacher)->post(route('exams.email', $exam), ['student' => $student])
            ->assertRedirect()->assertSessionHas('notice', 'Invitación enviada.');
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_presence_warning_requires_two_samples_and_is_logged_once(): void
    {
        [, $student, $exam] = $this->fixtures();
        config(['exam.internal_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['127.0.0.1:8002/presence' => Http::sequence()
            ->push(['people' => 0])->push(['people' => 0])->push(['people' => 0])->push(['people' => 1])]);
        $attempt = DB::table('attempts')->insertGetId([
            'exam_id' => $exam,
            'student_id' => $student,
            'token_hash' => hash('sha256', 'monitoring-token'),
            'verified_at' => now()->timestamp,
            'expires_at' => now()->addDay()->timestamp,
            'browser_binding' => hash('sha256', 'session-marker'),
        ]);
        $this->withSession(['oral.'.$attempt => 'session-marker']);
        foreach ([null, 'out_of_frame', 'out_of_frame', null] as $warning) {
            $this->post('/oral/monitoring-token/presence', [
                'frame' => UploadedFile::fake()->create('frame.jpg', 10, 'image/jpeg'),
            ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('warning', $warning);
        }
        $this->assertDatabaseCount('camera_warnings', 1);
    }

    public function test_console_publishes_agent_through_the_private_service(): void
    {
        config(['exam.internal_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['127.0.0.1:8001/provision' => Http::response(['agent_id' => 'agent_fixture', 'created' => true])]);

        $this->artisan('educa:agent:publish')
            ->expectsOutput('Agente creado en ElevenLabs.')
            ->expectsOutput('ELEVENLABS_AGENT_ID=agent_fixture')
            ->assertSuccessful();

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_mail_console_uses_resend_test_address_and_prints_id(): void
    {
        config([
            'services.resend.key' => 'test-resend-key',
            'services.resend.from' => 'Educa IA <exams@example.test>',
        ]);
        $transport = Mockery::mock(Transporter::class);
        $transport->shouldReceive('request')->once()->withArgs(function ($payload) {
            $request = $payload->toRequest(BaseUri::from('api.resend.com'), new Headers([]));
            $data = json_decode((string) $request->getBody(), true);

            return $data['to'] === ['delivered@resend.dev'] && $data['from'] === 'Educa IA <exams@example.test>';
        })->andReturn(['id' => 'resend-test-id']);
        $this->instance(Client::class, new Client($transport));

        $this->artisan('educa:mail:test')->expectsOutput('Resend aceptó el correo. ID: resend-test-id')->assertSuccessful();
    }

    private function fixtures(): array
    {
        $tenant = DB::table('institutions')->insertGetId(['name' => 'Institución de prueba']);
        $teacher = User::factory()->create(['institution_id' => $tenant]);
        $teacher->assignRole('teacher');
        $student = DB::table('students')->insertGetId([
            'institution_id' => $tenant, 'name' => 'Estudiante', 'email' => 'student@example.test', 'reference' => 'reference.jpg',
        ]);
        $exam = DB::table('exams')->insertGetId([
            'institution_id' => $tenant, 'user_id' => $teacher->id, 'title' => 'Examen de prueba',
            'syllabus' => 'Temario', 'rubric' => 'Criterios',
            'questions' => json_encode(['Primera pregunta', 'Segunda pregunta']),
        ]);

        return [$teacher, $student, $exam];
    }
}
