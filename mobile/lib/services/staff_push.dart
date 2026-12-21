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
  String? _registered;
  bool _disposed = false;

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

      _registration = messaging.onRegistered.listen((installationId) {
        _pendingRegistration = _pendingRegistration.then((_) async {
          if (_disposed || _registered == installationId) return;
          try {
            await api.registerNotificationDevice(token, installationId);
            _registered = installationId;
          } on UdoApiException {
            _registered = null;
            // The in-app inbox remains available when push registration fails.
          }
        });
      }, onError: (Object _) {});
      _foreground = FirebaseMessaging.onMessage.listen((_) => onNotification());
      await messaging.register();
    } catch (_) {
      // Missing Firebase services or permission never prevent inbox use.
    }
  }

  void dispose() {
    _disposed = true;
    unawaited(_registration?.cancel());
    unawaited(_foreground?.cancel());
  }
}
