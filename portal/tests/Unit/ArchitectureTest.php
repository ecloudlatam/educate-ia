<?php

namespace Tests\Unit;

use ArchUnitPHP\ArchUnit;
use ArchUnitPHP\Common\FluentApi\CheckOptions;
use ArchUnitPHP\Common\FluentApi\ExtractionStrictness;
use ArchUnitPHP\Testing\PHPUnit\ArchitectureConstraint;
use PHPUnit\Framework\TestCase;

final class ArchitectureTest extends TestCase
{
    public function test_statically_resolved_domain_code_does_not_depend_on_infrastructure(): void
    {
        $rule = ArchUnit::files(dirname(__DIR__, 2))
            ->inFolder('app/*/Domain/**')
            ->shouldNot()->dependOnFiles()->inFolder('app/**/Infrastructure/**', 'app/Infrastructure/**');

        // PresencePolicy uses a callable predicate. Only enforce statically resolved edges here.
        self::assertThat($rule, new ArchitectureConstraint(options: new CheckOptions(strictness: ExtractionStrictness::Permissive)));
    }

    public function test_practice_and_its_facade_have_no_cycles(): void
    {
        $rule = ArchUnit::files(dirname(__DIR__, 2))
            ->inPath('app/Practice/**', 'app/Services/Practices.php')
            ->should()->haveNoCycles();

        self::assertThat($rule, new ArchitectureConstraint);
    }
}
