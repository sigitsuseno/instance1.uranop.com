# Export Absensi Detail Semua Karyawan — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add an "Export Semua" Excel download on `/admin/attendance/overtime-calculation/{id}` that reproduces `sample_data/Absensi_Detail_November_2026.xlsx` for every employee with a roster in the selected period, excluding `GRP-JKT`.

**Architecture:** A new `AbsensiDetailExport` builds one sheet as a flat list of employee blocks (header → daily rows → TOTAL). A new controller action queries roster employees minus `GRP-JKT`, loads their `att_prepares` rows for the period, formats them, and returns the download. The existing single-employee export and its button stay untouched; the Vue page gets a second button.

**Tech Stack:** Laravel 12, Maatwebsite Excel, PhpSpreadsheet, Vue 3, PHPUnit.

**Spec:** Derived from `sample_data/Absensi_Detail_November_2026.xlsx` and the brainstorm in this session (no separate spec file).

## Global Constraints

- Group code is exactly `GRP-JKT` (hyphen).
- Employee scope: distinct `employee_id` in `sch_employee_shift_rosters` between `start_date` and `end_date`, minus employees having a `GRP-JKT` row in `employee_groups`; ordered by `employee_code` ascending.
- One sheet named `Detail Absensi`.
- Per employee: 1 header row + one row per calendar day in the range + 1 `TOTAL` row. Header repeated for every employee.
- Header columns: `NIP`, `Nama`, `Hari / Tanggal`, `Actual In`, `Actual Out`, `Lembur`, blank (7th column has no heading).
- `NIP` = `employees.employee_code`. Date label = Carbon `D, d M Y` (English, e.g. `Sun, 25 Oct 2026`).
- `Actual In/Out` = `H:i` when status is `hadir`, otherwise both cells show the status word: `off→Off`, `libur→Libur`, `absent→Alfa`, `skt→Sakit`, status starting with `c→Cuti`, starting with `i→Izin`, otherwise `ucfirst(status)`.
- `Lembur` = `overtime` minutes ÷ 60; blank-headed column = `overtime_count` ÷ 60. Format `X jam` with at most 2 decimals, trailing zeros stripped (`1 jam`, `1.5 jam`, `0.5 jam`), or `-` when the value is 0/missing. `lm`/`lm_count` are NOT exported.
- Missing `att_prepares` row for a day = `Alfa` in both Actual columns, `-` in both overtime columns.
- `TOTAL` row: `A:TOTAL` merged `A:E`, sums of both overtime columns in the same `X jam` format.
- Styling: Calibri 10, thin borders, all cells centered; header bold with fill `FFE5E7EB` and row height 20; total row bold with fill `FFF3F4F6`. Column widths A 8.284, B 36.277, C 20.138, D 12.568, E 13.568, F 11.569, G 12.854.

## File Structure

- Create `app/Modules/Attendance/Exports/AbsensiDetailExport.php` — formats blocks and styles the sheet.
- Modify `app/Modules/Attendance/Controllers/Api/V1/AttendanceApiController.php` — add `prepareOvertimeDetailAllExport()`.
- Modify `app/Modules/Attendance/Routes/api.php` — add `overtime-detail/export-all`.
- Modify `resources/js/Pages/Admin/Attendance/OvertimeCalculation/Detail.vue` — add "Export Semua" button + shared download helper.
- Create `tests/Feature/OvertimeDetailAllExportTest.php` — endpoint + sheet assertions.

---

### Task 1: Backend export + endpoint

**Files:**
- Create: `app/Modules/Attendance/Exports/AbsensiDetailExport.php`
- Modify: `app/Modules/Attendance/Controllers/Api/V1/AttendanceApiController.php` (after `prepareOvertimeDetailExport`, around line 748)
- Modify: `app/Modules/Attendance/Routes/api.php:67`
- Test: `tests/Feature/OvertimeDetailAllExportTest.php`

