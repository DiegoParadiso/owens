<?php

namespace Tests\Feature;

use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CashRegisterBlindClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_open_register_does_not_expose_expected_balance_or_movement_amounts(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);
        $register = $this->openRegister($cashier, 10000);
        CashMovement::create([
            'cash_session_id' => $register->id,
            'type' => 'income',
            'amount' => 3000,
            'description' => 'Ingreso manual',
        ]);
        CashMovement::create([
            'cash_session_id' => $register->id,
            'type' => 'expense',
            'amount' => 500,
            'description' => 'Egreso manual',
        ]);

        $this->actingAs($cashier)->get(route('cash_register.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('CashRegister/Index')
                ->where('openRegister.id', $register->id)
                ->missing('openRegister.opening_amount')
                ->missing('currentBalance')
                ->missing('income')
                ->missing('expense')
                ->missing('movements'));
    }

    public function test_open_register_report_is_not_available_before_closure(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);
        $register = $this->openRegister($cashier, 10000);

        $this->actingAs($cashier)
            ->get(route('cash_register.downloadPdf', $register->id))
            ->assertStatus(409);

        $register->update([
            'status' => 'closed',
            'closed_at' => now(),
            'closing_amount' => 10000,
        ]);

        $response = $this->actingAs($cashier)
            ->get(route('cash_register.downloadPdf', $register->id));

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_insufficient_cash_error_does_not_reveal_the_live_balance(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);
        $register = $this->openRegister($cashier, 500);

        $this->actingAs($cashier)
            ->from(route('cash_register.index'))
            ->post(route('cash_register.storeMovement', $register->id), [
                'type' => 'expense',
                'amount' => 501,
                'description' => 'Retiro de prueba',
            ])
            ->assertSessionHasErrors([
                'amount' => 'Efectivo insuficiente en caja.',
            ]);

        $this->assertDatabaseCount('cash_transactions', 0);
    }

    public function test_closure_reports_the_difference_after_count_and_rejects_a_second_close(): void
    {
        $cashier = User::factory()->create(['role' => 'cajero']);
        $register = $this->openRegister($cashier, 10000);
        CashMovement::create([
            'cash_session_id' => $register->id,
            'type' => 'income',
            'amount' => 3000,
            'description' => 'Ingreso manual',
        ]);
        CashMovement::create([
            'cash_session_id' => $register->id,
            'type' => 'expense',
            'amount' => 500,
            'description' => 'Egreso manual',
        ]);

        $this->actingAs($cashier)
            ->post(route('cash_register.close', $register->id), ['closing_amount' => 12400])
            ->assertRedirect(route('cash_register.index'))
            ->assertSessionHas('closure_summary', fn (array $summary) =>
                $summary['expected_balance'] === 12500.0
                && $summary['closing_amount'] === 12400.0
                && $summary['difference'] === -100.0
            );

        $this->from(route('cash_register.index'))
            ->post(route('cash_register.close', $register->id), ['closing_amount' => 12500])
            ->assertSessionHas('error', 'Esta caja ya está cerrada.');

        $this->assertDatabaseHas('cash_sessions', [
            'id' => $register->id,
            'status' => 'closed',
            'closing_amount' => 12400,
        ]);
    }

    private function openRegister(User $user, int $openingAmount): CashRegister
    {
        return CashRegister::create([
            'user_id' => $user->id,
            'opening_amount' => $openingAmount,
            'status' => 'open',
            'opened_at' => now(),
        ]);
    }
}