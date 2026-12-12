# LAPORAN AUDIT — WORKFLOW MONITORING STOK KEDALUWARSA (EXPIRED STOCK)

**Tanggal:** 12 Desember 2026  
**Ruang lingkup:** `Receiving → Wave → Session → Correction → Export`  
**Bahasa:** Indonesian  
**Sumber:** Analisis statis terhadap `app/Services/OpnameExpiredService.php`, `app/Models/OpnameExpiredWave.php`, `app/Models/OpnameExpiredSession.php`, `app/Services/OpnameSessionLifecycleService.php`, `app/Console/Commands/{GenerateOpnameExpired,BackfillQtyPcs}.php`, `app/Exports/OpnameExpiredExport.php` dan terkait, serta uji fitur di `tests/Feature/`.

---

## 1. Aliran Data Ujung-ke-Ujung (Text-Based Diagram)

```
RECEIVING (ledger kanonik)
  └─ Receiving / ReceivingItem
       ├── qty_pcs (nullable) · conversion_factor (nullable)
       ├── expired_date, kode_barang, kode_depo, sumber_material
       ├── source: VALIDASI_SJ | IMPORT_MANUAL | LEGACY_IMPORT
       └── batch (satu baris = tepat satu batch)
              │
              ▼ (tiap kali Receiving COMPLETED → syncAfterReceiving()
              │  dan jadwal Senin 06:00 → opname-expired:generate)
OPNAME EXPIRED SERVICE::generate()  [DB::transaction, idempotent via updateOrCreate]
  ├── purgeOrphanBaselineWaves()           — buang wave LEGACY yatim (tanpa ledger baseline)
  ├── carriedBatches()                      — wave TERBARU per kunci (barang\|depo\|expired)
  │   sebelum minggu target (lewatkan minggu terlewat)
  │   └─ skip wave sebelum minggu baseline & wave legacy tanpa baseline aktif
  ├── receivingAggregates()                 — eligibleItems():
  │       ├── batalkan batch CANCELLED (3 jalur: receiving_id / sj_validation_item_id / receiving_item_id)
  │       ├── pintu 1: jendela minggu (scan/terima/created)
  │       ├── pintu 2: belum tercermin di snapshot mana pun pada/after jangkar
  │       ├── exclusi baseline tercapai (tanggal ≤ baseline_date / baseline_covered_at / LEGACY-*)
  │       └─ exclusi baris yang sudah dihapus operator (dismissalExcludesItem)
  │   └─ agregasi per kunci: qty_crt = Σ actual_qty; qty_pcs = Σ totalPcs()
  ├── roll-forward per kunci:
  │   qty_ini_crt  = carried.effectiveCrt()  + agg.qty_crt
  │   qty_ini_pcs  = carried.effectivePcs()  + agg.qty_pcs
  │   qty_lalu_*   = carried efektif (minggu lalu)
  └─ rollForwardCarried(): wave tanpa penerimaan baru tetap dibawa ke minggu berikutnya
              │
              ▼
OPNAME EXPIRED WAVE (snapshot per minggu)
  qty_ini_crt/pcs · qty_koreksi_crt/pcs · status_ini · sisa_hari · rekomendasi
  effectiveCrt()  = max(0, qty_ini_crt  + qty_koreksi_crt)   ← stok final (tidak negatif)
  effectivePcs()  = max(0, qty_ini_pcs  + qty_koreksi_pcs)
              │
              ▼ (sesi dibuat per depo/minggu; item = wave)
OPNAME EXPIRED SESSION (OPEN → IN_PROGRESS → PENDING_APPROVAL → APPROVED/REVISI/CANCELLED)
  freezeSessionSnapshots()  [di /start, sekali]
    └─ qty_sistem_crt/pcs disimpan per item (snapshot, tidak berubah oleh Receiving baru)
    └─ capExpectedToWave(): total acuan wave dibatasi ke stok efektif wave
       → fisik 0 berarti stok HABIS (0), bukan minus
  verifySessionItem()  [petugas lapangan]
    └─ qty_fisik_crt/pcs, disposition, condition, photo, verified_at/by
    └─ batch diterbitkan untuk baris warisan tanpa label
  markInputComplete()  [petugas = assignee] → sinyal "siap divalidasi" (status tidak berubah)
              │
              ▼ (approver INDEPENDEN, ≠ penghitung — segregasi tugas)
approve() [OpnameSessionLifecycleService] → applyApprovedCorrections()
    ├── per item terverifikasi: adjustment = fisik − qty_sistem (snapshot)
    ├── tulis ke opname_expired_adjustments (ledger koreksi per batch)
    │   unique(session_id, wave_id, item_key) → mencegah koreksi ganda saat approval diulang
    │   wasRecentlyCreated → skip jika adjustment sudah ada
    ├── wave->increment('qty_koreksi_crt/pcs', $delta)  [atomik, anti race condition]
    ├── koreksi_by = assigned_to (petugas), validated_by = approver
    └─ disposition RETUR/DISPOSAL → batch->quarantine() (mengarantina batch)
              │
              ▼
EXPORT (ExpiredStockReportService::export → OpnameExpiredExport, 3 sheet)
  Sheet 1 "Stok Final"   ← STOK AKHIR (qty sistem + koreksi disetujui, effectiveCrt/Pcs)
  Sheet 2 "Detail SKU"   ← audit lengkap (qty sistem awal, koreksi, stok final, minggu lalu)
  Sheet 3 "Nama Barang"  ← satu baris per kode barang + nama bersih/master
```

