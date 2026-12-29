<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

final class FilamentBoundaryTest extends TestCase
{
    public function test_panel_does_not_run_database_queries_or_call_http_directly(): void
    {
        foreach (Finder::create()->files()->in(__DIR__.'/../../app/Filament')->name('*.php') as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b(?:DB|Http)::|::query\s*\(|->(?:whereRaw|orWhereRaw|orderByRaw|pluck|findOrFail|syncPermissions|syncInstitutionGroups)\s*\(/',
                $file->getContents(),
                $file->getRelativePathname()
            );
        }
    }
}
