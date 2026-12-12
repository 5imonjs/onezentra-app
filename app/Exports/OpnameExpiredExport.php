<?php

namespace App\Exports;

use App\Support\ProductNameResolver;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Export monitoring kedaluwarsa dalam dua tabel terpisah:
 *
 * - Sheet "Nama Barang": satu baris per kode barang + nama bersih.
 * - Sheet "Detail SKU": data monitoring lengkap, nama bersih, dan detail
 *   mentah master tetap disimpan untuk audit.
 *
 * Pemisahan ini mencegah kolom nama barang tercampur antara nama produk
 * dan string detail "SKU/NAMA" warisan import.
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
            new OpnameExpiredNameSheet($names),
            new OpnameExpiredDetailSheet($this->query, $resolver),
        ];
    }
}
