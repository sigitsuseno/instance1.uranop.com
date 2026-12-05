# Roster Lembur dari employee_overtime — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menghasilkan file Excel roster absensi & lembur per tanggal untuk satu pay period, bersumber dari `employee_overtime`, dengan tata letak seperti `sample_data/data_november_gaji.xlsx`.

**Architecture:** Satu service membangun baris grid (nama, NIP, status/OT per tanggal) dari `employee_overtime`; satu class export Maatwebsite merender baris itu; satu method controller + route men-download-nya. Service dipisah supaya bisa diuji tanpa menghasilkan file biner.

**Tech Stack:** Laravel, Maatwebsite/Excel (PhpSpreadsheet), PHPUnit + `RefreshDatabase` (sqlite in-memory).

**Spec:** `docs/superpowers/specs/2026-12-02-employee-overtime-roster-export-design.md`

## Global Constraints

- Sumber data **hanya** `App\Modules\Attendance\Models\EmployeeOvertime`; jangan baca `AttendancePrepare`.
- NIP diambil dari `employees.nip` (bukan `employee_code`).
- Baris karyawan diurutkan berdasarkan nama A–Z.
- Karyawan tanpa record di periode itu tidak muncul; karyawan dengan `resign_date` < tanggal awal periode tidak muncul.
- Hari Minggu dengan `lembur` > 0 → status `LEM`; selain itu pakai
  `AttendanceRosterExport::shortStatus()`.
- Nilai OT = `round((float) $record->lembur, 1)`.
- Tanggal tanpa record → status `A`, OT `0`.
- Jangan jalankan Pint massal.

## Review Focus

- Karyawan dengan `nip` null harus tetap menghasilkan sel NIP kosong, bukan error.
- Karyawan yang punya record tapi `resign_date` sebelum periode harus dibuang.
- Tanggal yang tidak punya record (gap) harus muncul sebagai `A` / `0`, bukan menggeser kolom.
- Minggu dengan `lembur = 0` harus memakai status aslinya (mis. `OFF`), bukan `LEM`.
- Header tanggal harus berurutan tepat satu pasang kolom per tanggal (C/D untuk tanggal pertama, dst.).

---

### Task 1: Service pembentuk baris roster

**Files:**
- Create: `app/Modules/Attendance/Services/EmployeeOvertimeRosterService.php`
- Test: `tests/Feature/EmployeeOvertimeRosterExportTest.php` (buat file baru)

**Interfaces:**
- Consumes: `EmployeeOvertime`, `PayPeriod`, `Employee`, `AttendanceRosterExport::shortStatus(?string): string`
- Produces: `EmployeeOvertimeRosterService::build(int $periodId): array` returning
  `['rows' => array<int, array<int, string|float>>, 'dates' => string[], 'period_label' => string, 'filename' => string]`.
  `rows` item: `[name, nip, status_1, ot_1, status_2, ot_2, ...]`.

- [ ] **Step 1: Write the failing test**

```php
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
            'start_date' => '2026-10-25',
            'end_date' => '2026-11-24',
            'status' => 'open',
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
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=test_service_membangun_grid_roster_dari_employee_overtime`
Expected: FAIL — class `EmployeeOvertimeRosterService` tidak ditemukan.

- [ ] **Step 3: Implement the service**

Create `EmployeeOvertimeRosterService` with:

```php
public function build(int $periodId): array
```

Langkah di dalamnya:
1. `PayPeriod::findOrFail($periodId)`.
2. Bangun `$dates` dari `start_date` s/d `end_date` (`Y-m-d`).
3. Ambil `EmployeeOvertime` untuk `pay_periode_id`, `whereBetween('date', [start, end])`,
   dengan relasi `employee`; buang record yang `employee->resign_date` ada dan
   `< $period->start_date`.
4. Group record per `employee_id` lalu urutkan grup berdasarkan `employee->name`
   (A–Z).
5. Per grup, buat `$row = [$employee->name, (string) ($employee->nip ?? '')]`;
   lalu untuk setiap tanggal ambil record pada tanggal itu:
   - tidak ada → `$row[] = 'A'; $row[] = 0.0;`
   - ada → `$status = $record->komponen['status'] ?? 'absent';`
     `$lembur = (float) $record->lembur;`
     `$isSunday = \Carbon\Carbon::parse($date)->isSunday();`
     `$row[] = ($isSunday && $lembur > 0) ? 'LEM' : AttendanceRosterExport::shortStatus($status);`
     `$row[] = round($lembur, 1);`
6. `period_label` = `$period->start_date->format('d M Y') . ' - ' . $period->end_date->format('d M Y')`
   (pakai `format`, bukan `translatedFormat`, agar bulan tetap bahasa Inggris:
   `25 Oct 2026 - 24 Nov 2026`).
7. `filename` = `'Roster_Lembur_EmployeeOvertime_' . start->format('Ymd') . '_' . end->format('Ymd') . '.xlsx'`.

Return `['rows' => $rows, 'dates' => $dates, 'period_label' => $periodLabel, 'filename' => $filename]`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test --filter=test_service_membangun_grid_roster_dari_employee_overtime`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Attendance/Services/EmployeeOvertimeRosterService.php tests/Feature/EmployeeOvertimeRosterExportTest.php
git commit -m "feat(attendance): build overtime roster rows from employee_overtime"
```

---

### Task 2: Export class + endpoint

**Files:**
- Create: `app/Modules/Attendance/Exports/EmployeeOvertimeRosterExport.php`
- Modify: `app/Modules/Attendance/Controllers/Api/V1/AttendanceApiController.php` (method baru setelah `prepareRosterExport`, sekitar baris 831)
- Modify: `app/Modules/Attendance/Routes/api.php:68` (tambah route)
- Test: `tests/Feature/EmployeeOvertimeRosterExportTest.php` (tambah test)

