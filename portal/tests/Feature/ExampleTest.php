<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_portal_shows_a_public_landing_page(): void
    {
        $response = $this->get('/');

        $response->assertOk()->assertSee('Evaluaciones orales para tu institución')->assertSee('/admin/login');
    }
}
