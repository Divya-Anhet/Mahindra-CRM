import 'dart:math';

import 'package:flutter/services.dart';

import '../models/udo_models.dart';

const _locationChannel = MethodChannel('udo/visit_location');
const _proofChannel = MethodChannel('udo/proof_file');

/// Reads the position once. Returns null when it is off, refused or not found.
Future<({double lat, double lng})?> currentLocation() async {
  try {
    final position = await _locationChannel.invokeMapMethod<String, double>(
      'currentLocation',
    );
    final lat = position?['lat'];
    final lng = position?['lng'];
    return lat == null || lng == null ? null : (lat: lat, lng: lng);
  } on PlatformException {
    return null;
  } on MissingPluginException {
    return null;
  }
}

/// Opens the phone's file picker. Returns null when nothing was chosen.
Future<ProofFile?> pickProof({required bool allowPdf}) async {
  final file = await _proofChannel.invokeMapMethod<String, Object?>('pick', {
    'allowPdf': allowPdf,
  });
  if (file == null) return null;
  return ProofFile(
    name: file['name']! as String,
    mimeType: file['mimeType']! as String,
    bytes: file['bytes']! as Uint8List,
  );
}

String newSubmissionKey() {
  final random = Random.secure();
  final bytes = List.generate(16, (_) => random.nextInt(256));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  final hex = bytes
      .map((byte) => byte.toRadixString(16).padLeft(2, '0'))
      .join();
  return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-'
      '${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}';
}
