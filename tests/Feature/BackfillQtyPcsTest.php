<?php

namespace Tests\Feature;

use App\Models\Npn;
use App\Models\OpnameExpiredWave;
use App\Models\ReceivingItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Command backfill PCS sudah deprecated — PCS adalah inputan fisik, bukan
 * hasil CRT × konversi. Test ini menjaga agar command itu tidak menulis
 * apa pun lagi.
 */
class BackfillQtyPcsTest extends TestCase
{
    use RefreshDatabase;

    private function npn(string $kode, string $conversion = '20'): Npn
    {
        return Npn::create([
            'BOSnetszProductId' => $kode,
            'szNickName' => $kode,
            'BOSnetdecUom' => $conversion,
            'SAPszUomId' => 'CRT',
            'szStatus' => 'EXISTING',
        ]);
    }

    private function ledger(string $kode, float $qty): ReceivingItem
    {
        return ReceivingItem::create([
            'source' => ReceivingItem::SOURCE_VALIDASI,
            'kode_barang' => $kode,
            'nama_barang' => $kode,
            'actual_qty' => $qty,
            'expected_qty' => $qty,
            'qty_pcs' => null,
            'conversion_factor' => null,
            'satuan' => 'CRT',
            'condition' => 'FISIK_BAGUS',
            'expired_date' => '2027-01-01',
            'tanggal_penerimaan' => '2026-12-01',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
        ]);
    }

    private function wave(
        string $kode,
        float $crt,
        float $pcs,
        float $laluCrt = 0,
        float $laluPcs = 0,
    ): OpnameExpiredWave {
        return OpnameExpiredWave::create([
            'week_start' => '2026-12-07',
            'week_end' => '2026-12-13',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'kode_barang' => $kode,
            'nama_barang' => $kode,
            'expired_date_ini' => '2027-01-01',
            'sisa_hari' => 30,
            'status_ini' => 'AMAN',
            'qty_ini_crt' => $crt,
            'qty_ini_pcs' => $pcs,
            'qty_lalu_crt' => $laluCrt,
            'qty_lalu_pcs' => $laluPcs,
        ]);
    }

    public function test_command_deprecated_tidak_menulis_apa_pun(): void
    {
        // Command ini deprecated: PCS adalah inputan fisik. Menulis
        // CRT × konversi ke qty_pcs membuat angka PCS membengkak ribuan.
        $this->npn('B-KONV');
        $ledger = $this->ledger('B-KONV', 5);
        $wave = $this->wave('B-KONV', 10, 0);

        $this->artisan('opname:backfill-qty-pcs')
            ->expectsOutputToContain('deprecated')
            ->assertExitCode(0);

        $this->assertNull($ledger->fresh()->qty_pcs);
        $this->assertNull($ledger->fresh()->conversion_factor);
        $this->assertEquals(0, (float) $wave->fresh()->qty_ini_pcs);
    }

    public function test_tanpa_konversi_dan_pcs_yang_sudah_ada_tidak_ditimpa(): void
    {
        $this->npn('B-ADA', '20');
        $sudahAda = $this->ledger('B-ADA', 5);
        $sudahAda->update(['qty_pcs' => 7]); // hitungan fisik petugas

        $waveSudahAda = $this->wave('B-ADA', 3, 5);
        $tanpaKonversi = $this->ledger('B-TANPA', 3);
        $waveTanpaKonversi = $this->wave('B-TANPA', 2, 0);

        $this->artisan('opname:backfill-qty-pcs')->assertExitCode(0);

        $this->assertEquals(7, (float) $sudahAda->fresh()->qty_pcs);
        $this->assertEquals(5, (float) $waveSudahAda->fresh()->qty_ini_pcs);
        $this->assertNull($tanpaKonversi->fresh()->qty_pcs);
        $this->assertEquals(0, (float) $waveTanpaKonversi->fresh()->qty_ini_pcs);
    }
}
