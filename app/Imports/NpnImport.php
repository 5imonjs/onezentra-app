<?php

namespace App\Imports;

use App\Models\Npn;
use App\Models\User;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

class NpnImport implements ToCollection, WithHeadingRow, WithMultipleSheets
{
    public int $imported = 0;

    public int $updated = 0;

    /**
     * Kolom baru yang boleh tidak ada di file lama. Semua kolom lain pada
     * headingMap adalah kontrak header file NPN terbaru dan wajib ada.
     */
    private const OPTIONAL_HEADERS = [
        'sznicknamenew',
        'decuomconversion1',
        'decuomconversion2',
    ];

    private const MAX_LENGTHS = [
        'BOSnetszProductId' => 50,
        'SAPszProductId' => 50,
        'szNickName' => 50,
        'szCompUomId' => 50,
        'szCompUomDesc' => 100,
        'szBarcode' => 100,
        'szBarcodeSekunder' => 100,
        'szBarcodeTersier' => 100,
    ];

    private const VALID_STATUSES = ['DEL', 'EXISTING', 'NPL', 'DELIST'];

    private array $headingMap = [
        'bosnetszproductid' => 'BOSnetszProductId',
        'sapszproductid' => 'SAPszProductId',
        'sznickname' => 'szNickName',
        'sznicknamenew' => 'szNickNameNew',
        'szshortdescription' => 'szShortDescription',
        'szlongdescription' => 'szLongDescription',
        'szcategory_1' => 'szCategory_1',
        'szcat1description' => 'szCat1Description',
        'szcategory_2' => 'szCategory_2',
        'szcat2description' => 'szCat2Description',
        'szcategory_3' => 'szCategory_3',
        'szcat3description' => 'szCat3Description',
        'szcategory_4' => 'szCategory_4',
        'szcat4description' => 'szCat4Description',
        'szcategory_5' => 'szCategory_5',
        'szcat5description' => 'szCat5Description',
        'szcategory_6' => 'szCategory_6',
        'szcat6description' => 'szCat6Description',
        'szcategory_7' => 'szCategory_7',
        'szcat7description' => 'szCat7Description',
        'szcategory_8' => 'szCategory_8',
        'szcat8description' => 'szCat8Description',
        'szcategory_9' => 'szCategory_9',
        'szcat9description' => 'szCat9Description',
        'szcategory_10' => 'szCategory_10',
        'szcat10description' => 'szCat10Description',
        'szcompuomid' => 'szCompUomId',
        'szcompuomdesc' => 'szCompUomDesc',
        'bosnetszuomid' => 'BOSnetszUomId',
        'bosnetdecuom' => 'BOSnetdecUom',
        'sapszuomid' => 'SAPszUomId',
        'sapdecuom' => 'SAPdecUom',
        'decuomconversion1' => 'decUomConversion1',
        'decuomconversion2' => 'decUomConversion2',
        'decweight' => 'decWeight',
        'declength' => 'decLength',
        'decwidth' => 'decWidth',
        'decheight' => 'decHeight',
        'decvolume' => 'decVolume',
        'decstoretemp' => 'decStoreTemp',
        'szbarcode' => 'szBarcode',
        'szbarcodesekunder' => 'szBarcodeSekunder',
        'szbarcodetersier' => 'szBarcodeTersier',
        'szstatus' => 'szStatus',
        'dtmvalidend' => 'dtmValidEnd',
        'sapszsalesorgid' => 'SAPszSalesOrgId',
        'sztaxtypeid' => 'szTaxTypeId',
        'decrate' => 'decRate',
    ];

    public function __construct(
        private User $user,
        private bool $validateHeaders = true,
    ) {}

    /**
     * File NPN berisi sheet utama (NPN30) plus sheet PIVOT/PERIODE NPL.
     * Hanya sheet pertama yang boleh diimpor; tanpa ini sheet NPL ikut
     * meng-update status/nama produk dan sheet pivot dianggap data kotor.
     */
    public function sheets(): array
    {
        return [0 => $this];
    }

