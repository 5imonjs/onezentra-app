<?php

namespace Tests\Feature;

use App\Models\Npn;
use App\Models\OpnameExpiredWave;
use App\Models\Permission;
use App\Models\ReceivingItem;
use App\Models\Role;
use App\Models\User;
use App\Services\ExpiredStockReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class ExpiredStockReportTest extends TestCase
{
    use RefreshDatabase;

    private function viewer(array $permissions): User
    {
        $role = Role::firstOrCreate(['slug' => 'expired_stock_'.uniqid()], ['name' => 'Expired Stock Viewer']);
        foreach (array_merge(['depot.view_all'], $permissions) as $slug) {
            $permission = Permission::firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'menu_group' => 'Laporan']
            );
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }

        $user = User::create([
            'email' => 'expired-stock-'.uniqid().'@example.com',
            'password' => 'password',
            'full_name' => 'Expired Stock User',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);
        $role->users()->attach($user->id);

        return $user;
    }

    private function receipt(): ReceivingItem
    {
        return ReceivingItem::create([
            'source' => 'IMPORT_MANUAL',
            'kode_barang' => 'BRG-A',
            'nama_barang' => 'Produk A',
            'actual_qty' => 10,
            'expected_qty' => 10,
            'qty_pcs' => 240,
            'satuan' => 'CRT',
            'expired_date' => now()->addDays(30)->toDateString(),
            'tanggal_penerimaan' => now()->subDay()->toDateString(),
            'sumber_material' => 'PT Sumber',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'condition' => 'GOOD',
        ]);
    }

    private function wave(): OpnameExpiredWave
    {
        return OpnameExpiredWave::create([
            'week_start' => now()->startOfWeek()->toDateString(),
            'week_end' => now()->endOfWeek()->toDateString(),
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'kode_barang' => 'BRG-B',
            'nama_barang' => 'Produk B',
            'sumber_material' => 'PT Sumber',
            // Tanggal tetap supaya "Sisa Simpan" deterministik: 1 Mar → 1 Apr
            // selalu 1 bulan 0 hari, tidak bergantung tanggal test dijalankan.
            'tanggal_penerimaan' => '2026-03-01',
            'expired_date_ini' => '2026-04-01',
            'sisa_hari' => 29,
            'status_ini' => 'PERHATIAN',
            'qty_ini_crt' => 10,
            'qty_ini_pcs' => 240,
            'qty_lalu_crt' => 8,
            'qty_lalu_pcs' => 192,
            'qty_koreksi_crt' => -2,
            'qty_koreksi_pcs' => -48,
        ]);
    }

    public function test_endpoint_menolak_user_tanpa_izin_laporan_manapun(): void
    {
        Sanctum::actingAs($this->viewer([]));

        $this->getJson('/api/v1/reports/expired-stock')->assertForbidden();
    }

    public function test_grain_ledger_memakai_skema_unified_dan_qty_mentah(): void
    {
        Sanctum::actingAs($this->viewer(['reports.penerimaan_batch_expired']));
        $item = $this->receipt();

        $res = $this->getJson('/api/v1/reports/expired-stock?grain=ledger')
            ->assertOk()
            ->assertJsonPath('meta.grain', 'ledger')
            ->assertJsonPath('meta.qty_sumber', 'mentah')
            ->assertJsonPath('data.0.grain', 'ledger')
            ->assertJsonPath('data.0.id', $item->id)
            ->assertJsonPath('data.0.qty_crt', 10)
            ->assertJsonPath('data.0.qty_pcs', 240)
            ->assertJsonPath('data.0.status_kode', 'FUTURE');

        $res->assertJsonPath('data.0.qty_koreksi_crt', null);
        $res->assertJsonPath('data.0.week_start', null);
        $this->assertArrayHasKey('status_tier', $res->json('data.0'));
        $this->assertArrayHasKey('rekomendasi', $res->json('data.0'));
    }

    public function test_grain_wave_memakai_skema_yang_sama_dan_qty_efektif(): void
    {
        Sanctum::actingAs($this->viewer(['reports.view', 'opname.view']));
        $wave = $this->wave();

        $res = $this->getJson('/api/v1/reports/expired-stock?grain=wave')
            ->assertOk()
            ->assertJsonPath('meta.grain', 'wave')
            ->assertJsonPath('meta.qty_sumber', 'efektif')
            ->assertJsonPath('data.0.grain', 'wave')
            ->assertJsonPath('data.0.id', $wave->id)
            ->assertJsonPath('data.0.qty_crt', 8)
            ->assertJsonPath('data.0.qty_pcs', 192)
            ->assertJsonPath('data.0.status_tier', 'PERHATIAN')
            ->assertJsonPath('data.0.status_lalu', null);

        $res->assertJsonPath('data.0.sisa_simpan', '0 Thn 1 Bln 0 Hr');
        $res->assertJsonPath('data.0.tanggal_expired', $wave->expired_date_ini->toDateString());
        $this->assertArrayHasKey('cluster', $res->json('data.0'));
        $this->assertArrayHasKey('koreksi_by', $res->json('data.0'));

        // Ringkasan memakai qty efektif, bukan snapshot mentah.
        $res->assertJsonPath('summary.total_qty_crt', 8)
            ->assertJsonPath('summary.total_qty_pcs', 192)
            ->assertJsonPath('summary.total_koreksi', -2)
            ->assertJsonPath('summary.total_koreksi_pcs', -48);
    }

    public function test_status_divalidasi_sesuai_grain(): void
    {
        Sanctum::actingAs($this->viewer(['reports.penerimaan_batch_expired']));

        $this->getJson('/api/v1/reports/expired-stock?grain=ledger&status=KRITIS')->assertStatus(422);
        $this->getJson('/api/v1/reports/expired-stock?grain=wave&status=FUTURE')->assertStatus(422);
    }

    public function test_query_ringkasan_wave_tidak_menyertakan_kolom_mentah(): void
    {
        // MySQL ONLY_FULL_GROUP_BY menolak `SELECT opname_expired_waves.*,
        // COUNT(*) ...` tanpa GROUP BY (error 1140). SQLite tidak, jadi pola
        // ini harus dijaga lewat SQL, bukan hanya lewat response test.
        $sql = ExpiredStockReportService::summaryQuery(['grain' => 'wave'])->toSql();

        $this->assertStringNotContainsString('opname_expired_waves.*', $sql);
        $this->assertStringNotContainsString('as principal_1', $sql);
        $this->assertStringContainsString('COUNT(*) as c', $sql);
    }

    public function test_export_mengikuti_grain(): void
    {
        Sanctum::actingAs($this->viewer(['reports.penerimaan_batch_expired']));
        $this->receipt();

        $this->get('/api/v1/reports/expired-stock/export?grain=ledger')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_export_wave_memakai_qty_efektif_dan_kolom_koreksi(): void
    {
        Sanctum::actingAs($this->viewer(['reports.view', 'opname.view']));
        $this->wave();

        $response = $this->get('/api/v1/reports/expired-stock/export?grain=wave');
        $response->assertOk();
        $spreadsheet = $this->spreadsheetFromResponse($response->streamedContent());

        $sheet = $spreadsheet->getSheetByName('Detail SKU');
        $this->assertNotNull($sheet);

        $rows = $sheet->rangeToArray('A1:X2');
        $headings = $rows[0];

        // Nama bersih, new name, alias, dan detail mentah dipisah; minggu
        // berformat dd/mm/yyyy.
        $this->assertSame('Nama Barang', $headings[2]);
        $this->assertSame('New Name', $headings[3]);
        $this->assertSame('Alias', $headings[4]);
        $this->assertSame('Detail SKU', $headings[5]);
        $this->assertSame('Minggu', $headings[6]);

        // Kolom mentah, koreksi, dan stok final dipisah agar tidak ambigu.
        $this->assertSame('Qty Sistem Awal (CRT/ZAK)', $headings[7]);
        $this->assertSame('Qty Sistem Awal (PCS)', $headings[8]);
        $this->assertSame('Koreksi Opname (CRT/ZAK)', $headings[9]);
        $this->assertSame('Koreksi Opname (PCS)', $headings[10]);
        $this->assertSame('Stok Final (CRT/ZAK)', $headings[11]);
        $this->assertSame('Stok Final (PCS)', $headings[12]);

        $this->assertEquals(10, (float) $rows[1][7]);
        $this->assertEquals(240, (float) $rows[1][8]);
        $this->assertEquals(-2, (float) $rows[1][9]);
        $this->assertEquals(-48, (float) $rows[1][10]);
        // Stok final = 10 + (-2) = 8 CRT, 240 + (-48) = 192 PCS.
        $this->assertEquals(8, (float) $rows[1][11]);
        $this->assertEquals(192, (float) $rows[1][12]);

        $this->assertSame('Produk B', $rows[1][2]);
        $this->assertSame('-', $rows[1][3]);
        $this->assertSame('-', $rows[1][4]);
        $this->assertSame('Produk B', $rows[1][5]);
        $this->assertSame(now()->startOfWeek()->format('d/m/Y'), $rows[1][6]);

        // Sheet pertama = tabel stok real, hanya angka final (tanpa kolom
        // sistem/koreksi) supaya user tidak membaca qty mentah sebagai stok.
        $this->assertSame('Stok Final', $spreadsheet->getSheet(0)->getTitle());
        $final = $spreadsheet->getSheetByName('Stok Final')->rangeToArray('A1:O2');
        $this->assertSame(
            ['Depo', 'Kode Barang', 'Nama Barang', 'New Name', 'Alias', 'Minggu', 'Expired Date', 'Sisa Hari', 'Status', 'Stok Final (CRT/ZAK)', 'Stok Final (PCS)', 'Sudah Opname', 'Tanggal Opname', 'Rekomendasi', 'Sumber Material'],
            $final[0]
        );
        $this->assertSame('DPO', $final[1][0]);
        $this->assertSame('BRG-B', $final[1][1]);
        $this->assertSame('Produk B', $final[1][2]);
        $this->assertSame('01-04-2026', $final[1][6]);
        $this->assertEquals(8, (float) $final[1][9]);
        $this->assertEquals(192, (float) $final[1][10]);
        $this->assertSame('Belum', $final[1][11]);

        $nameSheet = $spreadsheet->getSheetByName('Nama Barang');
        $this->assertNotNull($nameSheet);
        $names = $nameSheet->rangeToArray('A1:D2');
        $this->assertSame(['Kode Barang', 'Nama Barang', 'New Name', 'Alias'], $names[0]);
        $this->assertSame(['BRG-B', 'Produk B', '-', '-'], $names[1]);
    }

    public function test_export_memisahkan_nama_bersih_dan_detail_sku(): void
    {
        Sanctum::actingAs($this->viewer(['reports.view', 'opname.view']));

        Npn::create([
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'BOSnetszProductId' => '90101321112100',
            'SAPszProductId' => '9000003143',
            'szNickName' => 'BON5',
            'szNickNameNew' => 'DBBCO5',
            'szShortDescription' => 'DBBCO5/BON5-Dilan Bon Bon Chocolate 13gr',
        ]);

        OpnameExpiredWave::create([
            'week_start' => '2026-09-07',
            'week_end' => '2026-09-13',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'kode_barang' => '90101321112100',
            'nama_barang' => 'DBBCO5/BON5-Dilan Bon Bon Chocolate 13gr',
            'expired_date_ini' => '2027-01-01',
            'sisa_hari' => 100,
            'status_ini' => 'AMAN',
            'qty_ini_crt' => 5,
            'qty_ini_pcs' => 60,
            'qty_lalu_crt' => 0,
            'qty_lalu_pcs' => 0,
        ]);

        $response = $this->get('/api/v1/reports/expired-stock/export?grain=wave');
        $response->assertOk();
        $spreadsheet = $this->spreadsheetFromResponse($response->streamedContent());

        $rows = $spreadsheet->getSheetByName('Detail SKU')->rangeToArray('A1:X2');
        $this->assertSame('Dilan Bon Bon Chocolate 13gr', $rows[1][2]);
        $this->assertSame('DBBCO5', $rows[1][3]);
        $this->assertSame('BON5', $rows[1][4]);
        $this->assertSame('DBBCO5/BON5-Dilan Bon Bon Chocolate 13gr', $rows[1][5]);
        $this->assertSame('07/09/2026', $rows[1][6]);

        $names = $spreadsheet->getSheetByName('Nama Barang')->rangeToArray('A1:D2');
        $this->assertSame(
            ['90101321112100', 'Dilan Bon Bon Chocolate 13gr', 'DBBCO5', 'BON5'],
            $names[1]
        );
    }

    private function spreadsheetFromResponse(string $content): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'expired-wave').'.xlsx';
        file_put_contents($path, $content);

        try {
            return IOFactory::load($path);
        } finally {
            @unlink($path);
        }
    }
}
