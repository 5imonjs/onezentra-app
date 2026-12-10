<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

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
        $count = (int) ($this->depot['unique_products'] ?? $this->depot['total'] ?? 0);
        $depot = $this->depot['nama_depo'] ?? $this->depot['kode_depo'] ?? '-';
        $weekStart = Carbon::parse($this->weekStart)->format('d/m/Y');
        $weekEnd = Carbon::parse($this->depot['week_end'] ?? $this->weekStart)->format('d/m/Y');

        return new Envelope(
            subject: "[Pengingat] {$count} produk kritis · {$depot} · {$weekStart} s/d {$weekEnd}",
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
