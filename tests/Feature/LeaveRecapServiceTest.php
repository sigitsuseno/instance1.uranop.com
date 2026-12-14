<?php

namespace Tests\Feature;

use App\Modules\Employee\Models\Employee;
use App\Modules\Leave\Models\EmployeeLeave;
use App\Modules\Leave\Models\LeavePeriod;
use App\Modules\Leave\Models\LeavePolicy;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Services\LeaveRecapService;
use App\Modules\Settings\Models\EmployeeGroup;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeaveRecapServiceTest extends TestCase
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

    private function rowFor(array $data, string $name): array
    {
        foreach ($data['sections'] as $section) {
            foreach ($section['rows'] as $row) {
                if ($row['name'] === $name) {
                    return $row;
                }
            }
        }

        $this->fail("Baris {$name} tidak ditemukan");
    }

    public function test_memecah_cuti_tahunan_per_bulan_dan_menghitung_sisa(): void
    {
        $employee = $this->employee('BUDI');
        $this->quota($employee, 12);
        $this->request($employee, 'CT', '2026-03-30', '2026-04-02', 4);

        $data = (new LeaveRecapService())->build($this->period, Carbon::parse('2026-12-13'));
        $row = $this->rowFor($data, 'BUDI');

        $this->assertSame(13, count($data['months']));
        $this->assertSame('MARET', $data['months'][0]['label']);
        $this->assertSame('2026-03', $data['months'][0]['key']);
        $this->assertSame(2, $row['monthly']['2026-03']);
        $this->assertSame(2, $row['monthly']['2026-04']);
        $this->assertSame(12.0, (float) $row['quota']);
        $this->assertSame(8.0, (float) $row['balance']);
        $this->assertSame(83, $row['months_of_service']);
        $this->assertSame(12, $data['default_quota']);
    }

    public function test_karyawan_multigrup_hanya_muncul_di_jakarta(): void
    {
        $this->employee('JKT ALLIN', '2021-01-01', ['GRP-JKT', 'GRP-ALLIN']);
        $this->employee('ALLIN SAJA', '2021-01-01', ['GRP-ALLIN']);

        $data = (new LeaveRecapService())->build($this->period, Carbon::parse('2026-12-13'));

        $sections = collect($data['sections'])->mapWithKeys(fn ($s) => [$s['label'] => collect($s['rows'])->pluck('name')]);
        $this->assertContains('JKT ALLIN', $sections['A. JAKARTA']);
        $this->assertNotContains('JKT ALLIN', $sections['B. ALL IN']);
        $this->assertContains('ALLIN SAJA', $sections['B. ALL IN']);
    }

    public function test_karyawan_tanpa_grup_masuk_printing(): void
    {
        $this->employee('TANPA GRUP', '2021-01-01', ['BPJS-PROD']);

        $data = (new LeaveRecapService())->build($this->period, Carbon::parse('2026-12-13'));

        $printing = collect($data['sections'])->firstWhere('label', 'C. PRINTING');
        $this->assertNotNull($printing);
        $this->assertContains('TANPA GRUP', collect($printing['rows'])->pluck('name'));
    }

    public function test_pp_dipetakan_dan_tipe_lain_diabaikan(): void
    {
        $employee = $this->employee('PP TEST');
        $this->quota($employee, 12);
        $this->request($employee, 'CM', '2026-05-01', '2026-05-03', 3);
        $this->request($employee, 'CKM', '2026-06-01', '2026-06-02', 2);
        $this->request($employee, 'CH', '2026-07-01', '2026-07-02', 2);
        $this->request($employee, 'CTM', '2026-08-01', '2026-08-01', 1);
        $this->request($employee, 'CT', '2026-09-01', '2026-09-01', 1, 'pending');
        $this->request($employee, 'SKT', '2026-09-02', '2026-09-02', 1);

        $row = $this->rowFor((new LeaveRecapService())->build($this->period, Carbon::parse('2026-12-13')), 'PP TEST');

        $this->assertSame(3, $row['pp']['menikah']);
        $this->assertSame(2, $row['pp']['meninggal_kandung']);
        $this->assertSame(0, $row['pp']['meninggal_serumah']);
        $this->assertSame(2, $row['pp']['hajatan']);
        $this->assertSame(1, $row['pp']['istri_melahirkan']);
        $this->assertSame(0, $row['monthly']['2026-09']);
        $this->assertSame(12.0, (float) $row['balance']);
    }

    public function test_bulan_mengikuti_rentang_periode(): void
    {
        $period = LeavePeriod::create([
            'name' => 'Periode 2025-2026',
            'start_date' => '2025-04-10',
            'end_date' => '2026-03-18',
            'status' => 'active',
        ]);

        $data = (new LeaveRecapService())->build($period, Carbon::parse('2026-03-01'));

        $this->assertCount(12, $data['months']);
        $this->assertSame('APRIL', $data['months'][0]['label']);
        $this->assertSame('MARET', $data['months'][11]['label']);
        $this->assertSame('REKAPAN CUTI 2025 BERLAKU SAMPAI LEBARAN 2026', $data['title']);
    }
}
