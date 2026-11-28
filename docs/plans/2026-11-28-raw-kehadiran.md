# Raw Kehadiran Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Halaman **Raw Kehadiran** di menu Kehadiran yang menampilkan scanlog mentah per karyawan per hari dan mengekspornya ke Excel dengan bentuk berkas `sample_data/25 APRIL-24 MEI'26.xlsx`.

**Architecture:** Satu service membaca `att_raw_logs` (read-only), mengelompokkan scan per `(pin, tanggal)` dengan pagination server-side, dan dipakai bersama oleh endpoint list dan export. Export memakai Maatwebsite Excel dengan dua baris header seperti sample.

**Tech Stack:** Laravel 12, Eloquent, Maatwebsite Excel / PhpSpreadsheet, Vue 3 + Inertia router, Tailwind token CSS.

**Spec:** `docs/plans/2026-11-28-raw-kehadiran-design.md`

## Global Constraints

- Data **read-only**: jangan menulis apa pun ke `att_raw_logs` atau tabel lain.
- Join karyawan **wajib** `att_raw_logs.pin = employees.nip`, bukan `employee_code`.
- Maksimal **4** scan per baris; scan ke-5 dan seterusnya dibuang.
- Hanya hari yang punya scan yang muncul.
- Tanggal export `dd-mm-yyyy`, jam `H:i:s`.
- Nama sheet mengikuti gaya sample: `25 APRIL-24 MEI'26` (bulan Indonesia, tahun 2 digit).
- Kanvas tabel layar: `NIP | NAMA | TANGGAL | SCAN 1 | SCAN 2 | SCAN 3 | SCAN 4`.
- Jangan menjalankan Pint massal; jangan commit file lain yang sedang berubah di working tree (mis. export Salary).
- Perintah uji: `php artisan test --filter=RawKehadiran`.

## Review Focus

- **PIN tidak ada di master** (mis. `251`): tetap tampil dengan nama dari `att_raw_logs.employee_name`; Jabatan/Departemen kosong; tidak boleh hilang dari list/export.
- **Scan > 4 dalam sehari**: hanya 4 pertama (berdasarkan waktu) masuk; tidak error.
- **Periode tanpa log**: export tetap menghasilkan berkas berisi dua baris header, tanpa baris data.
- **Scan melewati tengah malam**: setiap scan tetap pada tanggal kalendernya sendiri (tidak digeser ke hari sebelumnya).
- **Urutan PIN**: PIN `2` tampil sebelum `10` (urutan numerik, seperti sample), bukan urutan teks.

---

### Task 1: Service + endpoint list Raw Kehadiran

**Files:**
- Create: `app/Modules/Attendance/Services/RawKehadiranService.php`
- Create: `app/Modules/Attendance/Controllers/Api/V1/RawKehadiranController.php`
- Modify: `app/Modules/Attendance/Routes/api.php` (tambah grup `attendance/raw` di dalam grup `v1` yang ber-`auth:sanctum`)
- Test: `tests/Feature/RawKehadiranTest.php`

**Interfaces:**
- Consumes: `App\Modules\Attendance\Models\RawLog` (`pin`, `employee_name`, `scan_datetime`), `App\Modules\Employee\Models\Employee` (`nip`, `name`, relasi `position()`, `department()`), `App\Modules\Payroll\Models\PayPeriod` (`start_date`, `end_date`).
- Produces:
  - `RawKehadiranService::paginate(PayPeriod $period, ?string $search, int $perPage, int $page): array` → `['data' => array<int, array>, 'current_page' => int, 'last_page' => int, 'total' => int]`.
  - `RawKehadiranService::rows(PayPeriod $period, ?string $search): array` → `array<int, array>`.
  - Baris berbentuk: `['pin' => string, 'nip' => string, 'name' => string, 'position' => string, 'department' => string, 'date' => 'Y-m-d', 'scans' => array<int, 'H:i:s'>]`.
  - `GET /api/v1/attendance/raw?period_id=&search=&page=&per_page=` → JSON `data` (array baris di atas), `current_page`, `last_page`, `total`.

- [ ] **Step 1: Tulis test gagal untuk list**

Buat `tests/Feature/RawKehadiranTest.php` dengan helper dan dua test pertama:

