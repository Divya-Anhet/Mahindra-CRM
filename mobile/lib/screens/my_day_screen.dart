import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../api/udo_api.dart';
import '../services/device.dart';
import '../ui/language.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import 'customers_screen.dart';
import 'record_work_screen.dart';

/// Attendance, work activities and travel claims.
class MyDayScreen extends StatefulWidget {
  const MyDayScreen({super.key, required this.api, required this.token});

  final UdoApi api;
  final String token;

  @override
  State<MyDayScreen> createState() => _MyDayScreenState();
}

class _MyDayScreenState extends State<MyDayScreen> {
  FieldSetup? _setup;
  PaginatedResult<WorkActivityRecord>? _activities;
  int _page = 1;
  bool _loading = true;
  bool _marking = false;
  String? _error;
  String? _attendanceError;
  LocationResult? _attendanceLocationResult;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load({int page = 1}) async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final setup = await widget.api.fetchFieldSetup(widget.token);
      final activities = await widget.api.fetchWorkActivities(
        widget.token,
        page: page,
      );
      if (!mounted) return;
      setState(() {
        _setup = setup;
        _activities = activities;
        _page = page;
      });
    } on UdoApiException catch (error) {
      if (mounted) {
        _handle(error, (message) => setState(() => _error = message));
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _handle(UdoApiException error, ValueChanged<String> show) {
    if (error.status == 401) {
      popRouteIfCurrent(context, error.message);
    } else {
      show(error.message);
    }
  }

  Future<void> _markAttendance() async {
    if (_marking) return;
    setState(() {
      _marking = true;
      _attendanceError = null;
      _attendanceLocationResult = null;
    });
    try {
      final result = await requestCurrentLocation(requirePrecise: true);
      if (!mounted) return;
      final position = result.position;
      if (position == null) {
        setState(() {
          _attendanceLocationResult = result;
          _attendanceError = result.messageFor(
            contextLabel: 'verify you are at the showroom',
          );
        });
        return;
      }
      final setup = _setup;
      if (setup != null && setup.hasShowroomGeofence) {
        final exactDistance = geofenceDistanceMetres(
          position.lat,
          position.lng,
          setup.showroomLat!,
          setup.showroomLng!,
        );
        final radius = setup.attendanceRadiusMetres!;
        if (exactDistance > radius) {
          final displayDistance = exactDistance.ceil() <= radius
              ? radius + 1
              : exactDistance.ceil();
          final away = formatGeofenceDistance(displayDistance);
          setState(
            () => _attendanceError =
                'You are $away from ${setup.showroomName}. Attendance needs you within $radius m. Move closer and try again.',
          );
          return;
        }
      }
      await widget.api.markAttendance(widget.token, position);
      if (mounted) await _load();
    } on UdoApiException catch (error) {
      if (mounted) {
        _handle(error, (message) => setState(() => _attendanceError = message));
      }
    } finally {
      if (mounted) setState(() => _marking = false);
    }
  }

  Future<void> _open(Widget screen, String saved) async {
    final result = await Navigator.of(context)
        .push<Object>(MaterialPageRoute(builder: (_) => screen));
    if (!mounted) return;
    if (result is String) {
      popRouteIfCurrent(context, result);
    } else if (result == true) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.tr(saved))));
      await _load();
    }
  }

  @override
  Widget build(BuildContext context) {
    final setup = _setup;
    final activities = _activities;
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('My day'))),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: _load,
          child: ListView(
            padding: const EdgeInsets.all(UdoTheme.space4),
            children: [
              if (_error != null)
                ErrorStateCard(message: _error!, onRetry: _load)
              else if (setup == null || activities == null)
                const Center(child: CircularProgressIndicator())
              else ...[
                _attendanceCard(context, setup),
                const SizedBox(height: UdoTheme.space4),
                FilledButton.icon(
                  onPressed: () => _open(
                    RecordWorkScreen(api: widget.api, token: widget.token),
                    'Activity saved.',
                  ),
                  icon: const Icon(Icons.add),
                  label: Text(context.tr('Add activity')),
                ),
                const SizedBox(height: UdoTheme.space5),
                Text(
                  context.tr('Activities'),
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                const SizedBox(height: UdoTheme.space2),
                if (activities.items.isEmpty)
                  EmptyStateCard(
                    icon: Icons.event_note_outlined,
                    title: context.tr('No activities yet'),
                    message: 'Work you add and customer visits appear here.',
                  )
                else
                  for (final activity in activities.items)
                    _activityCard(context, setup, activity),
                if (!_loading)
                  PageButtons(
                    page: _page,
                    lastPage: activities.lastPage,
                    onChange: (page) => _load(page: page),
                  ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _attendanceCard(BuildContext context, FieldSetup setup) {
    final markedAt = setup.attendanceMarkedAt;
    final locationResult = _attendanceLocationResult;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(UdoTheme.space4),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              context.tr('Showroom attendance'),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: UdoTheme.space2),
            if (markedAt != null) ...[
              Text('Marked at $markedAt'),
              if (setup.showroomName != null ||
                  setup.attendanceDistanceMetres != null)
                Padding(
                  padding: const EdgeInsets.only(top: 4),
                  child: Text(
                    [
                      ?setup.showroomName,
                      if (setup.attendanceDistanceMetres != null)
                        '${setup.attendanceDistanceMetres} m from showroom',
                    ].join(' · '),
                    style: const TextStyle(color: UdoTheme.muted),
                  ),
                ),
            ] else if (setup.attendanceBlocker != null)
              Text(
                context.tr(setup.attendanceBlocker!),
                style: const TextStyle(color: UdoTheme.muted),
              )
            else ...[
              if (setup.hasShowroomGeofence) ...[
                Wrap(
                  spacing: UdoTheme.space2,
                  runSpacing: UdoTheme.space2,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  children: [
                    Chip(
                      avatar: const Icon(Icons.radar_outlined, size: 18),
                      label: Text(
                        'Geofence: within ${setup.attendanceRadiusMetres} m of ${setup.showroomName}',
                      ),
                    ),
                    TextButton.icon(
                      onPressed: () =>
                          openMap(setup.showroomLat!, setup.showroomLng!),
                      icon: const Icon(Icons.map_outlined, size: 18),
                      label: Text(context.tr('View showroom')),
                    ),
                  ],
                ),
                const SizedBox(height: UdoTheme.space2),
              ],
              Text(
                setup.attendanceRadiusMetres != null
                    ? 'Signing in from home does not mark attendance. Move within ${setup.attendanceRadiusMetres} m of ${setup.showroomName} and tap Mark attendance — your location is checked once.'
                    : 'Signing in from home does not mark attendance. Tap Mark attendance when you reach ${setup.showroomName}. Your location is checked once.',
                style: const TextStyle(color: UdoTheme.muted),
              ),
              if (_attendanceError != null) ...[
                const SizedBox(height: UdoTheme.space3),
                UdoNotice(context.tr(_attendanceError!), isError: true),
              ],
              const SizedBox(height: UdoTheme.space3),
              OutlinedButton.icon(
                onPressed: _marking ? null : _markAttendance,
                icon: const Icon(Icons.my_location),
                label: Text(
                  context.tr(
                    _marking
                        ? 'Checking location…'
                        : _attendanceError == null
                        ? 'Mark attendance'
                        : 'Try again',
                  ),
                ),
              ),
              if (locationResult != null &&
                  (locationResult.canOpenLocationSettings ||
                      locationResult.canOpenAppSettings)) ...[
                const SizedBox(height: UdoTheme.space2),
                TextButton.icon(
                  onPressed: locationResult.canOpenLocationSettings
                      ? openLocationSettings
                      : openAppSettings,
                  icon: const Icon(Icons.settings_outlined),
                  label: Text(
                    context.tr(
                      locationResult.canOpenLocationSettings
                          ? 'Open location settings'
                          : 'Open app settings',
                    ),
                  ),
                ),
              ],
            ],
          ],
        ),
      ),
    );
  }

  Widget _activityCard(
    BuildContext context,
    FieldSetup setup,
    WorkActivityRecord activity,
  ) {
    final claim = activity.claim;
    return Card(
      margin: const EdgeInsets.only(bottom: UdoTheme.space3),
      child: Padding(
        padding: const EdgeInsets.all(UdoTheme.space4),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              [
                context.tr(activity.typeLabel),
                ?activity.customerName,
              ].join(' · '),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: 4),
            Text(
              [
                activity.happenedAtIst,
                ?activity.transport,
                if (activity.kilometres != null)
                  '${activity.kilometres!.toStringAsFixed(2)} km',
              ].join(' · '),
              style: const TextStyle(color: UdoTheme.muted),
            ),
            if (activity.notes != null) Text(activity.notes!),
            if (claim != null) ...[
              const SizedBox(height: UdoTheme.space2),
              Text('Travel claim ₹${claim.amount}: ${claim.statusLabel}'),
              if (claim.decisionReason != null) Text(claim.decisionReason!),
            ],
            if (!activity.canClaim &&
                activity.claimBlocker != null &&
                activity.claimBlocker!.trim().isNotEmpty &&
                (claim == null || claim.status == 'rejected')) ...[
              const SizedBox(height: UdoTheme.space2),
              Text(
                context.tr(activity.claimBlocker!),
                style: const TextStyle(color: UdoTheme.muted),
              ),
            ],
            if (activity.canClaim ||
                (activity.lat != null && activity.lng != null))
              Wrap(
                spacing: UdoTheme.space2,
                children: [
                  if (activity.canClaim)
                    TextButton.icon(
                      onPressed: () => _open(
                        TravelClaimScreen(
                          api: widget.api,
                          token: widget.token,
                          activity: activity,
                          setup: setup,
                        ),
                        'Travel claim sent for approval.',
                      ),
                      icon: const Icon(Icons.receipt_long_outlined),
                      label: Text(
                        context.tr(
                          claim == null ? 'Claim travel' : 'Claim again',
                        ),
                      ),
                    ),
                  if (activity.lat != null && activity.lng != null)
                    TextButton.icon(
                      onPressed: () => openMap(activity.lat!, activity.lng!),
                      icon: const Icon(Icons.map_outlined),
                      label: Text(context.tr('View on map')),
                    ),
                ],
              ),
          ],
        ),
      ),
    );
  }
}

