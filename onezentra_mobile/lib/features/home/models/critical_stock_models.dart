/// Model popup produk KRITIS dari endpoint `/api/v1/reminders/critical-stock`.
library;

String? _readString(dynamic value) {
  if (value == null) {
    return null;
  }
  var text = value.toString();
  return text.isEmpty ? null : text;
}

int? _readInt(dynamic value) {
  if (value is int) {
    return value;
  }
  if (value is num) {
    return value.toInt();
  }
  return int.tryParse(value?.toString() ?? '');
}

double? _readDouble(dynamic value) {
  if (value is num) {
    return value.toDouble();
  }
  return double.tryParse(value?.toString() ?? '');
}

/// Satu produk berstatus KRITIS.
class CriticalStockItem {
  const CriticalStockItem({
    required this.id,
    required this.kodeDepo,
    required this.namaDepo,
    required this.kodeBarang,
    required this.namaBarang,
    required this.expiredDate,
    required this.sisaHari,
    required this.qtyCrt,
    required this.qtyPcs,
    required this.rekomendasi,
  });

  factory CriticalStockItem.fromJson(Map<String, dynamic> json) =>
      CriticalStockItem(
        id: _readInt(json['id']) ?? 0,
        kodeDepo: _readString(json['kode_depo']),
        namaDepo: _readString(json['nama_depo']),
        kodeBarang: _readString(json['kode_barang']) ?? '-',
        namaBarang: _readString(json['nama_barang']),
        expiredDate: _readString(json['expired_date']),
        sisaHari: _readInt(json['sisa_hari']),
        qtyCrt: _readDouble(json['qty_crt']) ?? 0,
        qtyPcs: _readDouble(json['qty_pcs']) ?? 0,
        rekomendasi: _readString(json['rekomendasi']),
      );

  final int id;
  final String? kodeDepo;
  final String? namaDepo;
  final String kodeBarang;
  final String? namaBarang;
  final String? expiredDate;
  final int? sisaHari;
  final double qtyCrt;
  final double qtyPcs;
  final String? rekomendasi;

  String get depotLabel => namaDepo ?? kodeDepo ?? '-';
}

/// Ringkasan produk KRITIS minggu terbaru.
class CriticalStockSummary {
  const CriticalStockSummary({
    required this.weekStart,
    required this.total,
    required this.depotCount,
    required this.totalQtyCrt,
    required this.items,
  });

  factory CriticalStockSummary.fromJson(Map<String, dynamic> json) {
    var rawItems = json['items'];
    return CriticalStockSummary(
      weekStart: _readString(json['week_start']),
      total: _readInt(json['total']) ?? 0,
      depotCount: _readInt(json['depot_count']) ?? 0,
      totalQtyCrt: _readDouble(json['total_qty_crt']) ?? 0,
      items: rawItems is List
          ? rawItems
                .whereType<Map<String, dynamic>>()
                .map(CriticalStockItem.fromJson)
                .toList()
          : const <CriticalStockItem>[],
    );
  }

  final String? weekStart;
  final int total;
  final int depotCount;
  final double totalQtyCrt;
  final List<CriticalStockItem> items;

  bool get hasItems => total > 0 && items.isNotEmpty;
}
