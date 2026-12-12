<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\AttendancePrepare;
use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Schedule\Models\EmployeeShiftRoster;
use App\Modules\Settings\Models\EmployeeGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class OvertimeDetailAllExportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create([
            'name' => 'Test HR',
            'email' => 'hr-export-all@example.test',
            'password' => bcrypt('password'),
        ]);
    }

    private function employee(string $code, string $name): Employee
    {
        return Employee::create([
            'employee_code' => $code,
            'name' => $name,
            'gender' => 'L',
            'employment_status' => 'permanent',
            'join_date' => '2025-01-01',
            'is_active' => true,
        ]);
    }

    private function roster(Employee $employee, string $date): EmployeeShiftRoster
    {
        return EmployeeShiftRoster::create([
            'uuid' => (string) Str::uuid(),
            'employee_id' => $employee->id,
            'date' => $date,
            'status' => 'scheduled',
        ]);
    }

    private function prepare(Employee $employee, string $date, string $status, array $extra = []): AttendancePrepare
    {
        return AttendancePrepare::create(array_merge([
            'employee_id' => $employee->id,
            'date' => $date,
            'periode_start' => '2026-10-25',
            'periode_end' => '2026-11-24',
            'status' => $status,
            'is_locked' => false,
        ], $extra));
    }

    public function test_export_semua_karyawan_mengikuti_format_absensi_detail_dan_mengecualikan_grp_jkt(): void
    {
        $arwani = $this->employee('50024', 'MUHAMAD ARWANI');
        $fatkur = $this->employee('50030', 'FATKUR ROHMAN');
        $jakarta = $this->employee('50026', 'JKT EXCLUDED');
        $this->employee('50099', 'TANPA ROSTER');

        $this->roster($arwani, '2026-10-25');
        $this->roster($fatkur, '2026-10-25');
        $this->roster($jakarta, '2026-10-25');

        EmployeeGroup::create([
            'employee_id' => $jakarta->id,
            'reference_code' => 'GRP-JKT',
        ]);

        $this->prepare($arwani, '2026-10-25', 'off');
        $this->prepare($arwani, '2026-10-26', 'hadir', [
            'check_in' => '2026-10-26 13:51:00',
            'check_out' => '2026-10-26 23:51:00',
            'overtime' => 120,
            'overtime_count' => 210,
        ]);
        $this->prepare($arwani, '2026-10-27', 'hadir', [
            'check_in' => '2026-10-27 13:40:00',
            'check_out' => '2026-10-27 00:51:00',
            'overtime' => 30,
            'overtime_count' => 30,
        ]);
        $this->prepare($arwani, '2026-10-28', 'ct');
        $this->prepare($arwani, '2026-10-29', 'skt');
        $this->prepare($arwani, '2026-10-30', 'absent');
        $this->prepare($arwani, '2026-10-31', 'itm');
        $this->prepare($arwani, '2026-11-01', 'hadir', [
            'check_in' => '2026-11-01 07:00:00',
            'check_out' => '2026-11-01 15:00:00',
            'overtime' => 60,
            'overtime_count' => 60,
        ]);
        // 2026-11-02 sengaja tanpa record.

        $this->prepare($fatkur, '2026-10-25', 'off');

        $response = $this->actingAs($this->user, 'sanctum')
            ->get('/api/v1/attendance/prepare/overtime-detail/export-all?start_date=2026-10-25&end_date=2026-11-24');

        $response->assertOk();
        $response->assertHeader(
            'content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );

        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('Detail Absensi', $sheet->getTitle());
        $this->assertSame('NIP', $sheet->getCell('A1')->getValue());
        $this->assertNull($sheet->getCell('G1')->getValue());

        $this->assertSame('50024', (string) $sheet->getCell('A2')->getValue());
        $this->assertSame('MUHAMAD ARWANI', $sheet->getCell('B2')->getValue());
        $this->assertSame('Sun, 25 Oct 2026', $sheet->getCell('C2')->getValue());
        $this->assertSame('Off', $sheet->getCell('D2')->getValue());
        $this->assertSame('Off', $sheet->getCell('E2')->getValue());
        $this->assertSame('-', $sheet->getCell('F2')->getValue());

        $this->assertSame('13:51', $sheet->getCell('D3')->getValue());
        $this->assertSame('23:51', $sheet->getCell('E3')->getValue());
        $this->assertSame('2 jam', $sheet->getCell('F3')->getValue());
        $this->assertSame('3.5 jam', $sheet->getCell('G3')->getValue());
        $this->assertSame('0.5 jam', $sheet->getCell('F4')->getValue());
        $this->assertSame('Cuti', $sheet->getCell('D5')->getValue());
        $this->assertSame('Sakit', $sheet->getCell('D6')->getValue());
        $this->assertSame('Alfa', $sheet->getCell('D7')->getValue());
        $this->assertSame('Izin', $sheet->getCell('D8')->getValue());
        $this->assertSame('1 jam', $sheet->getCell('F9')->getValue());
        $this->assertSame('Alfa', $sheet->getCell('D10')->getValue());

        $this->assertNotSame('center', $sheet->getCell('C2')->getStyle()->getAlignment()->getHorizontal());
        $this->assertSame('center', $sheet->getCell('D2')->getStyle()->getAlignment()->getHorizontal());
        $this->assertEquals(22, $sheet->getRowDimension(33)->getRowHeight());

        $this->assertSame('TOTAL', $sheet->getCell('A33')->getValue());
        $this->assertSame('3.5 jam', $sheet->getCell('F33')->getValue());
        $this->assertSame('5 jam', $sheet->getCell('G33')->getValue());
        $this->assertContains('A33:E33', $sheet->getMergeCells());

        $this->assertNull($sheet->getCell('A34')->getValue());
        $this->assertNull($sheet->getCell('A35')->getValue());

        $this->assertSame('NIP', $sheet->getCell('A36')->getValue());
        $this->assertSame('50030', (string) $sheet->getCell('A37')->getValue());
        $this->assertSame('0 jam', $sheet->getCell('F68')->getValue());

        $this->assertNotContains('JKT EXCLUDED', array_column($sheet->toArray(), 1));
        $this->assertSame(68, $sheet->getHighestRow());
    }
}
