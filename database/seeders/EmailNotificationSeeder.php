<?php

namespace Database\Seeders;

use App\Models\EmailRecipient;
use Illuminate\Database\Seeder;

class EmailNotificationSeeder extends Seeder
{
    public function run(): void
    {
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'created', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima rencana kirim', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'created', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'cheker'],
            ['label' => 'CC cheker depo penerima', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'cancelled', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima pembatalan rencana kirim', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'cancelled', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'cheker'],
            ['label' => 'CC cheker depo pembatalan rencana kirim', 'is_active' => true]
        );

        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'validated', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima hasil validasi dokumen', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'validated', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi', 'is_active' => true]
        );
        // Barang di luar rencana: dilaporkan operator lapangan (termasuk dari
        // aplikasi mobile) dan keputusannya dikirim balik ke planner/BLC.
        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'extra_item', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima laporan barang luar rencana', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'extra_item', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi laporan barang luar rencana', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'extra_item_decision', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima keputusan barang luar rencana', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'extra_item_decision', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi keputusan barang luar rencana', 'is_active' => true]
        );

        EmailRecipient::updateOrCreate(
            ['document_type' => 'receiving', 'trigger' => 'completed', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima info selesai bongkar', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'receiving', 'trigger' => 'completed', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi info selesai bongkar', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'gate', 'trigger' => 'checked_in', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima info check-in gate', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'gate', 'trigger' => 'checked_in', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi info check-in gate', 'is_active' => true]
        );

        // Pengingat keterlambatan proses: mengikuti pola penerima email yang
        // sudah dipakai tiap modul (BLC di TO, admin/cheker di CC). Admin bisa
        // mengubahnya lewat halaman Penerima Email.
        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'reminder', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima pengingat validasi terlambat', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'sj_ba', 'trigger' => 'reminder', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi pengingat validasi', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'gate', 'trigger' => 'reminder', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima pengingat gate terlambat', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'gate', 'trigger' => 'reminder', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi pengingat gate', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'reminder', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima pengingat rencana kirim', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'reminder', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'cheker'],
            ['label' => 'CC cheker depo pengingat rencana kirim', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'eta_overdue', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC penerima pengingat ETA terlewat', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'rencana_kirim', 'trigger' => 'eta_overdue', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi pengingat ETA terlewat', 'is_active' => true]
        );

        // Selisih qty notifications
        EmailRecipient::updateOrCreate(
            ['document_type' => 'selisih', 'trigger' => 'selisih_qty', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi selisih qty', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'selisih', 'trigger' => 'selisih_qty', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi notifikasi selisih qty', 'is_active' => true]
        );

        // Standarisasi Tumpukan notifications
        EmailRecipient::updateOrCreate(
            ['document_type' => 'standarisasi_tumpukan', 'trigger' => 'submitted', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi standarisasi diajukan', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'standarisasi_tumpukan', 'trigger' => 'submitted', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi standarisasi diajukan', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'standarisasi_tumpukan', 'trigger' => 'approved', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi standarisasi disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'standarisasi_tumpukan', 'trigger' => 'approved', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi standarisasi disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'standarisasi_tumpukan', 'trigger' => 'rejected', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi standarisasi ditolak', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'standarisasi_tumpukan', 'trigger' => 'rejected', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
            ['label' => 'CC admin distribusi standarisasi ditolak', 'is_active' => true]
        );

        // Biaya THL notifications
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'submitted', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi pengajuan THL', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'submitted', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'cheker'],
            ['label' => 'CC cheker pengajuan THL', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'checked', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi THL diperiksa', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'checked', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'cheker'],
            ['label' => 'CC cheker THL diperiksa', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'rlh_approved', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi THL disetujui RLH', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'rlh_approved', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rlh'],
            ['label' => 'CC RLH notifikasi THL disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'approved', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi THL disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'approved', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rfah'],
            ['label' => 'CC RFAH notifikasi THL disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'rejected', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi THL ditolak', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'rejected', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rfah'],
            ['label' => 'CC RFAH notifikasi THL ditolak', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'revisi', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi THL revisi', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_thl', 'trigger' => 'revisi', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rfah'],
            ['label' => 'CC RFAH notifikasi THL revisi', 'is_active' => true]
        );

        // Biaya Retribusi notifications
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'submitted', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi pengajuan Retribusi', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'submitted', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'cheker'],
            ['label' => 'CC cheker pengajuan Retribusi', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'checked', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi Retribusi diperiksa', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'checked', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'cheker'],
            ['label' => 'CC cheker Retribusi diperiksa', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'rlh_approved', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi Retribusi disetujui RLH', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'rlh_approved', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rlh'],
            ['label' => 'CC RLH notifikasi Retribusi disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'approved', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi Retribusi disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'approved', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rfah'],
            ['label' => 'CC RFAH notifikasi Retribusi disetujui', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'rejected', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi Retribusi ditolak', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'rejected', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rfah'],
            ['label' => 'CC RFAH notifikasi Retribusi ditolak', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'revisi', 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
            ['label' => 'BLC notifikasi Retribusi revisi', 'is_active' => true]
        );
        EmailRecipient::updateOrCreate(
            ['document_type' => 'biaya_retribusi', 'trigger' => 'revisi', 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'rfah'],
            ['label' => 'CC RFAH notifikasi Retribusi revisi', 'is_active' => true]
        );

        // Opname expired: pengingat mingguan, sesi menunggu persetujuan,
        // keputusan approval (disetujui/revisi), dan pembatalan.
        $opnameKinds = [
            'completed' => 'selesai',
            'reminder' => 'pengingat',
            'critical_reminder' => 'produk kritis',
            'submitted' => 'menunggu persetujuan',
            'input_completed' => 'input selesai',
            'approved' => 'disetujui',
            'revisi' => 'perlu revisi',
            'cancelled' => 'dibatalkan',
        ];
        foreach ($opnameKinds as $trigger => $label) {
            EmailRecipient::updateOrCreate(
                ['document_type' => 'opname_expired', 'trigger' => $trigger, 'kode_depo' => null, 'field' => 'TO', 'recipient_type' => 'role', 'role_slug' => 'blc'],
                ['label' => "BLC notifikasi opname expired {$label}", 'is_active' => true]
            );
            EmailRecipient::updateOrCreate(
                ['document_type' => 'opname_expired', 'trigger' => $trigger, 'kode_depo' => null, 'field' => 'CC', 'recipient_type' => 'role', 'role_slug' => 'admin_distirbusi'],
                ['label' => "CC admin distribusi opname expired {$label}", 'is_active' => true]
            );
        }

        $this->command->info('Email notification defaults seeded.');
    }
}
