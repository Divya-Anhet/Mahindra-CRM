import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';

import '../api/udo_api.dart';

class StaffPush {
  static const _projectId = String.fromEnvironment('UDO_FCM_PROJECT_ID');
  static const _appId = String.fromEnvironment('UDO_FCM_APP_ID');
  static const _senderId = String.fromEnvironment('UDO_FCM_SENDER_ID');
  static const _apiKey = String.fromEnvironment('UDO_FCM_API_KEY');

  StreamSubscription<String>? _registration;
  StreamSubscription<RemoteMessage>? _foreground;
  Future<void> _pendingRegistration = Future<void>.value();
  Future<void> Function(String installationId, String language)? _save;
  String? _installationId;
  String _language = 'en';
  (String, String)? _registered;
  bool _disposed = false;

  void updateLanguage(String language) {
    if (_language == language) return;
    _language = language;
    _syncRegistration();
  }

  Future<void> start(
    UdoApi api,
    String token,
    VoidCallback onNotification,
  ) async {
    if (kIsWeb ||
        defaultTargetPlatform != TargetPlatform.android ||
        [
          _projectId,
          _appId,
          _senderId,
          _apiKey,
        ].any((value) => value.isEmpty)) {
      return;
    }

    try {
      if (Firebase.apps.isEmpty) {
        await Firebase.initializeApp(
          options: const FirebaseOptions(
            apiKey: _apiKey,
            appId: _appId,
            messagingSenderId: _senderId,
            projectId: _projectId,
          ),
        );
      }
      if (_disposed) return;

      final messaging = FirebaseMessaging.instance;
      final permissions = await messaging.requestPermission();
      if (_disposed ||
          permissions.authorizationStatus != AuthorizationStatus.authorized) {
        return;
      }

      _save = (installationId, language) => api.registerNotificationDevice(
        token,
        installationId,
        language: language,
      );
      _registration = messaging.onRegistered.listen((installationId) {
        _installationId = installationId;
        _syncRegistration();
      }, onError: (Object _) {});
      _foreground = FirebaseMessaging.onMessage.listen((_) => onNotification());
      await messaging.register();
    } catch (_) {
      // Missing Firebase services or permission never prevent inbox use.
    }
  }

  void _syncRegistration() {
    if (_disposed || _installationId == null) return;
    _pendingRegistration = _pendingRegistration.then((_) async {
      final installationId = _installationId;
      final save = _save;
      final language = _language;
      if (_disposed ||
          installationId == null ||
          save == null ||
          _registered == (installationId, language)) {
        return;
      }
      try {
        await save(installationId, language);
        _registered = (installationId, language);
      } on UdoApiException {
        _registered = null;
        // The in-app inbox remains available when push registration fails.
      }
    });
  }

  void dispose() {
    _disposed = true;
    unawaited(_registration?.cancel());
    unawaited(_foreground?.cancel());
  }
}
