import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart';

import '../models/udo_models.dart';

export '../models/udo_models.dart';

class UdoApiException implements Exception {
  const UdoApiException(this.message, [this.status]);

  final String message;
  final int? status;
}

class UdoApi {
  const UdoApi(this.baseUrl);

  final String baseUrl;

  static const _timeout = Duration(seconds: 15);
  static const _uploadTimeout = Duration(seconds: 90);
  static const _localHosts = {'localhost', '127.0.0.1', '10.0.2.2'};
  static const otpSignInEnabled =
      String.fromEnvironment('UDO_AUTH_MODE') == 'otp';

  static String? normalizeStaffMobile(String raw) {
    final cleaned = raw.trim().replaceAll(RegExp(r'[\s\-()]+'), '');
    if (cleaned.isEmpty) {
      return null;
    }

    final indian = RegExp(r'^(?:0|91)?([6-9][0-9]{9})$').firstMatch(cleaned);
    if (indian != null) {
      return '+91${indian.group(1)}';
    }

    if (RegExp(r'^\+[1-9][0-9]{7,14}$').hasMatch(cleaned)) {
      return cleaned;
    }

    return null;
  }

  static bool _isPrivateLanHost(String host) {
    if (_localHosts.contains(host)) return true;
    final parts = host.split('.');
    if (parts.length != 4) return false;
    final octets = parts.map(int.tryParse).toList();
    if (octets.any((o) => o == null || o < 0 || o > 255)) return false;
    final a = octets[0]!;
    final b = octets[1]!;
    return a == 10 ||
        (a == 172 && b >= 16 && b <= 31) ||
        (a == 192 && b == 168);
  }

  bool get isConfigured {
    final base = Uri.tryParse(baseUrl);
    if (base == null ||
        base.host.isEmpty ||
        base.userInfo.isNotEmpty ||
        base.hasFragment ||
        base.hasQuery) {
      return false;
    }
    return base.scheme == 'https' ||
        (kDebugMode && base.scheme == 'http' && _isPrivateLanHost(base.host));
  }

  Future<StaffSession> signIn(String mobile, String password) async {
    try {
      final payload = await _request(
        'POST',
        'auth/login',
        body: {'mobile': mobile, 'password': password},
      );

      return StaffSession.fromJson(payload!['data'] as Map<String, dynamic>);
    } on UdoApiException catch (error) {
      if (error.status == HttpStatus.unauthorized ||
          error.status == HttpStatus.forbidden ||
          error.status == HttpStatus.unprocessableEntity) {
        throw UdoApiException(
          'Incorrect mobile number or password.',
          error.status,
        );
      }
      rethrow;
    } on TypeError {
      throw const UdoApiException('The server returned an invalid response.');
    }
  }

  Future<void> requestSignInCode(String mobile) async {
    await _request(
      'POST',
      'auth/otp/request',
      body: {'mobile': mobile},
      allowedStatuses: const {HttpStatus.accepted},
    );
  }

  Future<StaffSession> verifySignInCode(String mobile, String code) async {
    final payload = await _request(
      'POST',
      'auth/otp/verify',
      body: {'mobile': mobile, 'otp': code},
    );
    try {
      return StaffSession.fromJson(payload!['data'] as Map<String, dynamic>);
    } on TypeError {
      throw const UdoApiException('The server returned an invalid response.');
    }
  }

  Future<StaffSession> restoreSession(String token) async {
    final payload = await _request('GET', 'me', token: token);
    try {
      return StaffSession.fromJson({'token': token, 'user': payload!['data']});
    } on TypeError {
      throw const UdoApiException('The server returned an invalid response.');
    }
  }

  Future<void> signOut(String token) async {
    try {
      await _request('POST', 'auth/logout', token: token);
    } on UdoApiException catch (error) {
      if (error.status != HttpStatus.unauthorized) rethrow;
    }
  }

  Future<int> fetchUnreadNotificationCount(String token) async {
    final payload = await _request(
      'GET',
      'notifications/unread-count',
      token: token,
    );
    return (payload!['data']['unread_count'] as num).toInt();
  }

  Future<void> registerNotificationDevice(
    String token,
    String installationId,
  ) async {
    await _request(
      'PUT',
      'notifications/device',
      token: token,
      body: {'installation_id': installationId},
      allowedStatuses: const {HttpStatus.noContent},
    );
  }