---

## 2. Penanganan `qty_pcs` di Setiap Tahap

### 2.1 Di mana `qty_pcs` boleh NULL

| Tabel / Kolom | Nullable? | Keterangan |
|---|---|---|
| `receiving_items.qty_pcs` | **Ya** | Baris VALIDASI_SJ / legacy lama bisa masuk ledger dengan `qty_pcs = NULL` dan `conversion_factor = NULL` (sebelum perbaikan `ensureReceiving`). |
| `receiving_items.conversion_factor` | **Ya** | Jika NULL juga, konversi CRT→PCS tidak tersedia. |
| `opname_expired_waves.qty_ini_pcs / qty_lalu_pcs` | Tidak (decimal:2, default 0) | Disimpan sebagai 0 kalau belum dikonversi; backfill diperlukan untuk isi nilai sebenarnya. |
| `opname_expired_session_items.qty_fisik_pcs` | **Ya** | Hasil hitung fisik petugas; boleh NULL saat belum diverifikasi. |
| `opname_expired_session_items.qty_sistem_pcs` | **Ya** | Snapshot sistem saat /start; boleh NULL pada baris warisan. |
| `opname_expired_adjustments.qty_pcs / expected_pcs / physical_pcs` | Tidak (default 0) | Diisi saat koreksi disetujui. |

### 2.2 Backfill yang berlaku

`BackfillQtyPcs` (`opname:backfill-qty-pcs`) menambal dua lapis:

1. **Ledger `receiving_items`** — hanya baris dengan `qty_pcs IS NULL` dan `actual_qty > 0` yang diisi dari faktor konversi NPN (`actual_qty × factor`). Nilai yang sudah ada **tidak pernah ditimpa** (bisa jadi hasil hitung fisik atau potongan PCS lepas). Baris tanpa konversi dilewati.
2. **Snapshot `opname_expired_waves`** — mengisi `qty_ini_pcs` / `qty_lalu_pcs` yang masih 0 sementara `qty_ini_crt` / `qty_lalu_crt > 0`, dari `CRT × factor`. Koreksi opname **tidak disentuh**.

Terdapat opsi `--dry-run`, `--skip-ledger`, `--skip-waves`.

### 2.3 Fallback konversi (tanpa menunggu backfill)

`ReceivingItem::totalPcsOrNull()`:
- `qty_pcs` jika tidak null → kembalikan;
- else `conversion_factor` jika tidak null → `actual_qty × conversion_factor`;
- else → `null`.

`ReceivingItem::totalPcs()` → sama di atas, tapi fallback `0.0`.

Di `OpnameExpiredService::receivingAggregates()` digunakan `totalPcs()` (jadi **tidak pernah null** di agregat generate; konversi dihitung di sana, bukan dianggap 0).

### 2.4 Risiko terkait `qty_pcs` NULL

- Di `resolveExpectedQuantities()` jalur batch: `expectedPcs = totalPcsOrNull() + adjustment.pcs`. Jika `qty_pcs` NULL **dan** `conversion_factor` NULL, `totalPcsOrNull()` = null; bila adjustment pcs = 0, `expectedPcs` = null. Selisih fisik − expected maka sama dengan kuantitas fisik penuh → koreksi berlebihan potensial pada baris tanpa konversi.
- `effectivePcs()` di model Wave melakukan `(float) null` → `0.0`, jadi tampilan tidak error, tetapi informasi PCS asli hilang bila backfill belum dijalankan.

