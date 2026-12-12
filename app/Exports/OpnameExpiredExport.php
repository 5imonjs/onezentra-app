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
            'Qty Efektif (CRT/ZAK)',
            'Qty Efektif (PCS)',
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
        return [
            $wave->kode_depo,
            $wave->kode_barang,
            $wave->nama_barang,
            $wave->week_start,
            // Stok efektif (sistem + koreksi opname checker), minimal 0 —
            // angka yang sama dengan tampilan monitoring. Qty mentah dan
            // koreksi tidak diekspor agar tidak ambigu bagi manajemen.
            $wave->effectiveCrt(),
            $wave->effectivePcs(),
            max(0.0, (float) $wave->qty_lalu_crt),
            max(0.0, (float) $wave->qty_lalu_pcs),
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
