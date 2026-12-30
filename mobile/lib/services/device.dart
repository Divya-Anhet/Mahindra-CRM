import 'dart:math';

import 'package:flutter/services.dart';

import '../models/udo_models.dart';

const _locationChannel = MethodChannel('udo/visit_location');
const _proofChannel = MethodChannel('udo/proof_file');

enum LocationFailure {
  permissionDenied,
  permissionDeniedForever,
  preciseRequired,
  mockLocation,
  servicesDisabled,
  timeout,
  unavailable,
}

class LocationResult {
  const LocationResult.success(({double lat, double lng}) this.position)
    : failure = null;

  const LocationResult.failed(LocationFailure this.failure) : position = null;

  final ({double lat, double lng})? position;
  final LocationFailure? failure;

  bool get isSuccess => position != null;
  bool get canOpenLocationSettings =>
      failure == LocationFailure.servicesDisabled;
  bool get canOpenAppSettings =>
      failure == LocationFailure.permissionDeniedForever ||
      failure == LocationFailure.preciseRequired;

  String messageFor({
    required String contextLabel,
    bool visitRequiresLocation = false,
  }) {
    return switch (failure) {
      LocationFailure.servicesDisabled =>
        'Location is turned off on this phone. Turn on Location and try again.',
      LocationFailure.permissionDenied =>
        'Location permission was denied. Allow location access to $contextLabel and try again.',
      LocationFailure.permissionDeniedForever => 'Location permission is turned off in app settings. Allow location access and try again.',
      LocationFailure.preciseRequired =>
        'Precise location is needed to $contextLabel. Allow precise location in app settings and try again.',
      LocationFailure.mockLocation => 'Mock location is turned on. Disable mock or fake GPS apps and try again.',
      LocationFailure.timeout => 'Could not get your location in time. Move near an entrance or open area and try again.',
      LocationFailure.unavailable || null =>
        visitRequiresLocation
            ? 'Location unavailable. Turn on location and try again. A visit saved without it will not count towards your target.'
            : 'Location unavailable. Turn on location and try again.',
    };
  }
}

/// Requests a fresh location fix once and reports why it failed when unavailable.
Future<LocationResult> requestCurrentLocation({
  bool requirePrecise = false,
}) async {
  try {
    final position = await _locationChannel.invokeMapMethod<String, double>(
      'currentLocation',
      requirePrecise ? {'requirePrecise': true} : null,
    );
    final lat = position?['lat'];
    final lng = position?['lng'];
    if (lat == null || lng == null) {
      return const LocationResult.failed(LocationFailure.unavailable);
    }
    return LocationResult.success((lat: lat, lng: lng));
  } on PlatformException catch (error) {
    final failure = switch (error.code) {
      'permission_denied' => LocationFailure.permissionDenied,
      'permission_denied_forever' => LocationFailure.permissionDeniedForever,
      'precise_required' => LocationFailure.preciseRequired,
      'mock_location' => LocationFailure.mockLocation,
      'services_disabled' => LocationFailure.servicesDisabled,
      'timeout' => LocationFailure.timeout,
      _ => LocationFailure.unavailable,
    };
    return LocationResult.failed(failure);
  } on MissingPluginException {
    return const LocationResult.failed(LocationFailure.unavailable);
  }
}

/// Reads the position once. Returns null when it is off, refused or not found.
Future<({double lat, double lng})?> currentLocation({
  bool requirePrecise = false,
}) async =>
    (await requestCurrentLocation(requirePrecise: requirePrecise)).position;

Future<bool> openLocationSettings() async {
  try {
    return await _locationChannel.invokeMethod<bool>('openLocationSettings') ??
        false;
  } on PlatformException {
    return false;
  } on MissingPluginException {
    return false;
  }
}

Future<bool> openAppSettings() async {
  try {
    return await _locationChannel.invokeMethod<bool>('openAppSettings') ??
        false;
  } on PlatformException {
    return false;
  } on MissingPluginException {
    return false;
  }
}

/// Straight-line Haversine distance in metres between two WGS84 coordinates,
/// matching the server-side showroom geofence calculation.
double geofenceDistanceMetres(
  double lat1,
  double lng1,
  double lat2,
  double lng2,
) {
  double rad(double degrees) => degrees * pi / 180.0;
  final dLat = rad(lat2 - lat1);
  final dLng = rad(lng2 - lng1);
  final a =
      pow(sin(dLat / 2), 2) +
      cos(rad(lat1)) * cos(rad(lat2)) * pow(sin(dLng / 2), 2);
  return 2 * 6371000 * asin(min(1.0, sqrt(a)));
}

String formatGeofenceDistance(int metres) =>
    metres >= 1000 ? '${(metres / 1000).toStringAsFixed(1)} km' : '$metres m';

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