**Interfaces:**
- Consumes: `EmployeeOvertimeRosterService::build(int)` dari Task 1.
- Produces: `GET /api/v1/attendance/prepare/overtime-roster-eo/export?period_id={id}` mengembalikan `.xlsx`.

- [ ] **Step 1: Add the failing endpoint test**

Tambahkan method ke test class yang sama:

```php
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
    $this->assertEquals(0, $sheet->getCell('F5')->getValue());
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=test_endpoint_menghasilkan_xlsx_roster_per_tanggal`
Expected: FAIL — 404 (route belum ada).

- [ ] **Step 3: Implement export class**

Create `EmployeeOvertimeRosterExport` implementing `FromArray, WithHeadings, WithStyles, WithColumnWidths, WithEvents`, constructor
`__construct(array $rows, array $dates, string $periodLabel)`, modeled on
`AttendanceRosterExport`:
- `headings()`: baris 1 `'ROSTER ABSENSI & LEMBUR'`, baris 2 `'PERIODE: '.strtoupper($periodLabel)`, baris 3 `''`, baris 4 `['Nama Karyawan','NIP', ...]` dengan label tanggal `$d->format('d/m').' '.$dayName` dan `... .' OT'` (**spasi, bukan newline**; urutan hari `Min,Sen,Sel,Rab,Kam,Jum,Sab`).
- `array()` returns `$this->rows`.
- `columnWidths()`: `A => 37`, `B => 10`, kolom tanggal `10`.
- `registerEvents()`: title tidak bold/merge (meniru sample), header baris 4 bold 10 + fill `FFE8EAED` + center + wrap, border tipis `A4:{lastCol}{lastRow}`, center semua kolom tanggal, tanpa freeze pane.

- [ ] **Step 4: Add controller method**

```php
public function employeeOvertimeRosterExport(Request $request)
{
    $periodId = $request->input('period_id');

    if (!$periodId) {
        $periodId = \App\Modules\Attendance\Models\EmployeeOvertime::query()
            ->whereNotNull('pay_periode_id')
            ->orderByDesc('pay_periode_id')
            ->value('pay_periode_id');
    }

    abort_if(!$periodId, 404, 'Tidak ada data lembur untuk diexport.');

    $data = app(\App\Modules\Attendance\Services\EmployeeOvertimeRosterService::class)
        ->build((int) $periodId);

    return Excel::download(
        new \App\Modules\Attendance\Exports\EmployeeOvertimeRosterExport(
            $data['rows'], $data['dates'], $data['period_label']
        ),
        $data['filename']
    );
}
```

- [ ] **Step 5: Add route**

Di grup `attendance/prepare`, setelah baris 68:

```php
Route::get('overtime-roster-eo/export', [AttendanceApiController::class, 'employeeOvertimeRosterExport'])
    ->name('attendance.prepare.overtime-roster-eo.export');
```

- [ ] **Step 6: Run test to verify it passes**

Run: `php artisan test --filter=test_endpoint_menghasilkan_xlsx_roster_per_tanggal`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Modules/Attendance/Exports/EmployeeOvertimeRosterExport.php \
  app/Modules/Attendance/Controllers/Api/V1/AttendanceApiController.php \
  app/Modules/Attendance/Routes/api.php \
  tests/Feature/EmployeeOvertimeRosterExportTest.php
git commit -m "feat(attendance): export overtime roster from employee_overtime"
```

---

### Task 3: Generate the actual November file

**Files:**
- Create: `sample_data/Roster_Lembur_EmployeeOvertime_20261025_20261124.xlsx` (artifact)

- [ ] **Step 1: Run all tests for this feature**

Run: `php artisan test --filter=EmployeeOvertimeRosterExportTest`
Expected: PASS (2 tests).

- [ ] **Step 2: Generate the file for period 11**

```bash
php artisan tinker --execute="
\$d = app(App\Modules\Attendance\Services\EmployeeOvertimeRosterService::class)->build(11);
\$bin = \Maatwebsite\Excel\Facades\Excel::raw(
    new App\Modules\Attendance\Exports\EmployeeOvertimeRosterExport(\$d['rows'], \$d['dates'], \$d['period_label']),
    \Maatwebsite\Excel\Excel::XLSX
);
file_put_contents(base_path('sample_data/Roster_Lembur_EmployeeOvertime_20261025_20261124.xlsx'), \$bin);
echo count(\$d['rows']).' rows'.PHP_EOL;
"
```

Expected: prints `233 rows`.

- [ ] **Step 3: Verify the artifact**

```bash
python - <<'PY'
import openpyxl
ws = openpyxl.load_workbook('sample_data/Roster_Lembur_EmployeeOvertime_20261025_20261124.xlsx', data_only=True).active
print(ws.max_row, ws.max_column, ws['A1'].value, ws['A2'].value)
print([ws.cell(4, c).value for c in range(1, 7)])
print([ws.cell(5, c).value for c in range(1, 7)])
PY
```

Expected: `237 64 ROSTER ABSENSI & LEMBUR PERIODE: 25 OCT 2026 - 24 NOV 2026`,
header `['Nama Karyawan','NIP','25/10 Min','25/10 Min OT','26/10 Sen','26/10 Sen OT']`.

- [ ] **Step 4: Commit**

```bash
git add sample_data/Roster_Lembur_EmployeeOvertime_20261025_20261124.xlsx
git commit -m "chore(sample): add employee_overtime roster export for November 2026"
```
