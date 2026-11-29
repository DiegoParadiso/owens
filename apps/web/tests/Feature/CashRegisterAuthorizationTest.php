<?php

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashRegisterAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_cannot_close_another_users_cash_session(): void
    {
        $owner = User::factory()->create(['role' => 'cajero']);
        $otherUser = User::factory()->create(['role' => 'cajero']);
        $register = CashRegister::create([
            'user_id' => $owner->id,
            'opening_amount' => 100,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $response = $this->actingAs($otherUser)->post(route('cash_register.close', $register->id), [
            'closing_amount' => 100,
        ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('cash_sessions', [
            'id' => $register->id,
            'status' => 'open',
            'closing_amount' => null,
        ]);
    }

    public function test_cashier_can_close_their_own_cash_session(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);
        $register = CashRegister::create([
            'user_id' => $cashier->id,
            'opening_amount' => 100,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $response = $this->actingAs($cashier)->post(route('cash_register.close', $register->id), [
            'closing_amount' => 95,
        ]);

        $response->assertRedirect(route('cash_register.index'));
        $this->assertDatabaseHas('cash_sessions', [
            'id' => $register->id,
            'status' => 'closed',
            'closing_amount' => 95,
        ]);
    }

    public function test_owner_can_close_another_users_cash_session(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cashier = User::factory()->create(['role' => 'cajero']);
        $register = CashRegister::create([
            'user_id' => $cashier->id,
            'opening_amount' => 100,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('cash_register.close', $register->id), [
            'closing_amount' => 100,
        ]);

        $response->assertRedirect(route('cash_register.index'));
        $this->assertDatabaseHas('cash_sessions', [
            'id' => $register->id,
            'status' => 'closed',
            'closing_amount' => 100,
        ]);
    }
}