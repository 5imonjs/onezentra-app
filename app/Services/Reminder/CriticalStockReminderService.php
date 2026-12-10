<?php

namespace App\Services\Reminder;

use App\Models\OpnameExpiredWave;
use App\Models\User;
use App\Services\OpnameExpiredService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Sumber data tunggal untuk pengingat produk berstatus KRITIS.
 *
 * Dipakai endpoint popup mobile (`/reminders/critical-stock`) dan command
 * email otomatis (`reminders:send-critical-stock`) supaya produk yang
 * diingatkan di dua kanal tidak pernah berbeda.
 */
class CriticalStockReminderService
{
    public const STATUS_KRITIS = 'KRITIS';

    /**
     * Stok efektif = qty awal + koreksi. Produk tanpa stok tidak perlu
     * diingatkan karena tidak ada barang yang bisa dikirim/diretur.
     */
    private const STOCK_POSITIVE = '(COALESCE(opname_expired_waves.qty_ini_crt, 0) '
        .'+ COALESCE(opname_expired_waves.qty_koreksi_crt, 0) '
        .'+ COALESCE(opname_expired_waves.qty_ini_pcs, 0) '
        .'+ COALESCE(opname_expired_waves.qty_koreksi_pcs, 0)) > 0';

    /**
     * Query dasar baris KRITIS dengan filter depot milik user.
     */
    public function query(?User $user = null, ?string $kodeDepo = null): Builder
    {
        $query = OpnameExpiredWave::query()
            ->where('status_ini', self::STATUS_KRITIS)
            ->whereRaw(self::STOCK_POSITIVE);

        if ($user?->isDepotScoped()) {
            $user->applyDepotFilter($query, 'kode_depo');
        }

        if (filled($kodeDepo)) {
            $query = $this->whereDepot($query, (string) $kodeDepo);
        }

        return $query;
    }

    /**
     * Baris lama dapat menyimpan depo kosong (null) yang ditampilkan sebagai
     * GENERAL, jadi filter kode itu harus memakai `whereNull`, bukan `where`.
     */
    private function whereDepot(Builder $query, string $kodeDepo): Builder
    {
        return $kodeDepo === OpnameExpiredService::DEPO_GENERAL
            ? $query->whereNull('kode_depo')
            : $query->where('kode_depo', $kodeDepo);
    }

    /**
     * Minggu monitoring terbaru yang punya baris KRITIS.
     */
    public function latestWeekStart(?User $user = null, ?string $kodeDepo = null): ?string
    {
        $latest = $this->query($user, $kodeDepo)->max('week_start');

        return $latest ? substr((string) $latest, 0, 10) : null;
    }

    /**
     * Ringkasan untuk popup mobile. Hanya beberapa baris pertama yang
     * dikirim agar payload tetap ringan; `total` tetap jumlah sebenarnya.
     *
     * @return array{
     *     week_start: ?string,
     *     total: int,
     *     depot_count: int,
     *     total_qty_crt: float,
     *     items: list<array<string, mixed>>
     * }
     */
    public function summary(?User $user = null, ?string $kodeDepo = null, int $limit = 50): array
    {
        $weekStart = $this->latestWeekStart($user, $kodeDepo);

        if ($weekStart === null) {
            return $this->emptySummary();
        }

        $base = $this->query($user, $kodeDepo)->where('week_start', $weekStart);

        $total = (clone $base)->count();
        $depotCount = (clone $base)->distinct()->count('kode_depo');
        $qty = (clone $base)->selectRaw(
            'COALESCE(SUM(COALESCE(qty_ini_crt, 0) + COALESCE(qty_koreksi_crt, 0)), 0) as total_crt'
        )->first();

        $rows = $base
            ->orderBy('sisa_hari')
            ->orderBy('expired_date_ini')
            ->orderBy('kode_depo')
            ->orderBy('kode_barang')
            ->limit(max(1, $limit))
            ->get();

        return [
            'week_start' => $weekStart,
            'total' => $total,
            'depot_count' => $depotCount,
            'total_qty_crt' => round((float) ($qty->total_crt ?? 0), 2),
            'items' => $rows->map(fn (OpnameExpiredWave $wave): array => $this->itemPayload($wave))->all(),
        ];
    }

    /**
     * Daftar depo yang punya baris KRITIS pada minggu tertentu.
     *
     * @return list<string>
     */
    public function depotCodes(string $weekStart): array
    {
        return $this->query()
            ->where('week_start', $weekStart)
            ->select('kode_depo')
            ->distinct()
            ->orderBy('kode_depo')
            ->pluck('kode_depo')
            ->map(fn ($kode): string => (string) ($kode ?: OpnameExpiredService::DEPO_GENERAL))
            ->values()
            ->all();
    }

    /**
     * Data satu depo untuk badan email. Baris dibatasi agar email tidak
     * membengkak; jumlah total tetap dikirim untuk konteks.
     *
     * @return array<string, mixed>
     */
    public function depotSummary(string $weekStart, string $kodeDepo, int $limit = 50): array
    {
        $base = $this->whereDepot(
            $this->query()->where('week_start', $weekStart),
            $kodeDepo,
        );

        $rows = (clone $base)
            ->orderBy('sisa_hari')
            ->orderBy('expired_date_ini')
            ->orderBy('kode_barang')
            ->limit(max(1, $limit))
            ->get();

        $total = (clone $base)->count();
        $uniqueProducts = (clone $base)->distinct()->count('kode_barang');
        $qty = (clone $base)->selectRaw(
            'COALESCE(SUM(COALESCE(qty_ini_crt, 0) + COALESCE(qty_koreksi_crt, 0)), 0) as total_crt, '
            .'COALESCE(SUM(COALESCE(qty_ini_pcs, 0) + COALESCE(qty_koreksi_pcs, 0)), 0) as total_pcs'
        )->first();

        return [
            'kode_depo' => $kodeDepo,
            'nama_depo' => $rows->first()?->nama_depo ?: $kodeDepo,
            'week_end' => Carbon::parse($weekStart)->addDays(6)->toDateString(),
            'total' => $total,
            'unique_products' => (int) $uniqueProducts,
            'shown' => $rows->count(),
            'total_qty_crt' => round((float) ($qty->total_crt ?? 0), 2),
            'total_qty_pcs' => round((float) ($qty->total_pcs ?? 0), 2),
            'context_id' => (int) ($rows->first()?->id ?? 0),
            'rows' => $rows->map(fn (OpnameExpiredWave $wave): array => $this->itemPayload($wave))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemPayload(OpnameExpiredWave $wave): array
    {
        return [
            'id' => $wave->id,
            'kode_depo' => $wave->kode_depo ?: OpnameExpiredService::DEPO_GENERAL,
            'nama_depo' => $wave->nama_depo ?: ($wave->kode_depo ?: OpnameExpiredService::DEPO_GENERAL),
            'kode_barang' => $wave->kode_barang,
            'nama_barang' => $wave->nama_barang,
            'expired_date' => $wave->expired_date_ini?->toDateString(),
            'sisa_hari' => $wave->sisa_hari,
            'qty_crt' => $wave->effectiveCrt(),
            'qty_pcs' => $wave->effectivePcs(),
            'rekomendasi' => $wave->rekomendasi,
        ];
    }

    /**
     * @return array{week_start: null, total: int, depot_count: int, total_qty_crt: float, items: list<array<string, mixed>>}
     */
    private function emptySummary(): array
    {
        return [
            'week_start' => null,
            'total' => 0,
            'depot_count' => 0,
            'total_qty_crt' => 0.0,
            'items' => [],
        ];
    }
}
