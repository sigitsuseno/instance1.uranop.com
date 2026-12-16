<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Payroll\Models\PayPeriod;
use App\Modules\Settings\Models\EmployeeGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceReportOrderTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create([
            'name' => 'Test Admin',
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
        ]);
    }

    private function period(): PayPeriod
    {
        return PayPeriod::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Desember 2026',
            'period_year' => 2026,
            'period_month' => 12,
            'start_date' => '2026-11-25',
            'end_date' => '2026-12-24',
        ]);
    }

    private function employee(string $name, string $code, string $group): Employee
    {
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'employee_code' => $code,
            'nip' => $code,
            'name' => $name,
            'gender' => 'L',
            'employment_status' => 'permanent',
            'join_date' => '2020-01-01',
            'is_active' => true,
        ]);

        EmployeeGroup::create([
            'employee_id' => $employee->id,
            'reference_code' => $group,
        ]);

        return $employee;
    }

    public function test_records_diurutkan_berdasarkan_employee_code_bukan_nama(): void
    {
        $this->employee('ALPHA', '50020', 'GRP-JKT');
        $this->employee('ZULU', '30011', 'GRP-PS1');
        $this->employee('BRAVO', '50001', 'GRP-GD');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/laporan/kehadiran?period_id='.$this->period()->id);

        $response->assertOk();

        $codes = collect($response->json('data.records'))->pluck('employee_code')->all();
        $this->assertSame(['30011', '50001', '50020'], $codes);
    }

    public function test_urutan_tetap_employee_code_saat_filter_grup_dipakai(): void
    {
        $this->employee('ALPHA', '50020', 'GRP-JKT');
        $this->employee('ZULU', '30011', 'GRP-PS1');
        $this->employee('BRAVO', '50001', 'GRP-PS1');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/laporan/kehadiran?period_id='.$this->period()->id.'&groups[]=GRP-PS1');

        $response->assertOk();

        $codes = collect($response->json('data.records'))->pluck('employee_code')->all();
        $this->assertSame(['30011', '50001'], $codes);
    }
}
