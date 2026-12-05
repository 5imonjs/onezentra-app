@extends('layouts.email', ['headerBg' => '#1e3a8a', 'headerSubColor' => '#bfdbfe'])

@section('title', 'Rencana Kirim Baru')

@section('content')
    <p style="margin: 0 0 16px; font-size: 14px; line-height: 1.6;">
        Halo,<br><br>
        Rencana kirim baru telah dibuat oleh
        <strong>{{ $rencanaKirim->creator?->full_name ?? 'Admin Planner' }}</strong>
        dan siap ditindaklanjuti. Berikut ringkasan dokumennya.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; font-size: 14px;">
        <tr>
            <td style="padding: 10px 12px; width: 170px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Tanggal RKH</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ optional($rencanaKirim->rkh_date)->format('d/m/Y') ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">No. PO Transporter</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $rencanaKirim->po_transporter ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Driver / Nopol</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $rencanaKirim->driver_name ?? '-' }} / {{ $rencanaKirim->nopol ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Tujuan</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ $rencanaKirim->destination_name ?? '-' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569;">Total Qty</td>
            <td style="padding: 10px 12px; border: 1px solid #e2e8f0; font-weight: 600;">{{ number_format((float) ($rencanaKirim->total_qty ?? 0), 2, ',', '.') }}</td>
        </tr>
    </table>

    @if(($items ?? null) && count($items) > 0)
        <h3 style="margin: 24px 0 4px; font-size: 14px; color: #0f172a;">Daftar Barang</h3>
        <p style="margin: 0 0 8px; font-size: 12px; color: #64748b;">{{ count($items) }} item dalam rencana kirim ini.</p>

        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; font-size: 13px;">
            <thead>
                <tr style="background: #f1f5f9; color: #334155;">
                    <th style="padding: 9px 10px; text-align: left; border: 1px solid #e2e8f0; width: 36px;">No</th>
                    <th style="padding: 9px 10px; text-align: left; border: 1px solid #e2e8f0;">Kode</th>
                    <th style="padding: 9px 10px; text-align: left; border: 1px solid #e2e8f0;">Nama Barang</th>
                    <th style="padding: 9px 10px; text-align: right; border: 1px solid #e2e8f0; width: 90px;">Qty</th>
                    <th style="padding: 9px 10px; text-align: left; border: 1px solid #e2e8f0; width: 76px;">Satuan</th>
                </tr>
            </thead>
            <tbody>
                @foreach($items as $i => $item)
                    <tr style="background: {{ $i % 2 === 0 ? '#ffffff' : '#f8fafc' }};">
                        <td style="padding: 9px 10px; border: 1px solid #e2e8f0; color: #64748b;">{{ $i + 1 }}</td>
                        <td style="padding: 9px 10px; border: 1px solid #e2e8f0; font-family: Consolas, Menlo, monospace; font-size: 12px;">{{ $item->kode_barang ?? '-' }}</td>
                        <td style="padding: 9px 10px; border: 1px solid #e2e8f0;">{{ $item->nama_barang ?? '-' }}</td>
                        <td style="padding: 9px 10px; border: 1px solid #e2e8f0; text-align: right; font-variant-numeric: tabular-nums;">{{ number_format((float) ($item->jumlah ?? 0), 2, ',', '.') }}</td>
                        <td style="padding: 9px 10px; border: 1px solid #e2e8f0;">{{ $item->satuan ?? '-' }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr style="background: #e2e8f0; font-weight: 700; color: #0f172a;">
                    <td colspan="3" style="padding: 10px; border: 1px solid #cbd5e1; text-align: right;">Total Qty</td>
                    <td style="padding: 10px; border: 1px solid #cbd5e1; text-align: right; font-variant-numeric: tabular-nums;">{{ number_format((float) ($rencanaKirim->total_qty ?? 0), 2, ',', '.') }}</td>
                    <td style="padding: 10px; border: 1px solid #cbd5e1;"></td>
                </tr>
            </tfoot>
        </table>
    @endif

    <div style="margin-top: 20px; padding: 12px 16px; background: #eff6ff; border-left: 4px solid #2563eb; border-radius: 4px;">
        <p style="margin: 0; font-size: 13px; line-height: 1.6; color: #1e40af;">
            Silakan buka menu <strong>Rencana Kirim</strong> di aplikasi ONEZENTRA untuk melihat detail dan melanjutkan proses berikutnya.
        </p>
    </div>
@endsection
