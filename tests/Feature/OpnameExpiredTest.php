<?php

namespace Tests\Feature;

use App\Imports\ReceivingItemImport;
use App\Mail\OpnameExpiredNotification;
use App\Models\ApprovalHistory;
use App\Models\Batch;
use App\Models\ClusterPrincipal;
use App\Models\EmailRecipient;
use App\Models\Npn;
use App\Models\OpnameExpiredBaselineAudit;
use App\Models\OpnameExpiredBaselineImport;
use App\Models\OpnameExpiredSession;
use App\Models\OpnameExpiredSessionItem;
use App\Models\OpnameExpiredWave;
use App\Models\Permission;
use App\Models\Receiving;
use App\Models\ReceivingItem;
use App\Models\RencanaKirim;
use App\Models\RencanaKirimItem;
use App\Models\Role;
use App\Models\SjValidation;
use App\Models\SjValidationItem;
use App\Models\User;
use App\Services\OpnameExpiredService;
use App\Support\ProductNameResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class OpnameExpiredTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-09-09 10:00:00');

        $role = Role::firstOrCreate(['slug' => 'opname_test'], ['name' => 'Opname Test']);
        foreach (['penerimaan.view', 'penerimaan.create', 'penerimaan.edit', 'penerimaan.delete', 'penerimaan.baseline', 'opname.view', 'opname.create', 'opname.edit', 'opname.delete'] as $slug) {
            $perm = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'menu_group' => 'Test']);
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }

        $this->user = User::create([
            'email' => 'opname@test.com',
            'password' => 'password',
            'full_name' => 'Opname User',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'operator',
            'status' => 'active',
        ]);
        $role->users()->attach($this->user->id);

        Sanctum::actingAs($this->user);
    }

    private function receipt(string $kode, string $nama, float $qty, string $expired, string $tanggalTerima, ?float $pcs = null, string $source = 'IMPORT_MANUAL'): ReceivingItem
    {
        return ReceivingItem::create([
            'source' => $source,
            'kode_barang' => $kode,
            'nama_barang' => $nama,
            'actual_qty' => $qty,
            'expected_qty' => $qty,
            'qty_pcs' => $pcs ?? $qty,
            'satuan' => 'CRT',
            'expired_date' => $expired,
            'tanggal_penerimaan' => $tanggalTerima,
            'sumber_material' => 'PT Pengirim Test',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'condition' => 'GOOD',
            'scanned_by' => $this->user->id,
        ]);
    }

    private function grantDeleteValidated(): void
    {
        $permission = Permission::firstOrCreate(
            ['slug' => 'opname.delete_validated'],
            ['name' => 'Hapus Wave Opname Tervalidasi', 'menu_group' => 'Opname', 'is_active' => true],
        );
        $role = Role::where('slug', 'opname_test')->firstOrFail();
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        User::clearPermissionCache($this->user->id);
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function baselineFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            'kode_barang', 'nama_barang', 'qty_crt_zak', 'qty_pcs',
            'tgl_expired_date', 'tgl_penerimaan',
        ], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');

        return UploadedFile::fake()->createWithContent('baseline.xlsx', (string) ob_get_clean());
    }

    public function test_generate_creates_wave_with_remaining_days_and_status(): void
    {
        $this->receipt('B-OP-01', 'Produk Aman', 10, '2027-01-01', '2026-09-09');
        $this->receipt('B-OP-02', 'Produk Kritis', 5, '2026-09-10', '2026-09-09');
        $this->receipt('B-OP-03', 'Produk Expired', 2, '2026-09-01', '2026-09-09');

        $result = app(OpnameExpiredService::class)->generate();

        $this->assertSame('2026-09-07', $result['week_start']);
        $this->assertSame('2026-09-13', $result['week_end']);
        $this->assertSame(3, $result['batches']);

        $this->assertDatabaseHas('opname_expired_waves', [
            'week_start' => '2026-09-07',
            'kode_barang' => 'B-OP-01',
            'sisa_hari' => 114,
            'status_ini' => 'AMAN',
            'qty_ini_crt' => 10,
        ]);

        $this->assertDatabaseHas('opname_expired_waves', [
            'week_start' => '2026-09-07',
            'kode_barang' => 'B-OP-02',
            'sisa_hari' => 1,
            'status_ini' => 'KRITIS',
        ]);

        $this->assertDatabaseHas('opname_expired_waves', [
            'week_start' => '2026-09-07',
            'kode_barang' => 'B-OP-03',
            'sisa_hari' => -8,
            'status_ini' => 'EXPIRED',
        ]);
    }

    public function test_generate_rolls_forward_quantity_to_next_week(): void
    {
        $this->receipt('B-OP-01', 'Produk Rolldir', 10, '2027-01-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-16 10:00:00');
        $this->receipt('B-OP-01', 'Produk Rolldir', 5, '2027-01-01', '2026-09-14');

        $result = app(OpnameExpiredService::class)->generate();

        $this->assertSame('2026-09-14', $result['week_start']);

        $wave = OpnameExpiredWave::where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-OP-01')
            ->first();

        $this->assertNotNull($wave);
        $this->assertEquals(10, $wave->qty_lalu_crt);
        $this->assertEquals(15, $wave->qty_ini_crt);
        $this->assertSame('NAIK +5', $wave->perubahan);
    }

    public function test_generate_carries_batch_forward_when_no_new_receiving(): void
    {
        $this->receipt('B-OP-01', 'Produk Lanjut', 10, '2026-10-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-16 10:00:00');
        $result = app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-OP-01')
            ->first();

        $this->assertNotNull($wave);
        $this->assertEquals(10, $wave->qty_lalu_crt);
        $this->assertEquals(10, $wave->qty_ini_crt);
        $this->assertNotNull($result);
    }

    public function test_deleting_zero_stock_wave_does_not_resurrect_previous_quantity_next_week(): void
    {
        $this->grantDeleteValidated();

        $this->receipt('B-ZERO-01', 'Produk Nol', 50, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate(); // minggu 2026-09-07: qty 50

        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate(); // minggu 2026-09-14: carry 50

        // Operator mengoreksi stok menjadi habis (50 - 50 = 0), lalu menghapus
        // baris "stok kosong" itu dari monitoring minggu ini.
        $wave = OpnameExpiredWave::query()
            ->where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-ZERO-01')
            ->firstOrFail();
        $wave->update(['qty_koreksi_crt' => -50, 'qty_koreksi_pcs' => -50, 'koreksi_by' => $this->user->id]);

        $this->deleteJson("/api/v1/opname-expired/{$wave->id}")->assertOk();

        $this->assertDatabaseHas('opname_expired_dismissals', [
            'kode_barang' => 'B-ZERO-01',
            'kode_depo' => 'DPO',
            'expired_date' => '2027-01-01',
            'last_wave_id' => $wave->id,
        ]);

        $this->travelTo('2026-09-23 10:00:00');
        app(OpnameExpiredService::class)->generate(); // minggu 2026-09-21

        $this->assertDatabaseMissing('opname_expired_waves', [
            'week_start' => '2026-09-21',
            'kode_barang' => 'B-ZERO-01',
        ]);
    }

    public function test_new_receipt_after_zero_stock_deletion_appears_with_only_new_quantity(): void
    {
        $this->grantDeleteValidated();

        $this->receipt('B-ZERO-02', 'Produk Nol Susulan', 50, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::query()
            ->where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-ZERO-02')
            ->firstOrFail();
        $wave->update(['qty_koreksi_crt' => -50, 'qty_koreksi_pcs' => -50, 'koreksi_by' => $this->user->id]);
        $this->deleteJson("/api/v1/opname-expired/{$wave->id}")->assertOk();

        // Penerimaan baru setelah penghapusan tetap harus muncul — tapi hanya
        // qty baru, bukan 50 dari snapshot lama.
        $this->travelTo('2026-09-23 10:00:00');
        $this->receipt('B-ZERO-02', 'Produk Nol Susulan', 5, '2027-01-01', '2026-09-22');
        app(OpnameExpiredService::class)->generate();

        $next = OpnameExpiredWave::query()
            ->where('week_start', '2026-09-21')
            ->where('kode_barang', 'B-ZERO-02')
            ->first();

        $this->assertNotNull($next);
        $this->assertEquals(0, $next->qty_lalu_crt);
        $this->assertEquals(5, $next->qty_ini_crt);
    }

    public function test_regenerating_same_week_after_zero_stock_deletion_does_not_recreate_row(): void
    {
        $this->grantDeleteValidated();

        $this->receipt('B-ZERO-03', 'Produk Nol Regenerate', 50, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::query()
            ->where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-ZERO-03')
            ->firstOrFail();
        $wave->update(['qty_koreksi_crt' => -50, 'qty_koreksi_pcs' => -50, 'koreksi_by' => $this->user->id]);
        $this->deleteJson("/api/v1/opname-expired/{$wave->id}")->assertOk();

        // Menekan Generate lagi di minggu yang sama tidak boleh menghidupkan
        // kembali baris stok kosong yang sudah dihapus.
        app(OpnameExpiredService::class)->generate();

        $this->assertDatabaseMissing('opname_expired_waves', [
            'week_start' => '2026-09-14',
            'kode_barang' => 'B-ZERO-03',
        ]);
    }

    public function test_deleting_wave_with_stock_still_rolls_forward_from_previous_snapshot(): void
    {
        // Penanda hanya untuk stok kosong. Stok yang masih ada tetap wajib
        // dipantau — menghapus baris minggu ini tidak boleh menghilangkannya.
        $this->receipt('B-KEEP-01', 'Produk Masih Ada', 10, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::query()
            ->where('week_start', '2026-09-07')
            ->where('kode_barang', 'B-KEEP-01')
            ->firstOrFail();
        $this->deleteJson("/api/v1/opname-expired/{$wave->id}")->assertOk();

        $this->assertDatabaseMissing('opname_expired_dismissals', [
            'kode_barang' => 'B-KEEP-01',
        ]);

        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate();

        $next = OpnameExpiredWave::query()
            ->where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-KEEP-01')
            ->first();

        $this->assertNotNull($next);
        $this->assertEquals(10, $next->qty_ini_crt);
    }

    public function test_generate_rolls_forward_expired_batch_until_acted_upon(): void
    {
        // Aturan baku: batch EXPIRED tidak boleh hilang dari monitoring —
        // terbawa ke minggu depan dengan qty + statusnya sampai ditindak.
        $this->receipt('B-OP-01', 'Produk Kadaluarsa', 10, '2026-09-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate();

        $this->assertDatabaseHas('opname_expired_waves', [
            'week_start' => '2026-09-07',
            'kode_barang' => 'B-OP-01',
            'status_ini' => 'EXPIRED',
        ]);

        $this->assertDatabaseHas('opname_expired_waves', [
            'week_start' => '2026-09-14',
            'kode_barang' => 'B-OP-01',
            'status_ini' => 'EXPIRED',
            'qty_ini_crt' => 10,
            'qty_lalu_crt' => 10,
        ]);
    }

    public function test_generate_carries_forward_across_skipped_week(): void
    {
        // Minggu 2026-09-14 dan 2026-09-21 sengaja tidak di-generate.
        // Bawaan harus melompat ke snapshot terakhir per kunci (2026-09-07),
        // bukan hanya tepat satu minggu sebelumnya — kalau tidak, stok
        // hilang dari monitoring selamanya hanya karena satu minggu terlewat.
        $this->receipt('B-SKIP-01', 'Produk Lompat Minggu', 10, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-28 10:00:00');
        $result = app(OpnameExpiredService::class)->generate();

        $this->assertSame('2026-09-28', $result['week_start']);

        $wave = OpnameExpiredWave::where('week_start', '2026-09-28')
            ->where('kode_barang', 'B-SKIP-01')
            ->first();

        $this->assertNotNull($wave);
        $this->assertEquals(10, $wave->qty_lalu_crt);
        $this->assertEquals(10, $wave->qty_ini_crt);
    }

    public function test_generate_includes_new_receipt_whose_date_passed_skipped_week(): void
    {
        // Penerimaan susulan produk yang sama dengan tanggal di minggu yang
        // terlewat (2026-09-14, tidak pernah di-generate) harus tetap masuk
        // generate berikutnya beserta qty-nya — bukan tenggelam karena kuncinya
        // sudah ada di wave lama.
        $this->receipt('B-SKIP-02', 'Produk Susulan Lewat', 10, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-28 10:00:00');
        $this->receipt('B-SKIP-02', 'Produk Susulan Lewat', 5, '2027-02-01', '2026-09-16', null, 'VALIDASI_SJ');

        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('week_start', '2026-09-28')
            ->where('kode_barang', 'B-SKIP-02')
            ->first();

        $this->assertNotNull($wave);
        $this->assertEquals(10, $wave->qty_lalu_crt);
        $this->assertEquals(15, $wave->qty_ini_crt);
        $this->assertSame('NAIK +5', $wave->perubahan);
    }

    public function test_generate_includes_late_input_after_snapshot_for_monitored_product(): void
    {
        // Penerimaan bulan lalu yang baru di-input hari ini untuk produk yang
        // SUDAH dimonitor: snapshot minggu jangkar (2026-09-07) diambil
        // sebelum baris susulan di-input, jadi baris itu belum tercermin di
        // wave mana pun — harus masuk generate berikutnya beserta qty-nya.
        $this->receipt('B-LATE-01', 'Produk Input Susulan', 10, '2027-02-01', '2026-09-09', null, 'VALIDASI_SJ');

        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-16 10:00:00');
        $this->receipt('B-LATE-01', 'Produk Input Susulan', 5, '2027-02-01', '2026-09-09', null, 'VALIDASI_SJ');

        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-LATE-01')
            ->first();

        $this->assertNotNull($wave);
        $this->assertEquals(10, $wave->qty_lalu_crt);
        $this->assertEquals(15, $wave->qty_ini_crt);
        $this->assertSame('NAIK +5', $wave->perubahan);
    }

    public function test_manual_stock_import_via_api_auto_generates_wave(): void
    {
        $file = $this->baselineFile([
            ['B-AUTO-IMP', 'Produk Auto Import', 4, 48, '2027-01-01', '2026-09-09'],
        ]);

        $response = $this->post('/api/v1/receiving-items/import', ['file' => $file], [
            'Accept' => 'application/json',
        ]);

        $response->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('opname_synced', true);

        $this->assertDatabaseHas('opname_expired_waves', [
            'kode_barang' => 'B-AUTO-IMP',
            'kode_depo' => 'DPO',
            'qty_ini_crt' => 4,
        ]);
    }

    public function test_manual_receipt_import_via_api_sets_import_source(): void
    {
        Npn::create([
            'BOSnetszProductId' => 'B-IMP-01',
            'SAPszProductId' => 'SAP-IMP-01',
            'szNickName' => 'Produk Import',
            'decUomConversion1' => 12,
            'szStatus' => 'EXISTING',
        ]);

        $this->postJson('/api/v1/receiving-items', [
            'kode_barang' => 'B-IMP-01',
            'qty_crt' => 3,
            'qty_pcs' => 36,
            'expired_date' => '2027-01-01',
            'tanggal_penerimaan' => '2026-09-09',
            'sumber_material' => 'PT Pengirim',
        ])->assertCreated();

        $this->assertDatabaseHas('receiving_items', [
            'kode_barang' => 'B-IMP-01',
            'source' => 'IMPORT_MANUAL',
            'kode_depo' => 'DPO',
            'actual_qty' => 3,
            'qty_pcs' => 36,
            'sumber_material' => 'PT Pengirim',
        ]);
    }

    public function test_manual_receipt_rejects_zero_qty(): void
    {
        $this->postJson('/api/v1/receiving-items', [
            'kode_barang' => 'B-ZERO',
            'qty_crt' => 0,
            'expired_date' => '2027-01-01',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('receiving_items', ['kode_barang' => 'B-ZERO']);
    }

    public function test_manual_receipt_keeps_pcs_as_physical_input_not_derived_from_conversion(): void
    {
        // PCS adalah inputan fisik tersendiri. Konversi NPN disimpan sebagai
        // kolom informasi dan tidak pernah dilipatkan ke qty_pcs.
        Npn::create([
            'BOSnetszProductId' => 'B-DERIVE',
            'szNickName' => 'Produk Derivasi',
            'decUomConversion1' => 12,
            'szStatus' => 'EXISTING',
        ]);

        $this->postJson('/api/v1/receiving-items', [
            'kode_barang' => 'B-DERIVE',
            'qty_crt' => 3,
            'expired_date' => '2027-01-01',
        ])->assertCreated();

        $this->assertDatabaseHas('receiving_items', [
            'kode_barang' => 'B-DERIVE',
            'qty_pcs' => null,
            'conversion_factor' => 12,
        ]);
    }

    public function test_wave_update_records_validation_and_koreksi(): void
    {
        $this->receipt('B-OP-01', 'Produk Validasi', 10, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-OP-01')->first();

        $this->putJson("/api/v1/opname-expired/{$wave->id}", [
            'qty_koreksi_crt' => -2,
        ])->assertStatus(422);

        $this->putJson("/api/v1/opname-expired/{$wave->id}", [
            'qty_koreksi_crt' => -2,
            'reason' => 'Koreksi manual hasil cek lapangan.',
        ])->assertOk();

        $wave->refresh();
        $this->assertEquals(-2, $wave->qty_koreksi_crt);
        $this->assertEquals(8, $wave->effectiveCrt());
        $this->assertNotNull($wave->koreksi_at);
        $this->assertSame($this->user->id, $wave->koreksi_by);

        $history = ApprovalHistory::where('subject_type', OpnameExpiredWave::class)
            ->where('subject_id', $wave->id)
            ->where('action', 'manual_adjust')
            ->firstOrFail();
        $this->assertSame('Koreksi manual hasil cek lapangan.', $history->reason);
        $this->assertSame('ADJUSTED', $history->to_status);
    }

    public function test_export_monitoring_memakai_qty_efektif_setelah_koreksi(): void
    {
        // Kasus user: stok sistem 335 CRT / 100 PCS, checker menghitung fisik
        // 135 CRT sehingga koreksi -200 CRT. Export monitoring wajib
        // menampilkan stok akhir 135, bukan snapshot 335.
        $this->receipt('B-EXP-01', 'Produk Export', 335, '2027-01-01', '2026-09-09', 100);
        app(OpnameExpiredService::class)->generate();

        OpnameExpiredWave::where('kode_barang', 'B-EXP-01')->firstOrFail()
            ->update([
                'qty_koreksi_crt' => -200,
                'qty_koreksi_pcs' => 0,
                'validated_at' => '2026-09-10 08:00:00',
            ]);

        $response = $this->get('/api/v1/opname-expired/export');
        $response->assertOk()->assertHeader(
            'content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );

        $temp = tempnam(sys_get_temp_dir(), 'opname-export').'.xlsx';
        file_put_contents($temp, $response->streamedContent());

        try {
            $spreadsheet = IOFactory::load($temp);
            $rows = $spreadsheet->getSheetByName('Detail SKU')->rangeToArray('A1:X2');
            $final = $spreadsheet->getSheetByName('Stok Final')->rangeToArray('A1:O2');
        } finally {
            @unlink($temp);
        }

        $this->assertSame('Nama Barang', $rows[0][2]);
        $this->assertSame('New Name', $rows[0][3]);
        $this->assertSame('Alias', $rows[0][4]);
        $this->assertSame('Detail SKU', $rows[0][5]);
        $this->assertSame('Minggu', $rows[0][6]);
        $this->assertSame('Qty Sistem Awal (CRT/ZAK)', $rows[0][7]);
        $this->assertSame('Koreksi Opname (CRT/ZAK)', $rows[0][9]);
        $this->assertSame('Stok Final (CRT/ZAK)', $rows[0][11]);

        $this->assertEquals(335, (float) $rows[1][7]);
        $this->assertEquals(100, (float) $rows[1][8]);
        $this->assertEquals(-200, (float) $rows[1][9]);
        $this->assertEquals(135, (float) $rows[1][11]);
        $this->assertEquals(100, (float) $rows[1][12]);
        // Minggu ditulis dd/mm/yyyy, bukan Y-m-d mentah.
        $this->assertSame('07/09/2026', $rows[1][6]);
        $this->assertSame('Produk Export', $rows[1][2]);
        $this->assertSame('-', $rows[1][3]);
        $this->assertSame('-', $rows[1][4]);
        $this->assertSame('Produk Export', $rows[1][5]);

        // Sheet pertama adalah stok real yang dipakai user: hanya angka final.
        $this->assertSame('Stok Final', $spreadsheet->getSheet(0)->getTitle());
        $this->assertSame('Stok Final (CRT/ZAK)', $final[0][9]);
        $this->assertSame('Stok Final (PCS)', $final[0][10]);
        $this->assertEquals(135, (float) $final[1][9]);
        $this->assertEquals(100, (float) $final[1][10]);
        $this->assertSame('Ya', $final[1][11]);
        $this->assertSame('10-09-2026', $final[1][12]);
    }

    public function test_stok_efektif_dibatasi_nol_bukan_negatif(): void
    {
        // Koreksi yang melebihi stok sistem berarti barang habis (0), bukan
        // angka minus. Angka minus membuat laporan manajemen tidak masuk akal
        // dan muncul sebagai baris "stok kosong" yang tidak bisa dibaca.
        $this->receipt('B-NEG-01', 'Produk Minus', 10, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-NEG-01')->firstOrFail();
        $wave->update(['qty_koreksi_crt' => -15, 'qty_koreksi_pcs' => -15]);

        $wave->refresh();
        $this->assertSame(0.0, $wave->effectiveCrt());
        $this->assertSame(0.0, $wave->effectivePcs());
    }

    public function test_generate_ulang_minggu_sama_mempertahankan_baris_terlambat_input(): void
    {
        // Baris bertanggal terima minggu lampau tetapi baru di-input sekarang
        // masuk lewat jembatan "belum tercermin di snapshot". Generate ulang
        // di minggu yang sama membangun kembali qty_ini, jadi baris itu tidak
        // boleh dianggap duplikat lalu hilang.
        $this->receipt('B-LATE-01', 'Produk Telat Input', 10, '2027-01-01', '2026-08-01');

        app(OpnameExpiredService::class)->generate();
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('week_start', '2026-09-07')
            ->where('kode_barang', 'B-LATE-01')
            ->first();

        $this->assertNotNull($wave);
        $this->assertEquals(10, (float) $wave->qty_ini_crt);
        $this->assertEquals(10, $wave->effectiveCrt());
    }

    public function test_generate_tidak_menghitung_pcs_dari_konversi_saat_qty_pcs_kosong(): void
    {
        // Baris dengan qty_pcs NULL tetap 0 PCS di monitoring. Konversi
        // adalah kolom informasi; melipatnya ke PCS menghasilkan angka
        // ribuan yang bukan hitungan petugas.
        $item = $this->receipt('B-KONV-1', 'Produk Konversi', 4, '2027-01-01', '2026-09-09');
        $item->update(['qty_pcs' => null, 'conversion_factor' => 20]);

        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-KONV-1')->firstOrFail();
        $this->assertEquals(4, (float) $wave->qty_ini_crt);
        $this->assertEquals(0, (float) $wave->qty_ini_pcs);
    }

    public function test_export_memisahkan_nama_bersih_dan_detail_sku(): void
    {
        // Master NPN menyimpan deskripsi dalam format "SKU/ALIAS-NAMA".
        // Sheet Nama Barang harus bersih, sheet Detail SKU tetap menyimpan
        // string mentahnya agar bisa diaudit.
        Npn::create([
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'BOSnetszProductId' => '90101321112100',
            'SAPszProductId' => '9000003143',
            'szNickName' => 'BON5',
            'szNickNameNew' => 'DBBCO5',
            'szShortDescription' => 'DBBCO5/BON5-Dilan Bon Bon Chocolate 13gr',
        ]);

        $this->receipt(
            '90101321112100',
            'DBBCO5/BON5-Dilan Bon Bon Chocolate 13gr',
            5,
            '2027-01-01',
            '2026-09-09',
            60,
        );
        app(OpnameExpiredService::class)->generate();

        $response = $this->get('/api/v1/opname-expired/export');
        $response->assertOk();

        $temp = tempnam(sys_get_temp_dir(), 'opname-export').'.xlsx';
        file_put_contents($temp, $response->streamedContent());

        try {
            $spreadsheet = IOFactory::load($temp);
            $rows = $spreadsheet->getSheetByName('Detail SKU')->rangeToArray('A1:X2');
            $names = $spreadsheet->getSheetByName('Nama Barang')->rangeToArray('A1:D2');
        } finally {
            @unlink($temp);
        }

        $this->assertSame('Dilan Bon Bon Chocolate 13gr', $rows[1][2]);
        $this->assertSame('DBBCO5', $rows[1][3]);
        $this->assertSame('BON5', $rows[1][4]);
        $this->assertSame('DBBCO5/BON5-Dilan Bon Bon Chocolate 13gr', $rows[1][5]);
        $this->assertSame('07/09/2026', $rows[1][6]);

        $this->assertSame(['Kode Barang', 'Nama Barang', 'New Name', 'Alias'], $names[0]);
        $this->assertSame(
            ['90101321112100', 'Dilan Bon Bon Chocolate 13gr', 'DBBCO5', 'BON5'],
            $names[1]
        );
    }

    public function test_export_mengambil_alias_setelah_sku(): void
    {
        // Kolom Alias = token antara "/" dan "-" pada detail master:
        // GKAOG5/AJTSZ-Garuda ... → AJTSZ.
        $samples = [
            'GKAOG5' => ['AJTSZ', 'Garuda Kacang Atom Original -33g'],
            'GKAOG7' => ['AJTM', 'Garuda Kacang Atom Original -100g'],
            'GKAOG8' => ['AJTF8Z', 'Garuda Kacang Atom Original -17gr'],
            'GKAPD9' => ['APC', 'Garuda Kacang Atom Pedas -220g'],
        ];

        foreach ($samples as $kode => [$alias, $nama]) {
            Npn::create([
                'kode_depo' => 'DPO',
                'nama_depo' => 'Depo Test',
                'BOSnetszProductId' => $kode,
                'szNickName' => $kode,
                'szShortDescription' => "{$kode}/{$alias}-{$nama}",
            ]);
            $this->receipt($kode, "{$kode}/{$alias}-{$nama}", 2, '2027-01-01', '2026-09-09');
        }
        app(OpnameExpiredService::class)->generate();

        $response = $this->get('/api/v1/opname-expired/export');
        $response->assertOk();
        $rows = $this->exportSheetRows($response->streamedContent(), 'Detail SKU');

        $mapped = collect(array_slice($rows, 1))
            ->mapWithKeys(fn (array $row): array => [(string) $row[1] => [$row[2], $row[3], $row[4]]])
            ->all();

        $this->assertSame([
            'GKAOG5' => ['Garuda Kacang Atom Original -33g', 'GKAOG5', 'AJTSZ'],
            'GKAOG7' => ['Garuda Kacang Atom Original -100g', 'GKAOG7', 'AJTM'],
            'GKAOG8' => ['Garuda Kacang Atom Original -17gr', 'GKAOG8', 'AJTF8Z'],
            'GKAPD9' => ['Garuda Kacang Atom Pedas -220g', 'GKAPD9', 'APC'],
        ], $mapped);

        // Pola tanpa alias harus menghasilkan null, bukan potongan nama.
        $this->assertNull(ProductNameResolver::aliasFromDetail('GTPOG7/Garuda Ting Ting Bar Pouch -6g -20pouch@11p'));
        $this->assertNull(ProductNameResolver::aliasFromDetail('BBSG250/BLUE BAND SERBAGUNA 250/230gr TIN'));
        $this->assertNull(ProductNameResolver::aliasFromDetail('OJCMO4/OKKY JELLY CANDY MANGGA 4.5 gr'));

        // New Name = kode sebelum "/", tetap terbaca walau tidak ada alias.
        $this->assertSame('GTPOG7', ProductNameResolver::newNameFromDetail('GTPOG7/Garuda Ting Ting Bar Pouch -6g -20pouch@11p'));
        $this->assertSame('BBSG250', ProductNameResolver::newNameFromDetail('BBSG250/BLUE BAND SERBAGUNA 250/230gr TIN'));
        $this->assertNull(ProductNameResolver::newNameFromDetail('Produk Export'));
        // Nama produk yang mengandung "/" tidak boleh dibaca sebagai kode.
        $this->assertNull(ProductNameResolver::newNameFromDetail('BLUE BAND SERBAGUNA 250/230gr TIN'));
    }

    public function test_export_mengikuti_filter_pencarian_nama_barang(): void
    {
        // Kasus user: cari nama barang lalu export → file hanya berisi hasil
        // pencarian. Tanpa kata kunci, export tetap mengambil semua baris.
        $this->receipt('B-CARI-1', 'Minyak Goreng Premium 2L', 5, '2027-01-01', '2026-09-09');
        $this->receipt('B-CARI-2', 'Gula Pasir Premium 1kg', 3, '2027-02-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $filtered = $this->get('/api/v1/opname-expired/export?search=Minyak');
        $filtered->assertOk();
        $filteredContent = $filtered->streamedContent();

        $detail = $this->exportSheetRows($filteredContent, 'Detail SKU');
        $this->assertCount(2, $detail, 'Header + 1 baris hasil pencarian saja.');
        $this->assertSame('B-CARI-1', $detail[1][1]);
        $this->assertSame('Minyak Goreng Premium 2L', $detail[1][2]);

        // Sheet stok final ikut filter yang sama.
        $final = $this->exportSheetRows($filteredContent, 'Stok Final');
        $this->assertCount(2, $final);
        $this->assertSame('B-CARI-1', $final[1][1]);
        $this->assertSame('Minyak Goreng Premium 2L', $final[1][2]);

        $names = $this->exportSheetRows($filteredContent, 'Nama Barang');
        $this->assertCount(2, $names);
        $this->assertSame(['B-CARI-1', 'Minyak Goreng Premium 2L', '-', '-'], $names[1]);

        // Tanpa filter: semua baris minggu berjalan ikut terunduh.
        $all = $this->get('/api/v1/opname-expired/export');
        $all->assertOk();
        $this->assertCount(3, $this->exportSheetRows($all->streamedContent(), 'Detail SKU'));
    }

    public function test_export_menolak_rentang_tanggal_terbalik(): void
    {
        // Validasi rentang harus sama dengan daftar; sebelumnya export diam-diam
        // menghasilkan file kosong saat tanggal akhir < tanggal mulai.
        $this->get('/api/v1/opname-expired/export?date_from=2026-09-27&date_to=2026-09-20')
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_to');
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function exportSheetRows(string $content, string $sheetName): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'opname-export').'.xlsx';
        file_put_contents($temp, $content);

        try {
            $sheet = IOFactory::load($temp)->getSheetByName($sheetName);
            $this->assertNotNull($sheet, "Sheet {$sheetName} tidak ditemukan.");

            return $sheet->toArray();
        } finally {
            @unlink($temp);
        }
    }

    public function test_wave_koreksi_is_used_as_next_week_baseline(): void
    {
        $this->receipt('B-OP-01', 'Produk Koreksi', 10, '2026-12-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-OP-01')->first();
        $wave->update([
            'qty_koreksi_crt' => -4,
            'koreksi_by' => $this->user->id,
            'koreksi_at' => now(),
        ]);

        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate();

        $next = OpnameExpiredWave::where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-OP-01')
            ->first();

        $this->assertEquals(6, $next->qty_lalu_crt);
        $this->assertEquals(6, $next->qty_ini_crt);
    }

    public function test_receiving_item_import_from_excel_template(): void
    {
        // Template kolom dipetakan di ReceivingItemImport
        $import = new ReceivingItemImport($this->user);
        $collection = new Collection([[
            'kode_barang' => 'B-XL-01',
            'nama_barang' => 'Produk Excel',
            'qty_crt_zak' => '4',
            'qty_pcs' => '48',
            'tgl_expired_date' => '2027-05-01',
            'tgl_penerimaan' => '2026-09-09',
            'sumber_material' => 'PT Supplier',
        ]]);

        $import->collection($collection);

        $this->assertSame(1, $import->imported);
        // Import mencatat minggu monitoring per baris: 2026-09-09 = minggu Senin 2026-09-07.
        $this->assertSame(['2026-09-07' => 1], $import->weeks);

        // Import ulang file yang sama: tidak menggandakan, dihitung duplikat.
        $retry = new ReceivingItemImport($this->user);
        $retry->collection($collection);

        $this->assertSame(0, $retry->imported);
        $this->assertSame(1, $retry->duplicates);
        $this->assertSame(1, ReceivingItem::where('kode_barang', 'B-XL-01')->count());
        $this->assertDatabaseHas('receiving_items', [
            'kode_barang' => 'B-XL-01',
            'source' => 'IMPORT_MANUAL',
            'kode_depo' => 'DPO',
            'actual_qty' => 4,
            'qty_pcs' => 48,
            'sumber_material' => 'PT Supplier',
        ]);
    }

    public function test_baseline_import_template_uses_same_columns_as_manual_template(): void
    {
        $res = $this->get('/api/v1/receiving-items/baseline/template')->assertOk();

        $temp = tempnam(sys_get_temp_dir(), 'baseline-template');
        file_put_contents($temp, $res->streamedContent() ?: $res->getContent());

        $sheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx)->load($temp)->getActiveSheet();
        $rows = $sheet->toArray();
        unlink($temp);

        // Template saldo awal harus bisa langsung dipakai importer yang sama
        // dengan stok manual: PRODUK, QTY DUS/BALL, QTY PCS, EXPIRED,
        // TANGGAL PENERIMAAN.
        $this->assertSame(
            ['PRODUK', 'QTY DUS/BALL', 'QTY PCS', 'EXPIRED', 'TANGGAL PENERIMAAN'],
            array_slice($rows[0], 0, 5),
        );

        // Contoh tanggal tampil dd/mm/yyyy agar operator tidak mengetik ISO
        // atau menukar hari dan bulan.
        $this->assertSame('31/01/2027', $sheet->getCell('D2')->getFormattedValue());
        $this->assertSame('05/09/2026', $sheet->getCell('E2')->getFormattedValue());
        $this->assertIsNumeric($sheet->getCell('D2')->getValue());
        $this->assertIsNumeric($sheet->getCell('E2')->getValue());
    }

    public function test_baseline_template_sample_imports_with_dd_mm_yyyy_dates(): void
    {
        $template = $this->get('/api/v1/receiving-items/baseline/template')->assertOk();

        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => UploadedFile::fake()->createWithContent(
                'template_saldo_awal.xlsx',
                $template->streamedContent() ?: $template->getContent(),
            ),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-09',
        ])->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('skipped', 0);

        $item = ReceivingItem::where('source', ReceivingItem::SOURCE_LEGACY)->firstOrFail();
        $this->assertSame('2027-01-31', $item->expired_date?->toDateString());
        $this->assertSame('2026-09-05', substr((string) $item->tanggal_penerimaan, 0, 10));
    }

    public function test_import_parses_dd_mm_yyyy_and_skips_invalid_dates(): void
    {
        $import = new ReceivingItemImport($this->user);
        $import->collection(new Collection([
            [
                'kode_barang' => 'B-DMY-01',
                'qty_crt_zak' => '2',
                'qty_pcs' => '24',
                'tgl_expired_date' => '31/01/2027',
                'tgl_penerimaan' => '05/09/2026',
            ],
            // 01/02/2027 harus 1 Februari, bukan 2 Januari (m/d/Y).
            [
                'kode_barang' => 'B-DMY-02',
                'qty_crt_zak' => '2',
                'qty_pcs' => '24',
                'tgl_expired_date' => '01/02/2027',
                'tgl_penerimaan' => '12/01/2026',
            ],
            // Tanggal kalender tidak valid dan tanggal terima tidak valid
            // harus dilewati, bukan disimpan sebagai hari lain/null.
            [
                'kode_barang' => 'B-DMY-03',
                'qty_crt_zak' => '2',
                'qty_pcs' => '24',
                'tgl_expired_date' => '31/02/2027',
                'tgl_penerimaan' => '05/09/2026',
            ],
            [
                'kode_barang' => 'B-DMY-04',
                'qty_crt_zak' => '2',
                'qty_pcs' => '24',
                'tgl_expired_date' => '31/01/2027',
                'tgl_penerimaan' => '31/13/2026',
            ],
        ]));

        $this->assertSame(2, $import->imported);
        $this->assertSame(2, $import->skipped);

        $valid = ReceivingItem::where('kode_barang', 'B-DMY-01')->firstOrFail();
        $this->assertSame('2027-01-31', $valid->expired_date?->toDateString());
        $this->assertSame('2026-09-05', substr((string) $valid->tanggal_penerimaan, 0, 10));

        $ambiguous = ReceivingItem::where('kode_barang', 'B-DMY-02')->firstOrFail();
        $this->assertSame('2027-02-01', $ambiguous->expired_date?->toDateString());
        $this->assertSame('2026-01-12', substr((string) $ambiguous->tanggal_penerimaan, 0, 10));

        $this->assertDatabaseMissing('receiving_items', ['kode_barang' => 'B-DMY-03']);
        $this->assertDatabaseMissing('receiving_items', ['kode_barang' => 'B-DMY-04']);
    }

    public function test_import_keeps_iso_excel_serial_and_compact_dates_working(): void
    {
        $import = new ReceivingItemImport($this->user);
        $import->collection(new Collection([
            [
                'kode_barang' => 'B-ISO-01',
                'qty_crt_zak' => '1',
                'tgl_expired_date' => '2027-03-15',
                'tgl_penerimaan' => '2026-09-01',
            ],
            [
                'kode_barang' => 'B-SERIAL-01',
                'qty_crt_zak' => '1',
                'tgl_expired_date' => Date::PHPToExcel(new \DateTimeImmutable('2027-03-15')),
                'tgl_penerimaan' => Date::PHPToExcel(new \DateTimeImmutable('2026-09-01')),
            ],
            [
                'kode_barang' => 'B-COMPACT-01',
                'qty_crt_zak' => '1',
                'tgl_expired_date' => '20270315',
                'tgl_penerimaan' => '20260901',
            ],
        ]));

        $this->assertSame(3, $import->imported);
        $this->assertSame(0, $import->skipped);

        foreach (['B-ISO-01', 'B-SERIAL-01', 'B-COMPACT-01'] as $kode) {
            $item = ReceivingItem::where('kode_barang', $kode)->firstOrFail();
            $this->assertSame('2027-03-15', $item->expired_date?->toDateString());
            $this->assertSame('2026-09-01', substr((string) $item->tanggal_penerimaan, 0, 10));
        }
    }

    public function test_validasi_sj_item_falls_back_to_rencana_kirim_attributes(): void
    {
        $rk = RencanaKirim::create([
            'rkh_date' => '2026-09-01',
            'po_transporter' => 'PO-001',
            'driver_name' => 'Budi',
            'nopol' => 'B 1234 CD',
            'expedisi' => 'Ekspedisi X',
            'shipper_name' => 'PT Kirim Sumber',
            'kode_depo' => 'DEP1',
            'nama_depo' => 'Depo Satu',
            'total_qty' => 4,
            'status' => 'COMPLETED',
            'created_by' => $this->user->id,
            'scheduled_at' => now(),
        ]);

        $receiving = Receiving::create([
            'rencana_kirim_id' => $rk->id,
            'status' => 'COMPLETED',
            'total_expected_qty' => 4,
            'total_received_qty' => 4,
            'checked_by' => $this->user->id,
            'actual_arrival_time' => '2026-09-08 08:00:00',
            'actual_start_time' => '2026-09-08 08:05:00',
        ]);

        $item = ReceivingItem::create([
            'source' => ReceivingItem::SOURCE_VALIDASI,
            'receiving_id' => $receiving->id,
            'kode_barang' => 'B-SJ-01',
            'nama_barang' => 'Barang SJ',
            'actual_qty' => 4,
            'expected_qty' => 4,
            'expired_date' => '2027-01-01',
        ]);

        // Kolom kosong di DB, namun API/UI membaca nilai turunan dari rencana kirim.
        $this->assertSame('PT Kirim Sumber', $item->sumber_material);
        $this->assertSame('DEP1', $item->kode_depo);
        $this->assertSame('Depo Satu', $item->nama_depo);
        $this->assertSame('2026-09-08', $item->tanggal_penerimaan);
        $this->assertNull($item->getRawOriginal('sumber_material'));
    }

    public function test_import_computes_pcs_from_npn_conversion_fallback(): void
    {
        // decUomConversion1 kosong di produksi; konversi ada di BOSnetdecUom.
        Npn::create([
            'BOSnetszProductId' => 'B-FB-01',
            'SAPszProductId' => 'SAP-FB-01',
            'szNickName' => 'Produk Fallback',
            'BOSnetdecUom' => '15',
            'SAPszUomId' => 'CRT',
            'szStatus' => 'EXISTING',
        ]);

        $import = new ReceivingItemImport($this->user);
        $import->collection(new Collection([[
            'kode_barang' => 'B-FB-01',
            'qty_crt_zak' => '2',
            'tgl_expired_date' => '2027-06-01',
            'tgl_penerimaan' => '2026-09-09',
        ]]));

        $item = ReceivingItem::where('kode_barang', 'B-FB-01')->first();

        $this->assertNotNull($item);
        $this->assertNull($item->qty_pcs, 'PCS tidak diturunkan dari konversi; tetap inputan.');
        $this->assertEquals(15, $item->conversion_factor);
        $this->assertSame('CRT', $item->satuan);
    }

    public function test_import_resolves_both_old_and_new_product_names_to_stable_code(): void
    {
        // Gramatik nama bisa berubah (lama vs baru), tapi BOSnetszProductId
        // tetap — import wajib menangkap keduanya dan menyimpan kode stabil.
        Npn::create([
            'BOSnetszProductId' => 'B-NAME-01',
            'SAPszProductId' => 'SAP-NAME-01',
            'szNickName' => 'NAMA-LAMA',
            'szNickNameNew' => 'NAMA-BARU',
            'szStatus' => 'EXISTING',
        ]);

        $import = new ReceivingItemImport($this->user);
        $import->collection(new Collection([
            [
                'produk' => 'NAMA-LAMA',
                'qty_crt_zak' => '1',
                'tgl_expired_date' => '2027-06-01',
                'tgl_penerimaan' => '2026-09-09',
            ],
            [
                'produk' => 'NAMA-BARU',
                'qty_crt_zak' => '1',
                'tgl_expired_date' => '2027-07-01',
                'tgl_penerimaan' => '2026-09-09',
            ],
        ]));

        $this->assertSame(2, $import->imported);
        $this->assertSame(2, ReceivingItem::where('kode_barang', 'B-NAME-01')->count());
    }

    public function test_import_issues_one_batch_per_row(): void
    {
        // Aturan baku: tiap baris ledger wajib tepat satu batch (IMP-).
        $import = new ReceivingItemImport($this->user);
        $import->collection(new Collection([[
            'kode_barang' => 'B-BT-01',
            'qty_crt_zak' => '3',
            'tgl_expired_date' => '2027-05-01',
            'tgl_penerimaan' => '2026-09-09',
        ]]));

        $item = ReceivingItem::where('kode_barang', 'B-BT-01')->first();
        $this->assertNotNull($item->verifiedBatch);
        $this->assertStringStartsWith('IMP-', $item->verifiedBatch->batch_number);

        // Idempoten: penerbitan ulang mengembalikan batch yang sama.
        $this->assertTrue(Batch::issueForReceivingItem($item)->is($item->verifiedBatch));
        $this->assertSame(1, Batch::where('receiving_item_id', $item->id)->count());
    }

    public function test_every_batch_has_a_unique_barcode(): void
    {
        // Aturan FEFO/traceability: tiap batch wajib ber-barcode unik
        // (dikunci unique constraint di database, bukan hanya di aplikasi).
        $a = $this->receipt('B-BC-01', 'Barcode 1', 2, '2027-02-01', '2026-09-09');
        $b = $this->receipt('B-BC-02', 'Barcode 2', 2, '2027-02-01', '2026-09-09');
        $ba = Batch::issueForReceivingItem($a);
        $bb = Batch::issueForReceivingItem($b);

        $this->assertNotNull($ba->barcode_label);
        $this->assertNotSame($ba->barcode_label, $bb->barcode_label);

        $this->expectException(UniqueConstraintViolationException::class);

        Batch::create([
            'batch_number' => Batch::generateNumber('BATCH-'),
            'barcode_label' => $ba->barcode_label,
            'status' => 'ACTIVE',
        ]);
    }

    public function test_index_returns_status_summary_and_multi_status_filter(): void
    {
        $this->receipt('B-SUM-01', 'Produk Aman', 10, '2027-01-01', '2026-09-09');
        $this->receipt('B-SUM-02', 'Produk Kritis', 10, '2026-09-10', '2026-09-09');
        $this->receipt('B-SUM-03', 'Produk Perhatian', 10, '2026-10-10', '2026-09-09');
        $this->receipt('B-SUM-04', 'Produk Expired', 10, '2026-09-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        // Ringkasan status harus mengurangi koreksi yang sudah disetujui.
        OpnameExpiredWave::where('kode_barang', 'B-SUM-01')->firstOrFail()
            ->update(['qty_koreksi_crt' => -4]);

        $res = $this->getJson('/api/v1/opname-expired')
            ->assertOk()
            ->assertJsonPath('meta.status_summary.AMAN.count', 1)
            ->assertJsonPath('meta.status_summary.PERHATIAN.count', 1)
            ->assertJsonPath('meta.status_summary.KRITIS.count', 1)
            ->assertJsonPath('meta.status_summary.EXPIRED.count', 1)
            ->assertJsonPath('meta.status_summary.AMAN.qty_crt', 6)
            ->assertJsonPath('meta.prev_week_start', '2026-08-31')
            ->assertJsonPath('meta.prev_status_summary.AMAN.count', 0);

        $this->assertSame(4, $res->json('meta.status_summary')['AMAN']['count'] + $res->json('meta.status_summary')['PERHATIAN']['count'] + $res->json('meta.status_summary')['KRITIS']['count'] + $res->json('meta.status_summary')['EXPIRED']['count']);

        $depot = $res->json('meta.depot_summary');
        $this->assertCount(4, $depot);
        $this->assertSame('DPO', $depot[0]['kode_depo']);
        $this->assertSame('AMAN', collect($depot)->sortBy('status')->first()['status']);
        $this->assertEquals(6, collect($depot)->sortBy('status')->first()['qty_crt']);

        $filtered = $this->getJson('/api/v1/opname-expired?statuses=KRITIS,EXPIRED')
            ->assertOk();

        $this->assertSame(2, $filtered->json('data.total'));
        $this->assertSame(['EXPIRED', 'KRITIS'], collect($filtered->json('data.data'))->pluck('status_ini')->unique()->sort()->values()->all());
    }

    public function test_cancelled_batch_is_excluded_from_opname(): void
    {
        // Batch label yang sudah tercetak jadi tidak berlaku begitu sesi
        // validasi dibatalkan (backend cancel() -> batches.status = CANCELLED).
        // Kalau Batch Expired tetap menghitungnya, operator akan melihat
        // stok yang labelnya sudah dibatalkan masih harus dikirim/retur.
        $rencana = RencanaKirim::create([
            'po_transporter' => 'PO-BATCH-TEST',
            'status' => 'DRAFT',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
        ]);

        $receiving = Receiving::create([
            'rencana_kirim_id' => $rencana->id,
            'status' => 'DRAFT',
        ]);

        $item = ReceivingItem::create([
            'receiving_id' => $receiving->id,
            'source' => 'IMPORT_MANUAL',
            'kode_barang' => 'B-CANCEL-01',
            'nama_barang' => 'Produk Dibatalkan',
            'actual_qty' => 10,
            'expected_qty' => 10,
            'qty_pcs' => 10,
            'satuan' => 'CRT',
            'expired_date' => '2027-01-01',
            'tanggal_penerimaan' => '2026-09-09',
            'sumber_material' => 'PT Pengirim Test',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'condition' => 'GOOD',
            'scanned_by' => $this->user->id,
        ]);

        $batch = Batch::create([
            'batch_number' => 'BATCH-TEST01',
            'barcode_label' => 'LBL-TEST01',
            'receiving_id' => $receiving->id,
            'status' => 'ACTIVE',
        ]);

        app(OpnameExpiredService::class)->generate();
        $this->assertDatabaseHas('opname_expired_waves', [
            'kode_barang' => 'B-CANCEL-01',
            'qty_ini_crt' => 10,
        ]);

        // Batalkan sesi -> label jadi tidak berlaku.
        $batch->update(['status' => 'CANCELLED']);
        OpnameExpiredWave::query()->delete();

        app(OpnameExpiredService::class)->generate();

        $this->assertDatabaseMissing('opname_expired_waves', [
            'kode_barang' => 'B-CANCEL-01',
        ]);
    }

    public function test_cancelled_sj_batch_without_receiving_is_excluded_from_opname(): void
    {
        // Batch hasil scan Validasi SJ dibuat hanya dengan `sj_validation_item_id`
        // (tanpa `receiving_id` / `receiving_item_id`). Eksklusi yang hanya
        // memeriksa `receiving_id` membuat label mati dari SJ tetap terhitung.
        $rk = RencanaKirim::create([
            'po_transporter' => 'PO-CANCEL-SJ',
            'status' => 'COMPLETED',
            'created_by' => $this->user->id,
        ]);

        $rkItem = RencanaKirimItem::create([
            'rencana_kirim_id' => $rk->id,
            'item_number' => 1,
            'kode_barang' => 'B-CANCEL-SJ',
            'nama_barang' => 'Produk SJ Dibatalkan',
            'jumlah' => 7,
            'satuan' => 'CRT',
        ]);

        $validation = SjValidation::create([
            'rencana_kirim_id' => $rk->id,
            'scan_code' => $rk->po_transporter,
            'status' => 'COMPLETED',
            'validated_by' => $this->user->id,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $sjItem = SjValidationItem::create([
            'sj_validation_id' => $validation->id,
            'rencana_kirim_item_id' => $rkItem->id,
            'kode_barang' => 'B-CANCEL-SJ',
            'nama_barang' => 'Produk SJ Dibatalkan',
            'expected_qty' => 7,
            'actual_qty' => 7,
            'satuan' => 'CRT',
            'expired_date' => '2027-01-01',
            'condition' => 'FISIK_BAGUS',
            'status' => 'VALIDATED',
        ]);

        $item = $this->receipt('B-CANCEL-SJ', 'Produk SJ Dibatalkan', 7, '2027-01-01', '2026-09-09', null, 'VALIDASI_SJ');
        $item->update(['sj_validation_item_id' => $sjItem->id]);

        $batch = Batch::create([
            'batch_number' => 'BATCH-SJ-CANCEL',
            'barcode_label' => 'LBL-SJ-CANCEL',
            'sj_validation_item_id' => $sjItem->id,
            'status' => 'ACTIVE',
        ]);

        app(OpnameExpiredService::class)->generate();
        $this->assertDatabaseHas('opname_expired_waves', [
            'kode_barang' => 'B-CANCEL-SJ',
            'qty_ini_crt' => 7,
        ]);

        // Sesi validasi dibatalkan → label SJ tidak berlaku lagi.
        $batch->update(['status' => 'CANCELLED']);
        OpnameExpiredWave::query()->delete();

        app(OpnameExpiredService::class)->generate();

        $this->assertDatabaseMissing('opname_expired_waves', [
            'kode_barang' => 'B-CANCEL-SJ',
        ]);
    }

    public function test_wave_delete_is_refused_once_used_by_a_session(): void
    {
        // Wave polos (belum tersentuh sesi) tetap boleh dihapus untuk regenerasi.
        $this->receipt('B-DEL-WAVE', 'Produk Hapus', 4, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();
        $plain = OpnameExpiredWave::where('kode_barang', 'B-DEL-WAVE')->firstOrFail();

        $this->deleteJson("/api/v1/opname-expired/{$plain->id}")->assertOk();
        $this->assertDatabaseMissing('opname_expired_waves', ['id' => $plain->id]);

        // Wave yang sudah dipakai sesi membawa bukti audit (foto/koreksi) dan
        // direferensikan dengan cascadeOnDelete → hapus harus ditolak.
        $this->receipt('B-DEL-WAVE2', 'Produk Hapus 2', 4, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();
        $used = OpnameExpiredWave::where('kode_barang', 'B-DEL-WAVE2')->firstOrFail();

        OpnameExpiredSessionItem::create([
            'session_id' => OpnameExpiredSession::create([
                'week_start' => '2026-09-07',
                'week_end' => '2026-09-13',
                'kode_depo' => 'DPO',
                'assigned_to' => $this->user->id,
                'status' => 'IN_PROGRESS',
                'created_by' => $this->user->id,
            ])->id,
            'wave_id' => $used->id,
            'batch_id' => null,
            'qty_fisik_crt' => 4,
            'verified_at' => now(),
            'verified_by' => $this->user->id,
        ]);

        $this->deleteJson("/api/v1/opname-expired/{$used->id}")->assertStatus(422);
        $this->assertDatabaseHas('opname_expired_waves', ['id' => $used->id]);
    }

    public function test_admin_master_level_needs_explicit_permission_to_delete_validated_wave(): void
    {
        $this->receipt('B-DEL-VALIDATED', 'Produk Tervalidasi', 4, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();
        $wave = OpnameExpiredWave::where('kode_barang', 'B-DEL-VALIDATED')->firstOrFail();
        $wave->update(['validated_by' => $this->user->id, 'validated_at' => now()]);

        $deletePermission = Permission::where('slug', 'opname.delete')->firstOrFail();
        $role = Role::create(['slug' => 'admin_master_opname_test', 'name' => 'Admin Master Opname Test']);
        $role->permissions()->attach($deletePermission);
        $admin = User::factory()->create([
            'level' => 'admin_master',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
        ]);
        $role->users()->attach($admin->id);
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/opname-expired/{$wave->id}")->assertStatus(422);
        $this->assertDatabaseHas('opname_expired_waves', ['id' => $wave->id]);

        $deleteValidatedPermission = Permission::firstOrCreate(
            ['slug' => 'opname.delete_validated'],
            ['name' => 'Hapus Wave Opname Tervalidasi', 'menu_group' => 'Opname', 'is_active' => true],
        );
        $role->permissions()->attach($deleteValidatedPermission);
        User::clearPermissionCache($admin->id);

        $this->deleteJson("/api/v1/opname-expired/{$wave->id}")->assertOk();
        $this->assertDatabaseMissing('opname_expired_waves', ['id' => $wave->id]);
    }

    public function test_pending_reports_eligible_split_by_source_before_generate(): void
    {
        // Baseline campuran: 1 baris SJ + 2 baris import pada minggu berjalan.
        // Sebelum generate, semuanya pending dan wave belum ada.
        $this->receipt('B-PEND-SJ', 'Produk SJ', 4, '2027-02-01', '2026-09-09', null, 'VALIDASI_SJ');
        $this->receipt('B-PEND-IM1', 'Produk Import 1', 3, '2027-02-01', '2026-09-09');
        $this->receipt('B-PEND-IM2', 'Produk Import 2', 2, '2027-02-01', '2026-09-09');

        $res = $this->getJson('/api/v1/opname-expired/pending?week_start=2026-09-07')->assertOk();

        $this->assertSame('2026-09-07', $res->json('data.week_start'));
        $this->assertFalse($res->json('data.wave_exists'));
        $this->assertSame(3, $res->json('data.eligible.total'));
        $this->assertSame(1, $res->json('data.eligible.sj'));
        $this->assertSame(2, $res->json('data.eligible.import'));
        $this->assertSame(3, $res->json('data.pending.total'));
        $this->assertSame(1, $res->json('data.pending.sj'));
        $this->assertSame(2, $res->json('data.pending.import'));
    }

    public function test_pending_is_zero_after_generate_and_tracks_new_import(): void
    {
        $this->receipt('B-PEND-G', 'Produk Generate', 5, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $afterGenerate = $this->getJson('/api/v1/opname-expired/pending?week_start=2026-09-07')->assertOk();
        $this->assertTrue($afterGenerate->json('data.wave_exists'));
        $this->assertSame(0, $afterGenerate->json('data.pending.total'));

        // Import susulan dengan kombinasi barang+expired baru = pending lagi.
        $this->receipt('B-PEND-NEW', 'Produk Susulan', 1, '2027-03-01', '2026-09-10');

        $afterImport = $this->getJson('/api/v1/opname-expired/pending?week_start=2026-09-07')->assertOk();
        $this->assertSame(1, $afterImport->json('data.pending.total'));
        $this->assertSame(1, $afterImport->json('data.pending.import'));
        $this->assertSame(0, $afterImport->json('data.pending.sj'));
    }

    public function test_bulk_destroy_deletes_selected_import_rows_but_never_sj(): void
    {
        $keep = $this->receipt('B-BULK-KEEP', 'Tetap Ada', 3, '2027-02-01', '2026-09-09');
        $drop = $this->receipt('B-BULK-DROP', 'Dihapus', 2, '2027-02-01', '2026-09-09');
        $sj = $this->receipt('B-BULK-SJ', 'Item SJ', 1, '2027-02-01', '2026-09-09', null, 'VALIDASI_SJ');

        // ID SJ ikut dikirim: harus diabaikan, bukan error, bukan terhapus.
        $res = $this->deleteJson('/api/v1/receiving-items/bulk', ['ids' => [$drop->id, $sj->id]])->assertOk();

        $this->assertSame(1, $res->json('deleted'));
        $this->assertDatabaseMissing('receiving_items', ['id' => $drop->id]);
        $this->assertDatabaseHas('receiving_items', ['id' => $keep->id]);
        $this->assertDatabaseHas('receiving_items', ['id' => $sj->id]);
    }

    public function test_bulk_destroy_all_clears_import_scope_only(): void
    {
        $this->receipt('B-BULK-A1', 'Import 1', 1, '2027-02-01', '2026-09-09');
        $this->receipt('B-BULK-A2', 'Import 2', 1, '2027-02-01', '2026-09-09');
        $sj = $this->receipt('B-BULK-A3', 'Item SJ', 1, '2027-02-01', '2026-09-09', null, 'VALIDASI_SJ');

        $res = $this->deleteJson('/api/v1/receiving-items/bulk', ['all' => true])->assertOk();

        $this->assertSame(2, $res->json('deleted'));
        $this->assertSame(0, ReceivingItem::where('source', 'IMPORT_MANUAL')->count());
        $this->assertDatabaseHas('receiving_items', ['id' => $sj->id]);
    }

    public function test_bulk_destroy_removes_batches_but_refuses_verified_ones(): void
    {
        // Baris berlabel biasa: ikut terhapus bersama labelnya.
        $plain = $this->receipt('B-BULK-B1', 'Biasa', 1, '2027-02-01', '2026-09-09');
        Batch::issueForReceivingItem($plain);

        $res = $this->deleteJson('/api/v1/receiving-items/bulk', ['ids' => [$plain->id]])->assertOk();

        $this->assertSame(1, $res->json('deleted'));
        $this->assertSame(1, $res->json('batches_deleted'));
        $this->assertSame(0, Batch::where('receiving_item_id', $plain->id)->count());

        // Baris yang labelnya sudah terverifikasi sesi: ditolak.
        $guarded = $this->receipt('B-BULK-B2', 'Terjaga', 1, '2027-02-01', '2026-09-09');
        $guardBatch = Batch::issueForReceivingItem($guarded);
        OpnameExpiredSessionItem::create([
            'session_id' => OpnameExpiredSession::create([
                'week_start' => '2026-09-07',
                'week_end' => '2026-09-13',
                'kode_depo' => 'DPO',
                'assigned_to' => $this->user->id,
                'status' => 'IN_PROGRESS',
                'created_by' => $this->user->id,
            ])->id,
            'wave_id' => OpnameExpiredWave::create([
                'week_start' => '2026-09-07',
                'week_end' => '2026-09-13',
                'kode_depo' => 'DPO',
                'kode_barang' => 'B-BULK-B2',
                'expired_date_ini' => '2027-02-01',
                'sisa_hari' => 100,
                'status_ini' => 'AMAN',
            ])->id,
            'batch_id' => $guardBatch->id,
            'qty_fisik_crt' => 1,
            'verified_at' => now(),
            'verified_by' => $this->user->id,
        ]);

        $this->deleteJson('/api/v1/receiving-items/bulk', ['ids' => [$guarded->id]])->assertStatus(422);
        $this->assertDatabaseHas('receiving_items', ['id' => $guarded->id]);
    }

    public function test_import_rows_anchor_to_import_week_regardless_of_file_date(): void
    {
        // Import berjangkar minggu IMPORT (scan/created) — bukan tanggal file;
        // baris bertanggal lama tapi diimport minggu ini tetap eligible; baris
        // SJ bertanggal lama juga ter-generate bila belum pernah masuk wave
        // (barang tidak tenggelam hanya karena minggu monitoringnya lewat).
        $baseline = $this->receipt('B-ANCHOR-IM', 'Baseline Lama', 2, '2027-02-01', '2026-08-06');
        $sj = $this->receipt('B-ANCHOR-SJ', 'SJ Lama', 2, '2027-02-01', '2026-08-06', null, 'VALIDASI_SJ');

        $res = $this->getJson('/api/v1/opname-expired/pending?week_start=2026-09-07')->assertOk();

        $this->assertSame(1, $res->json('data.eligible.import'));
        $this->assertSame(1, $res->json('data.eligible.sj'));
        $this->assertSame(2, $res->json('data.pending.total'));

        app(OpnameExpiredService::class)->generate();

        $this->assertDatabaseHas('opname_expired_waves', [
            'week_start' => '2026-09-07',
            'kode_barang' => 'B-ANCHOR-IM',
        ]);
        // Perilaku lama: baris SJ bertanggal lama ditepian. Sekarang: baris
        // yang belum pernah ter-generate tetap ikut sehingga barang tidak
        // tenggelam — semantics yang disengaja.
        $this->assertDatabaseHas('opname_expired_waves', [
            'week_start' => '2026-09-07',
            'kode_barang' => 'B-ANCHOR-SJ',
        ]);
    }

    public function test_index_returns_principal_2_from_cluster_principal_master(): void
    {
        // Join yang sama dengan laporan: BOSnet stabil dulu.
        $cp = ClusterPrincipal::create(['product_sku' => 'B-PRIN-01', 'principal_1' => 'PRIN-A', 'principal_2' => 'PRIN-B']);
        $cp->update(['bosnetsz_product_id' => 'B-PRIN-01']);
        $this->receipt('B-PRIN-01', 'Produk Principal', 4, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $res = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')->assertOk();

        $this->assertSame('PRIN-B', $res->json('data.data.0.principal_2'));
        $this->assertSame('PRIN-A', $res->json('data.data.0.principal_1'));
    }

    public function test_index_falls_back_to_direct_product_sku_join(): void
    {
        // SKU pendek yang belum terdaftar di NPN tetap ketemu master bila
        // product_sku-nya cocok langsung (jaring terakhir COALESCE).
        ClusterPrincipal::create(['product_sku' => 'BBSG20', 'principal_2' => 'PRIN-SKU']);
        $this->receipt('BBSG20', 'Produk SKU Pendek', 4, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $res = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')->assertOk();

        $this->assertSame('PRIN-SKU', $res->json('data.data.0.principal_2'));
    }

    public function test_index_joins_cluster_principal_via_new_nickname(): void
    {        // NPN kenal produk lewat nama baru; master CP memakai nama baru itu —
        // join lama-baru wajib menangkapnya walau ID stabil CP belum terisi.
        Npn::create([
            'BOSnetszProductId' => 'B-NICK-01',
            'SAPszProductId' => 'SAP-NICK-01',
            'szNickName' => 'NAMA-LAMA-JOIN',
            'szNickNameNew' => 'NAMA-BARU-JOIN',
            'szStatus' => 'EXISTING',
        ]);
        ClusterPrincipal::create(['product_sku' => 'NAMA-BARU-JOIN', 'principal_2' => 'PRIN-NEW']);
        $this->receipt('B-NICK-01', 'Produk Nama Baru', 4, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $res = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')->assertOk();

        $this->assertSame('PRIN-NEW', $res->json('data.data.0.principal_2'));
    }

    public function test_index_does_not_duplicate_wave_when_both_nicknames_have_master_rows(): void
    {        // Nickname lama & baru sama-sama punya baris cluster_principal:
        // satu join OR akan menggandakan wave. Yang baru menang secara
        // deterministik, wave tetap 1 baris.
        // CP dibuat SEBELUM NPN supaya kunci stabilnya kosong (hook saving
        // tidak menemukan NPN) — yang diuji di sini join nickname-nya.
        ClusterPrincipal::create(['product_sku' => 'NAMA-LAMA-DUP', 'principal_1' => 'PRIN-OLD']);
        ClusterPrincipal::create(['product_sku' => 'NAMA-BARU-DUP', 'principal_1' => 'PRIN-NEW']);
        Npn::create([
            'BOSnetszProductId' => 'B-NICK-DUP',
            'SAPszProductId' => 'SAP-NICK-DUP',
            'szNickName' => 'NAMA-LAMA-DUP',
            'szNickNameNew' => 'NAMA-BARU-DUP',
            'szStatus' => 'EXISTING',
        ]);
        $this->receipt('B-NICK-DUP', 'Produk Nama Ganda', 4, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $res = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')->assertOk();

        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame(1, count($res->json('data.data')));
        $this->assertSame('PRIN-NEW', $res->json('data.data.0.principal_1'));
    }

    public function test_index_sorts_by_allowlisted_columns(): void
    {
        $this->receipt('B-SORT-B', 'Produk B', 2, '2027-02-01', '2026-09-09');
        $this->receipt('B-SORT-A', 'Produk A', 9, '2027-03-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $asc = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&sort_by=produk&sort_dir=asc')->assertOk();
        $this->assertSame(['B-SORT-A', 'B-SORT-B'], collect($asc->json('data.data'))->pluck('kode_barang')->all());

        $desc = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&sort_by=crt&sort_dir=desc')->assertOk();
        $this->assertSame(['B-SORT-A', 'B-SORT-B'], collect($desc->json('data.data'))->pluck('kode_barang')->all());

        // Kolom di luar allowlist diabaikan (tetap 200, urutan bawaan).
        $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&sort_by=kode_depo;DROP&sort_dir=desc')->assertOk();
    }

    public function test_index_does_not_duplicate_wave_on_duplicate_master_rows(): void
    {        // Data kotor: 1 BOS menunjuk 2 baris master berbeda — wave tetap
        // 1 baris (dedup deterministik), bukan ganda.
        ClusterPrincipal::create(['product_sku' => 'DUP-1', 'principal_1' => 'AAA']);
        ClusterPrincipal::create(['product_sku' => 'DUP-2', 'principal_1' => 'BBB']);
        ClusterPrincipal::whereIn('product_sku', ['DUP-1', 'DUP-2'])
            ->update(['bosnetsz_product_id' => 'B-DUP-01']);
        $this->receipt('B-DUP-01', 'Produk Duplikat', 4, '2027-02-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $res = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')->assertOk();

        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame(1, count($res->json('data.data')));
    }

    public function test_progress_reports_submitted_vs_pending_per_depot(): void
    {
        // Lihat dua depo: butuh user global (tanpa depot.view_all, depo
        // LAIN tak terlihat karena scope).
        $globalRole = Role::firstOrCreate(['slug' => 'opname_global'], ['name' => 'Opname Global']);
        foreach (['opname.view', 'depot.view_all'] as $slug) {
            $perm = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            $globalRole->permissions()->syncWithoutDetaching([$perm->id]);
        }
        $global = User::create([
            'email' => 'opname-global@test.com',
            'password' => 'password',
            'full_name' => 'Opname Global',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);
        $globalRole->users()->attach($global->id);
        Sanctum::actingAs($global);

        // Dua depo: DPO tervalidasi penuh (terkirim), LAIN belum.
        $this->receipt('B-PRG-01', 'Produk Prog', 4, '2027-02-01', '2026-09-09');
        ReceivingItem::create([
            'source' => 'IMPORT_MANUAL',
            'kode_barang' => 'B-PRG-02',
            'actual_qty' => 2,
            'expected_qty' => 2,
            'expired_date' => '2027-02-01',
            'tanggal_penerimaan' => '2026-09-09',
            'kode_depo' => 'LAIN',
            'nama_depo' => 'Depo Lain',
            'scanned_by' => $this->user->id,
        ]);
        app(OpnameExpiredService::class)->generate();

        $openSession = OpnameExpiredSession::create([
            'week_start' => '2026-09-07',
            'week_end' => '2026-09-13',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'status' => OpnameExpiredSession::STATUS_OPEN,
        ]);

        OpnameExpiredWave::where('week_start', '2026-09-07')
            ->where('kode_depo', 'DPO')
            ->update(['validated_by' => $this->user->id, 'validated_at' => now()]);

        $res = $this->getJson('/api/v1/opname-expired/progress?week_start=2026-09-07')->assertOk();
        $depots = collect($res->json('data.depots'))->keyBy('kode_depo');

        $this->assertTrue((bool) $depots['DPO']['submitted']);
        $this->assertFalse((bool) $depots['LAIN']['submitted']);
        $this->assertTrue((bool) $depots['DPO']['has_open_session']);
        $this->assertSame($openSession->id, $depots['DPO']['open_session_id']);
        $this->assertFalse((bool) $depots['LAIN']['has_open_session']);
        $this->assertNull($depots['LAIN']['open_session_id']);
        $this->assertSame(1, $res->json('data.submitted_count'));
        $this->assertSame(1, $res->json('data.pending_count'));
    }

    public function test_progress_does_not_mark_depot_submitted_when_only_partial_waves_validated(): void
    {
        // Dua wave di depo yang sama; baru satu wave tervalidasi. Depo belum
        // "sudah kirim". Dulu cek "ada sesi COMPLETED" membuat depo langsung
        // dianggap terkirim walau wave lain belum divalidasi.
        $this->receipt('B-PRG-P1', 'Produk Partial 1', 4, '2027-02-01', '2026-09-09');
        $this->receipt('B-PRG-P2', 'Produk Partial 2', 4, '2027-03-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $waves = OpnameExpiredWave::where('week_start', '2026-09-07')->get();
        $this->assertCount(2, $waves);

        // Sesi COMPLETED untuk depo tersebut, tapi hanya sebagian wave
        // tervalidasi (satu wave).
        OpnameExpiredSession::create([
            'week_start' => '2026-09-07',
            'week_end' => '2026-09-13',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'status' => OpnameExpiredSession::STATUS_COMPLETED,
        ]);

        $waves->first()->update(['validated_by' => $this->user->id, 'validated_at' => now()]);

        $res = $this->getJson('/api/v1/opname-expired/progress?week_start=2026-09-07')->assertOk();
        $depot = collect($res->json('data.depots'))->firstWhere('kode_depo', 'DPO');

        $this->assertFalse((bool) $depot['submitted']);
        $this->assertSame(0, $res->json('data.submitted_count'));
        $this->assertSame(1, $res->json('data.pending_count'));
    }

    public function test_remind_sends_email_to_pending_depots_only(): void
    {
        Mail::fake();
        $this->receipt('B-RMD-01', 'Produk Remind', 4, '2027-02-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        EmailRecipient::create([
            'document_type' => 'opname_expired',
            'trigger' => 'reminder',
            'recipient_type' => 'email',
            'field' => 'TO',
            'email' => 'pengingat@example.com',
            'is_active' => true,
        ]);

        $res = $this->postJson('/api/v1/opname-expired/remind', ['week_start' => '2026-09-07'])->assertOk();

        $this->assertSame(['DPO'], $res->json('data.reminded'));
        Mail::assertSent(OpnameExpiredNotification::class, function ($mail) {
            return $mail->hasTo('pengingat@example.com') && $mail->kind === 'reminder';
        });
    }

    public function test_remind_rejected_when_all_submitted(): void
    {
        Mail::fake();
        $this->receipt('B-RMD2-01', 'Produk Remind 2', 4, '2027-02-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();
        OpnameExpiredWave::where('week_start', '2026-09-07')
            ->update(['validated_by' => $this->user->id, 'validated_at' => now()]);

        $this->postJson('/api/v1/opname-expired/remind', ['week_start' => '2026-09-07'])->assertStatus(422);
        Mail::assertNotSent(OpnameExpiredNotification::class);
    }

    public function test_progress_all_perm_shows_every_depot_to_scoped_user(): void
    {
        $this->receipt('B-PA-01', 'Produk PA', 4, '2027-02-01', '2026-09-09');
        ReceivingItem::create([
            'source' => 'IMPORT_MANUAL',
            'kode_barang' => 'B-PA-02',
            'actual_qty' => 2,
            'expected_qty' => 2,
            'expired_date' => '2027-02-01',
            'tanggal_penerimaan' => '2026-09-09',
            'kode_depo' => 'LAIN',
            'nama_depo' => 'Depo Lain',
            'scanned_by' => $this->user->id,
        ]);
        app(OpnameExpiredService::class)->generate();

        // Tanpa progress_all: user depot-scoped (DPO) hanya melihat DPO.
        $scoped = $this->getJson('/api/v1/opname-expired/progress?week_start=2026-09-07')->assertOk();
        $this->assertSame(['DPO'], collect($scoped->json('data.depots'))->pluck('kode_depo')->all());

        // Dengan progress_all: semua depo terlihat.
        $perm = Permission::firstOrCreate(['slug' => 'opname.progress_all'], ['name' => 'progress_all']);
        $this->user->roles()->first()->permissions()->syncWithoutDetaching([$perm->id]);
        Cache::forget("user:{$this->user->id}:permissions");

        $all = $this->getJson('/api/v1/opname-expired/progress?week_start=2026-09-07')->assertOk();
        $this->assertSame(['DPO', 'LAIN'], collect($all->json('data.depots'))->pluck('kode_depo')->sort()->values()->all());
    }

    public function test_wave_records_source_mix_for_visual_marker(): void
    {
        // Baris SJ (sumber sistem) + baris import satu kunci = campuran.
        $this->receipt('B-MIX-01', 'Produk Mix SJ', 4, '2027-02-01', '2026-09-09', null, 'VALIDASI_SJ');
        $this->receipt('B-MIX-01', 'Produk Mix Import', 3, '2027-02-01', '2026-09-09', null, 'IMPORT_MANUAL');
        $this->receipt('B-MIX-02', 'Produk Murni Import', 2, '2027-03-01', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $mixed = OpnameExpiredWave::where('kode_barang', 'B-MIX-01')->first();
        $this->assertSame(['sj' => 1, 'import' => 1, 'legacy' => 0], $mixed->source_mix);

        $pureImport = OpnameExpiredWave::where('kode_barang', 'B-MIX-02')->first();
        $this->assertSame(['sj' => 0, 'import' => 1, 'legacy' => 0], $pureImport->source_mix);

        $sjOnly = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&source=sj')->assertOk();
        $this->assertSame([], collect($sjOnly->json('data.data'))->pluck('kode_barang')->all());

        $impOnly = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&source=import')->assertOk();
        $this->assertSame(['B-MIX-02'], collect($impOnly->json('data.data'))->pluck('kode_barang')->all());

        $mixedOnly = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&source=mixed')->assertOk();
        $this->assertSame(['B-MIX-01'], collect($mixedOnly->json('data.data'))->pluck('kode_barang')->all());
    }

    public function test_list_accepts_date_range_overlap_instead_of_week_dropdown(): void
    {
        // Dua wave berurutan: 07 (lama) & 21 (baru). Rentang tanggal 20–27
        // hanya bersinggungan dengan minggu 21, bukan minggu 07.
        $this->receipt('B-RG-A', 'Produk Minggu Lama', 3, '2027-02-01', '2026-09-07');
        $this->receipt('B-RG-B', 'Produk Minggu Baru', 7, '2027-02-01', '2026-09-21');
        app(OpnameExpiredService::class)->generate(Carbon::parse('2026-09-07'));
        app(OpnameExpiredService::class)->generate(Carbon::parse('2026-09-21'));

        $res = $this->getJson('/api/v1/opname-expired?date_from=2026-09-20&date_to=2026-09-27')->assertOk();
        $this->assertSame(
            ['2026-09-21'],
            collect($res->json('data.data'))->pluck('week_start')->unique()->values()->all(),
        );
        // Rentang terbalik ditolak.
        $this->getJson('/api/v1/opname-expired?date_from=2026-09-27&date_to=2026-09-20')->assertStatus(422);
    }

    public function test_baseline_legacy_import_is_one_time_and_cutoff_prevents_double_count(): void
    {
        // Wave minggu SEBELUM baseline: stok historis ini sudah terwakili
        // oleh baseline dan tidak boleh ikut di-roll-forward lagi.
        $this->travelTo('2026-09-02 09:00:00');
        $this->receipt('B-BASE-01', 'Produk Baseline', 3, '2027-01-01', '2026-08-31');
        app(OpnameExpiredService::class)->generate();

        // Baris Receiving yang sudah ada SEBELUM baseline diimpor dianggap
        // sudah tercakup baseline (tidak dihitung dua kali).
        $this->travelTo('2026-09-09 09:00:00');
        $this->receipt('B-BASE-01', 'Produk Baseline', 4, '2027-01-01', '2026-09-01');

        $this->travelTo('2026-09-09 10:00:00');
        $rows = [['B-BASE-01', 'Produk Baseline', 10, 10, '2027-01-01', '2026-09-01']];

        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('opname_synced', true);

        $legacy = ReceivingItem::where('source', ReceivingItem::SOURCE_LEGACY)->firstOrFail();
        $this->assertNotNull($legacy->baseline_import_id);
        $this->assertStringStartsWith('LEGACY-', (string) $legacy->verifiedBatch?->batch_number);
        $this->assertDatabaseHas('opname_expired_baseline_imports', [
            'kode_depo' => 'DPO',
            'row_count' => 1,
        ]);
        $this->assertSame('2026-09-01', $legacy->baselineImport?->baseline_date?->toDateString());

        // Baseline pertama otomatis men-generate. Hanya baris legacy yang
        // masuk; Receiving lama (09:00) sudah tercakup cutoff.
        $wave = OpnameExpiredWave::where('kode_barang', 'B-BASE-01')
            ->where('week_start', '2026-09-07')
            ->firstOrFail();
        $this->assertEquals(10, (float) $wave->qty_ini_crt);
        $this->assertSame(1, $wave->source_mix['legacy']);
        $this->assertSame(0, $wave->source_mix['import']);

        // Filter sumber legacy hanya menampilkan wave baseline murni.
        $legacyOnly = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&source=legacy')->assertOk();
        $this->assertSame(['B-BASE-01'], collect($legacyOnly->json('data.data'))->pluck('kode_barang')->all());

        // Baseline hanya boleh sekali per depo.
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
        ])->assertStatus(422);

        // Receiving baru SETELAH baseline tetap dihitung sebagai stok baru.
        // Tanggal penerimaan harus setelah tanggal posisi baseline.
        $this->travelTo('2026-09-09 11:00:00');
        $this->receipt('B-BASE-01', 'Produk Baseline', 2, '2027-01-01', '2026-09-09');
        app(OpnameExpiredService::class)->generate();

        $wave->refresh();
        $this->assertEquals(12, (float) $wave->qty_ini_crt);
        $this->assertSame(['sj' => 0, 'import' => 1, 'legacy' => 1], $wave->source_mix);

        // Penerimaan lama yang baru diinput SETELAH baseline tidak boleh
        // dihitung lagi: tanggal penerimaannya masih tercakup baseline.
        $this->travelTo('2026-09-09 11:30:00');
        $late = $this->receipt('B-BASE-01', 'Produk Baseline', 5, '2027-01-01', '2026-09-01');
        app(OpnameExpiredService::class)->generate();

        $wave->refresh();
        $this->assertEquals(12, (float) $wave->qty_ini_crt, 'Baris late-input sebelum baseline tidak boleh menambah qty.');
        $this->assertSame('date', app(OpnameExpiredService::class)->baselineCoverageReason($late->fresh()));

        $mixedOnly = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&source=mixed')->assertOk();
        $this->assertSame(['B-BASE-01'], collect($mixedOnly->json('data.data'))->pluck('kode_barang')->all());

        // Setelah ada Receiving baru, wave ini bukan lagi legacy murni.
        $legacyAfter = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07&source=legacy')->assertOk();
        $this->assertSame([], collect($legacyAfter->json('data.data'))->pluck('kode_barang')->all());
    }

    public function test_reset_baseline_requires_reason_and_records_audit(): void
    {
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile([['B-REASON-01', 'Produk Alasan', 5, 5, '2027-01-01', '2026-09-01']]),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk();

        $baseline = OpnameExpiredBaselineImport::where('kode_depo', 'DPO')->firstOrFail();

        $this->putJson("/api/v1/receiving-items/baseline/{$baseline->id}/reset", [])
            ->assertStatus(422);

        $this->assertDatabaseCount('opname_expired_baseline_audits', 0);

        $this->putJson("/api/v1/receiving-items/baseline/{$baseline->id}/reset", [
            'reason' => 'Impor ulang karena data baseline berubah.',
        ])->assertOk();

        $this->assertDatabaseCount('opname_expired_baseline_audits', 1);
    }

    public function test_baseline_import_reports_duplicate_rows(): void
    {
        $rows = [
            ['B-DUP-01', 'Produk Duplikat', 4, 4, '2027-01-01', '2026-09-01'],
            ['B-DUP-01', 'Produk Duplikat', 4, 4, '2027-01-01', '2026-09-01'],
            ['B-DUP-02', 'Produk Berbeda', 6, 6, '2027-02-01', '2026-09-01'],
        ];

        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk()
            ->assertJsonPath('imported', 2)
            ->assertJsonPath('duplicates', 1)
            ->assertJsonPath('duplicate_rows.0.row', 3)
            ->assertJsonPath('duplicate_rows.0.kode_barang', 'B-DUP-01');
    }

    public function test_index_orders_by_fefo_by_default(): void
    {
        $this->receipt('B-FEFO-FAR', 'Produk Umur Panjang', 4, '2027-08-01', '2026-09-09');
        $this->receipt('B-FEFO-NEAR', 'Produk Expired Dekat', 4, '2026-09-20', '2026-09-09');

        app(OpnameExpiredService::class)->generate();

        $res = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')->assertOk();

        $this->assertSame(
            ['B-FEFO-NEAR', 'B-FEFO-FAR'],
            collect($res->json('data.data'))->pluck('kode_barang')->all()
        );
    }

    public function test_reset_baseline_deletes_manifest_and_legacy_rows_so_reimport_works(): void
    {
        $rows = [['B-RESET-01', 'Produk Reset', 10, 10, '2027-01-01', '2026-09-01']];
        $payload = [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ];

        $this->post('/api/v1/receiving-items/import-baseline', $payload)
            ->assertOk()
            ->assertJsonPath('imported', 1);

        $baseline = OpnameExpiredBaselineImport::where('kode_depo', 'DPO')->firstOrFail();
        $itemIds = ReceivingItem::where('baseline_import_id', $baseline->id)->pluck('id');
        $this->assertCount(1, $itemIds);
        $this->assertSame(1, Batch::count());

        $this->assertDatabaseHas('opname_expired_waves', ['kode_barang' => 'B-RESET-01']);

        $reset = $this->putJson("/api/v1/receiving-items/baseline/{$baseline->id}/reset", [
            'reason' => 'Reset baseline untuk impor ulang data terbaru.',
        ])
            ->assertOk()
            ->assertJsonPath('deleted_items', 1)
            ->assertJsonPath('deleted_batches', 1)
            ->assertJsonPath('deleted_waves', 1)
            ->assertJsonPath('kode_depo', 'DPO');

        $audit = OpnameExpiredBaselineAudit::findOrFail($reset->json('audit_id'));
        $this->assertSame('DPO', $audit->kode_depo);
        $this->assertSame('Reset baseline untuk impor ulang data terbaru.', $audit->reason);
        $this->assertSame($this->user->id, (int) $audit->actor_id);
        $this->assertSame(1, $audit->deleted_items);
        $this->assertSame(1, $audit->manifest_snapshot['items_count_snapshot']);
        $this->assertSame('DPO', $audit->manifest_snapshot['kode_depo']);

        $this->assertSoftDeleted('opname_expired_baseline_imports', ['id' => $baseline->id]);
        $this->assertSame(0, ReceivingItem::whereIn('id', $itemIds)->count());
        $this->assertSame(0, Batch::count());

        // Wave turunan baseline ikut hilang supaya baris saldo awal tidak
        // tertinggal di Monitoring Kedaluwarsa.
        $this->assertSame(0, OpnameExpiredWave::where('kode_barang', 'B-RESET-01')->count());
        $index = $this->getJson('/api/v1/opname-expired')->assertOk();
        $this->assertSame([], collect($index->json('data.data'))->pluck('kode_barang')->all());

        // Roll-forward minggu berikutnya tidak boleh menghidupkan lagi saldo
        // awal yang sudah dihapus.
        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate();
        $this->assertSame(0, OpnameExpiredWave::where('kode_barang', 'B-RESET-01')->count());

        // Baris lama sudah dibuang, jadi impor ulang tidak dianggap duplikat.
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('duplicates', 0);
    }

    public function test_generate_purges_legacy_waves_left_by_an_old_baseline_reset(): void
    {
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile([['B-ORPHAN-01', 'Produk Yatim', 8, 8, '2027-01-01', '2026-09-01']]),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk();

        $baseline = OpnameExpiredBaselineImport::where('kode_depo', 'DPO')->firstOrFail();
        $itemIds = ReceivingItem::where('baseline_import_id', $baseline->id)->pluck('id');

        // Simulasikan reset versi lama: ledger + manifes dibuang, wave
        // turunannya tertinggal.
        Batch::whereIn('receiving_item_id', $itemIds)->delete();
        ReceivingItem::whereIn('id', $itemIds)->delete();
        $baseline->delete();

        $this->assertSame(1, OpnameExpiredWave::where('kode_barang', 'B-ORPHAN-01')->count());

        // Generate menyapu wave legacy yatim; tidak perlu reset ulang.
        app(OpnameExpiredService::class)->generate();

        $this->assertSame(0, OpnameExpiredWave::where('kode_barang', 'B-ORPHAN-01')->count());
    }

    public function test_reimport_after_an_old_baseline_reset_does_not_keep_stale_legacy_waves(): void
    {
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile([['B-OLD-01', 'Produk Lama', 5, 5, '2027-01-01', '2026-09-01']]),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk();

        $baseline = OpnameExpiredBaselineImport::where('kode_depo', 'DPO')->firstOrFail();
        $itemIds = ReceivingItem::where('baseline_import_id', $baseline->id)->pluck('id');

        Batch::whereIn('receiving_item_id', $itemIds)->delete();
        ReceivingItem::whereIn('id', $itemIds)->delete();
        $baseline->delete();

        $this->assertDatabaseHas('opname_expired_waves', ['kode_barang' => 'B-OLD-01']);

        // Impor baseline baru tanpa menjalankan Generate lebih dulu tetap
        // membuang wave legacy lama; kalau tidak, baris produk lama terus
        // tampil di monitoring.
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile([['B-NEW-01', 'Produk Baru', 7, 7, '2027-02-01', '2026-09-01']]),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseMissing('opname_expired_waves', ['kode_barang' => 'B-OLD-01']);
        $this->assertDatabaseHas('opname_expired_waves', ['kode_barang' => 'B-NEW-01']);
    }

    public function test_reset_baseline_stays_allowed_when_wave_is_used_by_a_closed_session(): void
    {
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile([['B-SESS-01', 'Produk Sesi', 6, 6, '2027-01-01', '2026-09-01']]),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk();

        $baseline = OpnameExpiredBaselineImport::where('kode_depo', 'DPO')->firstOrFail();
        $wave = OpnameExpiredWave::where('kode_barang', 'B-SESS-01')->firstOrFail();

        $session = OpnameExpiredSession::create([
            'week_start' => '2026-09-07',
            'week_end' => '2026-09-13',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'status' => OpnameExpiredSession::STATUS_APPROVED,
        ]);

        OpnameExpiredSessionItem::create([
            'session_id' => $session->id,
            'wave_id' => $wave->id,
        ]);

        // Saldo awal memang boleh dihapus lalu diimpor ulang. Item sesi yang
        // belum terverifikasi ikut ter-cascade bersama wave; sesi induk tetap
        // ada sebagai riwayat.
        $this->putJson("/api/v1/receiving-items/baseline/{$baseline->id}/reset", [
            'reason' => 'Reset baseline untuk impor ulang data terbaru.',
        ])
            ->assertOk()
            ->assertJsonPath('deleted_waves', 1)
            ->assertJsonPath('deleted_session_items', 1);

        $this->assertDatabaseMissing('opname_expired_waves', ['id' => $wave->id]);
        $this->assertDatabaseMissing('opname_expired_session_items', ['wave_id' => $wave->id]);
        $this->assertSoftDeleted('opname_expired_baseline_imports', ['id' => $baseline->id]);
        $this->assertDatabaseHas('opname_expired_sessions', ['id' => $session->id]);
    }

    public function test_reset_baseline_is_allowed_while_opname_session_is_open_and_can_be_reimported(): void
    {
        $rows = [['B-RESET-02', 'Produk Reset', 4, 4, '2027-01-01', '2026-09-01']];

        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk();

        $baseline = OpnameExpiredBaselineImport::where('kode_depo', 'DPO')->firstOrFail();
        $wave = OpnameExpiredWave::where('kode_barang', 'B-RESET-02')->firstOrFail();

        $session = OpnameExpiredSession::create([
            'week_start' => '2026-09-07',
            'week_end' => '2026-09-13',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'status' => OpnameExpiredSession::STATUS_OPEN,
        ]);

        OpnameExpiredSessionItem::create([
            'session_id' => $session->id,
            'wave_id' => $wave->id,
        ]);

        // Sesi yang masih terbuka tidak boleh menahan hapus baseline: item
        // yang belum terverifikasi ikut ter-cascade, header sesi tetap ada.
        $this->putJson("/api/v1/receiving-items/baseline/{$baseline->id}/reset", [
            'reason' => 'Reset baseline untuk impor ulang data terbaru.',
        ])
            ->assertOk()
            ->assertJsonPath('deleted_waves', 1)
            ->assertJsonPath('deleted_session_items', 1);

        $this->assertDatabaseMissing('opname_expired_waves', ['id' => $wave->id]);
        $this->assertDatabaseMissing('opname_expired_session_items', ['wave_id' => $wave->id]);
        $this->assertSoftDeleted('opname_expired_baseline_imports', ['id' => $baseline->id]);
        $this->assertDatabaseHas('opname_expired_sessions', ['id' => $session->id]);

        // Alur yang diminta: hapus lalu impor ulang, meski sesi lama masih
        // berstatus terbuka.
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-01',
        ])->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('duplicates', 0);

        $this->assertDatabaseHas('opname_expired_waves', ['kode_barang' => 'B-RESET-02']);
    }

    public function test_baseline_install_needs_baseline_permission_without_penerimaan_create(): void
    {
        $role = Role::create(['slug' => 'baseline_only', 'name' => 'Baseline Only']);
        foreach (['penerimaan.view', 'penerimaan.baseline', 'opname.view'] as $slug) {
            $perm = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'menu_group' => 'Test']);
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }

        $baselineOnlyUser = User::create([
            'email' => 'baseline-only@test.com',
            'password' => 'password',
            'full_name' => 'Baseline Only',
            'kode_depo' => 'DPO2',
            'nama_depo' => 'Depo Dua',
            'level' => 'operator',
            'status' => 'active',
        ]);
        $role->users()->attach($baselineOnlyUser->id);
        Sanctum::actingAs($baselineOnlyUser);

        $rows = [['B-ONLY-01', 'Produk Admin Depo', 7, 7, '2027-01-01', '2026-09-08']];

        // Admin depo (operator) boleh memasang saldo awal tanpa izin tambah
        // penerimaan penuh — inilah alasan permission dipisah.
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO2',
            'nama_depo' => 'Depo Dua',
            'baseline_date' => '2026-09-08',
        ])->assertOk()
            ->assertJsonPath('imported', 1);

        $this->assertDatabaseHas('opname_expired_baseline_imports', [
            'kode_depo' => 'DPO2',
            'row_count' => 1,
        ]);
    }

    public function test_reclassified_baseline_row_is_still_counted_as_baseline(): void
    {
        $this->travelTo('2026-09-09 09:00:00');

        $rows = [['B-REBASE-01', 'Produk Rebaseline', 10, 10, '2027-01-01', '2026-09-08']];
        $this->post('/api/v1/receiving-items/import-baseline', [
            'file' => $this->baselineFile($rows),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'baseline_date' => '2026-09-08',
        ])->assertOk();

        $legacy = ReceivingItem::where('source', ReceivingItem::SOURCE_LEGACY)->firstOrFail();
        $this->assertSame('2026-09-08', substr((string) $legacy->tanggal_penerimaan, 0, 10));
        $legacy->update(['source' => ReceivingItem::SOURCE_VALIDASI]);
        $reclassified = $legacy->fresh();
        $this->assertSame('2026-09-08', substr((string) $reclassified->tanggal_penerimaan, 0, 10));

        // Baris baseline yang direklasifikasi ke VALIDASI_SJ tetap menjadi
        // stok awal, bukan "covered duplicate" yang dibuang dari wave.
        $service = app(OpnameExpiredService::class);
        $this->assertTrue($service->isBaselineRow($reclassified));
        $this->assertNull($service->baselineCoverageReason($reclassified));

        // Hapus wave hasil import agar generate benar-benar membangun ulang
        // dari ledger, bukan sekadar menyisakan snapshot lama.
        OpnameExpiredWave::where('week_start', '2026-09-07')->delete();

        app(OpnameExpiredService::class)->generate();
        $wave = OpnameExpiredWave::where('week_start', '2026-09-07')->firstOrFail();
        $this->assertEquals(10, (float) $wave->qty_ini_crt);
    }
}
