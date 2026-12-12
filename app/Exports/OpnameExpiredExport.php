<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OpnameExpiredExport implements FromQuery, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithMapping, WithStyles
{
    public function __construct(public EloquentBuilder|Relation $query) {}

    public function query(): Builder|EloquentBuilder|Relation
    {
        return $this->query;
    }

    public function headings(): array
    {
        return [
            'Depo',
            'Kode Barang',
            'Nama Barang',
            'Minggu',
            'Qty Sistem (CRT/ZAK)',
            'Qty Sistem (PCS)',
            'Koreksi (CRT/ZAK)',
            'Koreksi (PCS)',
            'Qty Stok (CRT/ZAK)',
            'Qty Stok (PCS)',
            'Qty Lalu (CRT/ZAK)',
            'Qty Lalu (PCS)',
            'Expired Date Ini',
            'Expired Date Lalu',
            'Sisa Hari',
            'Status Ini',
            'Status Lalu',
            'Perubahan',
            'Rekomendasi',
            'Sumber Material',
            'Tanggal Penerimaan',
        ];
    }

    public function map($wave): array
    {
        // Qty stok = snapshot sistem + koreksi opname yang disetujui. Kolom
        // mentah dan koreksi tetap diekspor supaya angka bisa direkonsiliasi;
        // tanpa kolom koreksi, file Excel terlihat berbeda dari layar
        // Monitoring (yang sudah memakai qty efektif).
        return [
            $wave->kode_depo,
            $wave->kode_barang,
            $wave->nama_barang,
            $wave->week_start,
            $wave->qty_ini_crt,
            $wave->qty_ini_pcs,
            $wave->qty_koreksi_crt,
            $wave->qty_koreksi_pcs,
            $wave->effectiveCrt(),
            $wave->effectivePcs(),
            $wave->qty_lalu_crt,
            $wave->qty_lalu_pcs,
            $wave->expired_date_ini?->format('d-m-Y'),
            $wave->expired_date_lalu?->format('d-m-Y'),
            $wave->sisa_hari,
            $wave->status_ini,
            $wave->status_lalu ?? '-',
            $wave->perubahan ?? '-',
            $wave->rekomendasi ?? '-',
            $wave->sumber_material ?? '-',
            // Wave lama (import/tak-pernah di-scan) belum punya
            // `tanggal_penerimaan` — fallback ke validated_at/created_at agar
            // export tetap menunjukkan tanggal (jangan nampilkan "-" terus).
            $wave->tanggal_penerimaan?->format('d-m-Y')
                ?? $wave->validated_at?->format('d-m-Y')
                ?? $wave->created_at?->format('d-m-Y')
                ?? '-',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => '@',
            'B' => '@',
            'D' => '@',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'color' => ['rgb' => '4F46E5']],
            ],
        ];
    }
}
