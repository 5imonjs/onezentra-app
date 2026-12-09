<!DOCTYPE html>
<html>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; line-height: 1.5;">
    <div style="max-width: 720px; margin: 0 auto; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden;">
        <div style="background: linear-gradient(to right, #7c2d12, #c2410c); padding: 24px; color: #fff;">
            <h1 style="margin: 0; font-size: 20px;">⚠️ Pengingat Produk Kritis</h1>
            <p style="margin: 4px 0 0; color: #ffedd5; font-size: 13px;">
                ONEZENTRA Warehouse Management · {{ $depot['nama_depo'] ?? $depot['kode_depo'] }} · Minggu {{ $weekStart }}
            </p>
        </div>
        <div style="padding: 24px;">
            <p>Halo,</p>
            <p>
                Terdapat <strong>{{ $depot['total'] }}</strong> produk berstatus
                <strong style="color: #c2410c;">KRITIS</strong>
                dengan total <strong>{{ number_format((float) ($depot['total_qty_crt'] ?? 0), 0, ',', '.') }} CRT</strong>.
                Segera lakukan pengiriman, retur, atau tindakan lain sebelum produk melewati tanggal kedaluwarsa.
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
                        <tr>
                            <td style="padding: 8px; border-bottom: 1px solid #f1f5f9;">
                                <strong>{{ $row['kode_barang'] }}</strong>
                                @if (! empty($row['nama_barang']))
                                    <br><span style="color: #64748b;">{{ $row['nama_barang'] }}</span>
                                @endif
                            </td>
                            <td style="padding: 8px; border-bottom: 1px solid #f1f5f9;">
                                {{ $row['expired_date'] ?? '-' }}
                            </td>
                            <td style="padding: 8px; text-align: right; border-bottom: 1px solid #f1f5f9;">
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
                <p style="margin-top: 12px; font-size: 12px; color: #64748b;">
                    Menampilkan {{ $depot['shown'] }} dari {{ $depot['total'] }} produk. Buka Monitoring Kedaluwarsa untuk daftar lengkap.
                </p>
            @endif

            <p style="margin-top: 20px;">
                Pengingat ini dikirim otomatis setiap pagi selama masih ada produk berstatus KRITIS.
                Penerima dapat diatur pada menu <strong>Penerima Email</strong> (Monitoring Kedaluwarsa →
                Pengingat produk kritis).
            </p>
            <p style="margin-top: 8px; font-size: 12px; color: #64748b;">Email ini dikirim otomatis oleh sistem.</p>
        </div>
    </div>
</body>
</html>
