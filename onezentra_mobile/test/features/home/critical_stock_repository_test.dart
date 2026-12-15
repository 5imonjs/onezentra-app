import 'package:flutter_test/flutter_test.dart';

import 'package:onezentra_mobile/features/home/repositories/critical_stock_repository.dart';

void main() {
  test(
    'memanggil endpoint /reminders/critical-stock dengan slash depan',
    () async {
      String? endpointDipanggil;
      var repository = CriticalStockRepository(
        get: (endpoint) async {
          endpointDipanggil = endpoint;
          return {
            'data': {
              'week_start': '2026-12-07',
              'total': 0,
              'depot_count': 0,
              'total_qty_crt': 0,
              'items': <dynamic>[],
            },
          };
        },
      );

      var summary = await repository.fetch();

      expect(endpointDipanggil, '/reminders/critical-stock');
      expect(summary.total, 0);
      expect(summary.hasItems, isFalse);
    },
  );

  test('meneruskan filter depo dan mem-parse item', () async {
    String? endpointDipanggil;
    var repository = CriticalStockRepository(
      get: (endpoint) async {
        endpointDipanggil = endpoint;
        return {
          'data': {
            'week_start': '2026-12-07',
            'total': 1,
            'depot_count': 1,
            'total_qty_crt': 10,
            'items': [
              {
                'id': 3,
                'kode_depo': 'DPT-A',
                'nama_depo': 'Depo A',
                'kode_barang': 'BRG-1',
                'nama_barang': 'Barang',
                'expired_date': '2026-12-12',
                'sisa_hari': 3,
                'qty_crt': 10,
                'qty_pcs': 100,
              },
            ],
          },
        };
      },
    );

    var summary = await repository.fetch(kodeDepo: 'DPT-A');

    expect(endpointDipanggil, '/reminders/critical-stock?kode_depo=DPT-A');
    expect(summary.hasItems, isTrue);
    expect(summary.items.single.kodeBarang, 'BRG-1');
    expect(summary.items.single.depotLabel, 'Depo A');
    expect(summary.items.single.qtyCrt, 10);
  });
}
