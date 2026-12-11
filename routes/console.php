<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hapus token mobile kedaluwarsa setiap hari agar tabel
// personal_access_tokens tidak menumpuk (mobile login per-perangkat).
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Generate wave opname expired setiap Senin pagi: rantai roll-forward
// mingguan tidak boleh bergantung seseorang mengingat klik "Generate".
Schedule::command('opname-expired:generate')->weeklyOn(1, '06:00');

// Pengingat otomatis proses yang terlambat > 30 menit (SJ/gate/RK).
// withoutOverlapping mencegah dua run mengirim email ganda untuk dokumen sama.
Schedule::command('reminders:send-overdue')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// ETA yang ditentukan planner sudah lewat tapi kendaraan belum check-in.
Schedule::command('reminders:send-eta-overdue')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Ringkasan produk berstatus KRITIS per depo. Dikirim sekali pagi agar
// pengingat tidak menjadi spam; penerima diatur di menu Penerima Email.
// Zona waktu eksplisit supaya tidak ikut APP_TIMEZONE server (default UTC):
// tanpa ini `dailyAt('07:00')` benar-benar jalan 07:00 UTC = 14:00 WIB.
Schedule::command('reminders:send-critical-stock')
    ->dailyAt('07:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();
