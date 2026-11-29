<?php

namespace Tests;

use App\Models\CashRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['session.driver' => 'array']);
    }

    protected function openCashRegisterFor(User $user): CashRegister
    {
        return CashRegister::create([
            'user_id' => $user->id,
            'opening_amount' => 0,
            'status' => 'open',
            'opened_at' => now(),
        ]);
    }
}