---

## 3. Aliran Koreksi (Koreksi) dan Pencegahan Stok Negatif

### 3.1 Aliran koreksi

1. Petugas mencatat `qty_fisik_*` + `disposition` per item sesi (`verifySessionItem`). **Petugas tidak menulis koreksi.**
2. Approver independen (`approve()`) memanggil `applyApprovedCorrections()`:
   - Delta per item = `fisik − qty_sistem` (snapshot yang dibekukan di /start).
   - Setiap delta ditulis ke `opname_expired_adjustments` (ledger koreksi per batch) dengan `expected_*` / `physical_*` untuk audit.
   - `unique(session_id, wave_id, item_key)` + pengecekan `wasRecentlyCreated` mencegah koreksi ganda jika approval diulang.
   - `wave->increment('qty_koreksi_crt/pcs', $delta)` dilakukan **atomik** (tidak baca-tulis biasa) agar transaksi pesaing yang commit di antara baca dan tulis tidak menimpa koreksi.
   - `koreksi_by = assigned_to` (petugas penyusun angka), `validated_by = approver` (identitas approver).
   - Jika `disposition ∈ {RETUR, DISPOSAL}` → `batch->quarantine()` (mengarantina batch).

### 3.2 Pencegahan stok negatif

Stok negatif dicegah pada **baca/tampilan**, bukan dibatasi pada tulisan kolom `qty_koreksi`:

- `OpnameExpiredWave::effectiveCrt()` = `max(0.0, qty_ini_crt + qty_koreksi_crt)`
- `OpnameExpiredWave::effectivePcs()` = `max(0.0, qty_ini_pcs + qty_koreksi_pcs)`

Jadi koreksi yang melebihi qty sistem → stok tampil `0`, tidak minus. Ini sengaja untuk pelaporan manajemen, bukan audit aritmetika mentah.

Di sisi session, `capExpectedToWave()` memastikan total acuan sistem satu wave tidak melebihi stok efektif wave (diskalakan proporsional; sisa pembulatan dimasukkan ke baris terakhir non-null). Dengan demikian fisik `0` berarti stok habis (`0`), bukan minus.

**Catatan:** Kolom `qty_koreksi_crt/pcs` sendiri di database tetap boleh negatif; clamping terjadi hanya lewat accessor `effectiveCrt()/effectivePcs()`. Laporan dan export memakai accessor ini, jadi konsisten, namun query agregat mentah di DB (bypassing model) masih bisa menunjukkan minus.

---

## 4. Logika Roll-Forward `generate()` dan Idempotensi

### 4.1 Roll-forward

Dipanggil oleh:
- `GenerateOpnameExpired` command (jadwal Senin 06:00 via `routes/console.php`, atau `--week` manual).
- `OpnameExpiredService::syncAfterReceiving()` setiap kali `Receiving` berstatus `COMPLETED` (tidak menunggu Senin).

Alur dalam `DB::transaction`:

1. `purgeOrphanBaselineWaves()` — hapus wave LEGACY yang kunci `barang|depo|expired`-nya tidak lagi punya baris ledger baseline. Wave yang masih dipakai sesi berjalan dilewati.
2. `carriedBatches()` — ambil wave **terbaru per kunci** sebelum minggu target (bukan cuma `subWeek()`), sehingga jika satu minggu terlewat generate, rantai tidak putus dan stok tetap terbawa. Wave sebelum minggu baseline & wave legacy tanpa baseline aktif dikecualikan.
3. `receivingAggregates()` — terima baru minggu ini (eligible items).
4. `qty_ini = carried.effective + agg` (roll-forward penuh; stok EXPIRED tetap dibawa sampai ditindak).
5. `rollForwardCarried()` — wave tanpa penerimaan baru tetap dibuat ulang untuk minggu ini (carried-only), dengan `qty_lalu = qty_ini = carried.effective`.

### 4.2 Idempotensi

