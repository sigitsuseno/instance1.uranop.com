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
 * Yang dijaga: berkasnya .xlsx, header persis sembilan kolom template HR, dan
 * nilainya terpetakan ke kolom yang benar (Tunjangan Skill ← tunjangan,
 * Insentive selalu 0 karena belum ada kolomnya).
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

    public function test_export_menghasilkan_berkas_xlsx_dengan_sembilan_kolom_template(): void
    {
        $employee = $this->employee('Budi Santoso', '0012345');
        $this->salary($employee);

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/employees/salaries/export');

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame([
            'NIP',
            'Gaji Pokok',
            'Tunjangan Skill',
            'Insentive',
            'Premi',
            'Tanggal Efektif',
            'Tanggal Akhir',
            'Nomer Surat',
            'Alasan',
        ], $sheet->rangeToArray('A1:I1')[0]);

        // NIP berawalan nol harus tetap teks.
        $this->assertSame('0012345', $sheet->getCell('A2')->getValue());
        $this->assertSame('Budi Santoso', $employee->name);

        $this->assertEquals(3_000_000, $sheet->getCell('B2')->getValue());
        $this->assertEquals(150_000, $sheet->getCell('C2')->getValue());
        $this->assertNotNull($sheet->getCell('D2')->getValue());
        $this->assertEquals(0, $sheet->getCell('D2')->getValue());
        $this->assertEquals(500_000, $sheet->getCell('E2')->getValue());

        $this->assertSame('2026-10-01', ExcelDate::excelToDateTimeObject($sheet->getCell('F2')->getValue())->format('Y-m-d'));
        $this->assertSame('2026-10-31', ExcelDate::excelToDateTimeObject($sheet->getCell('G2')->getValue())->format('Y-m-d'));

        $this->assertSame('SE/01/X/2026', $sheet->getCell('H2')->getValue());
        $this->assertSame('Penyesuaian tunjangan skill', $sheet->getCell('I2')->getValue());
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

        $this->assertSame(2, $sheet->getHighestRow());
        $this->assertSame('0012345', $sheet->getCell('A2')->getValue());

        $onlyInactive = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/employees/salaries/export?is_active=0');

        $onlyInactive->assertOk();
        $sheetInactive = IOFactory::load($onlyInactive->getFile()->getPathname())->getActiveSheet();

        $this->assertSame(2, $sheetInactive->getHighestRow());
        $this->assertSame('0067890', $sheetInactive->getCell('A2')->getValue());
    }

    public function test_export_menolak_pemanggil_tanpa_login(): void
    {
        $this->getJson('/api/v1/employees/salaries/export')->assertUnauthorized();
    }
}
