# Export Excel Rekap Cuti Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menambahkan export Excel pada halaman `/admin/leave/recap` yang menghasilkan rekap cuti bulanan berlayout seperti `sample_data/REKAP CUTI 2026-2027 .xlsx`.

**Architecture:** Perhitungan di `LeaveRecapService` (murni data, mudah diuji), presentasi workbook di `LeaveRecapExport` (FromArray + AfterSheet), controller hanya validasi → service → `Excel::download`. Frontend menambah satu tombol yang mengunduh via `fetch` + Blob.

**Tech Stack:** PHP 8.4, Laravel, `maatwebsite/excel` (PhpSpreadsheet), Vue 3, PHPUnit + sqlite in-memory.

**Spec:** `docs/superpowers/specs/2026-12-14-leave-recap-excel-export-design.md`

## Global Constraints

- Endpoint: `GET /api/v1/leave/export/recap?leave_period_id=…`, middleware `auth:sanctum`.
- Jangan mengubah skema database atau data.
- Jangan menjalankan Pint massal (`vendor/bin/pint` pada seluruh repo).
- Jangan commit kecuali diminta pemilik repo; langkah commit sengaja tidak ada.
- Label/bagian persis: `A. JAKARTA`, `B. ALL IN`, `C. PRINTING`.
- Tipe cuti dipetakan lewat `leave_types.code`: `CT`, `CM`, `CKM`, `CH`, `CTM`.
- Test dijalankan dengan `php artisan test --filter=<NamaTest>`.

## Review Focus

- Pengajuan cuti yang melewati dua bulan (mis. 30 Mar–2 Apr) harus terbagi
  `2026-03 => 2`, `2026-04 => 2`; bukan seluruhnya di bulan awal.
- Karyawan yang punya `GRP-JKT` sekaligus `GRP-ALLIN` hanya muncul sekali, di
  `A. JAKARTA`.
- Karyawan aktif tanpa grup terkait (mis. `BPJS-PROD`) tetap muncul, di
  `C. PRINTING`.
- Pengajuan `pending`/`rejected` serta tipe `SKT`/`ITM`/`IMT` tidak boleh
  menambah kolom bulan, PP, maupun mengurangi Sisa.
- Periode 12 bulan (Apr–Mar) dan 13 bulan (Mar–Mar) harus menghasilkan jumlah
  kolom, merge, dan posisi kolom PP yang benar; tidak boleh ada sel bergeser.

---

### Task 1: Perhitungan rekap (`LeaveRecapService`)

**Files:**
- Create: `app/Modules/Leave/Services/LeaveRecapService.php`
- Test: `tests/Feature/LeaveRecapServiceTest.php`

**Interfaces:**
- Consumes: `App\Modules\Employee\Models\Employee` (relasi `groups`, `position`,
  `department`), `App\Modules\Settings\Models\EmployeeGroup`,
  `App\Modules\Leave\Models\{LeaveType, LeavePolicy, LeavePeriod, EmployeeLeave, LeaveRequest}`.
- Produces: `App\Modules\Leave\Services\LeaveRecapService::build(LeavePeriod $period, \Carbon\Carbon $printDate): array`
  dengan bentuk:

```php
[
  'company' => ?string,                 // Company::first()->name
  'title' => string,                    // REKAPAN CUTI {tahun awal} BERLAKU SAMPAI LEBARAN {tahun akhir}
  'print_date' => Carbon,
  'months' => [ ['key' => '2026-03', 'label' => 'MARET'], ... ],   // inklusif dari bulan awal s.d. bulan akhir periode
  'pp_columns' => [
     ['key' => 'menikah', 'label' => 'Menikah', 'days' => 3],
     ['key' => 'meninggal_kandung', 'label' => 'Meninggal (kandung)', 'days' => 2],
     ['key' => 'meninggal_serumah', 'label' => 'Meninggal (serumah)', 'days' => 1],
     ['key' => 'hajatan', 'label' => 'Hajatan', 'days' => 2],
     ['key' => 'istri_melahirkan', 'label' => 'Istri Melahirkan', 'days' => 2],
  ],
  'default_quota' => ?int,              // LeavePolicy tipe CT -> entitlement_days
  'sections' => [                        // hanya bagian yang punya baris
     ['label' => 'A. JAKARTA', 'rows' => [
        [
          'no' => 1, 'nip' => string, 'name' => string, 'position' => string,
          'join_date' => ?string,        // Y-m-d
          'months_of_service' => ?int,
          'quota' => float, 'balance' => float,
          'monthly' => ['2026-03' => 2, ...],  // semua key bulan, 0 bila kosong
          'pp' => ['menikah' => 0, 'meninggal_kandung' => 0, 'meninggal_serumah' => 0, 'hajatan' => 0, 'istri_melahirkan' => 0],
        ],
     ]],
  ],
]
```

