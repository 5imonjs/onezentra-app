<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Npn extends Model
{
    use HasFactory;

    protected $table = 'npn';

    protected $fillable = [
        'kode_depo', 'nama_depo', 'created_by', 'validated_by',
        'BOSnetszProductId', 'SAPszProductId', 'szNickName', 'szNickNameNew',
        'szShortDescription', 'szLongDescription',
        'szCategory_1', 'szCat1Description',
        'szCategory_2', 'szCat2Description',
        'szCategory_3', 'szCat3Description',
        'szCategory_4', 'szCat4Description',
        'szCategory_5', 'szCat5Description',
        'szCategory_6', 'szCat6Description',
        'szCategory_7', 'szCat7Description',
        'szCategory_8', 'szCat8Description',
        'szCategory_9', 'szCat9Description',
        'szCategory_10', 'szCat10Description',
        'szCompUomId', 'szCompUomDesc',
        'BOSnetszUomId', 'BOSnetdecUom',
        'SAPszUomId', 'SAPdecUom',
        'decUomConversion1', 'decUomConversion2',
        'decWeight', 'decLength', 'decWidth', 'decHeight', 'decVolume',
        'decStoreTemp',
        'szBarcode', 'szBarcodeSekunder', 'szBarcodeTersier',
        'szStatus', 'dtmValidEnd',
        'is_provisional', 'provisional_note',
        'SAPszSalesOrgId', 'szTaxTypeId', 'decRate',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Konversi 1 satuan staging (CRT/ZAK) ke PCS.
     * Data produksi sering mengosongkan decUomConversion1 sementara nilainya
     * tersedia via BOSnetdecUom / SAPdecUom (keduanya varchar numerik).
     */
    public function pcConversion(): ?float
    {
        if ($this->decUomConversion1 !== null && is_numeric((string) $this->decUomConversion1)) {
            $conversion = (float) $this->decUomConversion1;
            if ($conversion > 0) {
                return $conversion;
            }
        }

        foreach ([$this->BOSnetdecUom, $this->SAPdecUom] as $candidate) {
            if ($candidate !== null && is_numeric(trim((string) $candidate))) {
                $conversion = (float) trim((string) $candidate);
                if ($conversion > 0) {
                    return $conversion;
                }
            }
        }

        return null;
    }

    public function stagingUom(): ?string
    {
        foreach ([$this->SAPszUomId, $this->BOSnetszUomId] as $uom) {
            if ($uom !== null && trim($uom) !== '') {
                return strtoupper(trim($uom));
            }
        }

        return null;
    }

    /**
     * Resolusi NPN oleh berbagai kunci identitas — sejajar resolusi di
     * import (ReceivingItemImport) & NpnController: dipakai untuk menampilkan
     * satuan komposit global (see OpnameExpiredService::compositeUnit).
     */
    public static function findByCode(string $code): ?Npn
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        return Npn::query()
            ->where(fn ($q) => $q
                ->orWhere('BOSnetszProductId', $code)
                ->orWhere('SAPszProductId', $code)
                ->orWhere('szBarcode', $code)
                ->orWhere('szNickName', $code)
                ->orWhere('szNickNameNew', $code))
            ->first();
    }

    protected function casts(): array
    {
        return [
            'decUomConversion1' => 'decimal:2',
            'decUomConversion2' => 'decimal:2',
            'decWeight' => 'decimal:2',
            'decLength' => 'decimal:2',
            'decWidth' => 'decimal:2',
            'decHeight' => 'decimal:2',
            'decVolume' => 'decimal:2',
            'dtmValidEnd' => 'datetime',
            'is_provisional' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
