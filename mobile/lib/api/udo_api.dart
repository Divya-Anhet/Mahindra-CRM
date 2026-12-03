import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart';

class StaffSession {
  const StaffSession({
    required this.token,
    required this.name,
    required this.mobile,
    required this.role,
  });

  factory StaffSession.fromJson(Map<String, dynamic> data) {
    final user = data['user'] as Map<String, dynamic>;
    return StaffSession(
      token: data['token'] as String,
      name: user['name'] as String,
      mobile: user['mobile'] as String,
      role: user['role'] as String,
    );
  }

  final String token;
  final String name;
  final String mobile;
  final String role;
}

class UdoApiException implements Exception {
  const UdoApiException(this.message, [this.status]);

  final String message;
  final int? status;
}

class UdoApi {
  const UdoApi(this.baseUrl);

  final String baseUrl;

  static const _timeout = Duration(seconds: 15);
  static const _localHosts = {'localhost', '127.0.0.1', '10.0.2.2'};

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
        (kDebugMode &&
            base.scheme == 'http' &&
            _localHosts.contains(base.host));
  }

  Future<StaffSession> signIn(String mobile, String password) async {
    final data = await _post(
      'auth/login',
      body: {'mobile': mobile, 'password': password},
    );

    try {
      return StaffSession.fromJson(data!);
    } on TypeError {
      throw const UdoApiException('The server returned an invalid response.');
    }
  }

  Future<void> signOut(String token) async {
    try {
      await _post('auth/logout', token: token);
    } on UdoApiException catch (error) {
      if (error.status != HttpStatus.unauthorized) rethrow;
    }
  }

  Future<Map<String, dynamic>?> _post(
    String path, {
    Map<String, String>? body,
    String? token,
  }) async {
    if (!isConfigured) {
      throw const UdoApiException(
        'The staff API URL is pending configuration.',
      );
    }

    final root = baseUrl.replaceFirst(RegExp(r'/+$'), '');
    final client = HttpClient()..connectionTimeout = _timeout;

    try {
      final request = await client.postUrl(Uri.parse('$root/api/v1/$path'));
      request.followRedirects = false;
      request.headers.set(HttpHeaders.acceptHeader, 'application/json');

      if (token != null) {
        request.headers.set(HttpHeaders.authorizationHeader, 'Bearer $token');
      }
      if (body != null) {
        request.headers.contentType = ContentType.json;
        request.write(jsonEncode(body));
      }

      final response = await request.close().timeout(_timeout);
      final responseBody = await utf8.decoder
          .bind(response)
          .join()
          .timeout(_timeout);

      if (response.statusCode == HttpStatus.noContent) return null;

      final message = switch (response.statusCode) {
        HttpStatus.unprocessableEntity =>
          'Check the mobile number and password.',
        HttpStatus.tooManyRequests =>
          'Too many attempts. Try again in a minute.',
        HttpStatus.serviceUnavailable =>
          'Staff sign-in is pending configuration.',
        HttpStatus.forbidden =>
          'This account cannot sign in to the mobile app.',
        _ => 'The request could not be completed.',
      };

      if (response.statusCode != HttpStatus.ok) {
        throw UdoApiException(message, response.statusCode);
      }

      final payload = jsonDecode(responseBody);
      if (payload is! Map || payload['data'] is! Map<String, dynamic>) {
        throw const UdoApiException('The server returned an invalid response.');
      }
      return payload['data'] as Map<String, dynamic>;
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
}
