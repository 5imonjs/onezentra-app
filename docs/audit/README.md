# Index Audit — OneZentra

**Terakhir diperbarui:** 29 November 2026

Folder ini menyimpan **arsip audit historis**. Sebagian besar file ditulis pada
30 Okt – 4 Nov 2026, sebelum rangkaian perubahan besar (ETA, Riwayat Aktivitas,
redesign opname, reminder, auto-update mobile, dan lain-lain). Karena itu:

> **Jangan memakai file di folder ini sebagai status rilis atau status sistem
> saat ini.** Gunakan dokumen acuan terkini di bawah, lalu buat file audit baru
> bertanggal bila perlu audit ulang.

## Acuan terkini (bukan arsip)

| Dokumen | Isi |
|---|---|
| [`../WEB_APP_FLOW.md`](../WEB_APP_FLOW.md) | Flow & modul web terkini |
| [`../MOBILE_APP_FLOW.md`](../MOBILE_APP_FLOW.md) | Flow & fitur mobile terkini |
| [`../MOBILE_APP_FLOW_EXPLAINED.md`](../MOBILE_APP_FLOW_EXPLAINED.md) | Ringkasan flow mobile |
| [`../MOBILE_IMPLEMENTATION_EXAMPLES.md`](../MOBILE_IMPLEMENTATION_EXAMPLES.md) | Pemetaan layar → provider → endpoint |
| [`../../.ai/rules/web.md`](../../.ai/rules/web.md) | Aturan & jebakan web |
| [`../../.ai/rules/mobile.md`](../../.ai/rules/mobile.md) | Aturan mobile (termasuk opname, reminder, auto-update) |
| [`../../.ai/rules/backend.md`](../../.ai/rules/backend.md) | Aturan backend/API |
| [`DOCS_AUDIT_2026-11-29.md`](DOCS_AUDIT_2026-11-29.md) | Audit dokumentasi web & mobile terbaru |

## Status arsip

| File | Tanggal snapshot | Scope | Status | Catatan |
|---|---|---|---|---|
| [`AUDIT_LIVE_2026-11-03.md`](AUDIT_LIVE_2026-11-03.md) | 2026-11-03 | Backend + web | **HISTORIS** | Audit live penuh terakhir; mobile di luar scope. Masih berguna sebagai baseline bukti, bukan status sekarang. |
| [`AUDIT_ISSUES.md`](AUDIT_ISSUES.md) | 2026-11-02 | Backend/web | **SUPERSEDED** | Klaim 49 test Laravel gagal bertentangan dengan `AUDIT_LIVE` (856/856 lulus). |
| [`FULL_SYSTEM_AUDIT.md`](FULL_SYSTEM_AUDIT.md) | 2026-11-02 | Web + mobile | **SUPERSEDED** | Menyatakan mobile tidak bisa diaudit dan web punya 3 test gagal; sudah tidak relevan. |
| [`PROJECT_INVENTORY.md`](PROJECT_INVENTORY.md) | 2026-11-02 | Repo | **SUPERSEDED** | Menghitung 38 halaman web; sekarang 40. |
| [`REPAIR_ROADMAP.md`](REPAIR_ROADMAP.md) | 2026-11-02 | Remediasi | **SUPERSEDED** | Fase perbaikan sudah dilampaui. |
| [`AUDIT_MOBILE_UI.md`](AUDIT_MOBILE_UI.md) | 2026-10-30 | Mobile | **SUPERSEDED** | Menyebut aplikasi selalu dark; sekarang Light/Dark manual. |
| [`AUDIT_ONEZENTRA.md`](AUDIT_ONEZENTRA.md) | 2026-10-30 | Web | **HISTORIS** | Audit komprehensif web pra-perubahan November. |
| [`FINAL_AUDIT_REPORT.md`](FINAL_AUDIT_REPORT.md) | 2026-10-31 | Mobile | **HISTORIS** | Ringkasan commit & build saat itu. |
| [`FINAL_AUDIT_RESULT.md`](FINAL_AUDIT_RESULT.md) | 2026-10-31 | Backend/DB | **HISTORIS** | Banyak item `UNVERIFIED`; tidak boleh dibaca sebagai status kini. |
| [`FINAL_COMPLETE_AUDIT_11_POINTS.md`](FINAL_COMPLETE_AUDIT_11_POINTS.md) | 2026-10-31 | Full system | **HISTORIS** | Checklist 11 titik versi awal. |
| [`FLUTTER_UI_UX_AUDIT_REPORT.md`](FLUTTER_UI_UX_AUDIT_REPORT.md) | 2026-10-31 | Mobile | **HISTORIS** | Mengaudit 11 halaman; sekarang 14 halaman + auto-update. |
| [`FULL_SYSTEM_AUDIT_REPORT.md`](FULL_SYSTEM_AUDIT_REPORT.md) | 2026-10-31 | Mobile | **HISTORIS** | Audit struktur & kualitas kode Flutter saat itu. |
| [`FULL_SYSTEM_COMPLETENESS_AUDIT.md`](FULL_SYSTEM_COMPLETENESS_AUDIT.md) | 2026-10-31 | Multi-region | **HISTORIS** | Banyak klaim DB belum diverifikasi. |

## Kontradiksi yang sudah dikoreksi

- **Jumlah test Laravel:** `AUDIT_ISSUES.md` mencatat 49 gagal; `AUDIT_LIVE_2026-11-03.md`
  mencatat 856/856 lulus pada 3 Nov. Jangan pakai angka lama sebagai gate.
- **Status mobile:** `FULL_SYSTEM_AUDIT.md` menyatakan mobile tidak diaudit;
  `AUDIT_MOBILE_UI.md` menyatakan selalu dark. Keduanya tidak berlaku sekarang.
- **Jumlah halaman:** inventaris 2 Nov mencatat 38 halaman web; per 29 Nov ada
  40 `page.tsx` dan 14 halaman mobile.
- **Laporan kedaluwarsa:** dulu dua laporan terpisah, sekarang satu halaman
  `reports/expired-stock` di sidebar.

## Cara menambah audit baru

1. Buat file baru `docs/audit/AUDIT_<TOPIK>_<YYYY-MM-DD>.md`.
2. Tulis tanggal, metode, scope, dan batas verifikasi secara eksplisit.
3. Jangan mengubah file arsip; tambahkan baris di tabel status ini.
4. Perbarui dokumen acuan terkait (`WEB_APP_FLOW.md` / `MOBILE_APP_FLOW.md`)
   bila ada fitur yang berubah.
