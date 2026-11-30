# Audit Dokumentasi Web & Mobile — 29 November 2026

**Metode:** inspeksi kode (`onezentra-web/`, `onezentra_mobile/`), perbandingan
dengan dokumen Markdown, dan penelusuran `git log`.
**Batas:** audit ini memeriksa **kesesuaian dokumentasi**, bukan menjalankan
seluruh test suite, uji beban, atau verifikasi visual di perangkat.

## Snapshot kode saat audit

| Area | Kondisi |
|---|---|
| Web | 40 `page.tsx`, 68 file test, Next.js 16.4.6 |
| Mobile | 14 `*_page.dart`, 38 file test, versi `1.0.24+28` |
| Perubahan sejak 10 Nov | 158 commit |
| Dokumen flow terakhir | 14 Nov (`docs/WEB_APP_FLOW.md`, `docs/MOBILE_APP_FLOW.md`) |
| Audit terakhir | 3 Nov (`docs/audit/AUDIT_LIVE_2026-11-03.md`) |

## Temuan

### 1. Dokumen flow tertinggal — diperbaiki

`WEB_APP_FLOW.md` dan `MOBILE_APP_FLOW.md` masih menggambarkan kondisi 10–14 Nov.
Fitur yang belum tercatat antara lain:

- Dashboard baru (KPI, tren 7 hari, sebaran status, progres opname, Perlu
  Tindakan, Aktivitas Terbaru).
- Riwayat Aktivitas + jejak perangkat/IP.
- Rencana Tiba (ETA) dan peringatan lewat ETA.
- Pengingat keterlambatan gate/validasi/rencana kirim + email.
- Saldo Awal/Baseline dan koreksi stok opname.
- Laporan kedaluwarsa yang digabung menjadi satu halaman.
- Mobile: banner pengingat, ETA di Gate, satuan komposit CRT/PCS, tab Opname di
  Riwayat, auto-update APK, tema Light/Dark manual.
- Perilaku lintas modul: tanggal `dd/mm/yyyy`, popup PO duplikat, qty minimal 1.

**Tindakan:** keempat dokumen flow/implementasi diperbarui pada 29 Nov 2026.

### 2. Arsip audit saling bertentangan — ditandai

File `docs/audit/*` dari 30 Okt–4 Nov memuat klaim yang sudah tidak berlaku,
misalnya 49 test Laravel gagal (bertentangan dengan 856/856 lulus pada 3 Nov),
mobile "selalu dark", dan 38 halaman web (sekarang 40). Semua file diberi
banner **HISTORIS/SUPERSEDED** dan dirangkum di [`README.md`](README.md).

### 3. Aturan mobile — sudah disusulkan

`.ai/rules/mobile.md` sebelumnya hanya membahas tema, auth, dan CI. Aturan
opname (input-only, `/opname-sessions`, `mark-complete` bukan approval),
pengingat (`/reminders` wajib slash depan), dan auto-update APK
(`/app/update-info`, format versi `x.y.z+n`, MethodChannel native) sudah
ditambahkan pada 29 Nov 2026.

### 4. Diagram & screenshot — sudah diperbarui

Aset lama (10 Nov) sudah diganti pada 29 Nov 2026:

- `docs/WEB_APP_FLOW.png` — diagram web 2600×1926 (akses, inbound, modul,
  lintas modul).
- `docs/MOBILE_APP_FLOW.png` — diagram mobile 2600×2110 (login, tiga langkah
  kerja, riwayat/opname, fitur pendukung).
- `docs/mobile_ui/login-*.png` — empat screenshot 1080×1920 dari build Flutter
  (Light/Dark, normal/focused), teks sudah terbaca.

File lama `WEB_APP_FLOW_V2.png`, `WEB_APP_FLOW_DETAILED.png`, dan
`WEB_APP_FLOW_STEPS.png` dibiarkan sebagai arsip karena tidak dirujuk dokumen.

## Cakupan dokumentasi setelah perbaikan

| Modul web | Tercatat |
|---|---|
| Akses Region → Depo → Login | ✅ |
| Dashboard & Perlu Tindakan | ✅ |
| Rencana Kirim + ETA + export | ✅ |
| Gate Check-in | ✅ |
| Validasi SJ + label | ✅ |
| Receiving / Detail Inbound | ✅ |
| Monitoring Kedaluwarsa + Sesi Opname + Baseline | ✅ |
| Data master (NPN, cluster, umur, standarisasi) | ✅ |
| Biaya THL, Retribusi, Tarif | ✅ |
| Laporan (6 menu) | ✅ |
| Riwayat Aktivitas, Users, Roles, Approval, Email, Reset Data | ✅ |

| Fitur mobile | Tercatat |
|---|---|
| Login + ganti server | ✅ |
| Check In + ETA | ✅ |
| Validasi SJ + satuan komposit + cetak label | ✅ |
| Check Out / Bongkar Selesai | ✅ |
| Riwayat terpadu + tab Opname | ✅ |
| Sesi Opname | ✅ |
| Pengingat | ✅ |
| Tema Light/Dark | ✅ |
| Auto-update APK | ✅ |
| Menu berbasis izin | ✅ |

## Rekomendasi berikutnya

1. ~~Perbarui `.ai/rules/mobile.md` dengan aturan opname, reminder, dan update.~~
   Sudah dikerjakan 29 Nov 2026.
2. ~~Regenerasi diagram flow dan screenshot UI saat rilis berikutnya.~~
   Diagram & screenshot sudah diregenerasi 29 Nov 2026.
3. Jalankan test suite penuh sebelum membuat klaim status rilis baru; audit ini
   tidak menggantikan bukti test.
4. Tambahkan audit baru bertanggal bila ada perubahan besar, dan jangan
   menimpa arsip historis.

## File yang diubah pada audit ini

- `.ai/rules/mobile.md`
- `docs/WEB_APP_FLOW.md` + `docs/WEB_APP_FLOW.png`
- `docs/MOBILE_APP_FLOW.md` + `docs/MOBILE_APP_FLOW.png`
- `docs/MOBILE_APP_FLOW_EXPLAINED.md`
- `docs/MOBILE_IMPLEMENTATION_EXAMPLES.md`
- `docs/mobile_ui/login-light.png`, `login-light-focused.png`,
  `login-dark.png`, `login-dark-focused.png`
- `docs/audit/README.md` (baru)
- `docs/audit/DOCS_AUDIT_2026-11-29.md` (baru, dokumen ini)
- Banner status pada 13 file arsip `docs/audit/*.md`
