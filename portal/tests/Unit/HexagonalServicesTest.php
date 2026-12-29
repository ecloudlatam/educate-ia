<?php

namespace Tests\Unit;

use App\Access\Domain\Modules;
use App\Generation\Domain\JsonOutput;
use App\Oral\Domain\ExamRules;
use App\Practice\Application\FindActiveLink;
use App\Practice\Application\Ports\LinkStore;
use App\Practice\Domain\LinkStatus;
use App\Practice\Domain\VirtualQuestions;
use App\Proctoring\Domain\PresencePolicy;
use App\Questions\Domain\QuestionText;
use App\Study\Application\ExportStudyDocument;
use App\Study\Application\Ports\DocumentRenderer;
use App\Study\Application\Ports\StudyImages;
use App\Usage\Application\Ports\UsageStore;
use App\Usage\Application\RecordUsage;
use PHPUnit\Framework\TestCase;

final class HexagonalServicesTest extends TestCase
{
    public function test_link_expiry_and_revocation_without_sql(): void
    {
        $links = $this->createMock(LinkStore::class);
        $link = (object) ['expires_at' => 100, 'revoked_at' => null];
        $links->method('byHash')->with(hash('sha256', 'abc'))->willReturn($link);
        $find = new FindActiveLink($links);
        self::assertSame($link, $find->execute('abc', 99));
        self::assertSame(LinkStatus::Ended, $find->execute('abc', 100));
        $link->revoked_at = 70;
        self::assertSame(LinkStatus::Ended, $find->execute('abc', 80));
        self::assertSame(LinkStatus::Missing, LinkStatus::check(null, 99));
    }

    public function test_costs_and_token_totals_before_storage(): void
    {
        $store = $this->createMock(UsageStore::class);
        $store->expects(self::once())->method('insert')->with(self::callback(fn ($row) => $row['estimated_cost_usd'] === 11.25 && $row['total_tokens'] === 2000000 && $row['credits_used'] === 0))->willReturn(12);
        self::assertSame(12, (new RecordUsage($store))->record(['provider' => 'gemini', 'model' => 'Pro', 'extracted_type' => 'questions', 'prompt_tokens' => 1000000, 'completion_tokens' => 1000000, 'credits_used' => -2]));
    }

    public function test_only_known_modules_are_synchronized(): void
    {
        self::assertSame([Modules::LIBRARY], Modules::selected(['root', Modules::LIBRARY, Modules::LIBRARY]));
        self::assertFalse(Modules::grantsAll('teacher'));
        self::assertTrue(Modules::grantsAll('representative'));
    }

    public function test_output_and_virtual_question_rules(): void
    {
        self::assertSame(['ok' => true], JsonOutput::decode("\x60\x60\x60json\n{\"ok\":true}\n\x60\x60\x60"));
        self::assertSame([], JsonOutput::decode('bad'));
        self::assertSame(['A', 'B'], QuestionText::lines(" A \n\nB "));
        $this->expectException(\UnexpectedValueException::class);
        VirtualQuestions::prepare((object) ['body' => 'A', 'expected' => '-']);
    }

    public function test_oral_binding_and_delayed_confirmation(): void
    {
        $attempt = (object) ['practice_link_id' => 7, 'participant' => 'ana', 'browser_binding' => hash('sha256', 'key'), 'verified_at' => null];
        self::assertTrue(ExamRules::accessible($attempt, true, true, 'key'));
        self::assertFalse(ExamRules::accessible($attempt, true, false, 'key'));
        self::assertFalse(ExamRules::accessible($attempt, true, true, 'other'));
        self::assertTrue(ExamRules::alreadyClosed(['finished' => false, 'position' => 2], 1));
    }

    public function test_presence_requires_two_samples_and_deduplicates_alerts(): void
    {
        $a = PresencePolicy::evaluate(['people' => 0], [], 100);
        $b = PresencePolicy::evaluate(['people' => 0], $a['sample'], 104);
        $c = PresencePolicy::evaluate(['people' => 0], $b['sample'], 106);
        self::assertFalse($a['record']);
        self::assertTrue($b['record']);
        self::assertSame('out_of_frame', $b['response']['warning']);
        self::assertFalse($c['record']);
    }

    public function test_pdf_receives_only_images_returned_by_material_store(): void
    {
        $images = $this->createMock(StudyImages::class);
        $images->expects(self::once())->method('embedded')->with([10, 12], 7)->willReturn([12 => ['caption' => 'ok']]);
        $renderer = $this->createMock(DocumentRenderer::class);
        $renderer->expects(self::once())->method('renderPdf')->with(self::callback(fn ($doc) => $doc['sections'][0]['images'] === [['caption' => 'ok']]), ['material_id' => 7])->willReturn('pdf');
        self::assertSame('pdf', (new ExportStudyDocument($images, $renderer))->renderPdf(['sections' => [['image_ids' => [10, 12]]]],['material_id' => 7]));
    }
}