  Future<PaginatedResult<StaffNotification>> fetchNotifications(
    String token, {
    int page = 1,
  }) async {
    final payload = await _request(
      'GET',
      'notifications',
      token: token,
      query: {'page': '$page'},
    );
    return _parsePaginated(payload!, StaffNotification.fromJson);
  }

  Future<void> readNotification(String token, int id) async {
    await _request(
      'POST',
      'notifications/$id/read',
      token: token,
      allowedStatuses: const {HttpStatus.noContent},
    );
  }

  Future<PaginatedResult<WhatsAppFollowUpTask>> fetchWhatsAppFollowUps(
    String token, {
    int page = 1,
  }) async {
    final payload = await _request(
      'GET',
      'whatsapp-follow-ups',
      token: token,
      query: {'page': '$page'},
    );
    return _parsePaginated(payload!, WhatsAppFollowUpTask.fromJson);
  }

  Future<void> completeWhatsAppFollowUp(String token, int id) async {
    await _request(
      'POST',
      'whatsapp-follow-ups/$id/complete',
      token: token,
      allowedStatuses: const {HttpStatus.noContent},
    );
  }

  Future<SalespersonDashboard> fetchDashboard(
    String token, {
    int? standId,
  }) async {
    final payload = await _request(
      'GET',
      'dashboard',
      token: token,
      query: standId != null ? {'stand_id': '$standId'} : null,
    );
    return SalespersonDashboard.fromJson(
      payload!['data'] as Map<String, dynamic>,
    );
  }

  Future<PaginatedResult<AutoStand>> fetchStands(
    String token, {
    String? query,
    String? category,
    int page = 1,
  }) async {
    final params = <String, String>{'page': '$page'};
    if (query != null && query.trim().isNotEmpty) {
      params['query'] = query.trim();
    }
    if (category != null && category.trim().isNotEmpty) {
      params['category'] = category.trim();
    }

    final payload = await _request(
      'GET',
      'stands',
      token: token,
      query: params,
    );
    return _parsePaginated(payload!, AutoStand.fromJson);
  }

  Future<AutoStand> fetchStand(String token, int standId) async {
    final payload = await _request('GET', 'stands/$standId', token: token);
    return AutoStand.fromJson(payload!['data'] as Map<String, dynamic>);
  }

  Future<VisitRecord> startOrGetVisit(
    String token,
    int standId, {
    String? notes,
    int? observedCount,
    double? latitude,
    double? longitude,
  }) async {
    final body = <String, dynamic>{};
    if (notes != null && notes.trim().isNotEmpty) {
      body['notes'] = notes.trim();
    }
    if (observedCount != null) body['observed_count'] = observedCount;
    if (latitude != null && longitude != null) {
      body['lat'] = latitude;
      body['lng'] = longitude;
    }

    final payload = await _request(
      'POST',
      'stands/$standId/visits',
      token: token,
      body: body,
      allowedStatuses: const {HttpStatus.ok, HttpStatus.created},
    );

    return VisitRecord.fromJson(payload!['data'] as Map<String, dynamic>);
  }

  Future<PaginatedResult<VisitRecord>> fetchVisits(
    String token, {
    int page = 1,
    int? standId,
  }) async {
    final payload = await _request(
      'GET',
      'visits',
      token: token,
      query: {'page': '$page', if (standId != null) 'stand_id': '$standId'},
    );
    return _parsePaginated(payload!, VisitRecord.fromJson);
  }

  Future<VisitRecord> endVisit(
    String token,
    int visitId, {
    String? notes,
  }) async {
    final body = <String, dynamic>{
      'ended_at': DateTime.now().toUtc().toIso8601String(),
    };
    if (notes != null && notes.trim().isNotEmpty) {
      body['notes'] = notes.trim();
    }

    final payload = await _request(
      'PATCH',
      'visits/$visitId',
      token: token,
      body: body,
    );
    return VisitRecord.fromJson(payload!['data'] as Map<String, dynamic>);
  }

  Future<PaginatedResult<FollowUpTask>> fetchTasks(
    String token, {
    required String status,
    required int page,
  }) async {
    final payload = await _request(
      'GET',
      'tasks',
      token: token,
      query: {'status': status, 'page': '$page'},
    );
    return _parsePaginated(payload!, FollowUpTask.fromJson);
  }

