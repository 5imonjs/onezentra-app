<?php

namespace App\Console\Commands;

use App\Models\Npn;
use App\Models\OpnameExpiredWave;
use App\Models\ReceivingItem;
use Illuminate\Console\Command;

/**
 * Isi qty_pcs yang hilang dari konversi NPN.
 *
 * @deprecated PCS adalah inputan fisik. Command ini mengubah PCS menjadi hasil
 * perkalian CRT × konversi lalu menampilkannya sebagai stok PCS, sehingga
 * angkanya membengkak ribuan. JANGAN dijalankan lagi; dipakai hanya untuk
 * menelusuri kerusakan data lama bila diperlukan.
 *
 * Baris VALIDASI_SJ lama (sebelum perbaikan ensureReceiving) masuk ledger
 * dengan `qty_pcs` NULL dan `conversion_factor` NULL, sehingga monitoring
 * kedaluwarsa menampilkan PCS kosong padahal master NPN punya konversi
 * (mis. 1 ZAK = 20 PCS). Command ini menambal dua lapis:
 *
 * 1. Ledger `receiving_items` — supaya generate/roll-forward berikutnya benar.
 * 2. Snapshot `opname_expired_waves` — supaya data historis langsung benar
 *    tanpa menunggu generate ulang (koreksi opname tidak disentuh).
 *
 * Hanya baris dengan qty_pcs = 0/NULL yang diisi; nilai yang sudah ada tidak
 * pernah ditimpa karena bisa jadi hasil hitung fisik checker atau potongan
 * PCS lepas.
 */
class BackfillQtyPcs extends Command
{
    protected $signature = 'opname:backfill-qty-pcs
        {--dry-run : Tampilkan perubahan tanpa menulis database}
        {--skip-ledger : Hanya perbaiki wave monitoring}
        {--skip-waves : Hanya perbaiki ledger penerimaan}';

    protected $description = 'Backfill qty PCS ledger penerimaan dan wave monitoring dari faktor konversi NPN';

    /** @var array<string, float|null> */
    private array $conversions = [];

    public function handle(): int
    {
        $this->warn('Command ini deprecated: PCS adalah inputan fisik, bukan hasil konversi. Mengabaikan permintaan.');
        $this->warn('Gunakan opsi ini hanya untuk audit kerusakan data lama.');

        return self::SUCCESS;
    }

    private function runLegacy(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('DRY RUN — tidak ada perubahan yang ditulis.');
        }

        if (! $this->option('skip-ledger')) {
            $this->backfillLedger($dryRun);
        }

        if (! $this->option('skip-waves')) {
            $this->backfillWaves($dryRun);
        }

        return self::SUCCESS;
    }

    private function backfillLedger(bool $dryRun): void
    {
        $updated = 0;
        $skipped = 0;

        ReceivingItem::query()
            ->whereNull('qty_pcs')
            ->where('actual_qty', '>', 0)
            ->orderBy('id')
            ->chunkById(200, function ($items) use (&$updated, &$skipped, $dryRun): void {
                foreach ($items as $item) {
                    $factor = $this->conversion($item->kode_barang);

                    if ($factor === null) {
                        $skipped++;

                        continue;
                    }

                    $pcs = round((float) $item->actual_qty * $factor, 2);

                    if ($dryRun) {
                        $this->line("  <comment>LEDGER</comment> #{$item->id} {$item->kode_barang}: {$item->actual_qty} × {$factor} = {$pcs} PCS");
                    } else {
                        $item->timestamps = false;
                        $item->forceFill(['conversion_factor' => $factor, 'qty_pcs' => $pcs])->saveQuietly();
                    }

                    $updated++;
                }
            });

        $this->info("Ledger penerimaan: {$updated} baris ".($dryRun ? 'akan diisi' : 'diisi').", {$skipped} dilewati (tanpa konversi).");
    }

    private function backfillWaves(bool $dryRun): void
    {
        $updated = 0;
        $skipped = 0;

        OpnameExpiredWave::query()
            ->where(function ($query): void {
                $query->where(fn ($q) => $q->where('qty_ini_pcs', 0)->where('qty_ini_crt', '>', 0))
                    ->orWhere(fn ($q) => $q->where('qty_lalu_pcs', 0)->where('qty_lalu_crt', '>', 0));
            })
            ->orderBy('id')
            ->chunkById(200, function ($waves) use (&$updated, &$skipped, $dryRun): void {
                foreach ($waves as $wave) {
                    $factor = $this->conversion($wave->kode_barang);

                    if ($factor === null) {
                        $skipped++;

                        continue;
                    }

                    $iniPcs = (float) $wave->qty_ini_pcs;
                    if ($iniPcs == 0.0 && (float) $wave->qty_ini_crt > 0) {
                        $iniPcs = round((float) $wave->qty_ini_crt * $factor, 2);
                    }

                    $laluPcs = (float) $wave->qty_lalu_pcs;
                    if ($laluPcs == 0.0 && (float) $wave->qty_lalu_crt > 0) {
                        $laluPcs = round((float) $wave->qty_lalu_crt * $factor, 2);
                    }

                    if ($dryRun) {
                        $this->line("  <comment>WAVE</comment> #{$wave->id} {$wave->week_start} {$wave->kode_depo}/{$wave->kode_barang}: ini {$wave->qty_ini_crt} × {$factor} = {$iniPcs}, lalu {$wave->qty_lalu_crt} × {$factor} = {$laluPcs}");
                    } else {
                        $wave->timestamps = false;
                        $wave->forceFill(['qty_ini_pcs' => $iniPcs, 'qty_lalu_pcs' => $laluPcs])->saveQuietly();
                    }

                    $updated++;
                }
            });

        $this->info("Wave monitoring: {$updated} baris ".($dryRun ? 'akan diisi' : 'diisi').", {$skipped} dilewati (tanpa konversi).");
    }

    private function conversion(?string $kodeBarang): ?float
    {
        $kode = trim((string) $kodeBarang);

        if ($kode === '') {
            return null;
        }

        if (! array_key_exists($kode, $this->conversions)) {
            $factor = Npn::findByCode($kode)?->pcConversion();
            $this->conversions[$kode] = $factor !== null && $factor > 0 ? $factor : null;
        }

        return $this->conversions[$kode];
    }
}