- `updateOrCreate` pada kunci `(week_start, kode_depo, kode_barang, expired_date_ini)` → generate dapat dipanggil berulang kali (termasuk tiap receiving selesai) tanpa duplikasi.
- Seluruh generate dibungkus `DB::transaction` → dua admin yang menekan Generate bersamaan tidak menghasilkan agregat campuran.
- `syncAfterReceiving` dipanggil dengan `user = null` (tanpa filter depot) karena dipicu sistem, bukan pengguna.
- `pendingSummary()` berbasis pada `eligibleItems()` yang sama dengan `generate()`, jadi angka "belum di-generate" tidak ambigu.

### 4.3 Penanganan dismissi (baris stok kosong dihapus operator)

- `isDismissedCarried()`: wave carried dengan `id <= dismissal.last_wave_id` tidak dibawa qty-nya.
- `dismissalExcludesItem()`: baris ledger lama yang dibuat sebelum waktu dismissi tidak dikembalikan; penerimaan **setelah** dismissi tetap masuk.
- Jika dismissed dan qty total = 0 → barus tidak dibentuk ulang.

---

## 5. Struktur Sheet Export dan Sheet "Stok Final"

Export diakses via `GET /api/v1/opname-expired/export` (dikelola `ExpiredStockReportService::export`), menggunakan paket `Maatwebsite Excel` dengan `OpnameExpiredExport` (tiga sheet melalui `WithMultipleSheets`).

### Sheet 1 — "Stok Final" ← **SHEET STOK AKHIR / FINAL STOCK**

Inilah satu-satunya tabel angka yang dipakai untuk membaca stok akhir. Nilai = snapshot sistem + koreksi opname yang disetujui (`effectiveCrt()` / `effectivePcs()`), yang sudah di-clamp ke minimum 0.

Kolom:
`Depo | Kode Barang | Nama Barang | New Name | Alias | Minggu | Expired Date | Sisa Hari | Status | Stok Final (CRT/ZAK) | Stok Final (PCS) | Sudah Opname | Tanggal Opname | Rekomendasi | Sumber Material`

### Sheet 2 — "Detail SKU"

Audit lengkap per wave. Termasuk kolom mentah dan koreksi supaya bisa direkonsiliasi (sheet "Stok Final" hanya ringkasan).

Kolom:
`Depo | Kode Barang | Nama Barang | New Name | Alias | Detail SKU | Minggu | Qty Sistem Awal (CRT) | Qty Sistem Awal (PCS) | Koreksi Opname (CRT) | Koreksi Opname (PCS) | Stok Final (CRT) | Stok Final (PCS) | Stok Minggu Lalu (CRT) | Stok Minggu Lalu (PCS) | Expired Date Ini | Expired Date Lalu | Sisa Hari | Status Ini | Status Lalu | Perubahan | Rekomendasi | Sumber Material | Tanggal Penerimaan`

### Sheet 3 — "Nama Barang"

Satu baris per `kode_barang` + nama bersih dari `ProductNameResolver` (NPN master menang; kode belum ada di master tidak berubah jadi nama kosong), dengan `new_name` dan `alias`.

Catatan: ada juga laporan terpisah `PenerimaanExpiredReportExport` (grain `ledger`, satu baris = satu penerimaan, qty mentah) yang **tidak boleh dijumlahkan lintas grain** dengan grain `wave` (dokumentasi di kode `ExpiredStockReportService`).

---

## 6. Risiko dan Gap yang Ditemukan di Kode

Berikut daftar risiko/gap yang tetap ada, mengutamakan dari yang berdampak pada akurasi stok dan integritas audit:

### A. Stok negatif hanya difisikkan pada accessor, bukan pada tulisan DB
`qty_koreksi_crt/pcs` di tabel `opname_expired_waves` boleh bernilai negatif secara fisik. Clamping ke `0` terjadi hanya di `effectiveCrt()/effectivePcs()`. Query atau laporan eksternal yang membaca kolom mentah (bypassing Eloquent model) akan melihat angka minus.

### B. `qty_pcs` bisa tetap NULL tanpa konversi
Jika `Npn::pcConversion()` mengembalikan null (barang tidak ada di master NPN), `BackfillQtyPcs` melewati baris itu baik di ledger maupun di wave. Di `resolveExpectedQuantities()` jalur batch, `expectedPcs` bisa menjadi `null`, sehingga selisih koreksi pcs = kuantitas fisik penuh → risiko koreksi berlebihan pada baris tanpa faktor konversi.