  Future<void> updateTask(
    String token,
    int id,
    Map<String, dynamic> input,
  ) async {
    await _request('PATCH', 'tasks/$id', token: token, body: input);
  }

  Future<QrTokenIssue> issueGeneralQr(String token) async {
    final payload = await _request(
      'POST',
      'qr/general',
      token: token,
      allowedStatuses: const {HttpStatus.created},
    );
    return QrTokenIssue.fromJson(payload!['data'] as Map<String, dynamic>);
  }

  Future<void> revokeGeneralQr(String token) async {
    await _request('DELETE', 'qr/general', token: token);
  }

  Future<LeadRecord> saveManualLead(
    String token,
    Map<String, dynamic> input, {
    int? leadId,
  }) async {
    final payload = await _request(
      leadId == null ? 'POST' : 'PATCH',
      leadId == null ? 'leads' : 'leads/$leadId/manual',
      token: token,
      body: input,
      allowedStatuses: const {HttpStatus.ok, HttpStatus.created},
    );
    return LeadRecord.fromJson(payload!['data'] as Map<String, dynamic>);
  }

  Future<bool> checkDuplicateRegistrationNumber(
    String token,
    String registrationNumber, {
    int? ignoreLeadId,
  }) async {
    final trimmed = registrationNumber.trim();
    if (trimmed.isEmpty) return false;
    try {
      final payload = await _request(
        'POST',
        'leads/plate-check',
        token: token,
        body: {'registration_number': trimmed, 'ignore_lead_id': ?ignoreLeadId},
      );
      final data = payload?['data'];
      return data is Map<String, dynamic> && data['duplicate'] == true;
    } on UdoApiException {
      return false;
    }
  }

  Future<QrTokenIssue> issueVisitQr(String token, int visitId) async {
    final payload = await _request(
      'POST',
      'visits/$visitId/qr',
      token: token,
      allowedStatuses: const {HttpStatus.created},
    );
    return QrTokenIssue.fromJson(payload!['data'] as Map<String, dynamic>);
  }

  Future<QrCodeMetadata> fetchVisitQrMetadata(String token, int visitId) async {
    final payload = await _request('GET', 'visits/$visitId/qr', token: token);
    return QrCodeMetadata.fromJson(payload!['data'] as Map<String, dynamic>);
  }

  Future<int> revokeVisitQr(
    String token,
    int visitId, {
    String reason = 'manual_revoke',
  }) async {
    final payload = await _request(
      'POST',
      'visits/$visitId/qr/revoke',
      token: token,
      body: {'reason': reason},
    );
    final data = payload!['data'] as Map<String, dynamic>;
    return (data['revoked_count'] as num).toInt();
  }

  Future<PaginatedResult<LeadRecord>> fetchLeads(
    String token, {
    int page = 1,
    int? standId,
    String? classification,
    String? dashboardFilter,
  }) async {
    final payload = await _request(
      'GET',
      'leads',
      token: token,
      query: {
        'page': '$page',
        if (standId != null) 'stand_id': '$standId',
        'classification': ?classification,
        'dashboard_filter': ?dashboardFilter,
      },
    );
    return _parsePaginated(payload!, LeadRecord.fromJson);
  }

  Future<void> updateLeadLocation(
    String token,
    int leadId,
    String description,
  ) async {
    await _request(
      'PATCH',
      'leads/$leadId/location',
      token: token,
      body: {'location_description': description},
    );
  }

  Future<LeadRecord> fetchLead(String token, int leadId) async {
    final payload = await _request('GET', 'leads/$leadId', token: token);
    try {
      return LeadRecord.fromJson(payload?['data'] as Map<String, dynamic>);
    } on TypeError {
      throw const UdoApiException('The server returned an invalid response.');
    }
  }

  Future<PaginatedResult<CustomerRecord>> fetchCustomers(
    String token, {
    int page = 1,
    String? search,
    String? from,
    String? to,
    ({double lat, double lng})? near,
  }) async {
    final payload = await _request(
      'GET',
      'customers',
      token: token,
      query: {
        'page': '$page',
        if (search != null && search.trim().isNotEmpty) 'search': search.trim(),
        'from': ?from,
        'to': ?to,
        if (near != null) ...{'lat': '${near.lat}', 'lng': '${near.lng}'},
      },
    );
    return _parsePaginated(payload!, CustomerRecord.fromJson);
  }

