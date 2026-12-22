<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeSalary;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Import gaji karyawan di /admin/employees/salaries/import memakai bentuk
 * sample_data/template_gaji.xlsx: judul di baris 1, header di baris 2, data
 * mulai baris 3. Semua baris disimpan sebagai riwayat dan is_active mengikuti
 * rentang tanggal efektif s/d end_date terhadap hari ini.
 */
class EmployeeSalaryImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/employees/salaries/import';

    private array $createdPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach ($this->createdPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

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

    /**
     * @param  array<int, array{0:string,1:string,2:float,3:float,4:float,5:float,6:string,7:string}>  $rows
     */
    private function workbook(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Gaji Karyawan');

        $sheet->setCellValue('A1', 'Gaji Karyawan');
        $sheet->mergeCells('A1:H1');

        $headings = [
            'NIP',
            'NAMA',
            'GAJI POKOK',
            'TUNJANGAN',
            'PREMI',
            'INSENTIF',
            'TANGGAL EFEKTIF',
            'END_DATE',
        ];
        foreach ($headings as $index => $heading) {
            $sheet->setCellValue([$index + 1, 2], $heading);
        }

        $rowNumber = 3;
        foreach ($rows as $row) {
            $sheet->setCellValueExplicit([1, $rowNumber], $row[0], DataType::TYPE_STRING);
            $sheet->setCellValue([2, $rowNumber], $row[1]);
            $sheet->setCellValue([3, $rowNumber], $row[2]);
            $sheet->setCellValue([4, $rowNumber], $row[3]);
            $sheet->setCellValue([5, $rowNumber], $row[4]);
            $sheet->setCellValue([6, $rowNumber], $row[5]);
            $sheet->setCellValue([7, $rowNumber], ExcelDate::PHPToExcel(Carbon::parse($row[6])));
            $sheet->setCellValue([8, $rowNumber], ExcelDate::PHPToExcel(Carbon::parse($row[7])));
            $rowNumber++;
        }

        $path = tempnam(sys_get_temp_dir(), 'gaji').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->createdPaths[] = $path;

        return $path;
    }

    private function import(string $path, User $user)
    {
        // UploadedFile::move() memindahkan berkas sumber — pakai salinan baru.
        $copy = tempnam(sys_get_temp_dir(), 'upload').'.xlsx';
        copy($path, $copy);
        $this->createdPaths[] = $copy;

        return $this->actingAs($user, 'sanctum')->post(self::URL, [
            'file' => new UploadedFile($copy, 'template_gaji.xlsx', null, null, true),
        ]);
    }

    public function test_import_template_menyimpan_semua_baris_dan_aktif_berdasarkan_tanggal(): void
    {
        $employee = $this->employee('PUTRI FAHMA RISMAWATI', '22');

        $path = $this->workbook([
            ['22', 'PUTRI FAHMA RISMAWATI', 2404632, 0, 0, 0, '2025-09-25', '2025-12-31'],
            ['22', 'PUTRI FAHMA RISMAWATI', 2595368, 50000, 100000, 0, '2026-01-01', '2026-12-31'],
        ]);

        $response = $this->import($path, $this->user());

        $response->assertOk();
        $response->assertJson([
            'stats' => ['total' => 2, 'success' => 2, 'failed' => 0],
        ]);

        $salaries = EmployeeSalary::where('employee_id', $employee->id)
            ->orderBy('effective_date')
            ->get();

        $this->assertCount(2, $salaries);

        $old = $salaries[0];
        $this->assertEquals(2404632, (float) $old->base_salary);
        $this->assertSame('2025-09-25', $old->effective_date->format('Y-m-d'));
        $this->assertSame('2025-12-31', $old->end_date->format('Y-m-d'));
        $this->assertFalse($old->is_active);
        $this->assertSame('initial', $old->change_type);
        $this->assertEquals(0, (float) $old->previous_basic_salary);

        $current = $salaries[1];
        $this->assertEquals(2595368, (float) $current->base_salary);
        $this->assertEquals(50000, (float) $current->tunjangan);
        $this->assertEquals(100000, (float) $current->premi);
        $this->assertSame('2026-01-01', $current->effective_date->format('Y-m-d'));
        $this->assertSame('2026-12-31', $current->end_date->format('Y-m-d'));
        $this->assertTrue($current->is_active);
        $this->assertSame('increase', $current->change_type);
        $this->assertEquals(2404632, (float) $current->previous_basic_salary);
    }

    public function test_urutan_baris_acak_dan_status_aktif_mengikuti_tanggal(): void
    {
        $employee = $this->employee('ASEP', '1231');

        $path = $this->workbook([
            // Baris 2026 muncul lebih dulu di file.
            ['1231', 'ASEP', 2595368, 0, 0, 0, '2026-01-01', '2026-12-31'],
            ['1231', 'ASEP', 2404632, 0, 0, 0, '2025-01-01', '2025-12-31'],
            // Masih akan berlaku tahun depan → nonaktif.
            ['1231', 'ASEP', 3000000, 0, 0, 0, '2027-01-01', '2027-12-31'],
        ]);

        $response = $this->import($path, $this->user());
        $response->assertOk();

        $salaries = EmployeeSalary::where('employee_id', $employee->id)
            ->orderBy('effective_date')
            ->get();

        $this->assertCount(3, $salaries);
        $this->assertSame([false, true, false], $salaries->pluck('is_active')->all());

        // previous_basic_salary tetap mengikuti urutan tanggal efektif.
        $this->assertEquals(0, (float) $salaries[0]->previous_basic_salary);
        $this->assertEquals(2404632, (float) $salaries[1]->previous_basic_salary);
        $this->assertEquals(2595368, (float) $salaries[2]->previous_basic_salary);
        $this->assertSame('increase', $salaries[2]->change_type);
    }

    public function test_nip_tidak_dikenal_dilaporkan_sebagai_gagal(): void
    {
        $path = $this->workbook([
            ['999999', 'TIDAK ADA', 1000000, 0, 0, 0, '2026-01-01', '2026-12-31'],
        ]);

        $response = $this->import($path, $this->user());

        $response->assertStatus(422);
        $response->assertJson([
            'stats' => ['total' => 1, 'success' => 0, 'failed' => 1],
        ]);
        $this->assertSame(999999, (int) $response->json('errors.0.nik'));
    }
}
