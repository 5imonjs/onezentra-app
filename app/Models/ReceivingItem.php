<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class ReceivingItem extends Model
{
    public const SOURCE_VALIDASI = 'VALIDASI_SJ';

    public const SOURCE_IMPORT = 'IMPORT_MANUAL';

    /**
     * Baseline awal dari Excel legacy. Bukan Receiving internal: tidak punya
     * batch asli produsen dan hanya boleh diimpor sekali per depo.
     */
    public const SOURCE_LEGACY = 'LEGACY_IMPORT';

    public const CONDITIONS = [
        'FISIK_BAGUS',
        'FISIK_RUSAK',
        'QTY_KURANG',
        'ISI_KEMASAN_KURANG',
        'EXPIRED_TIDAK_STANDAR',
        'LAINNYA',
    ];

    /**
     * Kondisi yang mewajibkan bukti foto — sejajar validasi SJ
     * (SjValidationController::scanItem) dan verifikasi sesi opname.
     */
    public const CONDITIONS_REQUIRING_PHOTO = [
        'FISIK_RUSAK',
        'QTY_KURANG',
        'ISI_KEMASAN_KURANG',
        'EXPIRED_TIDAK_STANDAR',
        'LAINNYA',
    ];

    public const CONDITION_ALIASES = [
        'GOOD' => 'FISIK_BAGUS',
        'LESS' => 'QTY_KURANG',
        'NOT GOOD' => 'FISIK_RUSAK',
        'DAMAGED' => 'FISIK_RUSAK',
        'MISSING' => 'LAINNYA',
    ];

    public static function normalizeCondition(?string $condition): ?string
    {
        if ($condition === null || trim($condition) === '') {
            return null;
        }

        $upper = strtoupper(trim($condition));

        return self::CONDITION_ALIASES[$upper]
            ?? (in_array($upper, self::CONDITIONS, true) ? $upper : 'LAINNYA');
    }

    protected $fillable = [
        'receiving_id', 'sj_validation_item_id', 'sj_validation_extra_item_id', 'rencana_kirim_item_id', 'barcode',
        'kode_barang', 'nama_barang', 'expected_qty', 'actual_qty',
        'satuan', 'condition', 'expired_date',         'notes', 'photo', 'scanned_by', 'scan_time',
        'selisih_qty', 'selisih_reason', 'validated_by',
        'source', 'baseline_import_id', 'baseline_covered_at', 'baseline_covered_by',
        'baseline_cover_note', 'sumber_material', 'kode_depo', 'nama_depo',
        'qty_pcs', 'conversion_factor', 'tanggal_penerimaan',
    ];

    protected function casts(): array
    {
        return [
            'expected_qty' => 'decimal:2',
            'actual_qty' => 'decimal:2',
            'qty_pcs' => 'decimal:2',
            'conversion_factor' => 'decimal:2',
            'expired_date' => 'date',
            'tanggal_penerimaan' => 'date',
            'scan_time' => 'datetime',
            'baseline_covered_at' => 'datetime',
        ];
    }

    public function receiving(): BelongsTo
    {
        return $this->belongsTo(Receiving::class);
    }

    public function validationItem(): BelongsTo
    {
        return $this->belongsTo(SjValidationItem::class);
    }

    /**
     * Catatan barang luar rencana yang sudah disetujui planner.
     */
    public function extraValidationItem(): BelongsTo
    {
        return $this->belongsTo(SjValidationExtraItem::class, 'sj_validation_extra_item_id');
    }

    /**
     * Batch label untuk item ini.
     *
     * Dicocokkan lewat `sj_validation_item_id`, bukan `batches.receiving_id`:
     * kolom itu menunjuk level DOKUMEN, jadi satu batch bisa keliru cocok ke
     * semua item dalam receiving yang sama. Batch dibuat satu per item
     * tervalidasi, jadi pengait per item inilah yang tepat.
     */
    public function batch(): HasOne
    {
        // Local key WAJIB ditulis eksplisit: default Eloquent memakai
        // receiving_items.id, sehingga query jadi
        // `batches.sj_validation_item_id = receiving_items.id` — tidak
        // pernah cocok karena kedua kolom beda arti. Yang benar:
        // `batches.sj_validation_item_id = receiving_items.sj_validation_item_id`.
        // whereNotNull mencegah baris tanpa sj_validation_item_id (extra item,
        // import manual) mencocokkan batch apa pun yang kolomnya NULL.
        return $this->hasOne(Batch::class, 'sj_validation_item_id', 'sj_validation_item_id')
            ->whereNotNull('sj_validation_item_id');
    }

    /**
     * Label hasil verifikasi sesi lapangan (aturan A2). Baris SJ memakai
     * batch(); baris import yang terverifikasi memakai relasi ini.
     */
    public function verifiedBatch(): HasOne
    {
        return $this->hasOne(Batch::class, 'receiving_item_id');
    }

    public function rencanaKirimItem(): BelongsTo
    {
        return $this->belongsTo(RencanaKirimItem::class);
    }

    public function scanner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function baselineImport(): BelongsTo
    {
        return $this->belongsTo(OpnameExpiredBaselineImport::class, 'baseline_import_id');
    }

    public function baselineCoveredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'baseline_covered_by');
    }

    public function getSumberMaterialFallback(): ?string
    {
        return $this->getRawOriginal('sumber_material') ?: $this->receiving?->rencanaKirim?->shipper_name;
    }

    public function getKodeDepoFallback(): ?string
    {
        return $this->getRawOriginal('kode_depo') ?? $this->receiving?->rencanaKirim?->kode_depo;
    }

    public function getNamaDepoFallback(): ?string
    {
        return $this->getRawOriginal('nama_depo') ?? $this->receiving?->rencanaKirim?->nama_depo;
    }

    /**
     * Tanggal penerimaan = tanggal barang benar-benar diterima. Untuk hasil
     * validasi SJ (tanpa tanggal penerimaan manual), jatuh ke momen receiving.
     */
    public function getTanggalPenerimaanFallback(): ?string
    {
        if ($this->getRawOriginal('tanggal_penerimaan')) {
            return $this->getRawOriginal('tanggal_penerimaan');
        }

        if ($this->scan_time) {
            return $this->scan_time->toDateString();
        }

        foreach ([$this->receiving?->actual_arrival_time, $this->receiving?->actual_start_time, $this->receiving?->created_at] as $moment) {
            if ($moment) {
                return Carbon::parse($moment)->toDateString();
            }
        }

        return $this->created_at?->toDateString();
    }

    /**
     * Total PCS untuk laporan.
     *
     * Baris dari validasi SJ/import lama bisa punya `qty_pcs` NULL padahal
     * konversinya diketahui — jatuh ke `conversion_factor` dulu, baru 0 kalau
     * dua-duanya kosong. Aturan ini sebelumnya hanya inline di
     * ReceivingItemController::groups(); dipindah ke sini supaya laporan dan
     * form import/enrich tidak lagi punya hitungan PCS yang berbeda.
     */
    public function totalPcsOrNull(): ?float
    {
        if ($this->qty_pcs !== null) {
            return (float) $this->qty_pcs;
        }

        if ($this->conversion_factor !== null) {
            return (float) $this->actual_qty * (float) $this->conversion_factor;
        }

        return null;
    }

    public function totalPcs(): float
    {
        return $this->totalPcsOrNull() ?? 0.0;
    }

    public function opnameAdjustments(): HasMany
    {
        return $this->hasMany(OpnameExpiredAdjustment::class, 'receiving_item_id');
    }

    protected function getSumberMaterialAttribute(?string $value): ?string
    {
        return $value ?? $this->getSumberMaterialFallback();
    }

    protected function getKodeDepoAttribute(?string $value): ?string
    {
        return $value ?? $this->getKodeDepoFallback();
    }

    protected function getNamaDepoAttribute(?string $value): ?string
    {
        return $value ?? $this->getNamaDepoFallback();
    }

    protected function getTanggalPenerimaanAttribute(?string $value): ?string
    {
        return $value ?? $this->getTanggalPenerimaanFallback();
    }
}
