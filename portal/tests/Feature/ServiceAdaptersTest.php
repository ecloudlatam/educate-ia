<?php

namespace Tests\Feature;

use App\Invitations\Application\Ports\InvitationSender;
use App\Invitations\Domain\Invitation;
use App\Models\StudentGroup;
use App\Models\User;
use App\Questions\Application\GeneratedQuestions;
use App\Questions\Application\GenerationRequest;
use App\Questions\Application\Ports\QuestionStore;
use App\Services\AccountInvitations;
use App\Services\StudentRosterImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ServiceAdaptersTest extends TestCase
{
    use RefreshDatabase;

    public function test_resending_after_delivery_failure_respects_throttle_and_reuses_account(): void
    {
        $sender = $this->createMock(InvitationSender::class);
        $sender->method('configured')->willReturn(true);
        $sender->expects($this->exactly(2))->method('send')->with($this->callback(
            fn (Invitation $invite) => $invite->email === 'docente@example.org' && $invite->token !== ''
        ))->willReturn(false, true);
        $this->app->instance(InvitationSender::class, $sender);
        $service = app(AccountInvitations::class);
        $institution = DB::table('institutions')->insertGetId(['name' => 'Escuela']);
        $user = $service->createAccount(['name' => 'Docente', 'email' => ' DOCENTE@example.org '], 'teacher', $institution);
        $this->assertFalse($service->send($user, 'Lista')['ok']);
        $this->assertStringContainsString('Espera', $service->send($user, 'Lista')['message']);
        $this->travel(61)->seconds();
        $this->assertTrue($service->send($user, 'Lista')['ok']);
        $this->assertTrue($user->fresh()->pending_activation);
        $this->assertSame(1, User::where('email', 'docente@example.org')->count());
    }

    public function test_duplicate_roster_records_merge_and_partial_updates_keep_existing_fields(): void
    {
        $institution = DB::table('institutions')->insertGetId(['name' => 'Escuela']);
        $user = User::factory()->create(['institution_id' => $institution, 'role' => 'teacher']);
        $group = StudentGroup::create(['institution_id' => $institution, 'user_id' => $user->id, 'name' => 'A']);
        $service = app(StudentRosterImporter::class);
        $id = ['identification' => '0123456789'];
        $summary = $service->syncEntries($group, [$id + ['name' => 'Ana'], $id + ['email' => 'ana@example.org']]);
        $this->assertSame(['inserted' => 1, 'updated' => 0, 'total' => 1], $summary);
        $this->assertSame(1, $service->syncEntries($group, [$id + ['name' => 'Ana María']])['updated']);
        $this->assertDatabaseHas('student_group_members', $id + ['name' => 'Ana María', 'email' => 'ana@example.org', 'student_group_id' => $group->id]);
    }

    public function test_scenario_failure_rolls_back_the_questionnaire(): void
    {
        $institution = DB::table('institutions')->insertGetId(['name' => 'Escuela']);
        $user = User::factory()->create(['institution_id' => $institution, 'role' => 'teacher']);
        $request = new GenerationRequest(
            (object) ['id' => 123], ['page_start' => 1, 'page_end' => 1, 'text' => 'Lectura', 'images' => []],
            [], 'Lectura', ['open_ended'], 1, ['open_ended' => 1], 'virtual_exam', null,
            ['user_id' => $user->id, 'institution_id' => $institution, 'create_scenario' => true, 'title' => 'Prueba']
        );
        $result = new GeneratedQuestions(
            [['type' => 'open_ended', 'compiled_question' => 'Pregunta', 'compiled_answer' => 'Respuesta']], [], 0, null, ['body' => 'Escenario']
        );
        DB::connection()->beforeExecuting(function ($sql, $bindings) {
            if (str_starts_with($sql, 'insert into') && in_array('scenario', $bindings, true)) {
                throw new \RuntimeException('scenario failed');
            }
        });
        try {
            app(QuestionStore::class)->save($request, $result, 'Pregunta', 'Respuesta');
            $this->fail('The scenario insert should have failed');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('scenario failed', $error->getMessage());
        }
        $this->assertDatabaseMissing('materials', ['title' => 'Prueba']);
    }
}
