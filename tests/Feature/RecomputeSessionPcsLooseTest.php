<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\OpnameExpiredAdjustment;
use App\Models\OpnameExpiredSession;
use App\Models\OpnameExpiredSessionItem;
use App\Models\OpnameExpiredWave;
use App\Models\ReceivingItem;
use App\Models\User;
use App\Services\OpnameExpiredService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecomputeSessionPcsLooseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-09-09 10:00:00');
    }

    public function test_dry_run_tidak_menulis_perubahan(): void
    {
        [$session, $wave, $adjustment] = $this->legacyApprovedSession();

        $this->artisan('opname:recompute-pcs-loose', ['session' => $session->id])
            ->assertSuccessful();

        $this->assertEquals(0, (float) $adjustment->fresh()->qty_pcs);
        $this->assertEquals(0, (float) $wave->fresh()->qty_koreksi_pcs);
    }

    public function test_apply_membentuk_ulang_pcs_dari_karton_dan_keping_lepas(): void
    {
        [$session, $wave, $adjustment] = $this->legacyApprovedSession();

        $this->artisan('opname:recompute-pcs-loose', ['session' => $session->id, '--apply' => true])
            ->assertSuccessful();

        $recomputed = $adjustment->fresh();
        $this->assertEquals(3660, (float) $recomputed->physical_pcs, '61 CRT × 60 + 0 PCS lepas.');
        $this->assertEquals(6000, (float) $recomputed->expected_pcs);
        $this->assertEquals(-2340, (float) $recomputed->qty_pcs);
        $this->assertStringContainsString('[recompute-pcs-lepas]', (string) $recomputed->notes);

        $wave->refresh();
        $this->assertEquals(-2340, (float) $wave->qty_koreksi_pcs);
        $this->assertEquals(61, $wave->effectiveCrt());
        $this->assertEquals(3660, $wave->effectivePcs());
    }

    public function test_apply_diulang_tidak_menggandakan_koreksi(): void
    {
        [$session, $wave, $adjustment] = $this->legacyApprovedSession();

        $this->artisan('opname:recompute-pcs-loose', ['session' => $session->id, '--apply' => true])
            ->assertSuccessful();
        $this->artisan('opname:recompute-pcs-loose', ['session' => $session->id, '--apply' => true])
            ->assertSuccessful();

        $this->assertEquals(-2340, (float) $adjustment->fresh()->qty_pcs);
        $this->assertEquals(3660, (float) $adjustment->fresh()->physical_pcs);
        $this->assertEquals(-2340, (float) $wave->fresh()->qty_koreksi_pcs);
        $this->assertEquals(3660, $wave->fresh()->effectivePcs());
    }

    public function test_sesi_tidak_ditemukan_mengembalikan_gagal(): void
    {
        $this->artisan('opname:recompute-pcs-loose', ['session' => 9999])
            ->assertFailed();
    }

    /**
     * Sesi lama: 100 CRT @60 = 6000 PCS, checker mengisi fisik 61 CRT dan
     * PCS 0, approval lama menulis qty_pcs = 0.
     *
     * @return array{0: OpnameExpiredSession, 1: OpnameExpiredWave, 2: OpnameExpiredAdjustment}
     */
    private function legacyApprovedSession(): array
    {
        $user = User::factory()->create(['kode_depo' => 'DPO', 'nama_depo' => 'Depo Test']);

        $ledger = ReceivingItem::create([
            'source' => 'IMPORT_MANUAL',
            'kode_barang' => 'B-RECOMP-01',
            'nama_barang' => 'Produk Recompute',
            'actual_qty' => 100,
            'expected_qty' => 100,
            'qty_pcs' => 6000,
            'conversion_factor' => 60,
            'satuan' => 'CRT',
            'expired_date' => '2027-02-01',
            'tanggal_penerimaan' => '2026-09-09',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'condition' => 'FISIK_BAGUS',
        ]);
        $batch = Batch::issueForReceivingItem($ledger);

        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-RECOMP-01')->firstOrFail();
        $wave->update([
            'qty_koreksi_crt' => -39,
            'qty_koreksi_pcs' => 0,
            'koreksi_by' => $user->id,
            'koreksi_at' => now(),
            'validated_by' => $user->id,
            'validated_at' => now(),
        ]);

        $session = OpnameExpiredSession::create([
            'week_start' => '2026-09-07',
            'week_end' => '2026-09-13',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $user->id,
            'created_by' => $user->id,
            'status' => OpnameExpiredSession::STATUS_APPROVED,
            'decided_by' => $user->id,
            'decided_at' => now(),
        ]);

        OpnameExpiredSessionItem::create([
            'session_id' => $session->id,
            'wave_id' => $wave->id,
            'batch_id' => $batch->id,
            'qty_fisik_crt' => 61,
            'qty_fisik_pcs' => 0,
            'qty_sistem_crt' => 100,
            'qty_sistem_pcs' => 0,
            'verified_at' => now(),
            'verified_by' => $user->id,
            'verified_via' => 'scan',
        ]);

        $adjustment = OpnameExpiredAdjustment::create([
            'session_id' => $session->id,
            'wave_id' => $wave->id,
            'batch_id' => $batch->id,
            'receiving_item_id' => $ledger->id,
            'item_key' => OpnameExpiredAdjustment::itemKeyFor($batch),
            'qty_crt' => -39,
            'qty_pcs' => 0,
            'expected_crt' => 100,
            'expected_pcs' => 0,
            'physical_crt' => 61,
            'physical_pcs' => 0,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        return [$session, $wave, $adjustment];
    }
}
