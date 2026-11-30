# Flow & Penjelasan Aplikasi Mobile OneZentra

Gambar: `docs/MOBILE_APP_FLOW.png` (diperbarui 29 November 2026)

## Tujuan
Aplikasi mobile OneZentra adalah alat lapangan (handheld) untuk Security & Cheker agar
proses penerimaan barang berjalan cepat, akurat, dan tercatat, terintegrasi dengan
backend Laravel yang sama dengan web.

## Alur Utama (3 langkah)
1. **Check In Point** — Security scan/ketik PO atau Nopol, periksa dokumen & kendaraan, catat Gate IN (status SCHEDULED → CHECKED_IN).
2. **Validasi SJ** — Cheker buka sesi dari PO, cek tiap item, isi qty aktual, expired, kondisi; kondisi khusus wajib foto; cetak label batch otomatis.
3. **Check Out Point** — Cheker pilih receiving aktif, cek detail, konfirmasi selesai bongkar (status → COMPLETED).

## Fitur Pendukung
- **Pengingat**: banner di Home untuk gate, validasi, dan rencana kirim yang terlambat.
- **Riwayat**: Gate, Validasi, Penerimaan, dan Opname dalam satu tempat.
- **Sesi Opname**: tugas hitung fisik & disposisi (ditugaskan dari web; monitoring/analisa di web).
- **Tema**: light/dark manual, disimpan di perangkat.
- **Panel Server**: ganti alamat API dari layar login.
- **Pembaruan aplikasi**: cek versi saat dibuka; update opsional bisa ditunda, update wajib mengunci aplikasi sampai APK baru dipasang.

## Implementasi (ringkas)
| Proses | Layar | Provider | Repository | Endpoint contoh |
|---|---|---|---|---|
| Login | `auth/pages/login_page.dart` | `AuthProvider` | `AuthRepository` | `POST /api/v1/mobile/login` |
| Check In | `gate/pages/gate_page.dart` | `GateProvider` | `GateRepository` | `POST /gate-transactions` |
| Validasi SJ | `validation/pages/validation_page.dart` | `ValidationProvider` | `ValidationRepository` | `POST /sj-validations/{id}/scan` |
| Check Out | `unload/pages/unload_page.dart` | `UnloadProvider` | `UnloadRepository` | `POST /receivings/{id}/complete` |
| Riwayat | `history/pages/history_page.dart` | — | Gate/Validation/Inbound/Opname Repo | `GET /gate-transactions`, `/sj-validations`, `/receivings`, `/opname-sessions` |
| Sesi Opname | `opname/pages/opname_expired_session_page.dart` | `OpnameExpiredSessionProvider` | `OpnameExpiredSessionRepository` | `GET /opname-sessions` |
| Pengingat | `home/widgets/reminder_banner.dart` | — | `ReminderRepository` | `GET /reminders` |
| Update APK | `core/app_update/app_update_gate.dart` | — | `AppUpdateService` | `GET /app/update-info` |

Permission contoh: `gate.view`, `gate.create`, `sj_validation.view`, `receiving.view`,
`receiving.edit`, `opname.view`, `opname.session.view`.

## Hasil Akhir
Semua transaksi tersimpan dan terlacak: Gate IN → Validasi → Check Out. Data menjadi
dasar laporan dan riwayat yang bisa dilihat kapan saja.