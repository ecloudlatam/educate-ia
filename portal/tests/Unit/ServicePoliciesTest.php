<?php

namespace Tests\Unit;

use App\Invitations\Domain\AccountPolicy;
use App\Invitations\Domain\InvitationStatus;
use App\Proctoring\Domain\StrikePolicy;
use App\Questions\Domain\QuestionPolicy;
use App\Roster\Domain\StudentRoster;
use PHPUnit\Framework\TestCase;

final class ServicePoliciesTest extends TestCase
{
    public function test_virtual_questions_require_an_answer_and_are_always_open(): void
    {
        $this->expectException(\RuntimeException::class);
        QuestionPolicy::validate('virtual_exam', [['type' => 'open_ended', 'compiled_question' => 'Pregunta', 'compiled_answer' => '-']]);
    }

    public function test_physical_limits_and_virtual_selection(): void
    {
        $config = ['questions_by_type' => ['open_ended' => 20, 'multiple_choice' => 18, 'sequence' => 5]];
        [, , $counts] = QuestionPolicy::selection($config + ['usage_mode' => 'physical_exam']);
        self::assertSame(['open_ended' => 15, 'multiple_choice' => 15], $counts);
        $this->expectException(\InvalidArgumentException::class);
        QuestionPolicy::selection($config);
    }

    public function test_first_suspension_reason_is_preserved(): void
    {
        $policy = new StrikePolicy(3);
        self::assertFalse($policy->decide(2, false, null, 'movement')['suspended']);
        self::assertTrue($policy->decide(3, false, null, 'movement')['suspended']);
        self::assertSame('movement', $policy->decide(4, true, 'movement', 'camera_off')['suspensionReason']);
    }

    public function test_import_preserves_leading_zeros_and_filters_bad_email(): void
    {
        $text = StudentRoster::parseText("Cédula;Nombre;Email\n0123456789;Ana;ANA@EXAMPLE.ORG");
        self::assertSame('0123456789', $text[0]['identification']);
        self::assertSame('ana@example.org', $text[0]['email']);
        $pdf = StudentRoster::fromPdf([['identification' => '012-3456789', 'email' => 'incorrecto'], ['identification' => '12']]);
        self::assertSame([['identification' => '0123456789', 'name' => null, 'email' => null]], $pdf);
    }

    public function test_active_accounts_and_recent_tokens_block_invitations(): void
    {
        self::assertSame(InvitationStatus::Active, AccountPolicy::blocked(false, true));
        self::assertSame(InvitationStatus::Throttled, AccountPolicy::blocked(true, true));
        self::assertNull(AccountPolicy::blocked(true, false));
    }
}
