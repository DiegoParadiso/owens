<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashRegisterOpeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_register_can_be_opened_with_zero_opening_amount(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);

        $this->actingAs($cashier)
            ->post(route('cash_register.store'), ['opening_amount' => 0])
            ->assertRedirect(route('cash_register.index'))
            ->assertSessionHas('success', 'Caja abierta exitosamente');

        $register = CashRegister::firstOrFail();
        $this->assertSame($cashier->id, $register->user_id);
        $this->assertSame(0.0, (float) $register->opening_amount);
        $this->assertSame('open', $register->status);
        $this->assertDatabaseCount('cash_sessions', 1);
    }

    public function test_cash_register_rejects_negative_opening_amount_without_persisting(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);

        $this->actingAs($cashier)
            ->from(route('cash_register.index'))
            ->post(route('cash_register.store'), ['opening_amount' => -0.01])
            ->assertSessionHasErrors('opening_amount');

        $this->assertDatabaseCount('cash_sessions', 0);
    }
}