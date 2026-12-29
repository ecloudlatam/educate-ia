<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PracticeArchitectureTest extends TestCase
{
    public function test_publication_and_catalog_do_not_reference_the_practices_facade(): void
    {
        foreach (['LaravelPublicationStore', 'LaravelPracticeCatalog'] as $name) {
            $source = file_get_contents(__DIR__.'/../../app/Practice/Infrastructure/'.$name.'.php');
            $this->assertStringNotContainsString('App\\Services\\Practices', $source, $name);
            $this->assertDoesNotMatchRegularExpression('/\bPractices\s*::/', $source, $name);
        }
    }
}
