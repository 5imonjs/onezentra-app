<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengecualian penerimaan email untuk satu user.
 *
 * `document_type` / `trigger` bernilai {@see self::ALL} berarti berlaku untuk
 * semua dokumen/trigger. Email user yang cocok tidak akan dimasukkan ke daftar
 * penerima, walau ia anggota role yang terdaftar di `email_recipients`.
 */
class EmailOptOut extends Model
{
    /** Sentinel "berlaku untuk semua dokumen/trigger". */
    public const ALL = '*';

    protected $fillable = ['user_id', 'document_type', 'trigger'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Email (lowercase) yang dikecualikan untuk pasangan dokumen + trigger ini.
     * Pencocokan memakai email karena resolusi role mengembalikan alamat, bukan
     * model user; `users.email` unik sehingga aman dipakai sebagai kunci.
     *
     * @return list<string>
     */
    public static function excludedEmails(string $documentType, string $trigger): array
    {
        return static::query()
            ->whereIn('document_type', [$documentType, self::ALL])
            ->whereIn('trigger', [$trigger, self::ALL])
            ->with('user:id,email')
            ->get()
            ->map(fn (EmailOptOut $optOut): string => mb_strtolower(trim((string) $optOut->user?->email)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
