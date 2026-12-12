<?php

namespace App\Exports;

use App\Support\ProductNameResolver;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Export monitoring kedaluwarsa dalam tiga tabel terpisah:
 *
 * - Sheet "Stok Final": tabel stok real (sistem + koreksi opname checker).
 *   Hanya kolom ini yang dipakai untuk membaca stok akhir.
 * - Sheet "Detail SKU": data monitoring lengkap untuk audit — qty sistem
 *   awal, koreksi, stok final, qty minggu lalu, dan detail mentah master.
 * - Sheet "Nama Barang": satu baris per kode barang + nama bersih.
 *
 * Pemisahan ini mencegah user salah membaca kolom qty mentah sebagai stok
 * akhir, dan mencegah kolom nama tercampur string detail "SKU/NAMA".
 */
class OpnameExpiredExport implements Export, WithMultipleSheets
{
    public function __construct(public EloquentBuilder|Relation $query) {}

    public function sheets(): array
    {
        $resolver = new ProductNameResolver;

        // Fallback nama transaksi per kode: nama master NPN tetap menang,
        // tetapi kode yang belum ada di master tidak boleh berubah jadi kode.
        $fallbacks = (clone $this->query)
            ->reorder()
            ->select(['opname_expired_waves.kode_barang', 'opname_expired_waves.nama_barang'])
            ->distinct()
            ->pluck('nama_barang', 'kode_barang');

        $names = $fallbacks
            ->map(fn ($nama, $kode): array => [
                'kode_barang' => (string) $kode,
                'nama_barang' => $resolver->name((string) $kode, is_string($nama) ? $nama : null),
                'new_name' => $resolver->newName((string) $kode, is_string($nama) ? $nama : null) ?? '-',
                'alias' => $resolver->alias((string) $kode, is_string($nama) ? $nama : null) ?? '-',
            ])
            ->sortBy('kode_barang')
            ->values()
            ->all();

        return [
            new OpnameExpiredFinalStockSheet(clone $this->query, $resolver),
            new OpnameExpiredDetailSheet(clone $this->query, $resolver),
            new OpnameExpiredNameSheet($names),
        ];
    }
}
