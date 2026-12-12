<?php

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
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
            'Nama Barang New',
            'Nama Barang Old',
            'Minggu',
            'Tanggal Penerimaan',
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
            'Tanggal Report Checker',
        ];
    }

    public function map($wave): array
    {
        [$namaNew, $namaOld] = $this->splitNamaBarang($wave->nama_barang);

        return [
            $wave->kode_depo,
            $wave->kode_barang,
            $namaNew,
            $namaOld,
            $this->minggu($wave->week_start),
            // Wave lama (import/tak-pernah di-scan) belum punya
            // `tanggal_penerimaan` — fallback ke validated_at/created_at agar
            // export tetap menunjukkan tanggal (jangan nampilkan "-" terus).
            $wave->tanggal_penerimaan?->format('d-m-Y')
                ?? $wave->validated_at?->format('d-m-Y')
                ?? $wave->created_at?->format('d-m-Y')
                ?? '-',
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
            // Kapan checker menyelesaikan laporannya (disetujui approver),
            // termasuk jam — jejak waktu hasil opname per baris.
            $wave->validated_at?->format('d/m/Y H:i:s')
                ?? $wave->koreksi_at?->format('d/m/Y H:i:s')
                ?? '-',
        ];
    }

    /**
     * Pisah string nama mentah "NEW/OLD-Deskripsi" menjadi dua kolom:
     * New = sebelum "/" (nama produk baru, di depan), Old = antara "/"
     * dan "-" (deskripsi setelah "-" tidak ikut). Baris tanpa "/" (nama
     * pendek hasil scan) masuk New utuh, Old "-".
     *
     * @return array{0: string, 1: string} [new, old]
     */
    private function splitNamaBarang(?string $nama): array
    {
        $nama = trim((string) ($nama ?? ''));

        if ($nama === '') {
            return ['-', '-'];
        }

        $slash = strpos($nama, '/');

        if ($slash === false) {
            return [$nama, '-'];
        }

        $new = trim(substr($nama, 0, $slash));
        $rest = substr($nama, $slash + 1);
        $dash = strpos($rest, '-');
        $old = trim($dash === false ? $rest : substr($rest, 0, $dash));

        return [$new === '' ? '-' : $new, $old === '' ? '-' : $old];
    }

    private function minggu(mixed $weekStart): string
    {
        if ($weekStart === null || trim((string) $weekStart) === '') {
            return '-';
        }

        try {
            return Carbon::parse((string) $weekStart)->format('d/m/Y');
        } catch (\Throwable) {
            return '-';
        }
    }

    public function columnFormats(): array
    {
        return [
            'A' => '@',
            'B' => '@',
            'C' => '@',
            'D' => '@',
            'E' => '@',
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
