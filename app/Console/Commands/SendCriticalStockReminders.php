<?php

namespace App\Console\Commands;

use App\Mail\CriticalStockNotification;
use App\Services\EmailNotificationService;
use App\Services\Reminder\CriticalStockReminderService;
use Illuminate\Console\Command;

class SendCriticalStockReminders extends Command
{
    protected $signature = 'reminders:send-critical-stock';

    protected $description = 'Kirim email pengingat otomatis untuk produk berstatus KRITIS per depo';

    /** Batas baris per email agar email tidak membengkak. */
    private const MAX_ROWS_PER_DEPOT = 50;

    public function handle(
        CriticalStockReminderService $criticalStock,
        EmailNotificationService $emails,
    ): int {
        $weekStart = $criticalStock->latestWeekStart();

        if ($weekStart === null) {
            $this->info('Tidak ada produk kritis untuk diingatkan.');

            return self::SUCCESS;
        }

        $sent = 0;

        foreach ($criticalStock->depotCodes($weekStart) as $kodeDepo) {
            $depot = $criticalStock->depotSummary($weekStart, $kodeDepo, self::MAX_ROWS_PER_DEPOT);

            if ((int) $depot['total'] === 0) {
                continue;
            }

            $emails->send(
                'opname_expired',
                'critical_reminder',
                (object) ['id' => $depot['context_id']],
                new CriticalStockNotification($weekStart, $depot),
                $kodeDepo,
            );

            $sent++;
        }

        $this->info("Pengingat produk kritis dikirim: {$sent} depo.");

        return self::SUCCESS;
    }
}