    public function collection(Collection $collection): void
    {
        if ($collection->isEmpty()) {
            throw ValidationException::withMessages([
                'file' => ['File import tidak memiliki baris data.'],
            ]);
        }

        if ($this->validateHeaders) {
            $this->assertRequiredHeaders($collection);
        }

        $seenBosIds = [];
        $position = 0;

        foreach ($collection as $row) {
            $position++;
            $rowNumber = $position + 1;
            $data = [];

            foreach ($row as $key => $value) {
                if (! is_string($key)) {
                    continue;
                }

                $key = $this->normalizeHeader($key);
                if (! isset($this->headingMap[$key])) {
                    continue;
                }

                $dbKey = $this->headingMap[$key];
                if (is_string($value)) {
                    // Excel sering menyisakan spasi di ujung kode. Tanpa trim,
                    // " B-1" tidak cocok dengan "B-1" dan import membuat baris
                    // duplikat untuk produk yang sama.
                    $value = trim($value);
                }

                if ($value === null || $value === '') {
                    continue;
                }

                if ($dbKey === 'dtmValidEnd') {
                    // Nilai 0/1970 tetap diproses menjadi null supaya data
                    // sentinel lama bisa dibersihkan, bukan dianggap kosong.
                    $data[$dbKey] = $this->normalizeDate($value, $rowNumber);

                    continue;
                }

                if ($dbKey === 'szStatus') {
                    $value = strtoupper(trim((string) $value));
                }

                $data[$dbKey] = $value;
            }

            if (empty($data)) {
                continue;
            }

            $this->validateRow($data, $rowNumber);

            $bosId = $data['BOSnetszProductId'];
            $bosKey = strtolower($bosId);
            if (isset($seenBosIds[$bosKey])) {
                throw ValidationException::withMessages([
                    'file' => ["Baris {$rowNumber}: BOSnetszProductId '{$bosId}' duplikat di dalam file."],
                ]);
            }
            $seenBosIds[$bosKey] = $rowNumber;

            $this->deriveUomConversion($data);

            $data = $this->user->depotAttributes($data);

            $sapId = $data['SAPszProductId'] ?? null;
            $barcode = $data['szBarcode'] ?? null;

            // Kunci baris saat mencari supaya import paralel tidak membuat
            // dua baris untuk BOS ID yang sama (diperkuat unique index).
            $existing = Npn::query()
                ->where('BOSnetszProductId', $bosId)
                ->lockForUpdate()
                ->first();

            // SAP ID dan barcode tidak unik per produk BOSnet: dua produk
            // berbeda (mis. CSP4OK dan CSP4O) bisa berbagi salah satunya.
            // Fallback ini hanya boleh mengisi baris legacy yang BOS ID-nya
            // masih kosong; kalau baris yang cocok sudah punya BOS ID lain,
            // itu produk berbeda dan harus dibuat sebagai baris baru. Dulu
            // baris kedua menimpa baris pertama sehingga salah satu produk
            // hilang dari NPN dan tidak pernah muncul di picker.
            if (! $existing && ! empty($sapId)) {
                $existing = $this->findLegacyMatch('SAPszProductId', $sapId, $bosId);
            }
            if (! $existing && ! empty($barcode)) {
                $existing = $this->findLegacyMatch('szBarcode', $barcode, $bosId);
            }

            if ($existing) {
                // NPN adalah master global: kode_depo hanya provenance importer
                // pertama. Import dari depo lain tidak boleh memindahkan
                // kepemilikan baris yang sudah ada.
                if (! empty($existing->kode_depo)) {
                    unset($data['kode_depo'], $data['nama_depo']);
                }
                $existing->update($data);
                $this->updated++;
            } else {
                $data['created_by'] = $this->user->id;
                Npn::create($data);
                $this->imported++;
            }
        }
    }

    private function assertRequiredHeaders(Collection $collection): void
    {
        $firstRow = $collection->first();
        $keys = $firstRow instanceof Collection
            ? $firstRow->keys()->all()
            : array_keys((array) $firstRow);

        $keys = array_map(fn (mixed $key): string => $this->normalizeHeader((string) $key), $keys);
        $required = array_diff(array_keys($this->headingMap), self::OPTIONAL_HEADERS);
        $missingKeys = array_values(array_diff($required, $keys));

        if ($missingKeys !== []) {
            $missing = array_map(fn (string $key): string => $this->headingMap[$key], $missingKeys);

            throw ValidationException::withMessages([
                'file' => ['Header wajib tidak ditemukan: '.implode(', ', $missing).'.'],
            ]);
        }
    }

