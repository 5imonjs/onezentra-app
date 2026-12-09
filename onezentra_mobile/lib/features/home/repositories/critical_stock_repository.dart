import 'package:onezentra_mobile/core/network/api_client.dart';
import 'package:onezentra_mobile/features/home/models/critical_stock_models.dart';

/// Transport GET yang bisa disuntik pada widget test.
typedef CriticalStockGet = Future<dynamic> Function(String endpoint);

/// Mengambil ringkasan produk KRITIS untuk popup beranda mobile.
class CriticalStockRepository {
  CriticalStockRepository({CriticalStockGet? get})
    : _get = get ?? ((endpoint) => ApiClient().get(endpoint));

  final CriticalStockGet _get;

  Future<CriticalStockSummary> fetch({String? kodeDepo}) async {
    var query = Uri(
      queryParameters: <String, String>{
        if (kodeDepo != null && kodeDepo.isNotEmpty) 'kode_depo': kodeDepo,
      },
    ).query;
    var endpoint = query.isEmpty
        ? '/reminders/critical-stock'
        : '/reminders/critical-stock?$query';

    var response = await _get(endpoint);
    if (response is! Map<String, dynamic>) {
      throw const ApiException('Respons server tidak valid.', 0);
    }
    var body = response['data'];
    if (body is! Map<String, dynamic>) {
      throw const ApiException('Respons server tidak valid.', 0);
    }
    return CriticalStockSummary.fromJson(body);
  }
}
