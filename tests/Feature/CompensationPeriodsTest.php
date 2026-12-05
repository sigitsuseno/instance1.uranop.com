<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Payroll\Models\PayPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompensationPeriodsTest extends TestCase
{
    use RefreshDatabase;

    private function period(string $name, int $year, int $month, string $start, string $end): PayPeriod
    {
        return PayPeriod::create([
            'name' => $name,
            'period_year' => $year,
            'period_month' => $month,
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'active',
            'is_split' => false,
        ]);
    }

    private function user(): User
    {
        return User::create([
            'name' => 'Test HR',
            'email' => 'hr-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
        ]);
    }

    public function test_dropdown_periode_mengambil_dari_pay_periods(): void
    {
        $this->period('November 2026', 2026, 11, '2026-10-25', '2026-11-24');
        $this->period('Desember 2026', 2026, 12, '2026-11-25', '2026-12-24');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/employees/compensation/periods');

        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.name', 'November 2026');
        $response->assertJsonPath('data.0.value', '2026-11');
        $response->assertJsonPath('data.1.name', 'Desember 2026');
        $response->assertJsonPath('data.1.value', '2026-12');
        $response->assertJsonPath('data.1.start_date', '2026-11-25');
        $response->assertJsonPath('data.1.end_date', '2026-12-24');
    }
}
