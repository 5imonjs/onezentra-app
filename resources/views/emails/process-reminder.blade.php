@extends('layouts.email', ['headerBg' => '#b45309', 'headerSubColor' => '#fde68a'])

@section('title', 'Pengingat Proses Tertunda')

@section('content')
    <p style="margin: 0 0 16px; font-size: 14px; line-height: 1.6;">
        Halo,<br><br>
        Proses berikut belum diselesaikan dan memerlukan tindakan Anda.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; font-size: 14px;">
        <tr>
            <td style="padding: 10px 12px; width: 170px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Proses</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $processLabel }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Dokumen</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600; font-family: Consolas, Menlo, monospace; font-size: 13px;">{{ $documentTitle }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Depo</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $depot }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Tertunda</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0;">
                <span style="display: inline-block; padding: 3px 10px; border-radius: 999px; background: #fef3c7; color: #92400e; font-size: 12px; font-weight: 700;">{{ $elapsedMinutes }} menit</span>
            </td>
        </tr>
    </table>

    <div style="margin-top: 20px; padding: 12px 16px; background: #fffbeb; border-left: 4px solid #f59e0b; border-radius: 4px;">
        <p style="margin: 0; font-size: 13px; line-height: 1.6; color: #92400e;">
            Silakan buka aplikasi <strong>ONEZENTRA</strong> dan selesaikan proses ini sesuai alur yang berlaku.
        </p>
    </div>

    <p style="margin: 16px 0 0; font-size: 12px; line-height: 1.6; color: #64748b;">
        Pengingat ini dikirim otomatis maksimal sekali setiap 2 jam per dokumen.
    </p>
@endsection
