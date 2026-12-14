<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Leave\Models\EmployeeLeave;
use App\Modules\Leave\Models\LeavePeriod;
use App\Modules\Leave\Models\LeavePolicy;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Organization\Models\Company;
use App\Modules\Settings\Models\EmployeeGroup;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeaveRecapExportTest extends TestCase
{
    use RefreshDatabase;

    private array $types = [];
    private LeavePeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CT' => 'decrement', 'CM' => 'none', 'CKM' => 'none', 'CH' => 'none', 'CTM' => 'none', 'SKT' => 'none'] as $code => $balance) {
            $this->types[$code] = LeaveType::create([
                'code' => $code,
                'name' => $code,
                'category' => $code === 'SKT' ? 'sick' : 'leave',
                'balance_type' => $balance,
            ]);
        }

        LeavePolicy::create([
            'uuid' => (string) Str::uuid(),
            'leave_type_id' => $this->types['CT']->id,
            'name' => 'Kebijakan Cuti Tahunan Standar',
            'entitlement_days' => 12,
        ]);

        $this->period = LeavePeriod::create([
            'name' => 'Periode 2026-2027 (Pasca Lebaran)',
            'start_date' => '2026-03-20',
            'end_date' => '2027-03-08',
            'status' => 'active',
        ]);

        Company::create(['name' => 'PT. KEMILAU UNGARAN SUKSES']);
    }

    private function user(): User
    {
        return User::create([
            'name' => 'Test HR',
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
        ]);
    }

    private function employee(string $name, ?string $join = '2020-01-01', array $groups = []): Employee
    {
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'employee_code' => 'EMP-'.Str::upper(Str::random(6)),
            'nip' => (string) random_int(100, 999),
            'name' => $name,
            'gender' => 'L',
            'employment_status' => 'permanent',
            'join_date' => $join,
            'is_active' => true,
        ]);

        foreach ($groups as $code) {
            EmployeeGroup::create(['employee_id' => $employee->id, 'reference_code' => $code]);
        }

        return $employee;
    }

    private function quota(Employee $employee, float $days): void
    {
        EmployeeLeave::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $this->types['CT']->id,
            'leave_period_id' => $this->period->id,
            'transaction_type' => 'increment',
            'amount' => $days,
        ]);
    }

    private function request(Employee $employee, string $code, string $start, string $end, int $days, string $status = 'approved'): void
    {
        LeaveRequest::create([
            'uuid' => (string) Str::uuid(),
            'employee_id' => $employee->id,
            'leave_type_id' => $this->types[$code]->id,
            'leave_period_id' => $this->period->id,
            'start_date' => $start,
            'end_date' => $end,
            'days_requested' => $days,
            'status' => $status,
        ]);

        // Produksi memotong amount pada record saldo saat cuti tahunan disetujui
        // (LeaveRequestService::decrementBalance), jadi fixture harus sama.
        if ($status === 'approved' && $code === 'CT') {
            $record = EmployeeLeave::where('employee_id', $employee->id)
                ->where('leave_type_id', $this->types['CT']->id)
                ->where('leave_period_id', $this->period->id)
                ->first();

            if ($record) {
                $record->update(['amount' => max(0, (float) $record->amount - $days)]);
            }
        }
    }

    public function test_export_menghasilkan_berkas_sesuai_sample(): void
    {
        $employee = $this->employee('BUDI', '2020-01-01', ['GRP-JKT']);
        $this->quota($employee, 12);
        $this->request($employee, 'CT', '2026-03-30', '2026-03-31', 2);

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/leave/export/recap?leave_period_id='.$this->period->id);

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString(
            'Rekap_Cuti_Periode_2026-2027_(Pasca_Lebaran).xlsx',
            (string) $response->headers->get('content-disposition')
        );

        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('REKAP CUTI', $sheet->getTitle());
        $this->assertSame('PT. KEMILAU UNGARAN SUKSES', $sheet->getCell('A1')->getValue());
        $this->assertSame('REKAPAN CUTI 2026 BERLAKU SAMPAI LEBARAN 2027', $sheet->getCell('A2')->getValue());
        $this->assertSame('A. JAKARTA', $sheet->getCell('A3')->getValue());

        $this->assertSame('No', $sheet->getCell('A5')->getValue());
        $this->assertSame('Rekap Penggunaan Cuti Tahunan (12)', $sheet->getCell('I5')->getValue());
        $this->assertSame('PERATURAN PERUSAHAAN (PP)', $sheet->getCell('V5')->getValue());
        $this->assertSame('MARET', $sheet->getCell('I6')->getValue());
        $this->assertSame('MARET', $sheet->getCell('U6')->getValue());
        $this->assertSame('Menikah', $sheet->getCell('V6')->getValue());
        $this->assertSame(12, (int) $sheet->getCell('G7')->getValue());

        $this->assertSame(1, (int) $sheet->getCell('A8')->getValue());
        $this->assertSame('BUDI', $sheet->getCell('C8')->getValue());
        $this->assertSame(12.0, (float) $sheet->getCell('G8')->getValue());
        $this->assertSame(10.0, (float) $sheet->getCell('H8')->getValue());
        $this->assertSame(2, (int) $sheet->getCell('I8')->getValue());
        $this->assertSame('', (string) $sheet->getCell('J8')->getValue());
    }

    public function test_export_tanpa_karyawan_tetap_berhasil(): void
    {
        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/leave/export/recap?leave_period_id='.$this->period->id);

        $response->assertOk();
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('PT. KEMILAU UNGARAN SUKSES', $sheet->getCell('A1')->getValue());
        $this->assertSame(4, $sheet->getHighestRow());
    }

    public function test_export_periode_12_bulan_menggeser_kolom_pp(): void
    {
        $this->employee('DUA BELAS', '2020-01-01', ['GRP-PS1']);

        $period = LeavePeriod::create([
            'name' => 'Periode 2025-2026',
            'start_date' => '2025-04-10',
            'end_date' => '2026-03-18',
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/leave/export/recap?leave_period_id='.$period->id);

        $response->assertOk();
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('APRIL', $sheet->getCell('I6')->getValue());
        $this->assertSame('MARET', $sheet->getCell('T6')->getValue());
        $this->assertSame('PERATURAN PERUSAHAAN (PP)', $sheet->getCell('U5')->getValue());
        $this->assertSame('Menikah', $sheet->getCell('U6')->getValue());
        $this->assertSame('Istri Melahirkan', $sheet->getCell('Y6')->getValue());
    }

    public function test_export_menolak_tanpa_login(): void
    {
        $this->getJson('/api/v1/leave/export/recap?leave_period_id=1')->assertUnauthorized();
    }

    public function test_export_menulis_tanggal_cetak_berformat(): void
    {
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->employee('TANGGAL', '2020-01-01', ['GRP-PS1']);

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/leave/export/recap?leave_period_id='.$this->period->id);

        $response->assertOk();
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('13/12/2026', $sheet->getCell('E4')->getFormattedValue());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