  Future<CustomerRecord> fetchCustomer(String token, int id) async {
    final payload = await _request('GET', 'customers/$id', token: token);
    return _parseRecord(payload!, CustomerRecord.fromJson);
  }

  Future<void> recordCustomerVisit(
    String token,
    int customerId,
    Map<String, dynamic> input,
  ) async {
    await _request(
      'POST',
      'customers/$customerId/visits',
      token: token,
      body: input,
      allowedStatuses: const {HttpStatus.ok, HttpStatus.created},
    );
  }

  Future<FieldSetup> fetchFieldSetup(String token) async {
    final payload = await _request('GET', 'field-setup', token: token);
    return _parseRecord(payload!, FieldSetup.fromJson);
  }

  Future<void> markAttendance(
    String token,
    ({double lat, double lng}) position,
  ) async {
    await _request(
      'POST',
      'attendance',
      token: token,
      body: {'lat': position.lat, 'lng': position.lng},
      allowedStatuses: const {HttpStatus.ok, HttpStatus.created},
    );
  }

  Future<PaginatedResult<WorkActivityRecord>> fetchWorkActivities(
    String token, {
    int page = 1,
  }) async {
    final payload = await _request(
      'GET',
      'work-activities',
      token: token,
      query: {'page': '$page'},
    );
    return _parsePaginated(payload!, WorkActivityRecord.fromJson);
  }

  Future<void> recordWorkActivity(
    String token,
    Map<String, dynamic> input,
  ) async {
    await _request(
      'POST',
      'work-activities',
      token: token,
      body: input,
      allowedStatuses: const {HttpStatus.ok, HttpStatus.created},
    );
  }

  Future<void> submitTravelClaim(
    String token,
    int activityId, {
    required String vehicleType,
    required Map<String, ProofFile> proofs,
  }) async {
    await _request(
      'POST',
      'work-activities/$activityId/claim',
      token: token,
      body: {'vehicle_type': vehicleType},
      files: proofs,
      allowedStatuses: const {HttpStatus.created},
    );
  }

  T _parseRecord<T>(
    Map<String, dynamic> payload,
    T Function(Map<String, dynamic>) fromJson,
  ) {
    try {
      return fromJson(payload['data'] as Map<String, dynamic>);
    } on TypeError {
      throw const UdoApiException('The server returned an invalid response.');
    }
  }

  PaginatedResult<T> _parsePaginated<T>(
    Map<String, dynamic> payload,
    T Function(Map<String, dynamic>) fromJson,
  ) {
    try {
      final rawList = payload['data'] as List<dynamic>;
      final meta = payload['meta'] as Map<String, dynamic>? ?? const {};
      final items = rawList
          .map((item) => fromJson(item as Map<String, dynamic>))
          .toList(growable: false);

      return PaginatedResult<T>(
        items: items,
        currentPage: (meta['current_page'] as num?)?.toInt() ?? 1,
        lastPage: (meta['last_page'] as num?)?.toInt() ?? 1,
        total: (meta['total'] as num?)?.toInt() ?? items.length,
      );
    } on TypeError {
      throw const UdoApiException('The server returned an invalid response.');
    }
  }