- [ ] **Step 1: Tulis test yang gagal**

Buat `tests/Feature/LeaveRecapServiceTest.php`:

```php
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
```

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=LeaveRecapServiceTest`
Expected: FAIL — `Class "App\Modules\Leave\Services\LeaveRecapService" not found`.

- [ ] **Step 3: Implementasikan `LeaveRecapService`**

Buat `app/Modules/Leave/Services/LeaveRecapService.php`. Isi:

- Konstanta `SECTIONS = ['A. JAKARTA' => ['GRP-JKT'], 'B. ALL IN' => ['GRP-ALLIN','GRP-GD','GRP-SPR','GRP-SPC'], 'C. PRINTING' => ['GRP-PS1','GRP-SS']]`
  dan `PP_TYPES = ['CM' => 'menikah', 'CKM' => 'meninggal_kandung', 'CH' => 'hajatan', 'CTM' => 'istri_melahirkan']`.
- Konstanta label bulan Indonesia `1 => 'JANUARI' … 12 => 'DESEMBER'`.
- `build()` melakukan:
  1. `LeaveType::whereIn('code', ['CT','CM','CKM','CH','CTM'])->pluck('id','code')`.
  2. `$employees = Employee::with(['groups','position','department'])->where('is_active', true)->get()`.
  3. Kuota per karyawan: `EmployeeLeave` periode ini, tipe CT, `transaction_type = 'increment'`, `groupBy('employee_id')`, `sum(amount)` → map.
  4. `LeaveRequest` periode ini, `status = 'approved'`, tipe ada di peta → ambil `employee_id, leave_type_id, start_date, end_date, days_requested`.
  5. Daftar bulan: mulai `$period->start_date->copy()->startOfMonth()` s.d. `$period->end_date->copy()->startOfMonth()`, pakai `addMonthNoOverflow()`.
  6. Untuk tiap karyawan tentukan label bagian dengan prioritas urutan `SECTIONS` (`collect($codes)->intersect(...)`); default `C. PRINTING`.
  7. Agregasi CT: untuk setiap hari `i = 0..days_requested-1`, tanggal `start_date + i`, hanya dihitung bila di dalam rentang periode, tambah `monthly[Y-m]`. Total used = jumlah `days_requested` seluruh CT approved (sama dengan halaman Saldo Cuti).
  8. Agregasi PP: jumlahkan `days_requested` per pemetaan `PP_TYPES`.
  9. `quota` = nilai map (default 0.0), `balance` = `max(0, quota - used)`, `position` = `position?->name ?? department?->name ?? ''`, `months_of_service` = `join_date ? (int) floor(join_date->diffInMonths($printDate)) : null`.
  10. Urutkan tiap bagian: `join_date` naik (null di akhir), lalu `name`; buang bagian tanpa baris; beri `no` berurutan dari 1 lintas bagian.
  11. `default_quota` = `LeavePolicy::where('leave_type_id', CT)->value('entitlement_days')`.
  12. `company` = `Company::first()?->name`, `title` = `REKAPAN CUTI {start_date->year} BERLAKU SAMPAI LEBARAN {end_date->year}`.

Jangan memakai query per karyawan di dalam loop; satu query per tabel.

- [ ] **Step 4: Jalankan test, pastikan lulus**

Run: `php artisan test --filter=LeaveRecapServiceTest`
Expected: PASS (5 tests).

---

### Task 2: Kelas export, endpoint, dan route

**Files:**
- Create: `app/Modules/Leave/Exports/LeaveRecapExport.php`
- Modify: `app/Modules/Leave/Controllers/Api/V1/LeaveApiController.php` (tambah `use`, satu method `exportRecap`)
- Modify: `app/Modules/Leave/Routes/api.php:55-59` (tambah satu route)
- Test: `tests/Feature/LeaveRecapExportTest.php`

**Interfaces:**
- Consumes: `LeaveRecapService::build()` (bentuk data di Task 1).
- Produces: `LeaveRecapExport::__construct(array $data)`; route
  `GET /api/v1/leave/export/recap?leave_period_id={id}`.

- [ ] **Step 1: Tulis test yang gagal**

Buat `tests/Feature/LeaveRecapExportTest.php` (helper setup sama seperti
Task 1; tambahkan `Company::create(['name' => 'PT. KEMILAU UNGARAN SUKSES'])`
dan user seperti `tests/Feature/RawKehadiranTest.php:18-29`):

```php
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
```

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=LeaveRecapExportTest`
Expected: FAIL — route 404 / class belum ada.

