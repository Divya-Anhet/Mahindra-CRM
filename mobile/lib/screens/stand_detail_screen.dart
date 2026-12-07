import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../api/udo_api.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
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
  static const _gpsEnabled = bool.fromEnvironment('UDO_VISIT_GPS_ENABLED');
  static const _locationChannel = MethodChannel('udo/visit_location');
  final _notesController = TextEditingController();
  final _countController = TextEditingController();
  bool _working = false;
  bool _locating = false;
  Map<String, double>? _location;
  String? _error;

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
      setState(() => _error = 'Enter a valid observed auto count.');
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
        await Navigator.of(context).push(
          MaterialPageRoute<void>(
            builder: (_) => QrDisplayScreen(
              api: widget.api,
              session: widget.session,
              visit: visit,
              standName: widget.stand.name,
            ),
          ),
        );
      } else {
        final started = visit.startedAtIst;
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              [
                'Checked in at ${widget.stand.name} (stand #${visit.standId}).',
                ?started,
              ].join(' '),
            ),
          ),
        );
        Navigator.of(context).pop(true);
      }
    } on UdoApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _getLocation() async {
    setState(() {
      _locating = true;
      _error = null;
    });
    try {
      final position = await _locationChannel.invokeMapMethod<String, double>(
        'currentLocation',
      );
      if (!mounted) return;
      setState(() {
        _location = position;
        if (position == null) {
          _error = 'Location unavailable. You can still check in.';
        }
      });
    } on PlatformException {
      if (mounted) {
        setState(
          () => _error = 'Location unavailable. You can still check in.',
        );
      }
    } on MissingPluginException {
      if (mounted) {
        setState(() => _error = 'Location unavailable on this device.');
      }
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
                        DetailRow(label: 'Locality', value: stand.locality),
                        const Divider(color: UdoTheme.line),
                        DetailRow(
                          label: 'Auto count',
                          value: '${stand.autoCount} autos',
                        ),
                        if (stand.lastVisitAt != null) ...[
                          const Divider(color: UdoTheme.line),
                          DetailRow(
                            label: 'Last visit (UTC)',
                            value: stand.lastVisitAt!,
                          ),
                        ],
                        if (stand.notes != null &&
                            stand.notes!.trim().isNotEmpty) ...[
                          const Divider(color: UdoTheme.line),
                          DetailRow(label: 'Notes', value: stand.notes!),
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
                          'Start visit & capture leads',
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
                          decoration: const InputDecoration(
                            labelText: 'Visit notes (optional)',
                            hintText: 'e.g. Morning stand visit',
                          ),
                        ),
                        if (_countsEnabled)
                          TextField(
                            controller: _countController,
                            keyboardType: TextInputType.number,
                            inputFormatters: [
                              FilteringTextInputFormatter.digitsOnly,
                            ],
                            decoration: const InputDecoration(
                              labelText: 'Observed auto count (optional)',
                            ),
                          ),
                        if (_gpsEnabled)
                          TextButton.icon(
                            onPressed: _locating || _working
                                ? null
                                : _location == null
                                ? _getLocation
                                : () => setState(() => _location = null),
                            icon: const Icon(Icons.my_location),
                            label: Text(
                              _locating
                                  ? 'Getting location…'
                                  : _location == null
                                  ? 'Add location'
                                  : 'Remove location',
                            ),
                          ),
                        const SizedBox(height: UdoTheme.space4),
                        FilledButton.icon(
                          onPressed: _working || _locating
                              ? null
                              : () => _checkIn(openQr: true),
                          icon: const Icon(Icons.qr_code_2),
                          label: Text(
                            _working ? 'Starting visit…' : 'Check in & Show QR',
                          ),
                        ),
                        const SizedBox(height: UdoTheme.space3),
                        OutlinedButton.icon(
                          onPressed: _working || _locating
                              ? null
                              : () => _checkIn(openQr: false),
                          icon: const Icon(Icons.login),
                          label: const Text('Check in only'),
                        ),
                      ],
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