  Future<Map<String, dynamic>?> _request(
    String method,
    String path, {
    String? token,
    Map<String, String>? query,
    Map<String, dynamic>? body,
    Map<String, ProofFile> files = const {},
    Set<int> allowedStatuses = const {HttpStatus.ok},
  }) async {
    if (!isConfigured) {
      throw const UdoApiException(
        'The staff API URL is pending configuration.',
      );
    }

    final root = baseUrl.replaceFirst(RegExp(r'/+$'), '');
    final baseUri = Uri.parse('$root/api/v1/$path');
    final uri = query == null || query.isEmpty
        ? baseUri
        : baseUri.replace(queryParameters: query);

    final client = HttpClient()..connectionTimeout = _timeout;
    final responseTimeout = files.isEmpty ? _timeout : _uploadTimeout;

    try {
      final request = await client.openUrl(method, uri);
      request.followRedirects = false;
      request.headers.set(HttpHeaders.acceptHeader, 'application/json');

      if (token != null) {
        request.headers.set(HttpHeaders.authorizationHeader, 'Bearer $token');
      }
      if (files.isNotEmpty) {
        _writeMultipart(request, body ?? const {}, files);
      } else if (body != null) {
        request.headers.contentType = ContentType.json;
        request.write(jsonEncode(body));
      }

      final response = await request.close().timeout(responseTimeout);
      final responseBody = await utf8.decoder
          .bind(response)
          .join()
          .timeout(responseTimeout);

      if (response.statusCode == HttpStatus.noContent) return null;

      if (!allowedStatuses.contains(response.statusCode)) {
        throw UdoApiException(
          _resolveErrorMessage(response.statusCode, responseBody),
          response.statusCode,
        );
      }

      final payload = jsonDecode(responseBody);
      if (payload is! Map<String, dynamic> || !payload.containsKey('data')) {
        throw const UdoApiException('The server returned an invalid response.');
      }
      return payload;
    } on FormatException {
      throw const UdoApiException('The server returned an invalid response.');
    } on IOException {
      throw const UdoApiException('Could not connect to the staff API.');
    } on TimeoutException {
      throw const UdoApiException('The server took too long to respond.');
    } finally {
      client.close(force: true);
    }
  }

  void _writeMultipart(
    HttpClientRequest request,
    Map<String, dynamic> fields,
    Map<String, ProofFile> files,
  ) {
    final boundary = 'udo-${DateTime.now().microsecondsSinceEpoch}';
    request.headers.set(
      HttpHeaders.contentTypeHeader,
      'multipart/form-data; boundary=$boundary',
    );
    for (final MapEntry(:key, :value) in fields.entries) {
      request.add(
        utf8.encode(
          '--$boundary\r\nContent-Disposition: form-data; name="$key"\r\n\r\n$value\r\n',
        ),
      );
    }
    for (final MapEntry(:key, :value) in files.entries) {
      final name = value.name.replaceAll(RegExp(r'["\r\n]'), '_');
      request
        ..add(
          utf8.encode(
            '--$boundary\r\nContent-Disposition: form-data; name="$key"; filename="$name"\r\n'
            'Content-Type: ${value.mimeType}\r\n\r\n',
          ),
        )
        ..add(value.bytes)
        ..add(utf8.encode('\r\n'));
    }
    request.add(utf8.encode('--$boundary--\r\n'));
  }

  String? _safeServerMessage(String? raw) {
    final trimmed = raw?.trim();
    if (trimmed == null || trimmed.isEmpty || trimmed.length > 220) {
      return null;
    }
    final lower = trimmed.toLowerCase();
    const technicalTokens = [
      'sqlstate',
      'stack trace',
      'exception',
      '<!doctype',
      '<html',
      'vendor/',
      '.php',
    ];
    if (technicalTokens.any(lower.contains)) {
      return null;
    }
    return trimmed;
  }

  String _resolveErrorMessage(int statusCode, String responseBody) {
    String? serverMessage;
    try {
      final decoded = jsonDecode(responseBody);
      if (decoded is Map<String, dynamic>) {
        final errors = decoded['errors'];
        if (errors is Map<String, dynamic> && errors.isNotEmpty) {
          final first = errors.values.first;
          if (first is List && first.isNotEmpty && first.first is String) {
            serverMessage = first.first as String;
          }
        }
        final message = decoded['message'];
        if (message is String) serverMessage ??= message;
      }
    } on FormatException {
      // Ignore non-JSON error bodies and fall back to status messages.
    }

    final safeMessage = _safeServerMessage(serverMessage);

    return switch (statusCode) {
      HttpStatus.unauthorized => 'Please sign in again to continue.',
      HttpStatus.unprocessableEntity =>
        safeMessage ?? 'Check the submitted details and try again.',
      HttpStatus.tooManyRequests =>
        safeMessage ?? 'Too many attempts. Try again in a minute.',
      HttpStatus.serviceUnavailable =>
        const {
              'Staff sign-in is pending configuration.',
              'Travel claims are temporarily closed.',
            }.contains(safeMessage)
            ? safeMessage!
            : 'The service is temporarily unavailable. Try again later.',
      HttpStatus.forbidden =>
        safeMessage ?? 'This account cannot access this action.',
      HttpStatus.notFound =>
        safeMessage ?? 'The requested record could not be found.',
      _ => 'The request could not be completed.',
    };
  }
}
