# Mobile rules (`onezentra_mobile/**`)

- Tema dikelola secara global: `AppTheme.light`/`AppTheme.dark` + `ThemeColors`
  extension + `ThemeProvider`. Hanya Light dan Dark (manual), TIDAK mengikuti
  brightness sistem. Default pertama kali = Light; preferensi user tersimpan di
  SharedPreferences (`theme_mode`) dan dipulihkan tanpa restart. Toggle di AppBar
  Home memanggil `ThemeProvider.setMode`. `lib/main.dart` memakai
  `themeMode: tp.mode`. `test/core/theme/theme_guard_test.dart` menjaga disiplin.
- Auth tokens live in `flutter_secure_storage`; the
  production API base URL is `https://api.onezentra.sbs/api/v1`
  (`lib/core/network/api_client.dart`). The previous IP-only trial endpoint
  `https://187.77.121.102/api/v1` remains available only as an explicit
  override, with its exact self-signed certificate pinned in the client.
- Sesi opname di mobile adalah **input-only**; approve/revise/assign tetap di
  web. Endpoint memakai `/opname-sessions` (BUKAN `/opname-expired-sessions`):
  list, `show`, `start`, `waves`, `items/{itemId}`, `mark-complete`, `cancel`.
  `markComplete` hanya penanda "input selesai" — status sesi tidak berubah dan
  koreksi tetap menunggu validasi web. Jangan menambah tombol approve/revise di
  mobile. Daftar tugas memakai `mine: true, activeOnly: true` (sesi
  APPROVED/COMPLETED/CANCELLED tidak boleh menumpuk di Tugas Lapangan); tab
  Riwayat memakai `history()` dengan status
  `PENDING_APPROVAL/APPROVED/COMPLETED/CANCELLED`. `verifyItem` mengirim
  multipart field `photo` untuk kondisi bermasalah.
- Menu **Monitoring Opname Expired** sengaja disembunyikan dari Home (analisa di
  web); route `/opname-expired` dan halamannya tetap ada. Jangan hapus route-nya
  saat merapikan menu — cukup biarkan blok menu tetap dikomentari.
- Pengingat keterlambatan: `GET /reminders` WAJIB memakai slash depan. Base
  `ApiClient` berakhir di `/api/v1`, jadi `'reminders'` menjadi
  `/api/v1reminders` dan server membalas 404. `ReminderBanner` fetch saat init,
  saat app resume, dan tiap 5 menit; auto-open maksimal sekali sehari lewat
  SharedPreferences `reminder_last_auto_shown`. Gagal fetch hanya menampilkan
  banner error — jangan memblokir Home. Tidak ada push notification.
- Auto-update APK: `AppUpdateGate` membungkus app di `lib/main.dart` dan memanggil
  `GET /app/update-info?platform=android` (publik, tanpa auth). Keputusan
  force/optional ada di fungsi murni `decideAppUpdate` dan harus tetap diuji
  unit. Versi terpasang dibaca dari `pubspec.yaml` yang dibundel dengan regex
  `version: x.y.z+n`, jadi bump versi wajib mempertahankan format itu. Gagal cek
  (offline/API down) menghasilkan `null` dan TIDAK boleh mengunci app. Layar
  wajib memakai MethodChannel `onezentra_mobile/updates` → `openUpdateUrl`
  (`android/.../MainActivity.kt`); jaga nama channel/aksi tetap sinkron.
- CI gates on formatting/analysis/tests. Before pushing run, in
  `onezentra_mobile/`: `dart format lib test`,
  `dart format --output=none --set-exit-if-changed lib test`,
  `flutter analyze`, `flutter test`.