**Interfaces:**
- Consumes: `EmployeeShiftRoster`, `Employee`, `EmployeeGroup`, `AttendancePrepare`, `Carbon`, `Maatwebsite\Excel\Facades\Excel`.
- Produces: `GET /api/v1/attendance/prepare/overtime-detail/export-all?start_date=YYYY-MM-DD&end_date=YYYY-MM-DD` → xlsx download; class `App\Modules\Attendance\Exports\AbsensiDetailExport` with `__construct(array $rows)` and `public static function formatHours(?int $minutes): string`.

- [ ] **Step 1: Write the failing feature test**

Create `tests/Feature/OvertimeDetailAllExportTest.php` with a `RefreshDatabase` test that:
- creates employees `50030` (with roster, non-JKT), `50024` (with roster, non-JKT, all `off`), `50026` (with roster, in `GRP-JKT`), and `50099` (no roster);
- creates roster rows for the first three on `2026-10-25`;
- creates `att_prepares` for `50030`: `2026-10-25 off`, `2026-10-26 hadir 13:51/23:51 ot=120 otc=210`, `2026-10-27 hadir 13:40/00:51 ot=30 otc=30`, `2026-10-28 ct`, `2026-10-29 skt`, `2026-10-30 absent`, `2026-10-31 itm`, `2026-11-01 hadir ot=60 otc=60`; no row for `2026-11-02`;
- creates `att_prepares` for `50024` all `off`;
- authenticates with `actingAs($user, 'sanctum')` and calls `/api/v1/attendance/prepare/overtime-detail/export-all?start_date=2026-10-25&end_date=2026-11-24`.

