import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:onezentra_mobile/core/theme/app_theme.dart';
import 'package:onezentra_mobile/features/home/models/critical_stock_models.dart';
import 'package:onezentra_mobile/features/home/repositories/critical_stock_repository.dart';

String _formatQty(double value) {
  if (value == value.truncateToDouble()) {
    return value.toInt().toString();
  }
  return value.toString();
}

String _formatDate(String? raw) {
  var date = raw == null ? null : DateTime.tryParse(raw);
  if (date == null) {
    return raw ?? '-';
  }
  return '${date.day.toString().padLeft(2, '0')}/'
      '${date.month.toString().padLeft(2, '0')}/${date.year}';
}

String _sisaHariLabel(int? days) {
  if (days == null) {
    return '-';
  }
  if (days < 0) {
    return 'Lewat ${-days} hari';
  }
  if (days == 0) {
    return 'Hari ini';
  }
  return '$days hari lagi';
}

/// Popup peringatan produk KRITIS saat beranda pertama kali dibuka.
///
/// Hanya muncul sekali per hari dan hanya bila ada baris berstatus KRITIS,
/// sehingga tidak mengganggu operator yang membuka aplikasi berulang kali.
/// Tidak memakai push notification: data diambil dari API yang sama dengan
/// pengingat email agar isinya konsisten.
class CriticalStockPopup extends StatefulWidget {
  const CriticalStockPopup({super.key, this.repository});

  final CriticalStockRepository? repository;

  @override
  State<CriticalStockPopup> createState() => _CriticalStockPopupState();
}

class _CriticalStockPopupState extends State<CriticalStockPopup> {
  static const autoShownKey = 'critical_stock_last_shown';

  late final CriticalStockRepository _repository =
      widget.repository ?? CriticalStockRepository();
  bool _loading = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    if (_loading || !mounted) {
      return;
    }
    _loading = true;

    try {
      var summary = await _repository.fetch();
      if (!mounted || !summary.hasItems) {
        return;
      }
      await _maybeShow(summary);
    } on Object {
      // Popup bersifat informatif; kegagalan jaringan tidak boleh
      // mengganggu alur kerja beranda. Kartu proses tertunda tetap ada.
    } finally {
      _loading = false;
    }
  }

  Future<void> _maybeShow(CriticalStockSummary summary) async {
    var today = DateTime.now().toIso8601String().substring(0, 10);

    try {
      var prefs = await SharedPreferences.getInstance();
      if (prefs.getString(autoShownKey) == today) {
        return;
      }
      await prefs.setString(autoShownKey, today);
    } on Object {
      // Bila penyimpanan lokal gagal, tetap tampilkan sekali pada sesi ini;
      // lebih baik operator melihat peringatan daripada peringatan hilang.
    }

    if (!mounted) {
      return;
    }

    await showDialog<void>(
      context: context,
      builder: (dialogContext) => _CriticalStockDialog(summary: summary),
    );
  }

  @override
  Widget build(BuildContext context) => const SizedBox.shrink();
}

class _CriticalStockDialog extends StatelessWidget {
  const _CriticalStockDialog({required this.summary});

  final CriticalStockSummary summary;

  @override
  Widget build(BuildContext context) {
    var colors = context.colors;
    var maxWidth = MediaQuery.of(context).size.width - 48;

    return Dialog(
      insetPadding: const EdgeInsets.symmetric(horizontal: 20, vertical: 24),
      backgroundColor: colors.surfaceCard,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
      child: ConstrainedBox(
        constraints: BoxConstraints(
          maxWidth: maxWidth.clamp(280, 560).toDouble(),
          maxHeight: MediaQuery.of(context).size.height * 0.8,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 20, 12, 12),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Container(
                    width: 44,
                    height: 44,
                    decoration: BoxDecoration(
                      color: colors.criticalWell,
                      borderRadius: BorderRadius.circular(14),
                    ),
                    child: Icon(
                      Icons.warning_amber_rounded,
                      color: colors.critical,
                      size: 26,
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'Peringatan Produk Kritis',
                          style: TextStyle(
                            fontSize: 18,
                            fontWeight: FontWeight.w800,
                            color: colors.textPrimary,
                          ),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          '${summary.total} produk di ${summary.depotCount} depo · '
                          '${_formatQty(summary.totalQtyCrt)} CRT',
                          style: TextStyle(
                            fontSize: 12,
                            color: colors.criticalText,
                            fontWeight: FontWeight.w600,
                          ),
                        ),
                        if (summary.weekStart != null) ...[
                          const SizedBox(height: 2),
                          Text(
                            'Minggu ${_formatDate(summary.weekStart)}',
                            style: TextStyle(
                              fontSize: 11,
                              color: colors.textSecondary,
                            ),
                          ),
                        ],
                      ],
                    ),
                  ),
                  IconButton(
                    icon: const Icon(Icons.close_rounded),
                    tooltip: 'Tutup',
                    onPressed: () => Navigator.of(context).pop(),
                  ),
                ],
              ),
            ),
            Divider(height: 1, color: colors.border),
            Flexible(
              child: SingleChildScrollView(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Segera lakukan pengiriman, retur, atau tindakan lain sebelum '
                      'produk melewati tanggal kedaluwarsa.',
                      style: TextStyle(
                        fontSize: 12,
                        color: colors.textSecondary,
                      ),
                    ),
                    const SizedBox(height: 10),
                    ...summary.items.map((item) => _CriticalStockTile(item: item)),
                  ],
                ),
              ),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 8, 20, 20),
              child: FilledButton(
                onPressed: () => Navigator.of(context).pop(),
                style: FilledButton.styleFrom(
                  backgroundColor: colors.critical,
                  foregroundColor: Colors.white,
                ),
                child: const Text('Mengerti'),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _CriticalStockTile extends StatelessWidget {
  const _CriticalStockTile({required this.item});

  final CriticalStockItem item;

  @override
  Widget build(BuildContext context) {
    var colors = context.colors;

    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: colors.criticalWell,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: colors.critical.withValues(alpha: 0.25)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      item.kodeBarang,
                      style: TextStyle(
                        fontSize: 13,
                        fontWeight: FontWeight.w800,
                        color: colors.textPrimary,
                      ),
                    ),
                    if (item.namaBarang != null)
                      Text(
                        item.namaBarang!,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(
                          fontSize: 12,
                          color: colors.textSecondary,
                        ),
                      ),
                  ],
                ),
              ),
              const SizedBox(width: 8),
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 8,
                  vertical: 3,
                ),
                decoration: BoxDecoration(
                  color: colors.critical.withValues(alpha: 0.15),
                  borderRadius: BorderRadius.circular(999),
                ),
                child: Text(
                  _sisaHariLabel(item.sisaHari),
                  style: TextStyle(
                    fontSize: 11,
                    fontWeight: FontWeight.w700,
                    color: colors.criticalText,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          Wrap(
            spacing: 12,
            runSpacing: 4,
            children: [
              Text(
                'Depo: ${item.depotLabel}',
                style: TextStyle(fontSize: 11, color: colors.textSecondary),
              ),
              Text(
                'Exp: ${_formatDate(item.expiredDate)}',
                style: TextStyle(fontSize: 11, color: colors.textSecondary),
              ),
              Text(
                '${_formatQty(item.qtyCrt)} CRT · ${_formatQty(item.qtyPcs)} PCS',
                style: TextStyle(
                  fontSize: 11,
                  fontWeight: FontWeight.w700,
                  color: colors.criticalText,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}
