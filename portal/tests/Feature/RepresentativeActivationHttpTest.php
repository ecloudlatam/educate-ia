<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class RepresentativeActivationHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_activation_form_can_submit_through_livewires_http_endpoint(): void
    {
        $institution = DB::table('institutions')->insertGetId(['name' => 'Colegio de prueba']);
        $representative = User::factory()->create([
            'role' => 'representative',
            'pending_activation' => true,
            'institution_id' => $institution,
        ]);
        $token = Password::createToken($representative);
        $response = $this->get(route('filament.representative.invitation', [$representative, $token]))->assertOk();

        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $snapshot));
        $this->assertSame(1, preg_match('/data-update-uri="([^"]+)"/', $response->getContent(), $uri));

        $this->postJson(html_entity_decode($uri[1]), [
            'components' => [[
                'snapshot' => html_entity_decode($snapshot[1]),
                'updates' => ['password' => 'clave123', 'passwordConfirmation' => 'clave123'],
                'calls' => [['path' => '', 'method' => 'resetPassword', 'params' => []]],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();

        $this->assertFalse($representative->fresh()->pending_activation);
        $this->assertFalse(Password::tokenExists($representative, $token));
    }
}
