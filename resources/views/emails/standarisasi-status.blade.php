@php
    $status = $standarisasi->status ?? 'pending';
    $isApproved = $status === 'approved';
    $isRejected = $status === 'rejected';
    $statusLabel = $isApproved ? 'Disetujui' : ($isRejected ? 'Ditolak' : 'Diajukan');
    $actionLabel = $isApproved ? 'disetujui' : ($isRejected ? 'ditolak' : 'diajukan');
    $badgeLabel = $isApproved ? 'DISETUJUI' : ($isRejected ? 'DITOLAK' : 'MENUNGGU PERSETUJUAN');
    $headerBg = $isApproved ? '#166534' : ($isRejected ? '#991b1b' : '#b45309');
    $headerSubColor = $isApproved ? '#bbf7d0' : ($isRejected ? '#fecaca' : '#fde68a');
    $accentColor = $isApproved ? '#15803d' : ($isRejected ? '#b91c1c' : '#b45309');
    $badgeBg = $isApproved ? '#dcfce7' : ($isRejected ? '#fee2e2' : '#fef3c7');
    $badgeColor = $isApproved ? '#166534' : ($isRejected ? '#991b1b' : '#92400e');
    $productName = $standarisasi->npn?->szNickName ?? $standarisasi->npn?->BOSnetszProductId ?? '-';
    $actorEmail = $isApproved || $isRejected
        ? ($standarisasi->approved_by_email ?? $standarisasi->requested_by_email ?? '-')
        : ($standarisasi->requested_by_email ?? '-');
    $eventAt = $isApproved || $isRejected
        ? ($standarisasi->updated_at ?? $standarisasi->created_at)
        : $standarisasi->created_at;
@endphp

@extends('layouts.email', ['headerBg' => $headerBg, 'headerSubColor' => $headerSubColor])

@section('title', 'Standarisasi Tumpukan '.$statusLabel)

@section('content')
    <p style="margin: 0 0 16px; font-size: 14px; line-height: 1.6;">
        Halo,<br><br>
        Pengajuan standarisasi tumpukan untuk produk <strong>{{ $productName }}</strong>
        telah <strong style="color: {{ $accentColor }};">{{ $actionLabel }}</strong>
        @if($actorEmail && $actorEmail !== '-')
            oleh <strong>{{ $actorEmail }}</strong>
        @endif
        pada <strong>{{ optional($eventAt)->format('d/m/Y H:i') ?? '-' }}</strong>.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; font-size: 14px;">
        <tr>
            <td style="padding: 10px 12px; width: 170px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Kode Produk (BOSnet)</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600; font-family: Consolas, Menlo, monospace; font-size: 13px;">{{ $standarisasi->npn?->BOSnetszProductId ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Nama Produk</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $productName }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Tier</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $standarisasi->tier ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Tinggi Tumpukan</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $standarisasi->tinggi_tumpukan ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Total Tier &times; Tinggi</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $standarisasi->total_tier_tinggi ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Depo</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $standarisasi->nama_depo ?? $standarisasi->kode_depo ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Status</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0;">
                <span style="display: inline-block; padding: 3px 10px; border-radius: 999px; background: {{ $badgeBg }}; color: {{ $badgeColor }}; font-size: 12px; font-weight: 700;">{{ $badgeLabel }}</span>
            </td>
        </tr>
    </table>

    <div style="margin-top: 20px; padding: 12px 16px; background: #f8fafc; border-left: 4px solid {{ $accentColor }}; border-radius: 4px;">
        <p style="margin: 0; font-size: 13px; line-height: 1.6; color: #334155;">
            @if($status === 'pending')
                Silakan tinjau pengajuan ini melalui menu <strong>Standarisasi Tumpukan</strong> di aplikasi ONEZENTRA.
            @elseif($isApproved)
                Standarisasi tumpukan ini sudah disetujui dan dapat digunakan sebagai acuan penataan barang.
            @else
                Pengajuan ini ditolak. Silakan periksa kembali data tumpukan dan ajukan ulang jika diperlukan.
            @endif
        </p>
    </div>
@endsection
