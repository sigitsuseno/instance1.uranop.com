# Roster Lembur dari `employee_overtime` — Design

Tanggal: 2026-12-02
Status: Disetujui — user memilih opsi **B** (sumber `employee_overtime`).

## Intent

Menghasilkan satu file Excel "ROSTER ABSENSI & LEMBUR" untuk satu periode
payroll, dengan tata letak kolom seperti `sample_data/data_november_gaji.xlsx`:
satu baris per karyawan, lalu sepasang kolom `status` dan `OT (jam)` untuk
setiap tanggal dalam periode.

## Keputusan yang sudah diambil

- **Sumber data: `employee_overtime` saja.** Tidak membaca `attendance_prepare`.
  Konsekuensinya angka OT bisa berbeda dari sample (sample terbukti berasal dari
  `attendance_prepare`; selisih ±14%). Ini diterima user.
- **Periode:** satu pay period, dipilih lewat `period_id`. Target: periode
  "November 2026" id 11 (25 Okt–24 Nov 2026).
- **Cakupan karyawan:** hanya karyawan yang punya record `employee_overtime`
  pada periode itu, dan `resign_date` kosong atau ≥ tanggal awal periode.
  Urut nama A–Z.
- **Kolom:** `Nama Karyawan`, `NIP`, lalu per tanggal `dd/mm Ddd` dan
  `dd/mm Ddd OT`.
- **Status:** dari `komponen.status` → kode pendek (`H`, `A`, `OFF`, `CT`,
  `SKT`, `ITM`, `IPA`, `IMT`, `CKM`). Hari **Minggu dengan `lembur` > 0**
  ditulis `LEM`, meniru sample.
- **OT:** nilai `lembur` (jam, sudah desimal), dibulatkan 1 desimal.
- **Tanggal tanpa record:** status `A`, OT `0`.

## Non-goals

- Tidak mereproduksi angka sample; sample berasal dari `attendance_prepare`.
- Tidak membedakan hari libur non-Minggu (tidak ada datanya di
  `employee_overtime`).
- Tidak mengubah export roster yang sudah ada
  (`attendance/prepare/overtime-roster/export`).

## Pendekatan yang dipertimbangkan

- **A. Dari `attendance_prepare`** — angka persis sample, tapi bukan
  `employee_overtime`. Ditolak user.
- **B. Dari `employee_overtime`** — sesuai permintaan; angka mengikuti isi
  tabel. **Dipilih.**

## Yang diserahkan ke builder

Detail styling (border, lebar kolom, header abu-abu) mengikuti
`AttendanceRosterExport`; nama endpoint dan nama file boleh mengikuti pola
yang sudah ada.