### C. Tidak ada karantina otomatis untuk wave berstatus `EXPIRED`
Stok yang expired tetap dibawa roll-forward (sengaja, agar tidak hilang dari monitoring sampai ditindak), namun tidak ada mekanisme otomatis yang mengarantina batch atau menghentikan roll-forward ketika `status_ini === 'EXPIRED'`. Pengendalian bergantung sepenuhnya pada petugas melalui disposition RETUR/DISPOSAL di sesi opname.

### D. `dismissalExcludesItem()` tergantung pada `ReceivingItem.created_at`
Jika `created_at` null pada baris ledger, baris itu **tidak dikecualikan** dari dismissi → potensi "kebangkitan" (resurrect) stok kosong yang sudah dihapus operator.

### E. `BackfillQtyPcs` tidak menyentuh koreksi opname
Dokumentasi di kode sudah menyebutkan ini (`koreksi opname tidak disentuh`), tetapi berarti wave historis yang sudah memiliki koreksi tidak akan pernah ditulis ulang qty PCS-nya oleh command ini. Data PCS historis pada wave dengan koreksi tetap mengikuti nilai lama.

### F. `capExpectedToWave()` memberikan sisa pembulatan ke baris terakhir non-null
Jika semua item dalam satu wave memiliki `qty_pcs = null` (unit PCS tidak tersedia), faktor PCS tidak akan pernah diterapkan dan residual pcs tidak terdistribusi. Ini aman secara total (total tetap sama batas), tetapi detail per-baris mungkin tidak represensif.

### G. Segregasi tugas diimplementasi di layanan, bukan dibatasi skema DB
`ensureDecider()` mencegah assien memvalidasi hasil hitungannya sendiri di level PHP. Tidak ada constraint database yang memberlakukan `decided_by ≠ assigned_to`; risiko jika ada jalan pintas API masa depan yang tidak melalui `OpnameSessionLifecycleService`.

### H. Sesi legacy `STATUS_COMPLETED`
Terdapat konstanta `STATUS_COMPLETED` yang didokumentasikan sebagai "Sesi lama pra-approval yang tercatat selesai (danger legacy)". Ia tidak termasuk dalam `OPEN_STATUSES`, sehingga treated sebagai final — namun keberadaannya sebagai status bahaya perlu di-review apakah masih ada data historis yang menggunakannya dan apakah perlu diarsipkan.

### I. `generate()` dengan `user = null` dari `syncAfterReceiving`
Ketika dipicu oleh Receiving selesai, tidak ada filter depot. Jika di masa depan ada multi-tenancy depot yang ketat, generate dipicu sistem akan memproses semua depot, bukan cuma depot terkait receiving yang selesai. (Saat ini perilaku ini disengaja untuk memastikan rantai roll-forward seluruhnya terpecah.)

### J. Export hanya mencakup grain `wave` untuk `opname-expired/export`
Laporan `PenerimaanExpiredReportExport` (grain ledger) memiliki endpoint terpisah (`/reports/penerimaan-batch-expired/export`). Pengguna perlu tahu mana endpoint mana untuk stok efektif vs. ledger mentah, untuk menghindari membaca qty mentah sebagai stok akhir.

---

## Rekomendasi Tindak Lanjut

1. Pertimbangkan menambahkan constraint/database check atau accessor tambahan agar `qty_koreksi` tidak boleh membuat stok efektif negatif di level tulisan (atau setidaknya dokumentasikan secara jelas bahwa clamping hanya di accessor).
2. Selesaikan master NPN untuk semua `kode_barang` aktif agar `BackfillQtyPcs` dapat mengisi `qty_pcs` dan menghindari `expectedPcs = null` di `resolveExpectedQuantities`.
3. Evaluasi apakah status `EXPIRED` memicu karantina otomatis atau penahanan roll-forward untuk batch yang telah melewati tanggal expired.
4. Pertimbangkan constraint DB `CHECK (decided_by <> assigned_to)` untuk menguatkan segregasi tugas di luar level layanan.
5. Tinjau data historis dengan status `STATUS_COMPLETED` dan putuskan apakah perlu diarsipkan atau dikonversi ke status final standar.

---

**Catatan:** Laporan ini disusun berdasarkan analisis statis codebase dan uji fitur yang ada. Background result dari subagent paralel belum tampa
kan pada waktu laporan ini ditulis; jika tersedia, temuan tambahan dapat disisipkan sebagai bagian tambahan.
