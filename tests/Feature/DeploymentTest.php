<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Running behind an HTTPS reverse proxy (docker-compose.prod.yml / Caddy).
 */
class DeploymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_forwarded_https_is_honored_only_from_trusted_proxies(): void
    {
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'aec.example.com', 'X-Forwarded-Port' => '443'];

        // Untrusted: plain http, as before
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
             ->get('/', $headers)
             ->assertRedirect('http://localhost/dashboard');

        // Wired to TRUSTED_PROXIES (config/trustedproxy.php, read by the framework)
        $this->assertArrayHasKey('proxies', config('trustedproxy') ?? []);

        config(['trustedproxy.proxies' => '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16']);
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
             ->get('/', $headers)
             ->assertRedirect('https://aec.example.com/dashboard');
    }

    public function test_self_service_sign_up_can_be_turned_off(): void
    {
        $this->get('/register')->assertOk();

        config(['aec.registration' => false]);
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'organization' => 'Intruder', 'name' => 'X', 'email' => 'x@intruder.test',
            'password' => 'password-123', 'password_confirmation' => 'password-123',
        ])->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'x@intruder.test']);
    }
}
