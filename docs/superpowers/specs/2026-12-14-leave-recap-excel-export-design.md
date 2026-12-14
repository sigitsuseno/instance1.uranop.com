# Export Excel Rekap Cuti — Desain

Tanggal: 2026-12-14
Halaman: `/admin/leave/recap`
Contoh acuan: `sample_data/REKAP CUTI 2026-2027 .xlsx` (sheet `REKAP CUTI`)

## Intent

HR membutuhkan file rekap cuti bulanan yang bentuknya sama dengan berkas
manual yang selama ini dicetak dari spreadsheet, langsung dari halaman Rekap
Cuti. File dipakai untuk dicetak/dibagikan, bukan diimpor kembali.

## Goals

- Tombol **Export Excel** pada halaman Rekap Cuti admin, memakai periode yang
  sedang dipilih di halaman.
- Layout, urutan kolom, judul, catatan PP, dan pengelompokan bagian mengikuti
  sample.
- Angka berasal dari data cuti aplikasi: kuota, cuti tahunan per bulan, saldo,
  cuti PP, masa kerja.

## Non-goals

- Tidak mengubah data/skema.
- Tidak menambah export pada halaman Supervisor.
- Tidak mengubah tipe cuti lain (sakit, izin) menjadi kolom.
- Tidak membuat PDF.

## Constraints

- Endpoint baru: `GET /api/v1/leave/export/recap?leave_period_id=…`,
  middleware `auth:sanctum` (setara `export/balances`).
- Unduhan di frontend memakai `fetch` + Blob + `filenameFromContentDisposition`
  (sama seperti export Raw Kehadiran), karena tautan biasa tidak membawa token.
- Library: `maatwebsite/excel` + PhpSpreadsheet yang sudah terpasang.
- Jangan menjalankan Pint massal.

## Approaches

1. **Mengisi ulang berkas sample sebagai template.** Cepat secara visual, tetapi
   template memuat data dan formula sistem lama, rawan salah timpa, dan sulit
   diuji. Ditolak.
2. **Membangun workbook baru dari nol di controller.** Konsisten dengan
   `exportBalances`, tetapi controller sudah 1.100+ baris dan agregasi bulanan
   cukup rumit untuk diuji terpisah. Ditolak.
3. **Service perhitungan + kelas export tipis (dipilih).** Perhitungan di
   `LeaveRecapService` (bisa diuji tanpa HTTP), presentasi di
   `LeaveRecapExport` (FromArray + AfterSheet), controller hanya memvalidasi,
   memanggil, dan mengunduh.

## Keputusan data

- Bagian dan prioritas (satu karyawan hanya muncul sekali):
  - `A. JAKARTA` — grup `GRP-JKT`
  - `B. ALL IN` — `GRP-ALLIN`, `GRP-GD`, `GRP-SPR`, `GRP-SPC`
  - `C. PRINTING` — `GRP-PS1`, `GRP-SS`, dan seluruh karyawan aktif yang tidak
    masuk dua bagian di atas (mis. SUGIRI, SARIMIN)
- Urutan baris: tanggal masuk naik (tanpa tanggal di akhir), lalu nama.
  Nomor urut menyambung antar bagian.
- Kolom bulan = bulan kalender yang dicakup periode terpilih, inklusif
  (periode 2026-03-20..2027-03-08 → 13 kolom MARET 2026..MARET 2027).
- Kolom bulan diisi cuti tahunan (CT) berstatus approved, dipecah per tanggal.
  Jika satu pengajuan melewati bulan, harinya dibagi; total harian dibatasi
  `days_requested`.
- PP: `CM`→Menikah, `CKM`→Meninggal (kandung), `CH`→Hajatan,
  `CTM`→Istri Melahirkan. Kolom "Meninggal (serumah)" selalu 0 karena tidak ada
  tipe cutinya. Angka jatah PP di baris header: 3, 2, 1, 2, 2.
- Hak Cuti = total `employee_leaves` increment tipe CT pada periode (bukan
  konstanta 12 milik sample).
- Sisa = max(0, hak − total hari CT approved).
- Divisi = nama jabatan, fallback nama departemen.
- Masa kerja = bulan penuh dari tgl masuk ke tanggal cetak (hari ini); kosong
  bila tgl masuk tidak ada.
- Judul dinamis: `REKAPAN CUTI {tahun awal} BERLAKU SAMPAI LEBARAN {tahun akhir}`.
- Bagian tanpa karyawan tidak dirender.

## Layout

- Baris 1–3: nama perusahaan, judul, catatan PP (kolom F), label bagian
  pertama (A3), dan `UU NO 6 TH 2023` (P1:S3).
- Baris 4: tanggal cetak di E4.
- Tiap bagian: header 3 baris (merge: A–F & H setinggi 3, G setinggi 2,
  kolom bulan & PP satu baris + sub-header dua baris), lalu baris data.
- Kolom: A No, B ID (NIP), C Nama, D Divisi, E Tgl masuk, F Masa Kerja,
  G Hak Cuti, H Sisa, I.. bulan, lalu 5 kolom PP.
- Gaya: Calibri 10, header bold di tengah, border tipis, lebar kolom mengikuti
  sample, orientasi landscape fit-to-width.

## Risiko yang diuji

- Cuti melewati batas bulan → terpecah benar.
- Karyawan multi-grup → muncul sekali di bagian berprioritas.
- Karyawan tanpa grup → tetap muncul di PRINTING.
- Pengajuan pending/rejected dan tipe non-CT → tidak masuk angka.
- Periode 12 vs 13 bulan → jumlah kolom, merge, dan posisi PP menyesuaikan.
