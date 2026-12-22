<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeSalary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Tests\TestCase;

/**
 * Export gaji karyawan di /admin/employees/salaries.
 *
 * Yang dijaga: berkasnya .xlsx dengan bentuk sample_data/template_gaji.xlsx —
 * judul "Gaji Karyawan" di baris 1 (merge A1:H1), header delapan kolom di
 * baris 2, data mulai baris 3, dan nilainya terpetakan ke kolom yang benar
 * (TUNJANGAN ← tunjangan, INSENTIF selalu 0 karena belum ada kolomnya).
 */
class EmployeeSalaryExportTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name = 'Test HR'): User
    {
        return User::create([
            'name' => $name,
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

    private function salary(Employee $employee, array $attributes = []): EmployeeSalary
    {
        return EmployeeSalary::create(array_merge([
            'employee_id' => $employee->id,
            'base_salary' => 3_000_000,
            'tunjangan' => 150_000,
            'premi' => 500_000,
            'effective_date' => '2026-10-01',
            'end_date' => '2026-10-31',
            'change_type' => 'adjustment',
            'letter_number' => 'SE/01/X/2026',
            'reason' => 'Penyesuaian tunjangan skill',
            'is_active' => true,
        ], $attributes));
    }

    public function test_export_menghasilkan_berkas_xlsx_sesuai_template_gaji(): void
    {
        $employee = $this->employee('Budi Santoso', '0012345');
        $this->salary($employee);

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/employees/salaries/export');

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('Gaji Karyawan', $sheet->getTitle());
        $this->assertSame('Gaji Karyawan', $sheet->getCell('A1')->getValue());
        $this->assertContains('A1:H1', array_map('strval', $sheet->getMergeCells()));

        $this->assertSame([
            'NIP',
            'NAMA',
            'GAJI POKOK',
            'TUNJANGAN',
            'PREMI',
            'INSENTIF',
            'TANGGAL EFEKTIF',
            'END_DATE',
        ], $sheet->rangeToArray('A2:H2')[0]);

        // NIP berawalan nol harus tetap teks.
        $this->assertSame('0012345', $sheet->getCell('A3')->getValue());
        $this->assertSame('Budi Santoso', $sheet->getCell('B3')->getValue());

        $this->assertEquals(3_000_000, $sheet->getCell('C3')->getValue());
        $this->assertEquals(150_000, $sheet->getCell('D3')->getValue());
        $this->assertEquals(500_000, $sheet->getCell('E3')->getValue());
        $this->assertEquals(0, $sheet->getCell('F3')->getValue());

        $this->assertSame('2026-10-01', ExcelDate::excelToDateTimeObject($sheet->getCell('G3')->getValue())->format('Y-m-d'));
        $this->assertSame('2026-10-31', ExcelDate::excelToDateTimeObject($sheet->getCell('H3')->getValue())->format('Y-m-d'));

        $this->assertSame('dd-mm-yyyy', $sheet->getStyle('G3')->getNumberFormat()->getFormatCode());
        $this->assertSame('dd-mm-yyyy', $sheet->getStyle('H3')->getNumberFormat()->getFormatCode());
        $this->assertSame('#,##0', $sheet->getStyle('C3')->getNumberFormat()->getFormatCode());
    }

    public function test_filter_pencarian_dan_status_ikut_dipakai_saat_export(): void
    {
        $budi = $this->employee('Budi Santoso', '0012345');
        $siti = $this->employee('Siti Aminah', '0067890');

        $this->salary($budi, ['is_active' => true]);
        $this->salary($siti, ['is_active' => false]);

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/employees/salaries/export?search=Budi');

        $response->assertOk();

        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame(3, $sheet->getHighestRow());
        $this->assertSame('0012345', $sheet->getCell('A3')->getValue());

        $onlyInactive = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/employees/salaries/export?is_active=0');

        $onlyInactive->assertOk();
        $sheetInactive = IOFactory::load($onlyInactive->getFile()->getPathname())->getActiveSheet();

        $this->assertSame(3, $sheetInactive->getHighestRow());
        $this->assertSame('0067890', $sheetInactive->getCell('A3')->getValue());
    }

    public function test_export_menolak_pemanggil_tanpa_login(): void
    {
        $this->getJson('/api/v1/employees/salaries/export')->assertUnauthorized();
    }
}
