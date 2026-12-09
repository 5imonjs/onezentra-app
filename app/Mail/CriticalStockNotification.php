<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CriticalStockNotification extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $depot  Ringkasan satu depo dari CriticalStockReminderService.
     */
    public function __construct(
        public string $weekStart,
        public array $depot,
    ) {}

    public function envelope(): Envelope
    {
        $count = (int) ($this->depot['total'] ?? 0);
        $depot = $this->depot['nama_depo'] ?? $this->depot['kode_depo'] ?? '-';

        return new Envelope(
            subject: "[Pengingat] {$count} produk kritis di {$depot} — minggu {$this->weekStart}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.critical-stock-notification',
            with: [
                'weekStart' => $this->weekStart,
                'depot' => $this->depot,
            ],
        );
    }
}
