<?php

namespace App\Support;

use App\Models\Npn;

/**
 * Resolusi nama produk dari master NPN.
 *
 * `receiving_items.nama_barang` mewarisi fallback import
 * `ReceivingItemImport` ke `npn.szShortDescription`, yang berformat
 * "SKU/NAMA" atau "ALIAS-SKU-NAMA". Export butuh nama bersih, sementara
 * detail mentah tetap disimpan sebagai kolom terpisah agar bisa diaudit.
 */
class ProductNameResolver
{
    /** @var array<string, string>|null */
    private ?array $details = null;

    /**
     * Detail mentah dari master (fallback ke nama transaksi bila master
     * belum mengenal kode tersebut).
     */
    public function detail(?string $kodeBarang, ?string $fallback = null): string
    {
        $kode = trim((string) $kodeBarang);
        $detail = $this->detailMap()[$kode] ?? null;

        if ($detail !== null && $detail !== '') {
            return $detail;
        }

        $fallback = trim((string) $fallback);

        if ($fallback !== '') {
            return $fallback;
        }

        return $kode;
    }

    /** Nama bersih tanpa prefix SKU/alias. */
    public function name(?string $kodeBarang, ?string $fallback = null): string
    {
        $clean = self::clean($this->detail($kodeBarang, $fallback));

        if ($clean !== '') {
            return $clean;
        }

        $kode = trim((string) $kodeBarang);

        return $kode !== '' ? $kode : '-';
    }

    /**
     * Alias/SKU pendek dari detail master: bagian antara "/" dan "-" pertama.
     *
     * Contoh: "GKAOG5/AJTSZ-Garuda Kacang Atom Original -33g" → "AJTSZ".
     * Null bila detail tidak berpola "SKU/ALIAS-NAMA" (mis. nama langsung
     * setelah "/" atau tanpa alias).
     */
    public function alias(?string $kodeBarang, ?string $fallback = null): ?string
    {
        return self::aliasFromDetail($this->detail($kodeBarang, $fallback));
    }

    /**
     * "New Name" = kode di DEPAN "/" pada detail master (nickname baru).
     *
     * Contoh: "GKAOG5/AJTSZ-Garuda Kacang Atom Original -33g" → "GKAOG5".
     */
    public function newName(?string $kodeBarang, ?string $fallback = null): ?string
    {
        return self::newNameFromDetail($this->detail($kodeBarang, $fallback));
    }

    public static function newNameFromDetail(?string $value): ?string
    {
        $detail = trim((string) $value);

        $slash = strpos($detail, '/');
        if ($slash === false || $slash === 0) {
            return null;
        }

        $prefix = trim(substr($detail, 0, $slash));

        // Kode asli tanpa spasi (GKAOG5, DBBCO5, GTCOG4). Nama produk yang
        // kebetulan mengandung "/" (mis. "250/230gr") harus ditolak.
        return preg_match('/^[A-Z][A-Z0-9_.\-]{1,29}$/', $prefix) ? $prefix : null;
    }

    public static function aliasFromDetail(?string $value): ?string
    {
        $detail = trim((string) $value);

        $slash = strpos($detail, '/');
        if ($slash === false) {
            return null;
        }

        $rest = ltrim(substr($detail, $slash + 1));
        $dash = strpos($rest, '-');

        if ($rest === '' || $dash === false || $dash === 0) {
            return null;
        }

        $alias = trim(substr($rest, 0, $dash));

        // Alias asli selalu kode pendek TANPA spasi (AJTSZ, AJTF8Z, APC).
        // Potongan nama seperti "Garuda Ting Ting Bar Pouch" harus ditolak.
        return preg_match('/^[A-Z][A-Z0-9_.]{1,19}$/', $alias) ? $alias : null;
    }

    /**
     * "SKU/NAMA" → "NAMA", lalu "ALIAS-NAMA" → "NAMA".
     *
     * Prefix hanya dipotong bila berbentuk kode (tanpa spasi). Bagian kanan
     * harus diawali huruf, sehingga nama seperti "250/230gr" tidak ikut
     * terpotong.
     */
    public static function clean(?string $value): string
    {
        $name = trim((string) $value);

        if ($name === '') {
            return '';
        }

        if (preg_match('/^[A-Z0-9_.\-]{2,30}\s*\/\s*([A-Za-z].*)$/', $name, $matches)) {
            $name = trim($matches[1]);
        }

        if (preg_match('/^((?=.*[A-Z])(?=.*[0-9])[A-Z0-9]{2,10})\s*-\s*(.+)$/', $name, $matches)) {
            $name = trim($matches[2]);
        }

        return $name;
    }

    /**
     * @return array<string, string>
     */
    private function detailMap(): array
    {
        if ($this->details !== null) {
            return $this->details;
        }

        $this->details = [];

        Npn::query()
            ->select(['BOSnetszProductId', 'SAPszProductId', 'szNickName', 'szNickNameNew', 'szShortDescription'])
            ->orderBy('id')
            ->cursor()
            ->each(function (Npn $npn): void {
                $detail = trim((string) $npn->szShortDescription);

                if ($detail === '') {
                    return;
                }

                foreach ([$npn->BOSnetszProductId, $npn->SAPszProductId, $npn->szNickName, $npn->szNickNameNew] as $code) {
                    $code = trim((string) $code);

                    // Kode duplikat: baris pertama menang agar hasil
                    // deterministik walau master punya data ganda.
                    if ($code !== '' && ! isset($this->details[$code])) {
                        $this->details[$code] = $detail;
                    }
                }
            });

        return $this->details;
    }
}
