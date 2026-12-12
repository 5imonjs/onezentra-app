<?php

namespace Tests\Feature;

use App\Mail\OpnameExpiredNotification;
use App\Models\ApprovalHistory;
use App\Models\Batch;
use App\Models\EmailRecipient;
use App\Models\OpnameExpiredAdjustment;
use App\Models\OpnameExpiredSession;
use App\Models\OpnameExpiredSessionItem;
use App\Models\OpnameExpiredWave;
use App\Models\Permission;
use App\Models\Receiving;
use App\Models\ReceivingItem;
use App\Models\RencanaKirim;
use App\Models\Role;
use App\Models\User;
use App\Services\OpnameExpiredService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Sesi opname lapangan (aturan A2 + base praktik stock opname): supervisor
 * menugaskan wave ke petugas; petugas menghitung fisik + disposisi tiap
 * batch (penghitungan TIDAK menulis wave); sesi dikirim untuk persetujuan;
 * approver independen menyetujui — koreksi wave baru berlaku saat itu.
 */
class OpnameExpiredSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $field;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-09-09 10:00:00');

        $role = Role::firstOrCreate(['slug' => 'opname_session_test'], ['name' => 'Opname Session Test']);
        foreach (['opname.view', 'opname.create', 'opname.edit', 'opname.session.view', 'opname.session.create', 'opname.session.edit', 'opname.session.approve', 'penerimaan.view', 'penerimaan.create', 'penerimaan.edit', 'penerimaan.delete'] as $slug) {
            $perm = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'menu_group' => 'Test']);
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }

        $this->supervisor = User::create([
            'email' => 'opname-supervisor@test.com',
            'password' => 'password',
            'full_name' => 'Opname Supervisor',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);
        $this->field = User::create([
            'email' => 'opname-field@test.com',
            'password' => 'password',
            'full_name' => 'Petugas Lapangan',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);
        $this->approver = User::create([
            'email' => 'opname-approver@test.com',
            'password' => 'password',
            'full_name' => 'Approver Opname',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);
        $role->users()->attach([$this->supervisor->id, $this->field->id, $this->approver->id]);
    }

    private function receipt(string $kode, float $qty, string $expired): ReceivingItem
    {
        return ReceivingItem::create([
            'source' => 'IMPORT_MANUAL',
            'kode_barang' => $kode,
            'nama_barang' => 'Produk '.$kode,
            'actual_qty' => $qty,
            'expected_qty' => $qty,
            'qty_pcs' => $qty,
            'satuan' => 'CRT',
            'expired_date' => $expired,
            'tanggal_penerimaan' => '2026-09-09',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'condition' => 'FISIK_BAGUS',
            'scanned_by' => $this->supervisor->id,
        ]);
    }

    private function makeSession(): OpnameExpiredSession
    {
        $this->receipt('B-SES-01', 10, '2027-02-01');
        $this->receipt('B-SES-02', 5, '2027-03-01');
        app(OpnameExpiredService::class)->generate();

        Sanctum::actingAs($this->supervisor);
        $waveIds = OpnameExpiredWave::where('week_start', '2026-09-07')->pluck('id')->all();

        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertCreated();

        return OpnameExpiredSession::find($res->json('data.id'))->load('items.wave');
    }

    /**
     * @param  array<int, int>  $waveIds
     */
    private function makeSessionWithWaves(array $waveIds): OpnameExpiredSession
    {
        Sanctum::actingAs($this->supervisor);
        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertCreated();

        return OpnameExpiredSession::findOrFail($res->json('data.id'));
    }

    /**
     * Sesi sudah dimulai dan kedua item dihitung — kandidat siap divalidasi.
     */
    private function countedSession(): OpnameExpiredSession
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        foreach ($session->items as $si) {
            $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$si->id}", [
                'qty_fisik_crt' => 5,
                'qty_fisik_pcs' => 5,
                'identified_via' => 'scan',
                'condition' => 'FISIK_BAGUS',
                'disposition' => 'RETUR',
            ])->assertOk();
        }

        return $session->fresh()->load('items.wave');
    }

    public function test_officers_endpoint_lists_active_users_of_requested_depot(): void
    {
        User::create([
            'email' => 'opname-inactive@test.com',
            'password' => 'password',
            'full_name' => 'Petugas Nonaktif',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'inactive',
        ]);
        $other = User::create([
            'email' => 'opname-other@test.com',
            'password' => 'password',
            'full_name' => 'Petugas Depo Lain',
            'kode_depo' => 'LNY',
            'nama_depo' => 'Depo Lain',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->supervisor);
        $res = $this->getJson('/api/v1/opname-sessions/officers?kode_depo=DPO')->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertContains($this->field->id, $ids);
        $this->assertNotContains($other->id, $ids);
        $this->assertCount(3, $ids);
        $this->assertSame(['id', 'full_name', 'email', 'level'], array_keys($res->json('data.0')));
    }

    public function test_officers_endpoint_rejects_depot_outside_user_scope(): void
    {
        Sanctum::actingAs($this->supervisor);

        $this->getJson('/api/v1/opname-sessions/officers?kode_depo=LNY')->assertForbidden();
    }

    public function test_officers_endpoint_requires_opname_session_create_permission(): void
    {
        $viewer = User::create([
            'email' => 'opname-viewer@test.com',
            'password' => 'password',
            'full_name' => 'Hanya Lihat',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/opname-sessions/officers?kode_depo=DPO')->assertForbidden();
    }

    public function test_counting_records_physical_results_without_touching_wave(): void
    {
        $session = $this->makeSession();
        $this->assertSame('OPEN', $session->status);
        $this->assertCount(2, $session->items);

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        $this->assertSame('IN_PROGRESS', $session->fresh()->status);

        $item = $session->items()->first();
        $this->assertNotNull($item->wave_id);

        // Base praktik: penghitungan hanya menyimpan hasil hitung + disposisi;
        // wave BELUM berubah selama sesi belum disetujui.
        $waveBefore = OpnameExpiredWave::find($item->wave_id);
        $res = $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 8,
            'qty_fisik_pcs' => 8,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'RETUR',
        ])->assertOk();

        $this->assertSame(1, $res->json('data.batches_issued'));

        $item = $item->fresh();
        // Koreksi & validasi SAMA SEKALI tidak ditulis di tahap penghitungan.
        $wave = OpnameExpiredWave::find($item->wave_id);
        $this->assertEquals(0, (float) $wave->qty_koreksi_crt);
        $this->assertNull($wave->validated_by);
        $this->assertSame('RETUR', $item->disposition);
        $this->assertNotNull($item->verified_at);
        $this->assertSame($this->field->id, (int) $item->verified_by);

        $batch = Batch::where('receiving_item_id', ReceivingItem::where('kode_barang', 'B-SES-01')->first()->id)->first();
        $this->assertNotNull($batch);
        $this->assertSame('ACTIVE', $batch->status);
    }

    public function test_full_flow_count_and_direct_approve_applies_wave_corrections(): void
    {
        $session = $this->makeSession();

        // Validasi ditolak selama masih ada baris belum dihitung.
        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertStatus(422);
        Sanctum::actingAs($this->field);

        $item = $session->items()->first();
        $item2 = $session->items()->whereKeyNot($item->id)->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 8,
            'qty_fisik_pcs' => 8,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'LANJUT',
        ])->assertOk();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item2->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'LANJUT',
        ])->assertOk();

        $this->assertSame('IN_PROGRESS', $session->fresh()->status);

        // Selama sesi aktif wave masih terkunci.
        Sanctum::actingAs($this->supervisor);
        $waveIds = $session->items->pluck('wave_id')->all();
        $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertStatus(422);

        // Proposisi: selisih fisik = (8-10) + (5-5) = -2.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $session->fresh();
        $wave = OpnameExpiredWave::find($item->wave_id);
        $this->assertEquals(-2, (float) $wave->qty_koreksi_crt);
        // Audit: penghitung = petugas, penyetuju = approver.
        $this->assertSame($this->field->id, (int) $wave->koreksi_by);
        $this->assertSame($this->approver->id, (int) $wave->validated_by);
        $this->assertNotNull($wave->validated_at);
        $this->assertSame('APPROVED', $session->fresh()->status);

        // Sesi keputusan final: penghitungan ulang ditolak.
        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 1,
            'identified_via' => 'scan',
            'disposition' => 'LANJUT',
        ])->assertStatus(422);

        $history = ApprovalHistory::where('subject_type', OpnameExpiredSession::class)->where('subject_id', $session->id)
            ->orderBy('id')->pluck('action')->all();
        $this->assertSame(['approve'], $history);
    }

    public function test_generate_ulang_setelah_approve_tidak_menerapkan_koreksi_dua_kali(): void
    {
        // Koreksi yang sudah disetujui tersimpan di qty_koreksi wave. Generate
        // ulang minggu yang sama membangun kembali qty_ini dari ledger mentah,
        // bukan dari ledger + koreksi — kalau ditambahkan dua kali, stok 10
        // dengan fisik 8 bisa tampil 6 (bahkan minus).
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        $session->load('items.wave');

        foreach ($session->items as $item) {
            $fisik = $item->wave->kode_barang === 'B-SES-01' ? 8 : 5;
            $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
                'qty_fisik_crt' => $fisik,
                'qty_fisik_pcs' => $fisik,
                'identified_via' => 'scan',
                'condition' => 'FISIK_BAGUS',
                'disposition' => 'LANJUT',
            ])->assertOk();
        }

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-SES-01')->firstOrFail();
        $this->assertEquals(10, (float) $wave->qty_ini_crt);
        $this->assertEquals(-2, (float) $wave->qty_koreksi_crt);
        $this->assertEquals(8, $wave->effectiveCrt());

        app(OpnameExpiredService::class)->generate();

        $wave->refresh();
        $this->assertEquals(10, (float) $wave->qty_ini_crt, 'Qty sistem awal tidak boleh ikut turun karena koreksi.');
        $this->assertEquals(-2, (float) $wave->qty_koreksi_crt);
        $this->assertEquals(8, $wave->effectiveCrt());
    }

    public function test_acuan_sesi_dibatasi_stok_efektif_wave(): void
    {
        // Stok sudah dikoreksi minggu lalu menjadi 50, tetapi dua batch di
        // ledger masih berjumlah 102. Acuan sesi baru harus mengikuti stok
        // efektif (50); fisik 0 berarti habis (0), bukan -52.
        $a = $this->receipt('B-CAP-01', 51, '2027-02-01');
        $b = $this->receipt('B-CAP-01', 51, '2027-02-01');
        Batch::issueForReceivingItem($a);
        Batch::issueForReceivingItem($b);

        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-CAP-01')->firstOrFail();
        $wave->update([
            'qty_koreksi_crt' => -52,
            'qty_koreksi_pcs' => -52,
            'koreksi_by' => $this->supervisor->id,
            'koreksi_at' => now(),
        ]);

        Sanctum::actingAs($this->supervisor);
        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => [$wave->id],
        ])->assertCreated();

        $session = OpnameExpiredSession::findOrFail($res->json('data.id'));
        $this->assertCount(2, $session->items);

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        $session->load('items');

        $snapshots = $session->items()->pluck('qty_sistem_crt')
            ->map(fn ($qty): float => (float) $qty);
        $this->assertEquals(50.0, $snapshots->sum(), 'Total acuan tidak boleh melebihi stok efektif wave.');

        foreach ($session->items as $item) {
            $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
                'qty_fisik_crt' => 0,
                'qty_fisik_pcs' => 0,
                'identified_via' => 'scan',
            ])->assertOk();
        }

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $wave->refresh();
        $this->assertEquals(-102, (float) $wave->qty_koreksi_crt);
        $this->assertEquals(0, $wave->effectiveCrt(), 'Stok habis harus 0, bukan minus.');
    }

    public function test_koreksi_pcs_adalah_inputan_fisik_tersendiri_tanpa_konversi(): void
    {
        // CRT dan PCS adalah dua kolom hitungan yang berdiri sendiri.
        // Faktor konversi disimpan sebagai informasi, tidak dilipatkan ke
        // PCS — kalaupun 25 CRT × 120 = 3000, kolom PCS tetap murni angka
        // yang diinput petugas.
        $receivingItem = ReceivingItem::create([
            'source' => 'IMPORT_MANUAL',
            'kode_barang' => 'B-LOOSE-01',
            'nama_barang' => 'Produk Inputan PCS',
            'actual_qty' => 25,
            'expected_qty' => 25,
            'qty_pcs' => 5,
            'conversion_factor' => 120,
            'satuan' => 'CRT',
            'expired_date' => '2027-02-01',
            'tanggal_penerimaan' => '2026-09-09',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'condition' => 'FISIK_BAGUS',
        ]);
        Batch::issueForReceivingItem($receivingItem);

        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-LOOSE-01')->firstOrFail();
        $this->assertEquals(25, (float) $wave->qty_ini_crt);
        $this->assertEquals(5, (float) $wave->qty_ini_pcs);

        Sanctum::actingAs($this->supervisor);
        $sessionId = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => [$wave->id],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$sessionId}/start")->assertOk();

        $payload = collect($this->getJson("/api/v1/opname-sessions/{$sessionId}")
            ->assertOk()->json('data.items'))->first();
        $this->assertEquals(25, (float) $payload['expected_crt']);
        $this->assertEquals(5, (float) $payload['expected_pcs'], 'Acuan PCS adalah nilai inputan, bukan hasil konversi.');
        $this->assertEquals(120, (float) $payload['conversion_factor'], 'Konversi ada sebagai kolom informasi tersendiri.');
        $this->assertArrayNotHasKey('expected_total_pcs', $payload);

        $item = OpnameExpiredSessionItem::where('session_id', $sessionId)->firstOrFail();
        $this->postJson("/api/v1/opname-sessions/{$sessionId}/items/{$item->id}", [
            'qty_fisik_crt' => 100,
            'qty_fisik_pcs' => 20,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'LANJUT',
        ])->assertOk();

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$sessionId}/approve")->assertOk();

        $wave->refresh();
        $this->assertEquals(100, $wave->effectiveCrt());
        $this->assertEquals(20, $wave->effectivePcs());
        $this->assertEquals(75, (float) $wave->qty_koreksi_crt);
        $this->assertEquals(15, (float) $wave->qty_koreksi_pcs);

        $adjustment = OpnameExpiredAdjustment::where('wave_id', $wave->id)->firstOrFail();
        $this->assertEquals(5, (float) $adjustment->expected_pcs);
        $this->assertEquals(20, (float) $adjustment->physical_pcs);
        $this->assertEquals(15, (float) $adjustment->qty_pcs);
        $this->assertSame($receivingItem->id, (int) $adjustment->receiving_item_id);
    }

    public function test_tanpa_faktor_konversi_pcs_dipakai_apa_adanya(): void
    {
        $this->receipt('B-NOFAC-01', 10, '2027-02-01');

        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-NOFAC-01')->firstOrFail();
        $session = $this->makeSessionWithWaves([$wave->id]);

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        $item = $session->items()->firstOrFail();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 8,
            'qty_fisik_pcs' => 3,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'LANJUT',
        ])->assertOk();

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $wave->refresh();
        $this->assertEquals(8, $wave->effectiveCrt());
        $this->assertEquals(3, $wave->effectivePcs());
    }

    public function test_mark_complete_sends_input_completed_email_to_recipients(): void
    {
        Mail::fake();

        EmailRecipient::create([
            'document_type' => 'opname_expired',
            'trigger' => 'input_completed',
            'recipient_type' => 'email',
            'field' => 'TO',
            'email' => 'blc-baru@example.com',
            'is_active' => true,
        ]);

        $session = $this->countedSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/mark-complete")->assertOk();

        Mail::assertSent(OpnameExpiredNotification::class, fn ($mail) => $mail->kind === 'input_completed' && $mail->hasTo('blc-baru@example.com'));
    }

    public function test_mark_input_complete_is_a_flag_not_an_approval(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        // Belum semua baris dihitung — penanda ditolak.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/mark-complete")->assertStatus(422);

        foreach ($session->items as $si) {
            $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$si->id}", [
                'qty_fisik_crt' => 5,
                'qty_fisik_pcs' => 5,
                'identified_via' => 'scan',
                'condition' => 'FISIK_BAGUS',
                'disposition' => 'LANJUT',
            ])->assertOk();
        }

        // Bukan petugas yang ditugaskan tidak boleh menandai.
        Sanctum::actingAs($this->supervisor);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/mark-complete")->assertForbidden();

        Sanctum::actingAs($this->field);
        $res = $this->postJson("/api/v1/opname-sessions/{$session->id}/mark-complete")->assertOk();
        $this->assertNotNull($res->json('data.input_completed_at'));
        // Status tidak berubah, koreksi wave belum berlaku.
        $this->assertSame('IN_PROGRESS', $session->fresh()->status);
        $this->assertNull($session->items->first()->wave->fresh()->validated_by);

        // Idempoten: jejak hanya sekali.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/mark-complete")->assertOk();
        $this->assertSame(1, ApprovalHistory::where('subject_type', OpnameExpiredSession::class)
            ->where('subject_id', $session->id)
            ->where('action', 'input_complete')->count());

        // Hitungan diubah → penanda dicabut, harus ditandai ulang.
        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 6,
            'identified_via' => 'manual',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'LANJUT',
        ])->assertOk();
        $this->assertNull($session->fresh()->input_completed_at);
    }

    public function test_counter_cannot_approve_own_counting(): void
    {
        $session = $this->countedSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertForbidden();
        $this->assertSame('IN_PROGRESS', $session->fresh()->status);
        $this->assertNull($session->items->first()->wave->fresh()->validated_by);
    }

    public function test_approve_rejects_unfinished_session(): void
    {
        $session = $this->makeSession();

        // Sesi baru (OPEN): tidak bisa langsung disetujui.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertStatus(422);
        $this->assertSame('OPEN', $session->fresh()->status);
    }

    public function test_revise_returns_session_to_officer_then_direct_approve(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        foreach ($session->items as $si) {
            $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$si->id}", [
                'qty_fisik_crt' => 5,
                'identified_via' => 'scan',
                'condition' => 'FISIK_BAGUS',
                'disposition' => 'LANJUT',
            ])->assertOk();
        }

        // Approver menolak: alasan wajib.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/revise")->assertStatus(422);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/revise", [
            'reason' => 'Hitungan PCS tidak cocok dengan foto',
        ])->assertOk();
        $this->assertSame('REVISI', $session->fresh()->status);
        $this->assertSame('Hitungan PCS tidak cocok dengan foto', $session->fresh()->decision_note);

        // Selama revisi wave tetap terkunci dan belum tervalidasi.
        $this->assertNull($session->items->first()->wave->fresh()->validated_by);

        // Petugas memperbaiki: item pertama yang dihitung ulang mengembalikan
        // sesi ke IN_PROGRESS, lalu divalidasi langsung oleh approver.
        Sanctum::actingAs($this->field);
        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'qty_fisik_pcs' => 5,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'RETUR',
        ])->assertOk();
        $this->assertSame('IN_PROGRESS', $session->fresh()->status);

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();
        $this->assertSame('APPROVED', $session->fresh()->status);

        $actions = ApprovalHistory::where('subject_type', OpnameExpiredSession::class)->where('subject_id', $session->id)
            ->orderBy('id')->pluck('action')->all();
        $this->assertSame(['revise', 'approve'], $actions);
    }

    public function test_verify_does_not_reissue_batch_for_labelled_row(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 10,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'LANJUT',
        ])->assertOk();

        // Verifikasi ulang baris yang sama: tidak ada label ganda dan koreksi
        // tetap dihitung sekali di approval (dari hasil hitung TERAKHIR).
        $res = $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 7,
            'identified_via' => 'scan',
            'condition' => 'FISIK_BAGUS',
            'disposition' => 'LANJUT',
        ])->assertOk();

        $this->assertSame(0, $res->json('data.batches_issued'));
        $this->assertSame(1, Batch::whereNotNull('receiving_item_id')->count());
        $this->assertEquals(0, (float) OpnameExpiredWave::find($item->wave_id)->qty_koreksi_crt);
    }

    public function test_cancel_session_writes_nothing(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/cancel", ['notes' => 'Hujan'])->assertOk();

        $this->assertSame('CANCELLED', $session->fresh()->status);
        $this->assertSame(0, Batch::whereNotNull('receiving_item_id')->count());
        $this->assertSame('0.00', (string) $session->items->first()->wave->fresh()->qty_koreksi_crt);
    }

    public function test_cancelled_session_can_be_restarted_with_fresh_snapshot(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        $item = OpnameExpiredSessionItem::where('session_id', $session->id)
            ->whereHas('wave', fn ($q) => $q->where('kode_barang', 'B-SES-01'))
            ->firstOrFail();
        $this->assertEquals(10, (float) $item->qty_sistem_crt);
        $waveId = $item->wave_id;

        // Sesi yang terlanjur membekukan qty salah dibatalkan, bukan diedit.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/cancel", ['notes' => 'Salah hitung'])
            ->assertOk();
        $this->assertSame('CANCELLED', $session->fresh()->status);

        // Koreksi ledger + generate ulang setelah sesi dibatalkan.
        ReceivingItem::where('kode_barang', 'B-SES-01')->firstOrFail()->update(['actual_qty' => 12]);
        app(OpnameExpiredService::class)->generate();

        // Wave yang sama boleh dimasukkan ke sesi baru: CANCELLED bukan pengunci.
        Sanctum::actingAs($this->supervisor);
        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => [$waveId],
        ])->assertCreated();
        $restarted = OpnameExpiredSession::findOrFail($res->json('data.id'));
        $this->assertNotSame($session->id, $restarted->id);

        // Snapshot sesi baru memakai qty hasil koreksi, bukan snapshot lama.
        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$restarted->id}/start")->assertOk();

        $newItem = OpnameExpiredSessionItem::where('session_id', $restarted->id)
            ->where('wave_id', $waveId)
            ->firstOrFail();
        $this->assertEquals(12, (float) $newItem->qty_sistem_crt);
    }

    public function test_session_expands_one_wave_into_per_batch_items(): void
    {
        // Dua baris ledger satu kunci (barang+depo+expired) = satu wave,
        // dua batch = dua verifikasi; koreksi wave menjumlahkan selisihnya.
        $r1 = $this->receipt('B-SES-M', 10, '2027-02-01');
        $r2 = $this->receipt('B-SES-M', 6, '2027-02-01');
        Batch::issueForReceivingItem($r1);
        Batch::issueForReceivingItem($r2);
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('kode_barang', 'B-SES-M')->first();
        $this->assertSame(['B-SES-M'], [$wave->kode_barang]);
        $this->assertCount(2, $wave->batch_numbers ?? []);

        Sanctum::actingAs($this->supervisor);
        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'assigned_to' => $this->field->id,
            'wave_ids' => [$wave->id],
        ])->assertCreated();

        $session = OpnameExpiredSession::find($res->json('data.id'));
        $this->assertCount(2, $session->items);
        $this->assertSame(2, $session->items->map->batch_id->unique()->count());

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        foreach ($session->items as $i => $si) {
            $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$si->id}", [
                'qty_fisik_crt' => 10 - $i,
                'identified_via' => 'scan',
                'condition' => 'FISIK_BAGUS',
                'disposition' => 'LANJUT',
            ])->assertOk();
        }

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        // Selisih: (10-10) + (9-6) = +3.
        $this->assertEquals(3, (float) $wave->fresh()->qty_koreksi_crt);
    }

    public function test_approve_sends_approved_email(): void
    {
        Mail::fake();

        // Penerima email dibaca saat keputusan diambil.
        EmailRecipient::create([
            'document_type' => 'opname_expired',
            'trigger' => 'approved',
            'recipient_type' => 'email',
            'field' => 'TO',
            'email' => 'disetujui@example.com',
            'is_active' => true,
        ]);

        $session = $this->countedSession();

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        Mail::assertSent(OpnameExpiredNotification::class, function ($mail) {
            return $mail->hasTo('disetujui@example.com') && $mail->kind === 'approved';
        });
    }

    public function test_wave_locked_while_in_open_session(): void
    {
        $session = $this->makeSession();
        $waveIds = $session->items->pluck('wave_id')->all();

        Sanctum::actingAs($this->supervisor);
        $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')
            ->assertOk()
            ->assertJsonPath('data.data.0.has_open_session', true)
            ->assertJsonPath('data.data.1.has_open_session', true);

        $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertStatus(422);

        // Setelah sesi pertama disetujui, wave bebas ditugaskan lagi.
        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        foreach ($session->items as $si) {
            $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$si->id}", [
                'qty_fisik_crt' => 5,
                'identified_via' => 'scan',
                'disposition' => 'LANJUT',
            ])->assertOk();
        }
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        Sanctum::actingAs($this->supervisor);
        $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')
            ->assertOk()
            ->assertJsonPath('data.data.0.has_open_session', false)
            ->assertJsonPath('data.data.1.has_open_session', false);

        $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertCreated();
    }

    public function test_create_session_accepts_more_than_500_waves(): void
    {
        $now = now();
        $rows = [];

        for ($i = 1; $i <= 501; $i++) {
            $rows[] = [
                'week_start' => '2026-09-07',
                'week_end' => '2026-09-13',
                'kode_depo' => 'DPO',
                'nama_depo' => 'Depo Test',
                'kode_barang' => sprintf('B-LIMIT-%03d', $i),
                'nama_barang' => 'Produk Limit '.$i,
                'expired_date_ini' => '2027-02-01',
                'sisa_hari' => 100,
                'status_ini' => 'AMAN',
                'qty_ini_crt' => 1,
                'qty_ini_pcs' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        collect($rows)->chunk(100)->each(fn ($chunk) => OpnameExpiredWave::insert($chunk->all()));
        $waveIds = OpnameExpiredWave::where('week_start', '2026-09-07')->pluck('id')->all();

        Sanctum::actingAs($this->supervisor);
        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertCreated();

        $this->assertCount(501, $res->json('data.items'));
        $this->assertDatabaseCount('opname_expired_session_items', 501);
    }

    public function test_verify_requires_identification_method(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        // Tanpa identified_via = input qty tanpa scan/cari dulu → ditolak.
        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
        ])->assertStatus(422);
        $this->assertNull($item->fresh()->verified_at);
    }

    public function test_verify_allows_count_without_disposition(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        // Disposisi sudah bukan bagian alur hitung: hasil tanpa disposisi
        // diterima langsung — tindak lanjut fisik diurus terpisah di lapangan.
        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
        ])->assertOk();
        $this->assertNotNull($item->fresh()->verified_at);
        $this->assertNull($item->fresh()->disposition);

        // Disposisi di luar daftar tetap ditolak bila berusaha dikirim.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 6,
            'identified_via' => 'scan',
            'disposition' => 'DIBAKAR',
        ])->assertStatus(422);
    }

    public function test_tandai_habis_fisik_nol_tanpa_disposisi_dan_koreksi_berlaku_saat_approve(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        $item = $session->items()->first();
        // Tandai habis: exp produk kosong di lapangan — tanpa disposisi.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 0,
            'identified_via' => 'manual',
            'notes' => 'Batch tidak ada secara fisik',
        ])->assertOk();

        $item = $item->fresh();
        $this->assertNotNull($item->verified_at);
        $this->assertEquals(0, (float) $item->qty_fisik_crt);
        $this->assertNull($item->disposition);
        $this->assertSame($this->field->id, (int) $item->verified_by);

        // Baris kedua dulu agar sesi bisa dikirim.
        $item2 = $session->items()->whereKeyNot($item->id)->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item2->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
            'disposition' => 'LANJUT',
        ])->assertOk();

        // Habis dengan disposisi justru ditolak: tidak ada barang untuk ditindak.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 0,
            'identified_via' => 'manual',
            'disposition' => 'DISPOSAL',
        ])->assertStatus(422);

        // Proposisi: selisih = (0 − 10 habis) + (5 − 5) = −10 dijumlah
        // seluruh batch satu wave.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $wave = OpnameExpiredWave::find($item->wave_id);
        $this->assertEquals(-10, (float) $wave->qty_koreksi_crt);
    }

    public function test_verify_requires_session_started_first(): void
    {
        $session = $this->makeSession();
        $this->assertSame('OPEN', $session->status);

        // Alur baku: "Mulai Sesi" wajib dulu — input lapangan saat OPEN
        // ditolak, supaya langkah OPEN → IN_PROGRESS tidak bisa dilewati.
        Sanctum::actingAs($this->field);
        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
            'disposition' => 'LANJUT',
        ])->assertStatus(422);

        $this->assertNull($item->fresh()->verified_at);
        $this->assertSame('OPEN', $session->fresh()->status);

        // Setelah mulai → hitung boleh.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
            'disposition' => 'LANJUT',
        ])->assertOk();
        $this->assertNotNull($item->fresh()->verified_at);
    }

    public function test_only_assigned_officer_counts(): void
    {
        $session = $this->makeSession();

        // Supervisor (memiliki semua permission) bukan petugas yang
        // ditugaskan — penghitungan sesi ditolak.
        Sanctum::actingAs($this->supervisor);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertForbidden();
        $this->assertSame('OPEN', $session->fresh()->status);

        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
            'disposition' => 'LANJUT',
        ])->assertForbidden();

        // Petugas yang ditugaskan tetap bisa.
        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
    }

    public function test_show_includes_per_batch_expected_qty(): void
    {
        $r1 = $this->receipt('B-EXP-01', 10, '2027-02-01');
        $r2 = $this->receipt('B-EXP-02', 5, '2027-02-01');
        $b1 = Batch::issueForReceivingItem($r1);
        Batch::issueForReceivingItem($r2);
        app(OpnameExpiredService::class)->generate();

        Sanctum::actingAs($this->supervisor);
        $waveIds = OpnameExpiredWave::where('week_start', '2026-09-07')->pluck('id')->all();
        $sessionId = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->field);
        $res = $this->getJson("/api/v1/opname-sessions/{$sessionId}")->assertOk();

        $items = collect($res->json('data.items'));
        $this->assertSame([5.0, 10.0], $items->pluck('expected_crt')->map(fn ($v) => (float) $v)->sort()->values()->all());
        $this->assertSame($b1->batch_number, $items->firstWhere('expected_crt', 10.0)['batch']['batch_number']);

        // Konteks penerimaan per baris: petugas (yang juga penerima barang)
        // menganalisa apakah selisih sudah terjadi sejak terima.
        $first = $items->first();
        $this->assertSame('2026-09-09', $first['tanggal_penerimaan']);
        $this->assertSame('FISIK_BAGUS', $first['condition_terima']);
        $this->assertSame(0.0, (float) $first['selisih_terima']);

        // Kolom eksplisit untuk export sesi: batch, barcode, tanggal.
        $row = $items->firstWhere('expected_crt', 10.0);
        $this->assertSame($b1->batch_number, $row['batch_number']);
        $this->assertSame($b1->barcode_label, $row['barcode_label']);

        // Sisa umur simpan per batch: umur saat terima (expired − terima)
        // dan sisa hari hidup saat ini — diambil dari baris B-EXP-01
        // (expired 2027-02-01).
        $row = $items->firstWhere('expected_crt', 10.0);
        $this->assertSame(
            (int) Carbon::parse('2026-09-09')->startOfDay()->diffInDays(
                Carbon::parse('2027-02-01')->startOfDay(),
            ),
            $row['umur_simpan_hari'],
        );
        $this->assertSame(
            (int) Carbon::today()->startOfDay()->diffInDays(
                Carbon::parse('2027-02-01')->startOfDay(),
            ),
            $row['sisa_hari'],
        );

        // Penanda barang baru: terima 2026-09-09 berada di minggu sesi
        // (2026-09-07 s/d 2026-09-13) → semua baris ditandai.
        $items->each(
            fn ($it) => $this->assertTrue(
                $it['diterima_minggu_ini'],
                "item {$it['id']}",
            ),
        );

        // Barang bawaan minggu sebelumnya (terima di luar rentang) —
        // tanpa penanda.
        $b1->receivingItem->update(['tanggal_penerimaan' => '2026-08-20']);
        $items = collect($this->getJson("/api/v1/opname-sessions/{$sessionId}")
            ->assertOk()
            ->json('data.items'));
        $this->assertFalse($items->firstWhere('expected_crt', 10.0)['diterima_minggu_ini']);
        $this->assertTrue($items->firstWhere('expected_crt', 5.0)['diterima_minggu_ini']);
    }

    public function test_show_mengisi_batch_dan_tanggal_untuk_stok_bawaan_tanpa_ledger_minggu_ini(): void
    {
        // Stok bawaan minggu lalu tidak punya baris ledger di minggu sesi.
        // Export sesi tetap harus menampilkan nomor batch (dari wave) dan
        // tanggal terima asal — bukan kolom kosong tanpa penjelasan.
        $r = $this->receipt('B-CAR-01', 10, '2027-02-01');
        $batch = Batch::issueForReceivingItem($r);

        app(OpnameExpiredService::class)->generate();

        $this->travelTo('2026-09-16 10:00:00');
        app(OpnameExpiredService::class)->generate();

        $wave = OpnameExpiredWave::where('week_start', '2026-09-14')
            ->where('kode_barang', 'B-CAR-01')
            ->firstOrFail();

        Sanctum::actingAs($this->supervisor);
        $sessionId = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-14',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => [$wave->id],
        ])->assertCreated()->json('data.id');

        $item = collect($this->getJson("/api/v1/opname-sessions/{$sessionId}")
            ->assertOk()
            ->json('data.items'))->first();

        $this->assertNull($item['batch']);
        $this->assertSame($batch->batch_number, $item['batch_number']);
        $this->assertSame($batch->barcode_label, $item['barcode_label']);
        $this->assertSame('2026-09-09', $item['tanggal_penerimaan']);
    }

    public function test_verify_problem_condition_requires_photo(): void
    {
        Storage::fake('public');
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        $item = $session->items()->first();

        // QTY_KURANG tanpa foto → ditolak (sejajar validasi penerimaan).
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'condition' => 'QTY_KURANG',
            'identified_via' => 'scan',
            'disposition' => 'LANJUT',
        ])->assertStatus(422);

        // Dengan foto → lolos.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'condition' => 'QTY_KURANG',
            'identified_via' => 'scan',
            'disposition' => 'LANJUT',
            'photo' => UploadedFile::fake()->image('rusak.jpg'),
        ])->assertOk();
        $this->assertNotNull($item->fresh()->photo);
    }

    public function test_add_waves_to_open_session(): void
    {
        $session = $this->makeSession();
        $this->assertCount(2, $session->items);

        // Wave baru muncul belakangan (generate susulan).
        $this->receipt('B-SES-ADD', 7, '2027-04-01');
        app(OpnameExpiredService::class)->generate();
        $newWave = OpnameExpiredWave::where('kode_barang', 'B-SES-ADD')->first();
        $this->assertNotNull($newWave);

        Sanctum::actingAs($this->supervisor);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/waves", [
            'wave_ids' => [$newWave->id],
        ])->assertOk();

        $this->assertCount(3, $session->fresh()->items);

        // Wave milik sesi ini tak bisa ditambah dua kali.
        $this->postJson("/api/v1/opname-sessions/{$session->id}/waves", [
            'wave_ids' => [$newWave->id],
        ])->assertStatus(422);
    }

    public function test_creator_can_reassign_officer_of_open_session(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->supervisor);
        $this->putJson("/api/v1/opname-sessions/{$session->id}/assign", [
            'assigned_to' => $this->approver->id,
        ])->assertOk();
        $this->assertSame($this->approver->id, $session->fresh()->assigned_to);

        // Petugas baru memang mampu mengerjakan; petugas lama sudah tidak.
        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
    }

    public function test_reassign_rejects_officer_of_other_depot(): void
    {
        $session = $this->makeSession();
        $other = User::create([
            'email' => 'opname-other-depo@test.com',
            'password' => 'password',
            'full_name' => 'Petugas Depo Lain',
            'kode_depo' => 'LNY',
            'nama_depo' => 'Depo Lain',
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->supervisor);
        $this->putJson("/api/v1/opname-sessions/{$session->id}/assign", [
            'assigned_to' => $other->id,
        ])->assertStatus(422);
    }

    public function test_start_freezes_qty_system_snapshot_against_mid_session_receiving(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        $item = OpnameExpiredSessionItem::where('session_id', $session->id)
            ->whereHas('wave', fn ($q) => $q->where('kode_barang', 'B-SES-01'))
            ->firstOrFail();

        $this->assertEquals(10, (float) $item->qty_sistem_crt);

        // Stok baru masuk setelah sesi dimulai. Generate ulang mengubah qty
        // wave, tetapi acuan sesi harus tetap snapshot 10.
        $this->travelTo('2026-09-09 11:00:00');
        $this->receipt('B-SES-01', 7, '2027-02-01');
        app(OpnameExpiredService::class)->generate();

        $res = $this->getJson("/api/v1/opname-sessions/{$session->id}")->assertOk();
        $payload = collect($res->json('data.items'))->firstWhere('id', $item->id);

        $this->assertNotNull($payload);
        $this->assertEquals(10, (float) $payload['expected_crt']);
        $this->assertTrue((bool) $payload['snapshot_frozen']);
    }

    public function test_session_history_and_search_are_available_to_auditors(): void
    {
        $session = $this->countedSession();

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();
        $history = $this->getJson("/api/v1/opname-sessions/{$session->id}/history")->assertOk();
        $this->assertNotEmpty($history->json('data'));
        $this->assertSame('approve', $history->json('data.0.action'));

        // Pencarian daftar mencakup nama petugas yang ditugaskan.
        Sanctum::actingAs($this->supervisor);
        $search = $this->getJson('/api/v1/opname-sessions?search=Petugas')->assertOk();
        $ids = collect($search->json('data.data'))->pluck('id')->all();
        $this->assertContains($session->id, $ids);
    }

    public function test_index_active_only_menyaring_status_penumpuk(): void
    {
        Sanctum::actingAs($this->supervisor);

        $approvable = $this->makeSession();
        $approvable->update(['status' => 'APPROVED']);

        $cancelled = $this->makeSession();
        $cancelled->update(['status' => 'CANCELLED']);
        $this->assertSame($cancelled->status, 'CANCELLED');

        $fetch = function (?string $params = null) use (&$fetch): array {
            $res = $this->getJson("/api/v1/opname-sessions?per_page=100{$params}")->assertOk();

            return collect($res->json('data.data'))->pluck('id')->all();
        };

        // Tanpa filter: semua sesi dikembalikan.
        $all = $fetch();
        $this->assertContains($approvable->id, $all);
        $this->assertContains($cancelled->id, $all);

        // Dengan active_only=1: sesi APPROVED/CANCELLED tak ikut muncul.
        $active = $fetch('&active_only=1');
        $this->assertNotContains($approvable->id, $active);
        $this->assertNotContains($cancelled->id, $active);
    }

    public function test_receiving_item_addition_is_blocked_while_depot_session_is_open(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();

        $this->postJson('/api/v1/receiving-items', [
            'kode_barang' => 'B-BLOCK-01',
            'nama_barang' => 'Produk Diblokir',
            'qty_crt' => 1,
            'qty_pcs' => 1,
            'expired_date' => '2027-05-01',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('receiving_items', ['kode_barang' => 'B-BLOCK-01']);

        // Perubahan saldo dan hapus baris juga mengubah stok: ditolak.
        $manual = ReceivingItem::where('kode_barang', 'B-SES-01')->firstOrFail();
        $this->putJson("/api/v1/receiving-items/{$manual->id}", ['qty_crt' => 99])->assertStatus(422);
        $this->deleteJson("/api/v1/receiving-items/{$manual->id}")->assertStatus(422);

        // Koreksi cakupan baseline juga ditolak: snapshot sesi sudah beku,
        // jadi koreksi harus setelah sesi selesai/dibatalkan.
        $this->putJson("/api/v1/receiving-items/{$manual->id}", ['baseline_covered' => true])->assertStatus(422);

        // Koreksi non-stok (catatan) tetap boleh di tengah sesi.
        $this->putJson("/api/v1/receiving-items/{$manual->id}", ['notes' => 'catatan lapangan'])->assertOk();
    }

    public function test_approved_corrections_create_ledger_and_next_session_uses_adjusted_quantity(): void
    {
        $session = $this->countedSession();
        $waveIds = $session->items->pluck('wave_id')->all();

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $this->assertDatabaseCount('opname_expired_adjustments', 2);

        $adjustment = OpnameExpiredAdjustment::where('session_id', $session->id)
            ->where('qty_crt', '!=', 0)
            ->firstOrFail();
        $this->assertSame($this->approver->id, (int) $adjustment->approved_by);
        $this->assertSame(10.0, (float) $adjustment->expected_crt);
        $this->assertSame(5.0, (float) $adjustment->physical_crt);
        $this->assertSame(-5.0, (float) $adjustment->qty_crt);
        $this->assertNotNull($adjustment->approved_at);

        // Sesi baru pada wave yang sama WAJIB membandingkan fisik dengan qty
        // yang sudah dikoreksi (5), bukan qty ledger asli (10).
        Sanctum::actingAs($this->supervisor);
        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => $waveIds,
        ])->assertCreated();

        $next = OpnameExpiredSession::find($res->json('data.id'));

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$next->id}/start")->assertOk();

        $nextFirst = $next->items()->where('wave_id', $adjustment->wave_id)->firstOrFail();
        $this->assertEquals(5, (float) $nextFirst->qty_sistem_crt);
    }

    public function test_approved_retur_disposition_quarantines_batch(): void
    {
        $session = $this->countedSession();
        $session->load('items.batch');

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $batches = $session->items->map->batch->filter()->unique('id');
        $this->assertCount(2, $batches);

        foreach ($batches as $batch) {
            $batch->refresh();
            $this->assertSame(Batch::STATUS_QUARANTINED, $batch->status);
            $this->assertSame($session->id, (int) $batch->quarantine_session_id);
            $this->assertSame($this->approver->id, (int) $batch->quarantined_by);
            $this->assertNotNull($batch->quarantined_at);
            $this->assertStringContainsString('RETUR', (string) $batch->quarantine_reason);
        }

        // Label terbit saat verifikasi lapangan; jejak lot di wave terisi
        // pada Generate berikutnya (sama seperti alur produksi).
        app(OpnameExpiredService::class)->generate();

        // Monitoring ikut menandai karantina (satu query untuk semua lot),
        // supaya panel detail tidak perlu menebak dari teks rekomendasi.
        $index = $this->getJson('/api/v1/opname-expired?week_start=2026-09-07')->assertOk();
        $flagged = collect($index->json('data.data'))
            ->filter(fn (array $row): bool => (bool) ($row['is_quarantined'] ?? false));

        $this->assertCount(2, $flagged);
        $this->assertSame(
            $batches->pluck('batch_number')->values()->all(),
            $flagged->flatMap(fn (array $row): array => $row['quarantined_batches'] ?? [])->values()->all(),
        );
    }

    public function test_approval_is_idempotent_for_adjustment_ledger(): void
    {
        $session = $this->countedSession();

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertOk();

        $this->assertDatabaseCount('opname_expired_adjustments', 2);
        $waveId = OpnameExpiredAdjustment::where('session_id', $session->id)
            ->where('qty_crt', '!=', 0)
            ->value('wave_id');

        // Status APPROVED menolak approval kedua, sehingga ledger tidak bisa
        // bertambah meski endpoint dipanggil ulang (double-submit).
        $this->postJson("/api/v1/opname-sessions/{$session->id}/approve")->assertStatus(422);
        $this->assertDatabaseCount('opname_expired_adjustments', 2);
        $this->assertEquals(-5, (float) OpnameExpiredWave::findOrFail($waveId)->qty_koreksi_crt);
    }

    public function test_index_returns_progress_counts_without_expanding_items(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        $first = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$first->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
        ])->assertOk();

        Sanctum::actingAs($this->supervisor);
        $res = $this->getJson('/api/v1/opname-sessions')->assertOk();
        $row = collect($res->json('data.data'))->firstWhere('id', $session->id);

        $this->assertSame(2, $row['items_count']);
        $this->assertSame(1, $row['verified_count']);
        // Daftar tidak boleh membawa item/wave/batch — dulu payload ini
        // berisi ribuan baris yang dibuang web & mobile.
        $this->assertArrayNotHasKey('items', $row);
    }

    public function test_action_responses_carry_state_without_item_payload(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $res = $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        $this->assertSame('IN_PROGRESS', $res->json('data.status'));
        $this->assertArrayNotHasKey('items', $res->json('data'));
    }

    public function test_show_omits_unused_verifier_relation(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $res = $this->getJson("/api/v1/opname-sessions/{$session->id}")->assertOk();
        $item = $res->json('data.items.0');

        $this->assertArrayNotHasKey('verifier', $item);
        $this->assertArrayHasKey('wave', $item);
        $this->assertArrayHasKey('batch', $item);
    }

    public function test_show_resolves_tanggal_penerimaan_from_receiving_without_lazy_load(): void
    {
        $rencana = RencanaKirim::create([
            'po_transporter' => 'SJ-REC-FALLBACK',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'status' => 'COMPLETED',
            'created_by' => $this->supervisor->id,
        ]);
        $receiving = Receiving::create([
            'rencana_kirim_id' => $rencana->id,
            'status' => 'COMPLETED',
            'actual_arrival_time' => '2026-09-01 08:00:00',
        ]);
        $row = $this->receipt('B-REC-FALLBACK', 4, '2027-02-01');
        $row->update(['receiving_id' => $receiving->id, 'tanggal_penerimaan' => null]);
        Batch::issueForReceivingItem($row);
        app(OpnameExpiredService::class)->generate();

        Sanctum::actingAs($this->supervisor);
        $wave = OpnameExpiredWave::where('kode_barang', 'B-REC-FALLBACK')->firstOrFail();
        $sessionId = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'assigned_to' => $this->field->id,
            'wave_ids' => [$wave->id],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->field);
        $items = collect($this->getJson("/api/v1/opname-sessions/{$sessionId}")
            ->assertOk()->json('data.items'));

        // Accessor jatuh ke receiving; eager-load mencegah satu query per
        // baris (dan LazyLoadingViolationException di mode dev/test).
        $this->assertSame('2026-09-01', $items->first()['tanggal_penerimaan']);
    }

    public function test_verify_response_item_matches_detail_shape_and_carries_session_state(): void
    {
        $receipt = $this->receipt('B-VERIFY-SHAPE', 10, '2027-02-01');
        $batch = Batch::issueForReceivingItem($receipt);
        app(OpnameExpiredService::class)->generate();

        Sanctum::actingAs($this->supervisor);
        $wave = OpnameExpiredWave::where('kode_barang', 'B-VERIFY-SHAPE')->firstOrFail();
        $sessionId = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'assigned_to' => $this->field->id,
            'wave_ids' => [$wave->id],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$sessionId}/start")->assertOk();
        $itemId = OpnameExpiredSessionItem::where('session_id', $sessionId)->firstOrFail()->id;
        $res = $this->postJson("/api/v1/opname-sessions/{$sessionId}/items/{$itemId}", [
            'qty_fisik_crt' => 8,
            'identified_via' => 'scan',
        ])->assertOk();

        $item = $res->json('data.item');
        // Mobile patches baris ini tanpa memuat ulang detail — semua field
        // tampilan harus ada, bukan hanya wave seperti sebelumnya.
        $this->assertSame($batch->batch_number, $item['batch']['batch_number']);
        $this->assertEquals(10, (float) $item['expected_crt']);
        $this->assertSame('2026-09-09', $item['tanggal_penerimaan']);
        $this->assertArrayHasKey('qty_fisik_crt', $item);
        $this->assertSame('IN_PROGRESS', $res->json('data.session.status'));
    }

    public function test_verify_after_revision_returns_updated_session_status(): void
    {
        $session = $this->countedSession();

        Sanctum::actingAs($this->approver);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/revise", [
            'reason' => 'Perbaiki hitungan fisik',
        ])->assertOk();

        Sanctum::actingAs($this->field);
        $item = $session->items()->first();
        $res = $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 4,
            'identified_via' => 'manual',
        ])->assertOk();

        // Status di response dipakai mobile untuk mengganti hint REVISI.
        $this->assertSame('IN_PROGRESS', $res->json('data.session.status'));
    }

    public function test_progress_endpoint_tracks_items_counted_from_mobile(): void
    {
        $session = $this->makeSession();

        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/start")->assertOk();
        $item = $session->items()->first();
        $this->postJson("/api/v1/opname-sessions/{$session->id}/items/{$item->id}", [
            'qty_fisik_crt' => 5,
            'identified_via' => 'scan',
        ])->assertOk();

        Sanctum::actingAs($this->supervisor);
        $res = $this->getJson('/api/v1/opname-expired/progress?week_start=2026-09-07')->assertOk();
        $depot = collect($res->json('data.depots'))->firstWhere('kode_depo', 'DPO');

        // Dashboard bergerak setelah input mobile, tanpa menunggu approval web.
        $this->assertSame(2, $depot['item_total']);
        $this->assertSame(1, $depot['item_counted']);
        $this->assertSame(50, $depot['item_pct']);
        $this->assertSame(2, $res->json('data.item_total'));
        $this->assertSame(1, $res->json('data.item_counted'));
        $this->assertSame(50, $res->json('data.item_pct'));
    }

    public function test_progress_ignores_items_from_cancelled_sessions(): void
    {
        $session = $this->countedSession();

        Sanctum::actingAs($this->supervisor);
        $this->postJson("/api/v1/opname-sessions/{$session->id}/cancel", [
            'notes' => 'Salah pilih wave',
        ])->assertOk();

        $res = $this->getJson('/api/v1/opname-expired/progress?week_start=2026-09-07')->assertOk();
        $depot = collect($res->json('data.depots'))->firstWhere('kode_depo', 'DPO');

        // Baris sesi batal tetap tersimpan untuk audit, tapi tidak boleh
        // menahan target/progres depo di dashboard.
        $this->assertSame(0, $depot['item_total']);
        $this->assertSame(0, $depot['item_counted']);
        $this->assertSame(0, $res->json('data.item_total'));
        $this->assertSame(0, $res->json('data.item_counted'));
    }

    public function test_progress_follows_active_recount_session_not_approved_history(): void
    {
        // Sesi Senin sudah APPROVED. Petugas membuat sesi baru untuk menghitung
        // ulang qty wave yang sama — dashboard harus mengikuti sesi recount
        // yang berjalan, bukan menjumlahkan sesi lama + sesi baru.
        $approved = $this->makeSession();
        $approved->update(['status' => OpnameExpiredSession::STATUS_APPROVED]);
        OpnameExpiredSessionItem::where('session_id', $approved->id)->update([
            'qty_fisik_crt' => 5,
            'qty_fisik_pcs' => 5,
            'verified_at' => now(),
            'verified_by' => $this->field->id,
        ]);

        Sanctum::actingAs($this->supervisor);
        $res = $this->postJson('/api/v1/opname-sessions', [
            'week_start' => '2026-09-07',
            'kode_depo' => 'DPO',
            'nama_depo' => 'Depo Test',
            'assigned_to' => $this->field->id,
            'wave_ids' => OpnameExpiredWave::where('week_start', '2026-09-07')->pluck('id')->all(),
        ])->assertCreated();

        $recountId = $res->json('data.id');
        Sanctum::actingAs($this->field);
        $this->postJson("/api/v1/opname-sessions/{$recountId}/start")->assertOk();
        $item = OpnameExpiredSessionItem::where('session_id', $recountId)->firstOrFail();
        $this->postJson("/api/v1/opname-sessions/{$recountId}/items/{$item->id}", [
            'qty_fisik_crt' => 4,
            'identified_via' => 'scan',
        ])->assertOk();

        Sanctum::actingAs($this->supervisor);
        $progress = $this->getJson('/api/v1/opname-expired/progress?week_start=2026-09-07')->assertOk();
        $depot = collect($progress->json('data.depots'))->firstWhere('kode_depo', 'DPO');

        // Hanya sesi recount: 2 baris, 1 terhitung — bukan 4/3 hasil
        // menjumlahkan sesi APPROVED + sesi recount.
        $this->assertSame(2, $depot['item_total']);
        $this->assertSame(1, $depot['item_counted']);
        $this->assertSame(2, $progress->json('data.item_total'));
        $this->assertSame(1, $progress->json('data.item_counted'));
    }

    public function test_index_filters_multiple_statuses_for_mobile_history(): void
    {
        $approved = $this->makeSession();
        $approved->update(['status' => OpnameExpiredSession::STATUS_APPROVED]);
        $cancelled = $this->makeSession();
        $cancelled->update(['status' => OpnameExpiredSession::STATUS_CANCELLED]);
        $open = $this->makeSession();

        Sanctum::actingAs($this->supervisor);
        $res = $this->getJson('/api/v1/opname-sessions?statuses[]=APPROVED&statuses[]=CANCELLED')
            ->assertOk();
        $ids = collect($res->json('data.data'))->pluck('id')->all();

        $this->assertContains($approved->id, $ids);
        $this->assertContains($cancelled->id, $ids);
        $this->assertNotContains($open->id, $ids);
    }
}
