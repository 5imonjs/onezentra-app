# Flow & Penjelasan Aplikasi Web OneZentra

Gambar: `docs/WEB_APP_FLOW.png` (diperbarui 29 Nov 2026; rincian teks di bawah
tetap menjadi acuan utama).

## Tujuan
Aplikasi web OneZentra adalah pusat pengelolaan gudang: perencanaan pengiriman,
penerimaan barang, opname stok, biaya, laporan, dan administrasi sistem. Semua modul
terintegrasi dalam satu backend Laravel dan dibatasi per region/depo.

## Akses & Login
1. Buka `/access-gateway` (alur **Region → Depo → Login**) atau `/login`.
2. Region dan depo menentukan konteks data yang boleh dilihat/diubah user.
3. Setelah login, sidebar hanya menampilkan menu yang izinnya dimiliki user
   (`hasPermission`); halaman juga menolak akses langsung tanpa izin.

## Dashboard
- **Ringkasan Hari Ini** — KPI operasional (rencana kirim, gate, validasi,
  receiving, opname, biaya) beserta tren aktivitas 7 hari.
- **Wawasan operasional** — tren aktivitas, sebaran status rencana kirim,
  progres opname, dan daftar peringatan: lewat ETA belum check-in,
  standarisasi pending, barang luar rencana, SJ belum divalidasi, serta
  Kritis + Expired.
- **Perlu Tindakan** — antrean kerja lintas modul dengan penanda "terlewat"
  untuk dokumen berusia lebih dari 30 menit.
- **Aktivitas Terbaru** — log lintas modul (termasuk aksi mobile dan login).
- **Pengingat keterlambatan** — banner/email otomatis untuk gate, validasi SJ,
  dan rencana kirim yang melewati batas waktu; penerima diatur di Penerima Email.

## Alur Utama: Alur Inbound (penerimaan barang)
1. **Replenishment** — Admin Planner membuat rencana kirim (dokumen, kendaraan,
   daftar barang, RKH, dan **Rencana Tiba/ETA**).
2. **Check In Point** — Security mencatat Gate IN kendaraan (scan PO/Nopol).
3. **Validasi Dokumen** — Cheker memvalidasi SJ vs fisik: qty aktual, expired,
   kondisi; batch & label tercetak otomatis. Barang di luar rencana harus
   disetujui sebelum sesi dapat dilanjutkan.
4. **Check Out Point** — Cheker menyelesaikan bongkar (receiving) → status
   COMPLETED. Qty diterima ikut menyinkronkan rencana kirim dan draft retribusi.
5. **Inbound (SJ)** — Master data penerimaan per depo.

## Modul Pendukung

### Stok & Opname
- **Monitoring Kedaluwarsa**: pantau batch mendekati/melewati expired
  (AMAN/PERHATIAN/KRITIS/EXPIRED), filter stok kosong (CRT/BALL, PCS, atau
  keduanya), penanda **STOK HABIS** untuk qty efektif 0, serta ekspor data.
- **Sesi Opname**: sesi hitung fisik dibuat dan ditugaskan dari web; input
  hitungan dilakukan lewat mobile. Progres sesi berjalan tampil di dashboard.
  Tersedia koreksi stok, karantina batch, dan **Saldo Awal/Baseline** (impor,
  reset, dan pembersihan baris baseline).

### Data Master
- **NPN**: katalog produk (termasuk satuan komposit/PCS).
- **Cluster Principal**: pengelompokan principal.
- **Standar Umur**: umur simpan/expired standar.
- **Standarisasi**: standar tinggi/tier tumpukan.

### Keuangan
- **Biaya THL** & **Biaya Retribusi**: input biaya + dokumen, dengan sinkronisasi
  qty dari penerimaan dan tombol refresh.
- **Tarif Retribusi**: tarif per depo.
- Approval berjenjang: Supervisor → RLH → RFAH/BLC/BAC (sesuai assignment).

### Laporan
Enam menu laporan: **Replenishment**, **Inbound**, **Stok Kedaluwarsa**
(laporan batch dan monitoring digabung jadi satu data), **Selisih Qty**,
**Biaya THL**, dan **Biaya Retribusi**. Filter tanggal + depo, pencarian barang,
detail per dokumen, serta ekspor Excel/PDF.

### Sistem
- **Riwayat Aktivitas**: audit trail lintas modul lengkap dengan info perangkat
  dan IP.
- **Users**, **Roles & Permissions**, **Pengaturan Approval**,
  **Setting Email & Penerima Email**, **Reset Data** (khusus admin_master;
  bisa per depo atau pilih dokumen).

### Perilaku Lintas Modul
- Semua input tanggal memakai format **dd/mm/yyyy** (`DmyDateInput`), bukan
  format bawaan browser.
- Simpan rencana kirim dengan PO yang sudah dipakai menampilkan popup dokumen
  lama; duplikat tetap ditolak backend (unik per depo).
- Jumlah barang wajib bilangan bulat minimal 1, termasuk saat impor Excel.
- Tema terang/gelap dapat diganti manual dan tersimpan.

## Manfaat
- Alur barang terkontrol dan tercatat end-to-end, termasuk ETA kedatangan.
- Selisih qty dan stok kosong terdeteksi dini.
- Biaya tidak cair tanpa persetujuan berjenjang.
- Jejak audit penuh untuk status, batch, aktivitas user, dan perangkat.
