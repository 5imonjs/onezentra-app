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
 * Sheet detail monitoring per wave: depo, kode, nama bersih, detail mentah
 * master, qty, expired, dan status.
 */
class OpnameExpiredDetailSheet implements FromQuery, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithMapping, WithStyles, WithTitle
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
            'Detail SKU',
            'Minggu',
            'Qty Sistem Awal (CRT/ZAK)',
            'Qty Sistem Awal (PCS)',
            'Koreksi Opname (CRT/ZAK)',
            'Koreksi Opname (PCS)',
            'Stok Final (CRT/ZAK)',
            'Stok Final (PCS)',
            'Stok Minggu Lalu (CRT/ZAK)',
            'Stok Minggu Lalu (PCS)',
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
        // Stok Final = snapshot sistem + koreksi opname yang disetujui.
        // Kolom mentah dan koreksi tetap diekspor supaya angka bisa
        // direkonsiliasi lewat sheet ini (sheet "Stok Final" hanya ringkas).
        //
        // Nama Barang = nama bersih dari master NPN (prefix SKU dibuang),
        // New Name = kode sebelum "/" (nickname baru, mis. GKAOG5),
        // Alias = kode antara "/" dan "-" (nickname lama, mis. AJTSZ),
        // Detail SKU = string mentah master/transaksi untuk audit.
        return [
            $wave->kode_depo,
            $wave->kode_barang,
            $this->resolver->name($wave->kode_barang, $wave->nama_barang),
            $this->resolver->newName($wave->kode_barang, $wave->nama_barang) ?? '-',
            $this->resolver->alias($wave->kode_barang, $wave->nama_barang) ?? '-',
            $this->resolver->detail($wave->kode_barang, $wave->nama_barang),
            $this->week($wave->week_start),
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
            'E' => '@',
            'F' => '@',
            'G' => '@',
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

    public function title(): string
    {
        return 'Detail SKU';
    }

    private function week(?string $weekStart): string
    {
        $weekStart = trim((string) $weekStart);

        return $weekStart === '' ? '-' : Carbon::parse($weekStart)->format('d/m/Y');
    }
}
