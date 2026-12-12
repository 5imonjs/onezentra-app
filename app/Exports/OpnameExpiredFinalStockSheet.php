<?php

namespace App\Exports;

use App\Support\ProductNameResolver;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Sheet pertama export: STOK FINAL.
 *
 * Satu-satunya tabel angka stok yang dipakai user. Nilainya = snapshot sistem
 * + koreksi opname checker yang sudah disetujui (qty efektif). Kolom sistem
 * mentah dan koreksi tidak ditampilkan di sini agar tidak ambigu; auditnya ada
 * di sheet "Detail SKU".
 */
class OpnameExpiredFinalStockSheet implements FromQuery, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithMapping, WithStyles, WithTitle
{
    public function __construct(
        public EloquentBuilder|Relation $query,
        private ProductNameResolver $resolver,
    ) {}

    public function query(): EloquentBuilder|Relation
    {
        return $this->query;
    }

    public function headings(): array
    {
        return [
            'Depo',
            'Kode Barang',
            'Nama Barang',
            'New Name',
            'Alias',
            'Minggu',
            'Expired Date',
            'Sisa Hari',
            'Status',
            'Stok Final (CRT/ZAK)',
            'Stok Final (PCS)',
            'Sudah Opname',
            'Tanggal Opname',
            'Rekomendasi',
            'Sumber Material',
        ];
    }

    public function map($wave): array
    {
        return [
            $wave->kode_depo,
            $wave->kode_barang,
            $this->resolver->name($wave->kode_barang, $wave->nama_barang),
            $this->resolver->newName($wave->kode_barang, $wave->nama_barang) ?? '-',
            $this->resolver->alias($wave->kode_barang, $wave->nama_barang) ?? '-',
            $this->week($wave->week_start),
            $wave->expired_date_ini?->format('d-m-Y') ?? '-',
            $wave->sisa_hari,
            $wave->status_ini,
            // Angka stok final: qty sistem + koreksi opname checker.
            $wave->effectiveCrt(),
            $wave->effectivePcs(),
            $wave->validated_at !== null ? 'Ya' : 'Belum',
            $wave->validated_at?->format('d-m-Y') ?? '-',
            $wave->rekomendasi ?? '-',
            $wave->sumber_material ?? '-',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => '@',
            'B' => '@',
            'D' => '@',
            'E' => '@',
            'F' => '@',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'color' => ['rgb' => '047857']],
            ],
        ];
    }

    public function title(): string
    {
        return 'Stok Final';
    }

    private function week(?string $weekStart): string
    {
        $weekStart = trim((string) $weekStart);

        return $weekStart === '' ? '-' : Carbon::parse($weekStart)->format('d/m/Y');
    }
}