class TravelClaimScreen extends StatefulWidget {
  const TravelClaimScreen({
    super.key,
    required this.api,
    required this.token,
    required this.activity,
    required this.setup,
  });

  final UdoApi api;
  final String token;
  final WorkActivityRecord activity;
  final FieldSetup setup;

  @override
  State<TravelClaimScreen> createState() => _TravelClaimScreenState();
}

class _TravelClaimScreenState extends State<TravelClaimScreen> {
  static const _proofLabels = {
    'odometer_photo': 'Odometer photo',
    'receipt': 'Receipt or ticket',
  };

  final _proofs = <String, ProofFile>{};
  List<String> get _vehicleTypes =>
      widget.activity.claimVehicleTypes ?? widget.setup.vehicleTypes;
  List<String> get _requiredProof =>
      widget.activity.claimRequiredProof ?? widget.setup.requiredProof;
  late String? _vehicle = _vehicleTypes
      .where(
        (type) =>
            type.toLowerCase() == widget.activity.transport?.toLowerCase(),
      )
      .firstOrNull;
  bool _sending = false;
  String? _error;

  Future<void> _pick(String proof) async {
    try {
      final file = await pickProof(allowPdf: proof == 'receipt');
      if (file != null && mounted) {
        setState(() {
          _proofs[proof] = file;
          _error = null;
        });
      }
    } on PlatformException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } on MissingPluginException {
      if (mounted) {
        setState(() => _error = 'Files cannot be chosen on this device.');
      }
    }
  }

  Future<void> _submit() async {
    if (_sending) return;
    final vehicle = _vehicle;
    if (vehicle == null) {
      setState(() => _error = 'Choose the vehicle type.');
      return;
    }
    setState(() {
      _sending = true;
      _error = null;
    });
    try {
      await widget.api.submitTravelClaim(
        widget.token,
        widget.activity.id,
        vehicleType: vehicle,
        proofs: _proofs,
      );
      if (mounted) popRouteIfCurrent(context, true);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        popRouteIfCurrent(context, error.message);
      } else {
        setState(() => _error = error.message);
      }
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final activity = widget.activity;
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('Travel claim'))),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(UdoTheme.space4),
          children: [
            Text(
              '${context.tr(activity.typeLabel)} · ${activity.happenedAtIst}',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            if (activity.kilometres != null)
              Text('${activity.kilometres!.toStringAsFixed(2)} km'),
            const SizedBox(height: UdoTheme.space4),
            DropdownButtonFormField<String>(
              initialValue: _vehicle,
              decoration: InputDecoration(
                labelText: context.tr('Vehicle type'),
              ),
              items: [
                for (final type in _vehicleTypes)
                  DropdownMenuItem(value: type, child: Text(type)),
              ],
              onChanged: (value) => setState(() => _vehicle = value),
            ),
            for (final MapEntry(:key, :value) in _proofLabels.entries) ...[
              const SizedBox(height: UdoTheme.space4),
              OutlinedButton.icon(
                onPressed: _sending ? null : () => _pick(key),
                icon: Icon(
                  _proofs.containsKey(key) ? Icons.check : Icons.attach_file,
                ),
                label: Text(
                  _proofs[key]?.name ??
                      '$value${_requiredProof.contains(key) ? '' : ' (optional)'}',
                  overflow: TextOverflow.ellipsis,
                ),
              ),
            ],
            const SizedBox(height: UdoTheme.space4),
            Text(
              activity.claimRatePerKm != null
                  ? 'Rate on trip date: ₹${activity.claimRatePerKm} per km. ${context.tr('The amount is calculated from the rate on the day of the trip.')}'
                  : context.tr(
                      'The amount is calculated from the rate on the day of the trip.',
                    ),
              style: const TextStyle(color: UdoTheme.muted),
            ),
            if (_error != null) ...[
              const SizedBox(height: UdoTheme.space4),
              UdoNotice(context.tr(_error!), isError: true),
            ],
            const SizedBox(height: UdoTheme.space4),
            FilledButton(
              onPressed: _sending ? null : _submit,
              child: Text(
                context.tr(_sending ? 'Sending…' : 'Send for approval'),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
