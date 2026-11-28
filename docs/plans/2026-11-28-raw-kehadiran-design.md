# Raw Kehadiran — Design

## Intent

Sediakan halaman baru **Raw Kehadiran** di submenu Kehadiran yang menampilkan
scanlog mentah per karyawan per hari, dan bisa diekspor Excel dengan bentuk
berkas yang sama seperti `sample_data/25 APRIL-24 MEI'26.xlsx`.

## Tujuan

- Submenu **Raw Kehadiran** di menu Kehadiran (admin), route `/admin/attendance/raw`.
- Tabel: `NIP | NAMA | TANGGAL | SCAN 1 | SCAN 2 | SCAN 3 | SCAN 4`, satu baris
  per karyawan per tanggal scan, maksimal 4 scan per baris.
- Filter **Periode Payroll** (default periode terbaru) + pencarian nama/NIP.
- Tombol **Export Excel** mengikuti sample persis:
  - Nama sheet: label periode gaya sample, mis. `25 APRIL-24 MEI'26`.
  - Baris 1: `Pegawai` (A–F) dan `Data scanlog` (G–K), bold.
  - Baris 2: `PIN, NIP, Nama, Jabatan, Departemen, Kantor, Tanggal, Scan 1–4`.
  - Data: `Tanggal` format `dd-mm-yyyy`, scan format `H:i:s`.
  - Urut PIN secara numerik (PIN `2` sebelum `10`, seperti sample), lalu tanggal;
    hanya hari yang punya scan.
  - Font 8pt Segoe UI, kedua baris header center (baris 1 bold), lebar kolom
    A–G = 14 dan H–K = 7, border tipis.

## Non-tujuan

- Tidak membuat/menghitung attendance record, tidak menyentuh sync/lembur.
- Tidak mengubah data scanlog (read-only).
- Tidak menambah kolom ke-5 untuk scan lebih dari 4.

## Keputusan

- **Sumber data:** `att_raw_logs`, read-only.
- **Join karyawan:** `att_raw_logs.pin` (= `employee_code` di raw log) ↔
  `employees.nip`. Bukan `employees.employee_code` (nilainya beda; sudah
  diverifikasi: raw `1` ↔ employee `nip=1`, `employee_code=50001`).
- **Fallback:** bila NIP tidak ada di master, pakai `employees` null dan
  `att_raw_logs.employee_name`; Jabatan/Departemen/Kantor kosong.
- **PIN:** nilai `att_raw_logs.pin`. **NIP:** `employees.nip`, fallback pin.
- **Kantor:** tidak ada field kantor di master karyawan → selalu kosong
  (sample juga kosong).
- **Scan:** ambil 4 scan pertama berdasarkan `scan_datetime`; kelebihan dipotong.
- **Tanggal:** tanggal kalender dari `scan_datetime`.
- **Periode:** dari `pay_periods.start_date` s/d `end_date`.
- **Filter ikut export:** pencarian dan periode yang aktif di layar dipakai saat
  export (sama dengan yang terlihat).
- **Akses:** endpoint dibatasi `role:superadmin|hrmanager|manajemen`, sama
  dengan visibilitas menu Kehadiran.
- **Nama berkas unduhan:** memakai nama periode (`Raw Kehadiran Mei 2026.xlsx`)
  agar tidak mengandung apostrof yang memotong nama berkas; nama sheet tetap
  gaya sample.

## Pendekatan yang dipilih

1. **Server-side grouping + pagination (dipilih).** Query baris terkelompok
   `(nip, tanggal)` untuk hitung/paginate, lalu ambil scan untuk halaman itu.
   Tetap ringan untuk ±6.400 baris/periode dan bisa dicari/diurutkan.
2. Grouping di memori seluruh periode — lebih sederhana tetapi menarik puluhan
   ribu log ke PHP setiap request; ditolak.
3. Satu baris per scan (bukan dikelompokkan) — tidak sesuai sample; ditolak.

## Bagian yang dibangun

- `app/Modules/Attendance/Exports/RawKehadiranExport.php` — `FromArray`,
  `WithHeadings`/`WithMapping`/`WithEvents`/`WithTitle`.
- `app/Modules/Attendance/Services/RawKehadiranService.php` — query baris
  terkelompok (paginate) + kumpulan scan, dipakai list dan export.
- `app/Modules/Attendance/Controllers/Api/V1/RawKehadiranController.php` —
  `index` + `export`.
- Route di `app/Modules/Attendance/Routes/api.php`:
  `GET /api/v1/attendance/raw` dan `GET /api/v1/attendance/raw/export`.
- `resources/js/Pages/Admin/Attendance/Raw/Index.vue` + route
  `/admin/attendance/raw` di `resources/js/router/index.js` + item sidebar
  `Raw Kehadiran` di `resources/js/Layouts/Admin/Sidebar.vue`.
- Test `tests/Feature/RawKehadiranTest.php` — header/format export,
  grouping 4 scan, filter periode & pencarian, auth.

## Dibiarkan ke pembangun

- Nama method internal dan bentuk response JSON (mengikuti pola endpoint lain:
  `data`, `current_page`, `last_page`, `total`).
- Label periode untuk nama sheet dihasilkan dari tanggal periode, bukan dari
  `pay_periods.name`.
