<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class HttpBoundaryTest extends TestCase
{
    public function test_http_controllers_and_requests_do_not_access_storage_or_output_ports(): void
    {
        foreach (['Controllers', 'Requests'] as $directory) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../app/Http/'.$directory)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $code = file_get_contents($file->getPathname());
                self::assertDoesNotMatchRegularExpression('~App\\\\(?:Services|[A-Za-z]+\\\\(?:Infrastructure|Application\\\\Ports))\\\\|Illuminate\\\\Database\\\\|Facades\\\\(?:DB|Storage|Http)\\b|\\b(?:DB|Storage|Http)::|::(?:query|where|findOrFail)\\s*\\(|->(?:where|whereIn|insertGetId|save|firstOrFail)\\s*\\(~', $code, $file->getFilename());
            }
        }
    }
}
