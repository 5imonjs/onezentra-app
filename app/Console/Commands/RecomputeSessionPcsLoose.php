<?php

namespace App\Console\Commands;

use App\Models\Npn;
use App\Models\OpnameExpiredAdjustment;
use App\Models\OpnameExpiredSession;
use App\Models\OpnameExpiredWave;
use App\Models\ReceivingItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hitung ulang koreksi PCS sesi lama ke semantik "PCS = keping lepas".
 *
 * Sesi sebelum perubahan menyimpan `physical_pcs` sebagai angka PCS yang
 * diinput checker (kebanyakan 0). Angka itu dipakai apa adanya sebagai
 * keping lepas; total keping dibentuk ulang dari
 * `CRT fisik × faktor konversi + PCS lepas`, lalu koreksi wave disetel ke
 * `total fisik − qty_ini_pcs` wave. Ini juga memperbaiki baris legacy yang
 * baseline PCS-nya tidak konsisten dengan CRT × faktor.
 *
 * Default dry-run. Tulisan hanya terjadi dengan `--apply`, di dalam satu
 * transaksi per wave. Adjustment lama tidak dihapus — ditandai dengan
 * `[recompute-pcs-lepas]` di kolom notes sebagai jejak audit.
 */
class RecomputeSessionPcsLoose extends Command
{
    protected $signature = 'opname:recompute-pcs-loose
        {session : ID sesi opname yang dihitung ulang}
        {--apply : Tulis perubahan ke database (tanpa flag ini hanya dry-run)}';

    protected $description = 'Hitung ulang koreksi PCS sesi lama: CRT fisik × konversi + PCS lepas';

    public function handle(): int
    {
        $sessionId = (int) $this->argument('session');
        $session = OpnameExpiredSession::find($sessionId);

        if ($session === null) {
            $this->error("Sesi #{$sessionId} tidak ditemukan.");

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        if (! $apply) {
            $this->warn('DRY RUN — gunakan --apply untuk menulis perubahan.');
        }

        $adjustments = OpnameExpiredAdjustment::where('session_id', $sessionId)
            ->with('wave')
            ->orderBy('id')
            ->get();

        if ($adjustments->isEmpty()) {
            $this->warn("Sesi #{$sessionId} tidak punya adjustment.");

            return self::SUCCESS;
        }

        /** @var array<string, float|null> $conversions */
        $conversions = [];
        $affected = 0;
        $skipped = 0;
        $shown = 0;

        foreach ($adjustments->groupBy('wave_id') as $waveId => $items) {
            /** @var OpnameExpiredWave $wave */
            $wave = $items->first()->wave;

            if ($wave === null) {
                $skipped++;
                $this->warn("  wave#{$waveId}: wave tidak ditemukan, dilewati.");

                continue;
            }

            $physicalTotals = [];
            $missingFactor = false;

            foreach ($items as $adjustment) {
                // Sudah direcompute: `physical_pcs` kini berisi TOTAL keping.
                // Pakai langsung supaya menjalankan perintah dua kali tidak
                // menggandakan angka (idempoten).
                if (str_contains((string) $adjustment->notes, '[recompute-pcs-lepas]')) {
                    $physicalTotals[$adjustment->id] = round((float) $adjustment->physical_pcs, 2);

                    continue;
                }

                $factor = $this->factorFor($adjustment, $conversions);

                if ($factor === null) {
                    $missingFactor = true;

                    break;
                }

                $physicalTotals[$adjustment->id] = round(
                    (float) $adjustment->physical_crt * $factor + (float) $adjustment->physical_pcs,
                    2,
                );
            }

            if ($missingFactor) {
                $skipped++;
                $this->warn("  wave#{$waveId} {$wave->kode_barang}: tanpa faktor konversi, dilewati.");

                continue;
            }

            $totalFisik = round(array_sum($physicalTotals), 2);
            $koreksiBaru = round($totalFisik - (float) $wave->qty_ini_pcs, 2);
            $koreksiLama = (float) $items->sum(fn (OpnameExpiredAdjustment $a): float => (float) $a->qty_pcs);
            $delta = round($koreksiBaru - $koreksiLama, 2);
            $affected++;

            if (! $apply) {
                if ($shown < 20) {
                    $this->line(sprintf(
                        '  wave#%s %s: koreksi PCS %s -> %s (%+g), fisik %s CRT / %s PCS lepas',
                        $wave->id,
                        $wave->kode_barang,
                        $koreksiLama,
                        $koreksiBaru,
                        $delta,
                        (float) $items->sum(fn (OpnameExpiredAdjustment $a): float => (float) $a->physical_crt),
                        (float) $items->sum(fn (OpnameExpiredAdjustment $a): float => (float) $a->physical_pcs),
                    ));
                    $shown++;
                }

                continue;
            }

            DB::transaction(function () use ($items, $physicalTotals, $totalFisik, $wave, $koreksiBaru, $delta): void {
                $terpakai = 0.0;
                $terakhir = array_key_last($physicalTotals);

                foreach ($items as $adjustment) {
                    $fisik = $physicalTotals[$adjustment->id];

                    if ($adjustment->id === $terakhir) {
                        $qtyPcs = round($koreksiBaru - $terpakai, 2);
                        $expectedPcs = round($fisik - $qtyPcs, 2);
                    } else {
                        $expectedPcs = $totalFisik > 0.0
                            ? round((float) $wave->qty_ini_pcs * ($fisik / $totalFisik), 2)
                            : 0.0;
                        $qtyPcs = round($fisik - $expectedPcs, 2);
                        $terpakai = round($terpakai + $qtyPcs, 2);
                    }

                    $notes = trim((string) $adjustment->notes);
                    $penanda = '[recompute-pcs-lepas]';

                    if (! str_contains($notes, $penanda)) {
                        $notes = $notes === '' ? $penanda : $notes.' '.$penanda;
                    }

                    $adjustment->forceFill([
                        'expected_pcs' => $expectedPcs,
                        'physical_pcs' => $fisik,
                        'qty_pcs' => $qtyPcs,
                        'notes' => $notes,
                    ])->saveQuietly();
                }

                if ($delta !== 0.0) {
                    $wave->increment('qty_koreksi_pcs', $delta);
                }
            });
        }

        $this->info(sprintf(
            'Sesi #%d: %d wave %s, %d dilewati (tanpa konversi).',
            $sessionId,
            $affected,
            $apply ? 'ditulis ulang' : 'akan ditulis ulang (dry-run)',
            $skipped,
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, float|null>  $conversions
     */
    private function factorFor(OpnameExpiredAdjustment $adjustment, array &$conversions): ?float
    {
        $sumber = $adjustment->receiving_item_id
            ? ReceivingItem::find($adjustment->receiving_item_id)
            : null;

        if ($sumber?->conversion_factor !== null && (float) $sumber->conversion_factor > 0) {
            return (float) $sumber->conversion_factor;
        }

        $kodeBarang = $adjustment->wave?->kode_barang;

        if (! is_string($kodeBarang) || trim($kodeBarang) === '') {
            return null;
        }

        if (! array_key_exists($kodeBarang, $conversions)) {
            $conversions[$kodeBarang] = Npn::findByCode($kodeBarang)?->pcConversion();
        }

        $factor = $conversions[$kodeBarang];

        return $factor !== null && $factor > 0 ? $factor : null;
    }
}
