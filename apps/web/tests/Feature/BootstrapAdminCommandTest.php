<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BootstrapAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_only_the_initial_admin_with_a_hidden_prompted_password(): void
    {
        $password = 'Owens-Admin-2026!';

        $this->artisan('owens:bootstrap-admin')
            ->expectsQuestion('Nueva contraseña del administrador (mínimo 12 caracteres)', $password)
            ->expectsQuestion('Confirma la nueva contraseña', $password)
            ->expectsOutputToContain('Cuenta admin@owens.com creada.')
            ->assertSuccessful();

        $admin = User::where('email', 'admin@owens.com')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertSame(1, User::count());

        $this->post(route('login.check'), [
            'email' => 'admin@owens.com',
            'password' => $password,
        ])->assertRedirect('/admin/dashboard');
    }

    public function test_it_does_not_change_an_existing_admin_password(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@owens.com',
            'role' => 'admin',
            'password' => 'Original-Password-2026!',
        ]);
        $originalHash = $admin->password;

        $this->artisan('owens:bootstrap-admin')
            ->expectsOutputToContain('Ya existe una cuenta con ese correo.')
            ->assertExitCode(1);

        $this->assertSame($originalHash, $admin->fresh()->password);
        $this->assertSame(1, User::count());
    }

    public function test_it_rejects_a_short_password_without_creating_the_admin(): void
    {
        $this->artisan('owens:bootstrap-admin')
            ->expectsQuestion('Nueva contraseña del administrador (mínimo 12 caracteres)', 'password')
            ->expectsOutputToContain('La contraseña debe tener al menos 12 caracteres.')
            ->assertExitCode(1);

        $this->assertSame(0, User::count());
    }
}