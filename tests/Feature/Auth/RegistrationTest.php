<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_registration_provisions_an_organization_with_default_rules(): void
    {
        $this->post('/register', [
            'name' => 'Jane Doe',
            'organization' => 'Globex',
            'email' => 'jane@globex.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $user = \App\Models\User::where('email', 'jane@globex.test')->firstOrFail();
        $this->assertSame('tenant_admin', $user->role);
        $this->assertSame('Globex', $user->tenant->name);
        $this->assertSame(4, \App\Models\ApprovalRule::allTenants()->where('tenant_id', $user->tenant_id)->count());
    }
}