Load the response with `\PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())` and assert:
```php
$this->assertSame('Detail Absensi', $sheet->getTitle());
$this->assertSame('NIP', $sheet->getCell('A1')->getValue());
$this->assertNull($sheet->getCell('G1')->getValue()); // blank heading
$this->assertSame('50030', $sheet->getCell('A2')->getValue());
$this->assertSame('FATKUR ROHMAN', $sheet->getCell('B2')->getValue());
$this->assertSame('Sun, 25 Oct 2026', $sheet->getCell('C2')->getValue());
$this->assertSame('Off', $sheet->getCell('D2')->getValue());
$this->assertSame('Off', $sheet->getCell('E2')->getValue());
$this->assertSame('-', $sheet->getCell('F2')->getValue());
$this->assertSame('13:51', $sheet->getCell('D3')->getValue());
$this->assertSame('23:51', $sheet->getCell('E3')->getValue());
$this->assertSame('2 jam', $sheet->getCell('F3')->getValue());
$this->assertSame('3.5 jam', $sheet->getCell('G3')->getValue());
$this->assertSame('0.5 jam', $sheet->getCell('F4')->getValue()); // 30 minutes
$this->assertSame('Cuti', $sheet->getCell('D5')->getValue());
$this->assertSame('Sakit', $sheet->getCell('D6')->getValue());
$this->assertSame('Alfa', $sheet->getCell('D7')->getValue());
$this->assertSame('Izin', $sheet->getCell('D8')->getValue());
$this->assertSame('1 jam', $sheet->getCell('F9')->getValue());  // 60 minutes
$this->assertSame('Alfa', $sheet->getCell('D10')->getValue()); // no prepare row
$this->assertSame('TOTAL', $sheet->getCell('A33')->getValue());
$this->assertSame('3.5 jam', $sheet->getCell('F33')->getValue());
$this->assertSame('5 jam', $sheet->getCell('G33')->getValue());
$this->assertSame('NIP', $sheet->getCell('A34')->getValue());  // second block header
$this->assertSame('50024', $sheet->getCell('A35')->getValue());
$this->assertSame('0 jam', $sheet->getCell('F66')->getValue());
$this->assertNotContains('JKT EXCLUDED', array_column($sheet->toArray(), 1));
$this->assertSame(66, $sheet->getHighestRow()); // 2 blocks × 33 rows
```
Use distinct employee names (`FATKUR ROHMAN`, `MUHAMAD ARWANI`, `JKT EXCLUDED`).

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=OvertimeDetailAllExportTest`
Expected: FAIL — 404 (route missing).

- [ ] **Step 3: Create `AbsensiDetailExport`**

Implement `FromArray`, `WithColumnWidths`, `WithEvents`:
- constructor stores rows; `array()` returns them.
- `formatHours(?int $minutes): string` returns `-` for null/0, else `rtrim(rtrim(number_format($minutes / 60, 2, '.', ''), '0'), '.') . ' jam'` (the second rtrim handles `1.` → `1`).
- `columnWidths()` returns the widths in Global Constraints.
- `AfterSheet`: set Calibri 10 on `A1:G{lastRow}`; scan rows for `A === 'NIP'` and `A === 'TOTAL'`; header rows bold + fill `FFE5E7EB` + height 20 + borders `A:G`; every non-header row gets thin borders `A:G` and centered alignment; total rows bold + fill `FFF3F4F6`, then `mergeCells("A{r}:E{r}")`; freeze none.
- Sheet title: in the controller `Excel::download(new AbsensiDetailExport($rows), $filename)`, then the export class must set the active sheet title to `Detail Absensi`. Easiest: add `WithTitle`? Maatwebsite has `WithTitle` concern (`public function title(): string`). Use `Maatwebsite\Excel\Concerns\WithTitle`.

- [ ] **Step 4: Add controller action**

```php
public function prepareOvertimeDetailAllExport(Request $request)
{
    $startDate = $request->input('start_date', Carbon::now()->startOfMonth()->toDateString());
    $endDate = $request->input('end_date', Carbon::now()->endOfMonth()->toDateString());

    $employeeIds = \App\Modules\Schedule\Models\EmployeeShiftRoster::whereBetween('date', [$startDate, $endDate])
        ->distinct()->pluck('employee_id');

    $employees = \App\Modules\Employee\Models\Employee::whereIn('id', $employeeIds)
        ->whereDoesntHave('groups', fn ($q) => $q->where('reference_code', 'GRP-JKT'))
        ->orderBy('employee_code')
        ->get(['id', 'employee_code', 'name']);

    $prepares = AttendancePrepare::whereIn('employee_id', $employees->pluck('id'))
        ->whereBetween('date', [$startDate, $endDate])
        ->get()
        ->keyBy(fn ($row) => $row->employee_id . '|' . $row->date->toDateString());

    $dates = [];
    for ($d = Carbon::parse($startDate)->copy(); $d->lte(Carbon::parse($endDate)); $d->addDay()) {
        $dates[] = $d->toDateString();
    }

    $rows = [];
    foreach ($employees as $employee) {
        $rows[] = ['NIP', 'Nama', 'Hari / Tanggal', 'Actual In', 'Actual Out', 'Lembur', null];
        $sumOt = 0; $sumOtc = 0;
        foreach ($dates as $date) {
            $prepare = $prepares->get($employee->id . '|' . $date);
            [$in, $out, $label] = $this->absensiCells($prepare, $date); // helper below
            $ot = $prepare?->overtime ?? 0;
            $otc = $prepare?->overtime_count ?? 0;
            $sumOt += $ot; $sumOtc += $otc;
            $rows[] = [
                $employee->employee_code, $employee->name,
                Carbon::parse($date)->format('D, d M Y'),
                $in, $out,
                \App\Modules\Attendance\Exports\AbsensiDetailExport::formatHours($ot),
                \App\Modules\Attendance\Exports\AbsensiDetailExport::formatHours($otc),
            ];
        }
        $rows[] = ['TOTAL', null, null, null, null,
            \App\Modules\Attendance\Exports\AbsensiDetailExport::formatHours($sumOt),
            \App\Modules\Attendance\Exports\AbsensiDetailExport::formatHours($sumOtc)];
    }

    $filename = 'Absensi_Detail_' . Carbon::parse($startDate)->format('Ymd') . '_' . Carbon::parse($endDate)->format('Ymd') . '.xlsx';
    return Excel::download(new \App\Modules\Attendance\Exports\AbsensiDetailExport($rows), $filename);
}
```

Add private `absensiCells(?AttendancePrepare $prepare, string $date): array` in the controller:
- null prepare → `['Alfa', 'Alfa']`; `status === 'hadir'` → `[check_in H:i or '-', check_out H:i or '-']`.
- For `hadir`, `Actual In` = `$prepare->check_in?->format('H:i') ?? '-'`, same for out.
- Otherwise label per Global Constraints and return `[$label, $label]`.

- [ ] **Step 5: Add the route**

In `app/Modules/Attendance/Routes/api.php`, after line 67:
```php
Route::get('overtime-detail/export-all', [AttendanceApiController::class, 'prepareOvertimeDetailAllExport'])->name('attendance.prepare.overtime-detail.export-all');
```

- [ ] **Step 6: Run test to verify it passes**

Run: `php artisan test --filter=OvertimeDetailAllExportTest`
Expected: PASS.

- [ ] **Step 7: Run the neighboring export tests**

Run: `php artisan test --filter="EmployeeOvertimeRosterExportTest|RawKehadiranTest"`
Expected: PASS (no regressions from the route/controller changes).

---

### Task 2: Frontend "Export Semua" button

**Files:**
- Modify: `resources/js/Pages/Admin/Attendance/OvertimeCalculation/Detail.vue`

**Interfaces:**
- Consumes: `GET /api/v1/attendance/prepare/overtime-detail/export-all` from Task 1.
- Produces: `handleExportAll()` and `isExportingAll` in the page.

- [ ] **Step 1: Add shared download helper**

Inside `<script setup>`, add:
```js
function downloadFromApi(path, filename) {
  const token = localStorage.getItem('token')
  return fetch(path, { headers: { Authorization: `Bearer ${token}` } }).then(async (response) => {
    if (!response.ok) throw new Error('Gagal export data')
    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', filename)
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
  })
}
```
Rewrite `handleExport()` to use it with the existing URL and filename (no behavior change).

- [ ] **Step 2: Add `handleExportAll`**

```js
const isExportingAll = ref(false)
async function handleExportAll() {
  isExportingAll.value = true
  try {
    const params = new URLSearchParams({ start_date: startDate.value, end_date: endDate.value })
    await downloadFromApi(
      `/api/v1/attendance/prepare/overtime-detail/export-all?${params}`,
      `Absensi_Detail_${startDate.value}_${endDate.value}.xlsx`
    )
  } catch (e) {
    alert('Gagal export Excel: ' + e.message)
  } finally {
    isExportingAll.value = false
  }
}
```

- [ ] **Step 3: Add the button**

In the header action group, after the existing Export button:
```vue
<button
    @click="handleExportAll"
    :disabled="isExportingAll"
    class="px-4 py-2 bg-green-600 text-white rounded-lg hover:bg-green-700 transition flex items-center gap-2 shadow-sm text-sm font-medium disabled:opacity-50"
>
    <i class="bx bx-file" v-if="!isExportingAll"></i>
    <i class="bx bx-loader-alt bx-spin" v-else></i>
    Export Semua
</button>
```

- [ ] **Step 4: Build the frontend**

Run: `npm run build`
Expected: build succeeds.

---

## Review Focus

- Roster employee with **no** `GRP-JKT` group must appear; `GRP-JKT` employee with roster must not (covered in Task 1 test).
- Employee with roster but no `att_prepares` row must still get a block and `Alfa`/`-` cells (Task 1 test, `D10`).
- 30- and 60-minute values must render `0.5 jam` and `1 jam`, never `0.5 jam`/`1.0 jam` variants (Task 1 test, `F4`/`F9`).
- A 7th header cell must stay blank (Task 1 test, `G1`).
- Missing/unreadable session token must surface an alert, not a silent empty download (Task 2 helper throws on `!response.ok`).
