<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_loads(): void
    {
        $this->get(route('login'))->assertOk();
    }

    public function test_registration_creates_department_user_and_logs_in(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'New Operator',
            'email' => 'new.operator@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect(route('assets.index'));
        $this->assertAuthenticated();

        $this->assertDatabaseHas('users', [
            'email' => 'new.operator@example.com',
            'role' => Role::DEPARTMENT_USER,
        ]);
    }

    public function test_registration_cannot_choose_privileged_role(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Sneaky User',
            'email' => 'sneaky@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'administrator',
        ]);

        $this->assertDatabaseHas('users', [
            'email' => 'sneaky@example.com',
            'role' => Role::DEPARTMENT_USER,
        ]);
    }

    public function test_admin_can_log_in(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@biomedops.com',
            'password' => Hash::make('password'),
            'role' => 'administrator',
        ]);

        $this->post(route('login.store'), [
            'email' => 'admin@biomedops.com',
            'password' => 'password',
        ])->assertRedirect(route('assets.index'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_invalid_login_is_rejected(): void
    {
        User::factory()->create([
            'email' => 'engineer@biomedops.com',
            'password' => Hash::make('password'),
            'role' => Role::ENGINEER,
        ]);

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => 'engineer@biomedops.com',
                'password' => 'wrong-password',
            ])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_logout_invalidates_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_guest_is_redirected_from_protected_routes(): void
    {
        $this->get(route('assets.index'))->assertRedirect(route('login'));
    }
}