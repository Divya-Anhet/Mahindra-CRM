import 'package:flutter/material.dart';

const _indiaOffset = Duration(hours: 5, minutes: 30);

// Use UTC fields to hold Kolkata wall-clock values without the device offset.
DateTime indiaWallTime(DateTime instant) => instant.toUtc().add(_indiaOffset);

String formatIndiaWallTime(BuildContext context, DateTime wallTime) {
  final localizations = MaterialLocalizations.of(context);
  final date = localizations.formatShortDate(wallTime);
  final time = localizations.formatTimeOfDay(TimeOfDay.fromDateTime(wallTime));
  return '$date, $time IST';
}

String formatIstDateTime(BuildContext context, DateTime instant) =>
    formatIndiaWallTime(context, indiaWallTime(instant));

String? formatIstTimestamp(BuildContext context, String? timestamp) {
  final parsed = timestamp == null ? null : DateTime.tryParse(timestamp);
  // Offset-bearing API timestamps are parsed as UTC. A bare local time is ambiguous.
  return parsed != null && parsed.isUtc
      ? formatIstDateTime(context, parsed)
      : null;
}

// The booking API supplies a calendar date and a showroom-local slot, not an instant.
String formatIndiaSlot(String? date, String? slot, {String separator = ' '}) =>
    [?date, if (slot != null) '$slot IST'].join(separator);