```php
<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\RawLog;
use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Payroll\Models\PayPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RawKehadiranTest extends TestCase
{
    use RefreshDatabase;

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

    private function period(): PayPeriod
    {
        return PayPeriod::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Mei 2026',
            'period_year' => 2026,
            'period_month' => 5,
            'start_date' => '2026-04-25',
            'end_date' => '2026-05-24',
        ]);
    }

    private function log(string $pin, string $datetime, string $name = 'TANPA MASTER'): RawLog
    {
        return RawLog::create([
            'pin' => $pin,
            'employee_code' => $pin,
            'employee_name' => $name,
            'scan_datetime' => $datetime,
        ]);
    }

    public function test_list_mengelompokkan_scan_per_karyawan_per_hari(): void
    {
        $this->employee('SATYAHADI MURDITOMO', '1');
        $this->log('1', '2026-04-25 07:43:27', 'SATYAHADI MURDITOMO');
        $this->log('1', '2026-04-25 17:05:50', 'SATYAHADI MURDITOMO');
        $this->log('1', '2026-04-27 07:10:38', 'SATYAHADI MURDITOMO');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.pin', '1')
            ->assertJsonPath('data.0.nip', '1')
            ->assertJsonPath('data.0.name', 'SATYAHADI MURDITOMO')
            ->assertJsonPath('data.0.date', '2026-04-25')
            ->assertJsonPath('data.0.scans', ['07:43:27', '17:05:50'])
            ->assertJsonPath('data.1.date', '2026-04-27')
            ->assertJsonPath('data.1.scans', ['07:10:38']);
    }

    public function test_scan_lewat_tengah_malam_tetap_pada_tanggal_kalendernya(): void
    {
        $this->employee('SHIFT MALAM', '7');
        $this->log('7', '2026-05-02 23:59:00', 'SHIFT MALAM');
        $this->log('7', '2026-05-03 00:01:00', 'SHIFT MALAM');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.date', '2026-05-02')
            ->assertJsonPath('data.0.scans', ['23:59:00'])
            ->assertJsonPath('data.1.date', '2026-05-03')
            ->assertJsonPath('data.1.scans', ['00:01:00']);
    }

    public function test_list_membatasi_scan_menjadi_empat_dan_mengurutkan_pin_numerik(): void
    {
        $this->employee('DUA', '2');
        $this->employee('SEPULUH', '10');
        foreach (['06:00:00', '07:00:00', '08:00:00', '09:00:00', '10:00:00'] as $time) {
            $this->log('10', "2026-05-02 {$time}", 'SEPULUH');
        }
        $this->log('2', '2026-05-02 07:00:00', 'DUA');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('data.0.pin', '2')
            ->assertJsonPath('data.1.pin', '10')
            ->assertJsonCount(4, 'data.1.scans')
            ->assertJsonPath('data.1.scans.3', '09:00:00');
    }
}
```

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=RawKehadiranTest`
Expected: FAIL (404 / route belum ada).

- [ ] **Step 3: Buat `RawKehadiranService`**

```php
<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Models\RawLog;
use App\Modules\Employee\Models\Employee;
use App\Modules\Payroll\Models\PayPeriod;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RawKehadiranService
{
    public function paginate(PayPeriod $period, ?string $search, int $perPage, int $page): array
    {
        $query = $this->groupedQuery($period, $search);
        [$start, $end] = $this->range($period);

        $total = (int) DB::table(DB::raw('('.$query->toSql().') as grouped'))
            ->setBindings($query->getBindings())
            ->count();

        $pairs = (clone $query)
            ->orderByRaw('LENGTH(att_raw_logs.pin)')
            ->orderBy('att_raw_logs.pin')
            ->orderBy('scan_date')
            ->forPage($page, $perPage)
            ->get();

        return [
            'data' => $this->buildRows($pairs, $start, $end),
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'total' => $total,
        ];
    }

    public function rows(PayPeriod $period, ?string $search): array
    {
        $query = $this->groupedQuery($period, $search);
        [$start, $end] = $this->range($period);

        $pairs = $query
            ->orderByRaw('LENGTH(att_raw_logs.pin)')
            ->orderBy('att_raw_logs.pin')
            ->orderBy('scan_date')
            ->get();

        return $this->buildRows($pairs, $start, $end);
    }

    private function range(PayPeriod $period): array
    {
        return [
            Carbon::parse($period->start_date)->startOfDay(),
            Carbon::parse($period->end_date)->endOfDay(),
        ];
    }

    private function groupedQuery(PayPeriod $period, ?string $search): Builder
    {
        [$start, $end] = $this->range($period);

        $query = RawLog::query()
            ->leftJoin('employees', 'employees.nip', '=', 'att_raw_logs.pin')
            ->whereBetween('att_raw_logs.scan_datetime', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->selectRaw('att_raw_logs.pin as pin')
            ->selectRaw('MAX(att_raw_logs.employee_name) as raw_name')
            ->selectRaw('MAX(employees.name) as master_name')
            ->selectRaw('DATE(att_raw_logs.scan_datetime) as scan_date')
            ->groupBy('att_raw_logs.pin', DB::raw('DATE(att_raw_logs.scan_datetime)'));

        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('att_raw_logs.pin', 'like', "%{$search}%")
                    ->orWhere('att_raw_logs.employee_name', 'like', "%{$search}%")
                    ->orWhere('employees.name', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    private function buildRows($pairs, Carbon $start, Carbon $end): array
    {
        if ($pairs->isEmpty()) {
            return [];
        }

        $pins = $pairs->pluck('pin')->unique()->values()->all();

        $employees = Employee::with(['position:id,name', 'department:id,name'])
            ->whereIn('nip', $pins)
            ->get()
            ->keyBy('nip');

        $scans = RawLog::query()
            ->whereIn('pin', $pins)
            ->whereBetween('scan_datetime', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->orderBy('pin')
            ->orderBy('scan_datetime')
            ->get(['pin', 'scan_datetime'])
            ->groupBy(fn ($log) => $log->pin.'|'.Carbon::parse($log->scan_datetime)->format('Y-m-d'));

        $rows = [];

        foreach ($pairs as $pair) {
            $date = Carbon::parse($pair->scan_date)->format('Y-m-d');
            $employee = $employees->get($pair->pin);

            $rows[] = [
                'pin' => (string) $pair->pin,
                'nip' => (string) ($employee?->nip ?: $pair->pin),
                'name' => (string) ($employee?->name ?: ($pair->master_name ?: $pair->raw_name ?: '')),
                'position' => (string) ($employee?->position?->name ?? ''),
                'department' => (string) ($employee?->department?->name ?? ''),
                'date' => $date,
                'scans' => ($scans->get($pair->pin.'|'.$date) ?? collect())
                    ->take(4)
                    ->map(fn ($log) => Carbon::parse($log->scan_datetime)->format('H:i:s'))
                    ->values()
                    ->all(),
            ];
        }

        return $rows;
    }
}
```

- [ ] **Step 4: Buat controller dan route**

`RawKehadiranController::index()` memvalidasi `period_id` (required, exists `pay_periods,id`), `search` (nullable string max 100), `per_page` (integer 1–500, default 100), `page` (integer min 1, default 1), memuat period, lalu `return response()->json($service->paginate(...))`. Route ditaruh di grup `v1` pada `app/Modules/Attendance/Routes/api.php`:

```php
Route::prefix('attendance/raw')->group(function () {
    Route::get('/', [\App\Modules\Attendance\Controllers\Api\V1\RawKehadiranController::class, 'index'])
        ->name('attendance.raw.index');
});
```

- [ ] **Step 5: Jalankan test, pastikan lulus**

Run: `php artisan test --filter=RawKehadiranTest`
Expected: PASS (3 test).

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Attendance/Services/RawKehadiranService.php app/Modules/Attendance/Controllers/Api/V1/RawKehadiranController.php app/Modules/Attendance/Routes/api.php tests/Feature/RawKehadiranTest.php
git commit -m "feat(attendance): add raw kehadiran list endpoint"
```

---

### Task 2: Export Excel sesuai sample

**Files:**
- Create: `app/Modules/Attendance/Exports/RawKehadiranExport.php`
- Modify: `app/Modules/Attendance/Controllers/Api/V1/RawKehadiranController.php`
- Modify: `app/Modules/Attendance/Routes/api.php`
- Modify: `tests/Feature/RawKehadiranTest.php`

**Interfaces:**
- Consumes: `RawKehadiranService::rows(PayPeriod $period, ?string $search): array` dan bentuk baris dari Task 1.
- Produces: `GET /api/v1/attendance/raw/export?period_id=&search=` → unduhan `Raw Kehadiran {label}.xlsx`.

- [ ] **Step 1: Tambah test export yang gagal**

Tambahkan ke `RawKehadiranTest`:

```php
public function test_export_menghasilkan_berkas_sesuai_sample(): void
{
    $this->employee('DUA', '2');
    $this->employee('SEPULUH', '10');
    $this->log('10', '2026-05-02 06:00:00', 'SEPULUH');
    $this->log('10', '2026-05-02 07:00:00', 'SEPULUH');
    $this->log('2', '2026-04-25 07:43:27', 'DUA');
    $this->log('2', '2026-04-25 17:05:50', 'DUA');

    $response = $this->actingAs($this->user(), 'sanctum')
        ->get('/api/v1/attendance/raw/export?period_id='.$this->period()->id);

    $response->assertOk();
    $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

    $this->assertSame("25 APRIL-24 MEI'26", $sheet->getTitle());
    $this->assertSame('Pegawai', $sheet->getCell('A1')->getValue());
    $this->assertSame('Data scanlog', $sheet->getCell('G1')->getValue());
    $this->assertSame(
        ['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Tanggal', 'Scan 1', 'Scan 2', 'Scan 3', 'Scan 4'],
        $sheet->rangeToArray('A2:K2')[0]
    );

    $this->assertSame('2', $sheet->getCell('A3')->getValue());
    $this->assertSame('2', $sheet->getCell('B3')->getValue());
    $this->assertSame('DUA', $sheet->getCell('C3')->getValue());
    $this->assertSame('25-04-2026', $sheet->getCell('G3')->getValue());
    $this->assertSame('07:43:27', $sheet->getCell('H3')->getValue());
    $this->assertSame('17:05:50', $sheet->getCell('I3')->getValue());
    $this->assertSame('', (string) $sheet->getCell('J3')->getValue());

    // PIN 10 setelah PIN 2 (numerik)
    $this->assertSame('10', $sheet->getCell('A4')->getValue());
}

public function test_export_karyawan_tanpa_master_dan_periode_kosong(): void
{
    $this->log('251', '2026-05-02 07:00:00', 'ORANG LAMA');

    $response = $this->actingAs($this->user(), 'sanctum')
        ->get('/api/v1/attendance/raw/export?period_id='.$this->period()->id);

    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();
    $this->assertSame('251', $sheet->getCell('A3')->getValue());
    $this->assertSame('251', $sheet->getCell('B3')->getValue());
    $this->assertSame('ORANG LAMA', $sheet->getCell('C3')->getValue());
    $this->assertSame('', (string) $sheet->getCell('D3')->getValue());

    $emptyPeriod = PayPeriod::create([
        'uuid' => (string) Str::uuid(), 'name' => 'Kosong', 'period_year' => 2026,
        'period_month' => 6, 'start_date' => '2026-05-25', 'end_date' => '2026-06-24',
    ]);

    $empty = $this->actingAs($this->user(), 'sanctum')
        ->get('/api/v1/attendance/raw/export?period_id='.$emptyPeriod->id);

    $empty->assertOk();
    $emptySheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($empty->getFile()->getPathname())->getActiveSheet();
    $this->assertSame(2, $emptySheet->getHighestRow());
}

public function test_export_menolak_pemanggil_tanpa_login(): void
{
    $this->getJson('/api/v1/attendance/raw/export?period_id=1')->assertUnauthorized();
}
```

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=RawKehadiranTest`
Expected: FAIL (route export belum ada).

- [ ] **Step 3: Buat `RawKehadiranExport`**

Class implements `FromArray, WithHeadings, WithColumnWidths, WithEvents, WithTitle`.

- Constructor `__construct(array $rows, string $sheetTitle)`.
- `title(): string` mengembalikan `$sheetTitle` (potong 31 karakter).
- `headings(): array` mengembalikan dua baris:
  `['Pegawai', '', '', '', '', '', 'Data scanlog', '', '', '', '']` dan
  `['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Tanggal', 'Scan 1', 'Scan 2', 'Scan 3', 'Scan 4']`.
- `array(): array` memetakan tiap baris service menjadi
  `[$pin, $nip, $name, $position, $department, '', Carbon::parse($date)->format('d-m-Y'), ...array_pad($scans, 4, '')]`.
- `columnWidths(): array` → `['A' => 14, 'H' => 7]` (sama seperti sample).
- `registerEvents()` `AfterSheet`: font `Segoe UI` 8pt untuk `A1:K{last}`, baris 1 dan 2 bold, baris 2 center, border tipis `A2:K{last}`.
- Label periode dibuat di controller dengan bulan Indonesia (`JANUARI`…`DESEMBER`):
  `strtoupper($start->format('d')).' '.$bulan[$start->month].'-'.$end->format('d').' '.$bulan[$end->month]."'".$end->format('y')`.
  Bila `start_date`/`end_date` kosong, pakai `$period->name`.

- [ ] **Step 4: Tambah endpoint export**

Controller `export()`: validasi `period_id`, `search`; ambil period; `$rows = $service->rows($period, $search)`; label dari tanggal period; return `Excel::download(new RawKehadiranExport($rows, $label), "Raw Kehadiran {$label}.xlsx")`. Route `GET attendance/raw/export` (taruh sebelum grup `attendance/raw` atau di dalamnya sebelum `/` — path statis tidak bentrok dengan `/`).

- [ ] **Step 5: Jalankan test, pastikan lulus**

Run: `php artisan test --filter=RawKehadiranTest`
Expected: PASS (5 test).

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Attendance/Exports/RawKehadiranExport.php app/Modules/Attendance/Controllers/Api/V1/RawKehadiranController.php app/Modules/Attendance/Routes/api.php tests/Feature/RawKehadiranTest.php
git commit -m "feat(attendance): export raw kehadiran to excel matching sample"
```

---

### Task 3: Halaman Vue, router, sidebar, changelog

**Files:**
- Create: `resources/js/Pages/Admin/Attendance/Raw/Index.vue`
- Modify: `resources/js/router/index.js`
- Modify: `resources/js/Layouts/Admin/Sidebar.vue` (grup `Kehadiran`)
- Modify: `docs/changelog.md`

**Interfaces:**
- Consumes: `GET /api/v1/payroll/periods`, `GET /api/v1/attendance/raw`, `GET /api/v1/attendance/raw/export`; `BaseButton` dari `Components/BaseButton.vue`, `useApi` dari `composables/useApi`.
- Produces: route `/admin/attendance/raw` dan item submenu **Raw Kehadiran**.

- [ ] **Step 1: Buat `Raw/Index.vue`**

Mengikuti gaya `Recap/Index.vue`:
- Header: judul **Raw Kehadiran**, subtitle "Scanlog mentah per karyawan per hari (read-only)."
- Filter bar: select **Periode Payroll** (default periode pertama dari `/api/v1/payroll/periods`), input **Cari Nama/NIP**, tombol **Filter**, **Reset**, dan **Export Excel**.
- Tabel: kolom `NIP | NAMA | TANGGAL | SCAN 1 | SCAN 2 | SCAN 3 | SCAN 4`; tanggal tampil `dd-mm-yyyy`; scan kosong tampil `—` berwarna `text-(--text-soft)`.
- Pagination Prev/Next + `Total: N data`, mengikuti markup Recap.
- `fetchRows(page = 1)` memanggil endpoint list dengan `period_id`, `page`, `per_page=100`, `search`; isi `rows` dan `pagination`.
- `handleExport()` memakai `fetch` + header `Authorization: Bearer <token localStorage>`, ambil `content-disposition` untuk nama berkas (fallback `Raw Kehadiran.xlsx`), buat blob link, klik, revoke (pola Recap).
- Loading/empty state: "Silakan pilih periode..." bila belum ada periode; "Belum ada scanlog untuk periode ini." bila kosong.

- [ ] **Step 2: Daftarkan route**

Di `resources/js/router/index.js` tambah import (dekat import attendance lain):

```js
const RawKehadiran = () => import('../Pages/Admin/Attendance/Raw/Index.vue')
```

dan route setelah `attendance.recap`:

```js
{ path: 'attendance/raw', name: 'attendance.raw', component: RawKehadiran, meta: { title: 'Raw Kehadiran' } },
```

- [ ] **Step 3: Tambah submenu sidebar**

Di `resources/js/Layouts/Admin/Sidebar.vue` grup `Kehadiran`, setelah `Resume Kehadiran`:

```js
{ title: 'Raw Kehadiran', icon: 'bx bx-list-ul', route: '/admin/attendance/raw' },
```

- [ ] **Step 4: Build frontend**

Run: `npm run build`
Expected: build selesai tanpa error.

- [ ] **Step 5: Tambah changelog**

Di `docs/changelog.md` paling atas (setelah `# Changelog`), tambah tanggal `## 2026-11-28` dengan satu butir `[New]` yang menyebut menu Kehadiran → **Raw Kehadiran** (`/admin/attendance/raw`), kolom tabel, filter periode/pencarian, dan export Excel sesuai format sample.

- [ ] **Step 6: Commit**

```bash
git add resources/js/Pages/Admin/Attendance/Raw/Index.vue resources/js/router/index.js resources/js/Layouts/Admin/Sidebar.vue docs/changelog.md docs/plans/2026-11-28-raw-kehadiran-design.md docs/plans/2026-11-28-raw-kehadiran.md
git commit -m "feat(attendance): add raw kehadiran page with excel export"
```

---

## Verifikasi Akhir

- `php artisan test --filter=RawKehadiranTest` → semua PASS.
- `php artisan route:list --path=attendance/raw` → dua route (`index`, `export`).
- Buka `/admin/attendance/raw`, pilih periode, cek tabel & export.
- `git status` memastikan tidak ada file fitur Salary yang ikut ter-commit.