- [ ] **Step 3: Implementasikan `LeaveRecapExport`**

Buat `app/Modules/Leave/Exports/LeaveRecapExport.php` dengan
`FromArray`, `WithColumnWidths`, `WithEvents`, `WithTitle`:

- Constructor menyimpan `$data`, menghitung `$monthCount`, `$ppStartIndex = 9 + $monthCount`
  (1-based; A=1), dan `$lastCol = Coordinate::stringFromColumnIndex(8 + $monthCount + 5)`,
  lalu membangun `$rows` + `$blocks` (daftar `['header_row' => int, 'data_end' => int]`).
- `array()` mengembalikan `$rows`. `title()` mengembalikan `REKAP CUTI`.
- Baris 1: `[0]` company, `[5]` catatan `> Suami/isteri, orang tua/mertua atau anak atau menantu meninggal dunia: 2 hari`, `[15]` `UU NO 6 TH 2023`.
- Baris 2: `[0]` title, `[5]` catatan `> Anggota keluarga dalam satu rumah meninggal dunia (Diluar suami,istri,anak,mertua) : 1 hari`.
- Baris 3: `[0]` label bagian pertama, `[5]` catatan `> Hajatan, Khitan, Baptis : 2 hari`.
- Baris 4: `[4]` tanggal cetak (`Date::PHPToExcel($data['print_date'])`).
- Untuk tiap bagian: bila bukan bagian pertama, sisipkan satu baris kosong lalu baris label di kolom A. Lalu tiga baris header:
  - header 1: `No, ID, Nama, Divisi, Tgl masuk, MASA KERJA, Hak Cuti, SISA CUTI`, `Rekap Penggunaan Cuti Tahunan (12)` di awal kolom bulan, `PERATURAN PERUSAHAAN (PP)` di `$ppStartIndex`.
  - header 2: label bulan di kolom bulan; label PP dari `pp_columns`.
  - header 3: `default_quota` di G, angka `days` PP di kolom PP.
- Lalu baris data: `no, nip, name, position, join_date Excel, months_of_service, quota, balance`, nilai bulan (`''` bila 0), nilai PP (`''` bila 0).
- `columnWidths()`: A 5.57, B 6.14, C 39.71, D 19, E 17.86, F 7.86, G 8.57, H 8.57, tiap kolom bulan 6.14, PP `[8.57, 10, 10, 8, 9.14]`.
- `registerEvents()` `AfterSheet`:
  - font default Calibri 10 untuk seluruh rentang; A1 bold 18; A2 Arial 11 bold; baris label bagian bold 12; catatan F1:F3 Arial 8 bold; `P1` bold 14 center.
  - `mergeCells('P1:S3')`.
  - per blok header `h`: merge `A-F` dan `H` dari `h` ke `h+2`, `G` dari `h` ke `h+1`,
    `I{h}:{kolomBulanAkhir}{h}`, `{PP awal}{h}:{lastCol}{h}`, tiap kolom bulan `h+1:h+2`,
    tiap kolom PP `h+1:h+2`.
  - border tipis `A{h}:{lastCol}{data_end}`, header bold + center + wrap, data center kecuali C dan D rata kiri.
  - tinggi baris: 1→23.25, 2→18.75, 3→21.75, 4→21.75, header→15/21.75/16.5, data→15.
  - `getPageSetup()->setOrientation(LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0)`.
- Kolom E data memakai format `DD/MM/YYYY`.

- [ ] **Step 4: Tambahkan method controller dan route**

