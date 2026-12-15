import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:onezentra_mobile/core/theme/app_theme.dart';
import 'package:onezentra_mobile/features/home/repositories/critical_stock_repository.dart';
import 'package:onezentra_mobile/features/home/widgets/critical_stock_popup.dart';

CriticalStockRepository _repository(Map<String, dynamic> payload) =>
    CriticalStockRepository(get: (endpoint) async => {'data': payload});

String _today() => DateTime.now().toIso8601String().substring(0, 10);

Map<String, dynamic> _payload({int total = 2, bool withItems = true}) => {
  'week_start': '2026-12-07',
  'total': total,
  'depot_count': 1,
  'total_qty_crt': 15,
  'items': withItems
      ? [
          {
            'id': 1,
            'kode_depo': 'DPT-A',
            'nama_depo': 'Depo A',
            'kode_barang': 'BRG-001',
            'nama_barang': 'Produk Kritis Satu',
            'expired_date': '2026-12-12',
            'sisa_hari': 3,
            'qty_crt': 10,
            'qty_pcs': 100,
            'rekomendasi': 'SEGERA kirim/retur',
          },
          {
            'id': 2,
            'kode_depo': 'DPT-A',
            'nama_depo': 'Depo A',
            'kode_barang': 'BRG-002',
            'nama_barang': 'Produk Kritis Dua',
            'expired_date': '2026-12-13',
            'sisa_hari': 4,
            'qty_crt': 5,
            'qty_pcs': 50,
            'rekomendasi': 'SEGERA kirim/retur',
          },
        ]
      : <dynamic>[],
};

Future<void> _pump(
  WidgetTester tester,
  CriticalStockRepository repository,
) async {
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light,
      home: const Scaffold(body: SizedBox.shrink()),
    ),
  );
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light,
      home: Scaffold(body: CriticalStockPopup(repository: repository)),
    ),
  );
  await tester.pump();
  await tester.pump(const Duration(milliseconds: 50));
}

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
  });

  testWidgets('menampilkan popup produk kritis saat pertama dibuka', (
    tester,
  ) async {
    await _pump(tester, _repository(_payload()));

    expect(find.text('Peringatan Produk Kritis'), findsOneWidget);
    expect(find.text('2 produk di 1 depo · 15 CRT'), findsOneWidget);
    expect(find.text('BRG-001'), findsOneWidget);
    expect(find.text('Produk Kritis Satu'), findsOneWidget);
    expect(find.text('Depo: Depo A'), findsWidgets);
    expect(find.text('3 hari lagi'), findsOneWidget);
    expect(find.text('10 CRT · 100 PCS'), findsOneWidget);
  });

  testWidgets('tidak menampilkan popup dua kali pada hari yang sama', (
    tester,
  ) async {
    SharedPreferences.setMockInitialValues({
      'critical_stock_last_shown': _today(),
    });

    await _pump(tester, _repository(_payload()));

    expect(find.text('Peringatan Produk Kritis'), findsNothing);
  });

  testWidgets('tidak menampilkan popup bila tidak ada produk kritis', (
    tester,
  ) async {
    await _pump(tester, _repository(_payload(total: 0, withItems: false)));

    expect(find.text('Peringatan Produk Kritis'), findsNothing);
  });

  testWidgets('kegagalan API tidak mengganggu beranda', (tester) async {
    await _pump(
      tester,
      CriticalStockRepository(
        get: (endpoint) async => throw StateError('offline'),
      ),
    );

    expect(find.text('Peringatan Produk Kritis'), findsNothing);
    expect(tester.takeException(), isNull);
  });
}