    private function normalizeHeader(string $key): string
    {
        // Buang BOM yang kadang tertinggal di sel pertama file CSV/XLSX.
        $key = preg_replace('/^\xEF\xBB\xBF/', '', ltrim($key)) ?? $key;
        $key = strtolower(trim($key));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $key), '_');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateRow(array $data, int $rowNumber): void
    {
        $bosId = $data['BOSnetszProductId'] ?? null;

        if (! is_string($bosId) || trim($bosId) === '') {
            throw ValidationException::withMessages([
                'file' => ["Baris {$rowNumber}: BOSnetszProductId wajib diisi."],
            ]);
        }

        foreach (self::MAX_LENGTHS as $field => $maxLength) {
            $value = $data[$field] ?? null;
            if ($value !== null && mb_strlen((string) $value) > $maxLength) {
                throw ValidationException::withMessages([
                    'file' => ["Baris {$rowNumber}: {$field} melebihi {$maxLength} karakter."],
                ]);
            }
        }

        $status = $data['szStatus'] ?? null;
        if ($status !== null && ! in_array($status, self::VALID_STATUSES, true)) {
            throw ValidationException::withMessages([
                'file' => ["Baris {$rowNumber}: szStatus '{$status}' tidak dikenal."],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function deriveUomConversion(array &$data): void
    {
        if (array_key_exists('decUomConversion1', $data)) {
            return;
        }

        // Samakan urutan fallback dengan Npn::pcConversion(): BOSnet dulu,
        // baru SAP. Tanpa ini baris hasil import punya conversion NULL dan
        // receiving manual tidak bisa menghitung qty pcs.
        foreach (['BOSnetdecUom', 'SAPdecUom'] as $source) {
            $candidate = $data[$source] ?? null;
            if ($candidate === null || ! is_numeric(trim((string) $candidate))) {
                continue;
            }

            $conversion = (float) trim((string) $candidate);
            if ($conversion > 0) {
                $data['decUomConversion1'] = $conversion;

                return;
            }
        }
    }

    private function normalizeDate(mixed $value, int $rowNumber): ?string
    {
        try {
            if ($value instanceof DateTimeInterface) {
                $date = Carbon::instance($value);
            } elseif (is_numeric($value)) {
                $date = $this->dateFromNumeric((float) $value);
            } else {
                $text = trim((string) $value);

                if ($text === '' || $text === '0') {
                    return null;
                }

                if (preg_match('/^(8888|9999)$/', $text) === 1) {
                    $date = Carbon::createFromFormat('Y-m-d H:i:s', "{$text}-12-31 00:00:00");
                } elseif (preg_match('/^\d{8}$/', $text) === 1) {
                    $date = Carbon::createFromFormat('Ymd', $text)->startOfDay();
                } elseif (is_numeric($text)) {
                    $date = $this->dateFromNumeric((float) $text);
                } else {
                    $date = Carbon::parse($text);
                }
            }
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'file' => ["Baris {$rowNumber}: dtmValidEnd '{$value}' bukan tanggal yang valid."],
            ]);
        }

        if ($date === null || $date->year <= 1970) {
            return null;
        }

        return $date->toDateTimeString();
    }

    private function dateFromNumeric(float $value): ?Carbon
    {
        if ($value <= 0) {
            return null;
        }

        // Nilai 20260301 sering muncul sebagai angka, bukan serial Excel.
        if ($value >= 10000000 && $value <= 99991231) {
            return Carbon::createFromFormat('Ymd', (string) (int) $value)->startOfDay();
        }

        return Carbon::instance(ExcelDate::excelToDateTimeObject($value));
    }

    /**
     * Cari baris lama yang boleh di-update lewat SAP ID/barcode.
     *
     * Kalau file import membawa BOS ID, hanya baris tanpa BOS ID yang boleh
     * dicocokkan lewat kolom sekunder. Baris dengan BOS ID berbeda adalah
     * produk lain dan tidak boleh ditimpa.
     */
    private function findLegacyMatch(string $column, string $value, ?string $bosId): ?Npn
    {
        $query = Npn::query()->where($column, $value);

        if (! empty($bosId)) {
            $query->where(function ($q): void {
                $q->whereNull('BOSnetszProductId')
                    ->orWhere('BOSnetszProductId', '');
            });
        }

        return $query->first();
    }
}
