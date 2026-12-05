<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\EmployeeOvertime;
use App\Modules\Attendance\Services\EmployeeOvertimeRosterService;
use App\Modules\Employee\Models\Employee;
use App\Modules\Payroll\Models\PayPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeOvertimeRosterExportTest extends TestCase
{
    use RefreshDatabase;

    private function period(): PayPeriod
    {
        return PayPeriod::create([
            'name' => 'November 2026',
            'period_year' => 2026,
            'period_month' => 11,
            'start_date' => '2026-10-25',
            'end_date' => '2026-11-24',
            'status' => 'active',
            'is_split' => false,
        ]);
    }

    private function employee(string $name, string $nip, array $extra = []): Employee
    {
        return Employee::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'employee_code' => 'EMP-'.Str::upper(Str::random(6)),
            'nip' => $nip,
            'name' => $name,
            'gender' => 'L',
            'employment_status' => 'permanent',
            'join_date' => '2025-01-01',
            'is_active' => true,
        ], $extra));
    }

    private function overtime(Employee $employee, PayPeriod $period, string $date, string $status, float $hours): void
    {
        EmployeeOvertime::create([
            'uuid' => (string) Str::uuid(),
            'employee_id' => $employee->id,
            'pay_periode_id' => $period->id,
            'date' => $date,
            'lembur' => $hours,
            'lembur_hitung' => 0,
            'nominal' => 0,
            'insentif' => 0,
            'komponen' => ['status' => $status],
        ]);
    }

    public function test_service_membangun_grid_roster_dari_employee_overtime(): void
    {
        $period = $this->period();
        $budi = $this->employee('Budi Santoso', '001');
        $ani = $this->employee('Ani Lestari', '002');
        $resign = $this->employee('Cici Resign', '003', ['resign_date' => '2026-06-30']);
        $this->employee('Dodi Tanpa Record', '004');

        $this->overtime($budi, $period, '2026-10-25', 'hadir', 8);   // Minggu
        $this->overtime($budi, $period, '2026-10-26', 'hadir', 2);
        $this->overtime($budi, $period, '2026-10-27', 'off', 0);
        $this->overtime($budi, $period, '2026-10-28', 'absent', 0);
        $this->overtime($ani, $period, '2026-10-25', 'hadir', 4);
        $this->overtime($resign, $period, '2026-10-25', 'hadir', 8);

        $result = app(EmployeeOvertimeRosterService::class)->build($period->id);

        $this->assertSame(31, count($result['dates']));
        $this->assertSame('2026-10-25', $result['dates'][0]);
        $this->assertSame('2026-11-24', $result['dates'][30]);
        $this->assertCount(2, $result['rows']);

        $aniRow = $result['rows'][0];
        $this->assertSame('Ani Lestari', $aniRow[0]);
        $this->assertSame('002', $aniRow[1]);
        $this->assertSame('LEM', $aniRow[2]);
        $this->assertSame(4.0, $aniRow[3]);

        $budiRow = $result['rows'][1];
        $this->assertSame('Budi Santoso', $budiRow[0]);
        $this->assertSame('001', $budiRow[1]);
        $this->assertSame('LEM', $budiRow[2]);   // Minggu + lembur
        $this->assertSame(8.0, $budiRow[3]);
        $this->assertSame('H', $budiRow[4]);     // Senin
        $this->assertSame(2.0, $budiRow[5]);
        $this->assertSame('OFF', $budiRow[6]);   // Selasa
        $this->assertSame(0.0, $budiRow[7]);
        $this->assertSame('A', $budiRow[8]);     // Rabu
        $this->assertSame(0.0, $budiRow[9]);
        $this->assertSame('A', $budiRow[10]);    // Kamis: tanpa record
        $this->assertSame(0.0, $budiRow[11]);
    }

    public function test_endpoint_menghasilkan_xlsx_roster_per_tanggal(): void
    {
        $period = $this->period();
        $ani = $this->employee('Ani Lestari', '002');
        $this->overtime($ani, $period, '2026-10-25', 'hadir', 4);

        $user = \App\Modules\Auth\Models\User::create([
            'name' => 'Test HR',
            'email' => 'hr-'.Str::lower(Str::random(6)).'@example.test',
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->get('/api/v1/attendance/prepare/overtime-roster-eo/export?period_id='.$period->id);

        $response->assertOk();
        $response->assertHeader(
            'content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );

        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())
            ->getActiveSheet();

        $this->assertSame('ROSTER ABSENSI & LEMBUR', $sheet->getCell('A1')->getValue());
        $this->assertSame('PERIODE: 25 OCT 2026 - 24 NOV 2026', $sheet->getCell('A2')->getValue());
        $this->assertSame('Nama Karyawan', $sheet->getCell('A4')->getValue());
        $this->assertSame('NIP', $sheet->getCell('B4')->getValue());
        $this->assertSame('25/10 Min', $sheet->getCell('C4')->getValue());
        $this->assertSame('25/10 Min OT', $sheet->getCell('D4')->getValue());
        $this->assertSame('Ani Lestari', $sheet->getCell('A5')->getValue());
        $this->assertSame('002', $sheet->getCell('B5')->getValue());
        $this->assertSame('LEM', $sheet->getCell('C5')->getValue());
        $this->assertEquals(4.0, $sheet->getCell('D5')->getValue());
        $this->assertSame('A', $sheet->getCell('E5')->getValue());
        $this->assertNotNull($sheet->getCell('F5')->getValue());
        $this->assertSame(0.0, (float) $sheet->getCell('F5')->getValue());
    }
}