Di `LeaveApiController`:

```php
use App\Modules\Leave\Services\LeaveRecapService;
use App\Modules\Leave\Exports\LeaveRecapExport;
use Carbon\Carbon;

public function exportRecap(Request $request, LeaveRecapService $recapService)
{
    $validated = $request->validate([
        'leave_period_id' => 'required|exists:leave_periods,id',
    ]);

    $period = LeavePeriod::findOrFail($validated['leave_period_id']);
    $data = $recapService->build($period, Carbon::today());

    $filename = 'Rekap_Cuti_'.str_replace([' ', '/'], '_', $period->name).'.xlsx';

    return Excel::download(new LeaveRecapExport($data), $filename);
}
```

Di `app/Modules/Leave/Routes/api.php` blok Export routes tambahkan:

```php
Route::get('export/recap', [\App\Modules\Leave\Controllers\Api\V1\LeaveApiController::class, 'exportRecap']);
```

- [ ] **Step 5: Jalankan test, pastikan lulus**

Run: `php artisan test --filter=LeaveRecapExportTest`
Expected: PASS (4 tests).

---

### Task 3: Tombol export di halaman Rekap Cuti

**Files:**
- Modify: `resources/js/Pages/Admin/Leave/Recap.vue` (header periode baris 8-21, script baris 104-208)

**Interfaces:**
- Consumes: route Task 2, `resources/js/utils/contentDisposition.js` → `filenameFromContentDisposition(header, fallback)`.
- Produces: tombol `Export Excel` yang mengunduh berkas.

- [ ] **Step 1: Tambah tombol di template**

Pada blok `div.w-72` di header, ubah menjadi baris fleksibel berisi select
peristiwa yang sudah ada + tombol:

```vue
<BaseButton
  variant="success"
  :loading="exporting"
  :disabled="!selectedPeriodId"
  @click="exportRecapExcel"
>
  <template #icon-left><i class="bx bx-download text-base"></i></template>
  Export Excel
</BaseButton>
```

- [ ] **Step 2: Tambah state dan fungsi unduh**

Di `<script setup>` tambahkan `import { filenameFromContentDisposition } from '../../../utils/contentDisposition'`,
`const exporting = ref(false)`, dan:

```js
async function exportRecapExcel() {
  if (!selectedPeriodId.value) {
    notify.error('Pilih periode terlebih dahulu.')
    return
  }

  exporting.value = true
  try {
    const token = localStorage.getItem('token')
    const response = await fetch(
      `/api/v1/leave/export/recap?leave_period_id=${selectedPeriodId.value}`,
      { headers: { 'Authorization': `Bearer ${token}` } }
    )
    if (!response.ok) throw new Error('Gagal export')

    const filename = filenameFromContentDisposition(
      response.headers.get('content-disposition') || '',
      'Rekap Cuti.xlsx'
    )
    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', filename)
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
  } catch (e) {
    notify.error('Gagal export Excel: ' + e.message)
  } finally {
    exporting.value = false
  }
}
```

- [ ] **Step 3: Build frontend**

Run: `npm run build`
Expected: selesai tanpa error Vite.

---

### Task 4: Verifikasi akhir

**Files:** tidak ada file baru.

- [ ] **Step 1: Jalankan seluruh test terkait cuti**

Run: `php artisan test --filter="LeaveRecap|LeaveBalances|Leave"`
Expected: PASS untuk seluruh test cuti yang sudah ada; tidak ada regresi.

- [ ] **Step 2: Cek data nyata periode 2026-2027**

Run:

```bash
php artisan tinker --execute="
\$p = App\Modules\Leave\Models\LeavePeriod::find(2);
\$d = (new App\Modules\Leave\Services\LeaveRecapService())->build(\$p, now());
foreach (\$d['sections'] as \$s) { echo \$s['label'].' = '.count(\$s['rows']).' karyawan'.PHP_EOL; }
echo 'months = '.count(\$d['months']).PHP_EOL;
"
```

Expected: tiga bagian muncul (JAKARTA/ALL IN/PRINTING), total baris = 239
karyawan aktif, `months = 13`.

- [ ] **Step 3: Laporkan hasil**

Sebutkan jumlah test lulus, hasil build, dan jumlah karyawan per bagian.
Jangan commit; tunggu instruksi pemilik repo.
