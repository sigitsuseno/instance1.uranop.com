<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\RawLog;
use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Payroll\Models\PayPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RawKehadiranTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create([
            'name' => 'Test HR',
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
        ]);
    }

    private function employee(string $name, string $nip): Employee
    {
        return Employee::create([
            'uuid' => (string) Str::uuid(),
            'employee_code' => 'EMP-'.Str::upper(Str::random(6)),
            'nip' => $nip,
            'name' => $name,
            'gender' => 'L',
            'employment_status' => 'permanent',
            'join_date' => '2025-01-01',
            'is_active' => true,
        ]);
    }

    private function period(): PayPeriod
    {
        return PayPeriod::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Mei 2026',
            'period_year' => 2026,
            'period_month' => 5,
            'start_date' => '2026-04-25',
            'end_date' => '2026-05-24',
        ]);
    }

    private function log(string $pin, string $datetime, string $name = 'TANPA MASTER'): RawLog
    {
        return RawLog::create([
            'pin' => $pin,
            'employee_code' => $pin,
            'employee_name' => $name,
            'scan_datetime' => $datetime,
        ]);
    }

    public function test_list_mengelompokkan_scan_per_karyawan_per_hari(): void
    {
        $this->employee('SATYAHADI MURDITOMO', '1');
        $this->log('1', '2026-04-25 07:43:27', 'SATYAHADI MURDITOMO');
        $this->log('1', '2026-04-25 17:05:50', 'SATYAHADI MURDITOMO');
        $this->log('1', '2026-04-27 07:10:38', 'SATYAHADI MURDITOMO');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.pin', '1')
            ->assertJsonPath('data.0.nip', '1')
            ->assertJsonPath('data.0.name', 'SATYAHADI MURDITOMO')
            ->assertJsonPath('data.0.date', '2026-04-25')
            ->assertJsonPath('data.0.scans', ['07:43:27', '17:05:50'])
            ->assertJsonPath('data.1.date', '2026-04-27')
            ->assertJsonPath('data.1.scans', ['07:10:38']);
    }

    public function test_scan_lewat_tengah_malam_tetap_pada_tanggal_kalendernya(): void
    {
        $this->employee('SHIFT MALAM', '7');
        $this->log('7', '2026-05-02 23:59:00', 'SHIFT MALAM');
        $this->log('7', '2026-05-03 00:01:00', 'SHIFT MALAM');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.date', '2026-05-02')
            ->assertJsonPath('data.0.scans', ['23:59:00'])
            ->assertJsonPath('data.1.date', '2026-05-03')
            ->assertJsonPath('data.1.scans', ['00:01:00']);
    }

    public function test_list_membatasi_scan_menjadi_empat_dan_mengurutkan_pin_numerik(): void
    {
        $this->employee('DUA', '2');
        $this->employee('SEPULUH', '10');
        foreach (['06:00:00', '07:00:00', '08:00:00', '09:00:00', '10:00:00'] as $time) {
            $this->log('10', "2026-05-02 {$time}", 'SEPULUH');
        }
        $this->log('2', '2026-05-02 07:00:00', 'DUA');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('data.0.pin', '2')
            ->assertJsonPath('data.1.pin', '10')
            ->assertJsonCount(4, 'data.1.scans')
            ->assertJsonPath('data.1.scans.3', '09:00:00');
    }
}
