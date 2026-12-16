<!DOCTYPE html>
<html>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; line-height: 1.5;">
    <div style="max-width: 720px; margin: 0 auto; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden;">
        @php
            $formatDate = static fn ($value): string => filled($value)
                ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y')
                : '-';
        @endphp
        <div style="background-color: #7c2d12; background-image: linear-gradient(to right, #7c2d12, #c2410c); padding: 24px; color: #ffffff;">
            <h1 style="margin: 0; font-size: 20px; color: #ffffff;">⚠️ Pengingat Produk Kritis</h1>
            <p style="margin: 4px 0 0; color: #ffedd5; font-size: 13px;">
                {{ $depot['nama_depo'] ?? $depot['kode_depo'] }}
                · {{ $formatDate($weekStart) }} s/d {{ $formatDate($depot['week_end'] ?? $weekStart) }}
            </p>
        </div>
        <div style="padding: 24px;">
            <p style="margin: 0 0 4px; font-size: 15px;">
                <strong>{{ $depot['unique_products'] ?? $depot['total'] }} produk</strong>
                · {{ $depot['total'] }} baris
                · <strong>{{ number_format((float) ($depot['total_qty_crt'] ?? 0), 0, ',', '.') }} CRT</strong>
                + <strong>{{ number_format((float) ($depot['total_qty_pcs'] ?? 0), 0, ',', '.') }} PCS</strong>
            </p>
            <p style="margin: 0 0 8px; color: #b45309; font-size: 13px;">
                Mohon menjadi perhatian dan action plan Bapak/Ibu Leader.
            </p>

            <table style="width: 100%; border-collapse: collapse; margin-top: 16px; font-size: 13px;">
                <thead>
                    <tr style="background: #fff7ed;">
                        <th style="padding: 8px; text-align: left; border-bottom: 2px solid #fed7aa;">Produk</th>
                        <th style="padding: 8px; text-align: left; border-bottom: 2px solid #fed7aa;">Expired</th>
                        <th style="padding: 8px; text-align: right; border-bottom: 2px solid #fed7aa;">Sisa Hari</th>
                        <th style="padding: 8px; text-align: right; border-bottom: 2px solid #fed7aa;">Qty CRT</th>
                        <th style="padding: 8px; text-align: right; border-bottom: 2px solid #fed7aa;">Qty PCS</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (($depot['rows'] ?? []) as $row)
                        @php($isUrgent = ($row['sisa_hari'] ?? null) !== null && (int) $row['sisa_hari'] <= 7)
                        <tr>
                            <td style="padding: 8px; border-bottom: 1px solid #f1f5f9;">
                                <strong>{{ $row['kode_barang'] }}</strong>
                                @if (! empty($row['nama_barang']))
                                    <br><span style="color: #64748b;">{{ $row['nama_barang'] }}</span>
                                @endif
                            </td>
                            <td style="padding: 8px; border-bottom: 1px solid #f1f5f9;">{{ $formatDate($row['expired_date'] ?? null) }}</td>
                            <td style="padding: 8px; text-align: right; border-bottom: 1px solid #f1f5f9;{{ $isUrgent ? ' color: #b91c1c; font-weight: bold;' : '' }}">
                                {{ $row['sisa_hari'] ?? '-' }}
                            </td>
                            <td style="padding: 8px; text-align: right; border-bottom: 1px solid #f1f5f9;">
                                {{ number_format((float) ($row['qty_crt'] ?? 0), 0, ',', '.') }}
                            </td>
                            <td style="padding: 8px; text-align: right; border-bottom: 1px solid #f1f5f9;">
                                {{ number_format((float) ($row['qty_pcs'] ?? 0), 0, ',', '.') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if (($depot['total'] ?? 0) > ($depot['shown'] ?? 0))
                <p style="margin: 12px 0 0; font-size: 12px; color: #64748b;">
                    Menampilkan {{ $depot['shown'] }} dari {{ $depot['total'] }} baris. Lihat
                    Monitoring Kedaluwarsa untuk daftar lengkap.
                </p>
            @endif

            <p style="margin: 20px 0 0; font-size: 12px; color: #64748b;">
                Email dikirim otomatis — harap tidak membalas email ini.
            </p>
        </div>
    </div>
</body>
</html>
