<?php

namespace Tests\Feature;

use App\Mail\CriticalStockNotification;
use App\Models\EmailNotificationLog;
use App\Models\EmailRecipient;
use App\Models\OpnameExpiredWave;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Reminder\CriticalStockReminderService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CriticalStockReminderTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $overrides */
    private function wave(string $kodeDepo, string $kodeBarang, string $status = 'KRITIS', array $overrides = []): OpnameExpiredWave
    {
        return OpnameExpiredWave::create(array_merge([
            'week_start' => '2026-12-07',
            'week_end' => '2026-12-13',
            'kode_depo' => $kodeDepo,
            'nama_depo' => 'Depo '.$kodeDepo,
            'kode_barang' => $kodeBarang,
            'nama_barang' => 'Produk '.$kodeBarang,
            'sumber_material' => 'PT Test',
            'expired_date_ini' => '2026-12-12',
            'sisa_hari' => 3,
            'status_ini' => $status,
            'qty_ini_crt' => 10,
            'qty_ini_pcs' => 100,
            'rekomendasi' => 'SEGERA kirim/retur',
        ], $overrides));
    }

    /** @param list<string> $permissions */
    private function userWith(string $kodeDepo, array $permissions): User
    {
        $role = Role::firstOrCreate(
            ['slug' => 'critical-'.md5($kodeDepo.implode(',', $permissions))],
            ['name' => 'Critical Role'],
        );

        foreach ($permissions as $slug) {
            $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }

        $user = User::create([
            'email' => 'critical-'.uniqid().'@example.com',
            'password' => 'password',
            'full_name' => 'Critical User',
            'kode_depo' => $kodeDepo,
            'nama_depo' => 'Depo '.$kodeDepo,
            'level' => 'staff_logistic',
            'status' => 'active',
        ]);
        $role->users()->attach($user->id);

        return $user->fresh();
    }

    public function test_endpoint_hanya_mengembalikan_produk_kritis_dalam_scope_depo(): void
    {
        Sanctum::actingAs($this->userWith('DPT-A', ['opname.session.view']));

        $this->wave('DPT-A', 'KRITIS-1');
        $this->wave('DPT-A', 'KRITIS-2', 'KRITIS', ['qty_ini_crt' => 5, 'qty_ini_pcs' => 50]);
        $this->wave('DPT-A', 'EXPIRED-1', 'EXPIRED');
        $this->wave('DPT-A', 'AMAN-1', 'AMAN');
        $this->wave('DPT-A', 'KOSONG', 'KRITIS', ['qty_ini_crt' => 0, 'qty_ini_pcs' => 0]);
        $this->wave('DPT-A', 'MINGGU-LALU', 'KRITIS', ['week_start' => '2026-11-30', 'week_end' => '2026-12-06']);
        $this->wave('DPT-B', 'DEPO-LAIN');

        $res = $this->getJson('/api/v1/reminders/critical-stock')->assertOk();

        $this->assertSame('2026-12-07', $res->json('data.week_start'));
        $this->assertSame(2, $res->json('data.total'));
        $this->assertSame(1, $res->json('data.depot_count'));
        $this->assertCount(2, $res->json('data.items'));
        $this->assertEqualsCanonicalizing(
            ['KRITIS-1', 'KRITIS-2'],
            collect($res->json('data.items'))->pluck('kode_barang')->all(),
        );
        $this->assertSame('DPT-A', $res->json('data.items.0.kode_depo'));
    }

    public function test_endpoint_menolak_user_tanpa_akses_opname(): void
    {
        Sanctum::actingAs($this->userWith('DPT-A', ['gate.view']));

        $this->getJson('/api/v1/reminders/critical-stock')->assertForbidden();
    }

    public function test_command_mengirim_satu_email_per_depo_dan_mengabaikan_non_kritis(): void
    {
        Mail::fake();

        EmailRecipient::create([
            'document_type' => 'opname_expired',
            'trigger' => 'critical_reminder',
            'kode_depo' => null,
            'field' => 'TO',
            'recipient_type' => 'email',
            'email' => 'ops@critical.test',
            'label' => 'Ops pengingat kritis',
            'is_active' => true,
        ]);

        $this->wave('DPT-A', 'A-KRITIS');
        $this->wave('DPT-A', 'A-EXPIRED', 'EXPIRED');
        $this->wave('DPT-B', 'B-KRITIS', 'KRITIS', ['qty_ini_crt' => 4, 'qty_ini_pcs' => 40]);

        $this->artisan('reminders:send-critical-stock')->assertSuccessful();

        Mail::assertSent(CriticalStockNotification::class, 2);

        Mail::assertSent(CriticalStockNotification::class, function (CriticalStockNotification $mail): bool {
            return $mail->hasTo('ops@critical.test')
                && $mail->depot['kode_depo'] === 'DPT-A'
                && $mail->depot['total'] === 1
                && str_contains($mail->envelope()->subject, '1 produk kritis · Depo DPT-A')
                && str_contains($mail->envelope()->subject, '07/12/2026 s/d 13/12/2026');
        });

        $html = (string) Mail::sent(CriticalStockNotification::class)->first()->render();
        $this->assertStringContainsString('Pengingat Produk Kritis', $html);
        $this->assertStringContainsString('background-color: #7c2d12', $html);
        $this->assertStringContainsString('h1 style="margin: 0; font-size: 20px; color: #ffffff;"', $html);
        $this->assertStringContainsString('A-KRITIS', $html);
        $this->assertStringNotContainsString('A-EXPIRED', $html);
        $this->assertStringContainsString('07/12/2026 s/d 13/12/2026', $html);
        $this->assertStringContainsString('12/12/2026', $html);
        $this->assertStringNotContainsString('2026-12-12', $html);
        $this->assertStringContainsString('Mohon menjadi perhatian dan action plan Bapak/Ibu Leader.', $html);
        $this->assertStringContainsString('Email dikirim otomatis — harap tidak membalas email ini.', $html);

        $this->assertSame(2, EmailNotificationLog::where('document_type', 'opname_expired')
            ->where('trigger', 'critical_reminder')
            ->where('status', EmailNotificationLog::STATUS_SENT)
            ->count());
    }

    public function test_command_tetap_mengirim_email_untuk_baris_tanpa_kode_depo(): void
    {
        Mail::fake();

        EmailRecipient::create([
            'document_type' => 'opname_expired',
            'trigger' => 'critical_reminder',
            'kode_depo' => null,
            'field' => 'TO',
            'recipient_type' => 'email',
            'email' => 'ops@critical.test',
            'is_active' => true,
        ]);

        $this->wave('', 'TANPA-DEPO', 'KRITIS', ['kode_depo' => null, 'nama_depo' => null]);

        $this->artisan('reminders:send-critical-stock')->assertSuccessful();

        Mail::assertSent(CriticalStockNotification::class, function (CriticalStockNotification $mail): bool {
            return $mail->depot['kode_depo'] === 'GENERAL'
                && $mail->depot['total'] === 1
                && $mail->depot['rows'][0]['kode_depo'] === 'GENERAL';
        });
    }

    public function test_command_tidak_mengirim_email_bila_tidak_ada_produk_kritis(): void
    {
        Mail::fake();
        EmailRecipient::create([
            'document_type' => 'opname_expired',
            'trigger' => 'critical_reminder',
            'kode_depo' => null,
            'field' => 'TO',
            'recipient_type' => 'email',
            'email' => 'ops@critical.test',
            'is_active' => true,
        ]);
        $this->wave('DPT-A', 'AMAN-1', 'AMAN');

        $this->artisan('reminders:send-critical-stock')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_depot_summary_memisahkan_produk_unik_dari_baris_dan_menghitung_total_pcs(): void
    {
        $this->wave('DPT-A', 'DUP', 'KRITIS', ['expired_date_ini' => '2026-12-10', 'qty_ini_crt' => 10, 'qty_ini_pcs' => 100]);
        $this->wave('DPT-A', 'DUP', 'KRITIS', ['expired_date_ini' => '2026-12-20', 'qty_ini_crt' => 5, 'qty_ini_pcs' => 50]);
        $this->wave('DPT-A', 'LAIN', 'KRITIS', ['qty_ini_crt' => 2, 'qty_ini_pcs' => 20]);

        $depot = app(CriticalStockReminderService::class)->depotSummary('2026-12-07', 'DPT-A');

        $this->assertSame(3, $depot['total']);
        $this->assertSame(2, $depot['unique_products']);
        $this->assertSame(17.0, $depot['total_qty_crt']);
        $this->assertSame(170.0, $depot['total_qty_pcs']);
        $this->assertSame('2026-12-13', $depot['week_end']);
    }

    public function test_service_menghitung_stok_efektif_setelah_koreksi(): void
    {
        $wave = $this->wave('DPT-A', 'KOREKSI', 'KRITIS', [
            'qty_ini_crt' => 10,
            'qty_koreksi_crt' => -4,
            'qty_ini_pcs' => 100,
            'qty_koreksi_pcs' => -25,
        ]);

        $summary = app(CriticalStockReminderService::class)->summary();

        $this->assertSame(1, $summary['total']);
        $this->assertSame(6.0, $summary['total_qty_crt']);
        $this->assertSame($wave->id, $summary['items'][0]['id']);
        $this->assertSame(6.0, $summary['items'][0]['qty_crt']);
        $this->assertSame(75.0, $summary['items'][0]['qty_pcs']);
    }

    public function test_jadwal_pengingat_kritis_jalan_pukul_tujuh_wib_apa_pun_timezone_server(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'reminders:send-critical-stock'));

        $this->assertNotNull($event, 'Jadwal reminders:send-critical-stock tidak terdaftar.');
        $this->assertSame('0 7 * * *', $event->expression);
        $this->assertSame('Asia/Jakarta', $event->timezone);
    }
}
