import 'package:flutter/material.dart';

import '../ui/language.dart';

import 'package:flutter/services.dart';

import '../api/udo_api.dart';
import '../services/device.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';
import 'qr_display_screen.dart';

class StandDetailScreen extends StatefulWidget {
  const StandDetailScreen({
    super.key,
    required this.api,
    required this.session,
    required this.stand,
  });

  final UdoApi api;
  final StaffSession session;
  final AutoStand stand;

  @override
  State<StandDetailScreen> createState() => _StandDetailScreenState();
}

class _StandDetailScreenState extends State<StandDetailScreen> {
  static const _countsEnabled = bool.fromEnvironment(
    'UDO_VISIT_OBSERVED_COUNT_ENABLED',
  );
  final _notesController = TextEditingController();
  final _countController = TextEditingController();
  late Future<PaginatedResult<VisitRecord>> _visitHistory = _loadVisitHistory();
  bool _locationEnabled = false;
  bool _working = false;
  bool _locating = false;
  bool _sessionExpired = false;
  Map<String, double>? _location;
  LocationResult? _locationFailure;
  String? _error;

  void _notifySessionExpired(String message) {
    if (_sessionExpired) return;
    _sessionExpired = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) {
        popRouteIfCurrent(context, message);
      }
    });
  }

  @override
  void initState() {
    super.initState();
    _loadLocationSetting();
  }

  Future<void> _loadLocationSetting() async {
    try {
      final setup = await widget.api.fetchFieldSetup(widget.session.token);
      if (mounted && setup.locationEnabled != _locationEnabled) {
        setState(() => _locationEnabled = setup.locationEnabled);
      }
    } on UdoApiException catch (error) {
      if (error.status == 401) {
        _notifySessionExpired(error.message);
      }
    } catch (_) {
      // Keep location off if setup cannot be loaded.
    }
  }

  Future<PaginatedResult<VisitRecord>> _loadVisitHistory() {
    final request = widget.api
        .fetchVisits(widget.session.token, standId: widget.stand.id)
        .catchError((Object error, StackTrace stackTrace) {
          if (error is UdoApiException && error.status == 401) {
            _notifySessionExpired(error.message);
          }
          Error.throwWithStackTrace(error, stackTrace);
        });
    // Keep early errors available for FutureBuilder to render after a retry.
    request.ignore();
    return request;
  }

  void _refreshVisitHistory() {
    final history = _loadVisitHistory();
    setState(() {
      _visitHistory = history;
    });
  }

  @override
  void dispose() {
    _notesController.dispose();
    _countController.dispose();
    super.dispose();
  }

  Future<void> _checkIn({required bool openQr}) async {
    if (_working || _locating) return;
    final count = int.tryParse(_countController.text.trim());
    if (_countController.text.trim().isNotEmpty &&
        (count == null || count < 0 || count > 1000000)) {
      setState(() => _error = context.tr('Enter a valid observed auto count.'));
      return;
    }

    setState(() {
      _working = true;
      _error = null;
    });

    try {
      final visit = await widget.api.startOrGetVisit(
        widget.session.token,
        widget.stand.id,
        notes: _notesController.text,
        observedCount: count,
        latitude: _location?['lat'],
        longitude: _location?['lng'],
      );
      if (!mounted) return;

      if (openQr) {
        final result = await Navigator.of(context).push<Object>(
          MaterialPageRoute<Object>(
            builder: (_) => QrDisplayScreen(
              api: widget.api,
              session: widget.session,
              visit: visit,
              standName: widget.stand.name,
            ),
          ),
        );
        if (!mounted) return;
        if (result is String) {
          popRouteIfCurrent(context, result);
          return;
        }
        _refreshVisitHistory();
      } else {
        final started =
            visit.startedAtIst ?? formatIstTimestamp(context, visit.startedAt);
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              [
                if (Localizations.localeOf(context).languageCode == 'en')
                  'Checked in at ${widget.stand.name} (stand #${visit.standId}).'
                else
                  '${context.tr('Checked in (IST)')} · ${widget.stand.name} (#${visit.standId})',
                ?started,
              ].join(' '),
            ),
          ),
        );
        popRouteIfCurrent(context, true);
      }
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        popRouteIfCurrent(context, error.message);
      } else {
        setState(() => _error = error.message);
      }
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _getLocation() async {
    setState(() {
      _locating = true;
      _error = null;
      _locationFailure = null;
    });
    try {
      final result = await requestCurrentLocation();
      if (!mounted) return;
      final position = result.position;
      setState(() {
        _location = position == null
            ? null
            : {'lat': position.lat, 'lng': position.lng};
        if (position == null) {
          _locationFailure = result;
          _error = result.failure == LocationFailure.unavailable
              ? context.tr('Location unavailable. You can still check in.')
              : context.tr(
                  '${result.messageFor(contextLabel: 'record the stand visit location')} You can still check in.',
                );
        }
      });
    } finally {
      if (mounted) setState(() => _locating = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final stand = widget.stand;

    return Scaffold(
      appBar: AppBar(title: Text(stand.name)),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: ListView(
              padding: const EdgeInsets.all(UdoTheme.space4),
              children: [
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(UdoTheme.space5),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Expanded(
                              child: Text(
                                stand.name,
                                style: Theme.of(context)
                                    .textTheme
                                    .headlineSmall,
                              ),
                            ),
                            const SizedBox(width: UdoTheme.space2),
                            CategoryBadge(category: stand.category),
                          ],
                        ),
                        const SizedBox(height: UdoTheme.space3),
                        DetailRow(
                          label: context.tr('Locality'),
                          value: stand.locality,
                        ),
                        const Divider(color: UdoTheme.line),
                        DetailRow(
                          label: context.tr('Auto count'),
                          value: '${stand.autoCount} ${context.tr('autos')}',
                        ),
                        if (stand.customerCount != null) ...[
                          const Divider(color: UdoTheme.line),
                          DetailRow(
                            label: context.tr('Customers'),
                            value: '${stand.customerCount}',
                          ),
                        ],
                        if (formatIstTimestamp(context, stand.lastVisitAt)
                            case final lastVisit?) ...[
                          const Divider(color: UdoTheme.line),
                          DetailRow(
                            label: context.tr('Last visit'),
                            value: lastVisit,
                          ),
                        ],
                        if (stand.notes != null &&
                            stand.notes!.trim().isNotEmpty) ...[
                          const Divider(color: UdoTheme.line),
                          DetailRow(
                            label: context.tr('Notes'),
                            value: stand.notes!,
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
                const SizedBox(height: UdoTheme.space4),
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(UdoTheme.space5),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Text(
                          context.tr('Start visit & capture leads'),
                          style: Theme.of(context).textTheme.titleMedium,
                        ),
                        const SizedBox(height: UdoTheme.space3),
                        if (_error != null) ...[
                          UdoNotice(_error!, isError: true),
                          const SizedBox(height: UdoTheme.space3),
                        ],
                        TextField(
                          controller: _notesController,
                          maxLines: 2,
                          textInputAction: TextInputAction.done,
                          decoration: InputDecoration(
                            labelText: context.tr('Visit notes (optional)'),
                            hintText: context.tr('e.g. Morning stand visit'),
                          ),
                        ),
                        if (_countsEnabled)
                          TextField(
                            controller: _countController,
                            keyboardType: TextInputType.number,
                            inputFormatters: [
                              FilteringTextInputFormatter.digitsOnly,
                            ],
                            decoration: InputDecoration(
                              labelText: context.tr(
                                'Observed auto count (optional)',
                              ),
                            ),
                          ),
                        if (_locationEnabled) ...[
                          TextButton.icon(
                            onPressed: _locating || _working
                                ? null
                                : _location == null
                                ? _getLocation
                                : () => setState(() {
                                    _location = null;
                                    _locationFailure = null;
                                  }),
                            icon: const Icon(Icons.my_location),
                            label: Text(
                              _locating
                                  ? context.tr('Getting location…')
                                  : _location == null
                                  ? context.tr('Add location')
                                  : context.tr('Remove location'),
                            ),
                          ),
                          if (_locationFailure != null &&
                              (_locationFailure!.canOpenLocationSettings ||
                                  _locationFailure!.canOpenAppSettings))
                            TextButton.icon(
                              onPressed:
                                  _locationFailure!.canOpenLocationSettings
                                  ? openLocationSettings
                                  : openAppSettings,
                              icon: const Icon(Icons.settings_outlined),
                              label: Text(
                                context.tr(
                                  _locationFailure!.canOpenLocationSettings
                                      ? 'Open location settings'
                                      : 'Open app settings',
                                ),
                              ),
                            ),
                        ],
                        const SizedBox(height: UdoTheme.space4),
                        FilledButton.icon(
                          onPressed: _working || _locating
                              ? null
                              : () => _checkIn(openQr: true),
                          icon: const Icon(Icons.qr_code_2),
                          label: Text(
                            _working
                                ? context.tr('Starting visit…')
                                : context.tr('Check in & Show QR'),
                          ),
                        ),
                        const SizedBox(height: UdoTheme.space3),
                        OutlinedButton.icon(
                          onPressed: _working || _locating
                              ? null
                              : () => _checkIn(openQr: false),
                          icon: const Icon(Icons.login),
                          label: Text(context.tr('Check in only')),
                        ),
                      ],
                    ),
                  ),
                ),
                const SizedBox(height: UdoTheme.space4),
                _buildVisitHistory(context),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Widget _buildVisitHistory(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          context.tr('Recent visits'),
          style: Theme.of(context).textTheme.titleMedium,
        ),
        const SizedBox(height: UdoTheme.space2),
        FutureBuilder<PaginatedResult<VisitRecord>>(
          future: _visitHistory,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              return ErrorStateCard(
                message: switch (snapshot.error) {
                  UdoApiException(:final message) => message,
                  _ => context.tr('Unable to load visits for this stand.'),
                },
                onRetry: _refreshVisitHistory,
              );
            }

            final history = snapshot.data!;
            if (history.items.isEmpty) {
              return EmptyStateCard(
                icon: Icons.history,
                title: context.tr('No visits yet'),
                message: context.tr(
                  'Your visits to this stand will appear here.',
                ),
              );
            }

            return Card(
              child: Padding(
                padding: const EdgeInsets.all(UdoTheme.space4),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      '${history.total} ${context.tr(history.total == 1 ? 'visit' : 'visits')}',
                    ),
                    for (final visit in history.items.take(3)) ...[
                      const Divider(color: UdoTheme.line),
                      DetailRow(
                        label:
                            visit.startedAtIst ??
                            formatIstTimestamp(context, visit.startedAt) ??
                            context.tr('Visit time not recorded'),
                        value:
                            Localizations.localeOf(context).languageCode == 'en'
                            ? '${visit.durationMinutes} min · ${visit.leadsCount} ${visit.leadsCount == 1 ? 'lead' : 'leads'} captured'
                            : '${visit.durationMinutes} ${context.tr('min')} · ${visit.leadsCount} ${context.tr('leads')}',
                      ),
                    ],
                  ],
                ),
              ),
            );
          },
        ),
      ],
    );
  }
}
