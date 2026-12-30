import 'package:flutter/material.dart';

import '../api/udo_api.dart';
import '../services/device.dart';
import '../ui/language.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';

/// Records a visit when a customer is given, or any other work activity.
/// Pops true once saved, or the message when the session has ended.
class RecordWorkScreen extends StatefulWidget {
  const RecordWorkScreen({
    super.key,
    required this.api,
    required this.token,
    this.customerId,
    this.customerName,
  });

  final UdoApi api;
  final String token;
  final int? customerId;
  final String? customerName;

  @override
  State<RecordWorkScreen> createState() => _RecordWorkScreenState();
}

class _RecordWorkScreenState extends State<RecordWorkScreen> {
  final _form = GlobalKey<FormState>();
  final _transport = TextEditingController();
  final _kilometres = TextEditingController();
  final _notes = TextEditingController();
  final _submissionKey = newSubmissionKey();
  FieldSetup? _setup;
  String? _loadError;
  String? _type;
  String? _visitTransport;
  String? _error;
  bool _saving = false;
  bool _locationFailed = false;
  LocationResult? _locationResult;

  bool get _isVisit => widget.customerId != null;
  bool get _needsTransport => _type == 'showroom' || _type == 'test_drive';
  bool get _usesLocation =>
      _setup!.locationEnabled && (_isVisit || _type == 'test_drive');

  @override
  void initState() {
    super.initState();
    _loadSetup();
  }

  @override
  void dispose() {
    _transport.dispose();
    _kilometres.dispose();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _loadSetup() async {
    setState(() => _loadError = null);
    try {
      final setup = await widget.api.fetchFieldSetup(widget.token);
      if (mounted) setState(() => _setup = setup);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        popRouteIfCurrent(context, error.message);
      } else {
        setState(() => _loadError = error.message);
      }
    }
  }

  Future<void> _save({bool withoutLocation = false}) async {
    if (_saving || !_form.currentState!.validate()) return;
    setState(() {
      _saving = true;
      _error = null;
      _locationResult = null;
    });
    try {
      ({double lat, double lng})? position;
      if (_usesLocation && !withoutLocation) {
        final result = await requestCurrentLocation();
        if (!mounted) return;
        position = result.position;
        if (position == null) {
          setState(() {
            _locationFailed = true;
            _locationResult = result;
            final base = result.messageFor(
              contextLabel: _isVisit
                  ? 'record the visit location'
                  : 'record the activity location',
              visitRequiresLocation: _isVisit && _setup!.visitRequiresLocation,
            );
            _error =
                _isVisit &&
                    _setup!.visitRequiresLocation &&
                    !base.contains('will not count')
                ? '$base A visit saved without it will not count towards your target.'
                : base;
          });
          return;
        }
      }
      final transport = _isVisit ? _visitTransport : _transport.text.trim();
      final input = <String, dynamic>{
        'submission_key': _submissionKey,
        if (transport != null && transport.isNotEmpty) 'transport': transport,
        if (_setup!.enterKilometres && _kilometres.text.trim().isNotEmpty)
          'km_entered': _kilometres.text.trim(),
        if (_notes.text.trim().isNotEmpty) 'notes': _notes.text.trim(),
        if (position != null) ...{'lat': position.lat, 'lng': position.lng},
      };
      if (_isVisit) {
        await widget.api.recordCustomerVisit(
          widget.token,
          widget.customerId!,
          input,
        );
      } else {
        await widget.api.recordWorkActivity(widget.token, {
          ...input,
          'type': _type,
        });
      }
      if (mounted) popRouteIfCurrent(context, true);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        popRouteIfCurrent(context, error.message);
      } else {
        setState(() => _error = error.message);
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final setup = _setup;
    return Scaffold(
      appBar: AppBar(
        title: Text(context.tr(_isVisit ? 'Record visit' : 'Add activity')),
      ),
      body: SafeArea(
        child: setup == null
            ? _loadError == null
                  ? const Center(child: CircularProgressIndicator())
                  : Padding(
                      padding: const EdgeInsets.all(UdoTheme.space4),
                      child: ErrorStateCard(
                        message: _loadError!,
                        onRetry: _loadSetup,
                      ),
                    )
            : Form(
                key: _form,
                child: ListView(
                  padding: const EdgeInsets.all(UdoTheme.space4),
                  children: _fields(context, setup),
                ),
              ),
      ),
    );
  }

  List<Widget> _fields(BuildContext context, FieldSetup setup) {
    final visitTransportOptions = <String>{
      for (final mode
          in (setup.vehicleTypes.isNotEmpty
              ? setup.vehicleTypes
              : const ['Two-wheeler', 'Four-wheeler']))
        if (mode.trim().isNotEmpty) mode.trim(),
    }.toList(growable: false);
    final selectedVisitTransport =
        (_visitTransport != null &&
            visitTransportOptions.contains(_visitTransport))
        ? _visitTransport!
        : '';

    return [
      if (_isVisit)
        Text(
          widget.customerName ?? '',
          style: Theme.of(context).textTheme.titleMedium,
        )
      else
        DropdownButtonFormField<String>(
          initialValue: _type,
          decoration: InputDecoration(labelText: context.tr('Work type')),
          items: [
            for (final type in setup.workTypes.entries)
              DropdownMenuItem(
                value: type.key,
                child: Text(context.tr(type.value)),
              ),
          ],
          validator: (value) =>
              value == null ? context.tr('Choose the type of work.') : null,
          onChanged: (value) => setState(() {
            _type = value;
            _locationFailed = false;
            _error = null;
          }),
        ),
      const SizedBox(height: UdoTheme.space4),
      if (_isVisit)
        DropdownButtonFormField<String>(
          initialValue: selectedVisitTransport,
          isExpanded: true,
          decoration: InputDecoration(
            labelText: context.tr('Mode of transport (optional)'),
          ),
          items: [
            DropdownMenuItem(
              value: '',
              child: Text(context.tr('Not specified')),
            ),
            for (final mode in visitTransportOptions)
              DropdownMenuItem(value: mode, child: Text(context.tr(mode))),
          ],
          onChanged: _saving
              ? null
              : (value) => setState(() => _visitTransport = value),
        )
      else
        TextFormField(
          controller: _transport,
          maxLength: 40,
          decoration: InputDecoration(
            labelText: context.tr(
              _needsTransport
                  ? 'Mode of transport'
                  : 'Mode of transport (optional)',
            ),
            hintText: context.tr('For example, two-wheeler or bus'),
            counterText: '',
          ),
          validator: (value) => _needsTransport && (value ?? '').trim().isEmpty
              ? context.tr('Enter the mode of transport.')
              : null,
        ),
      if (!_isVisit && setup.vehicleTypes.isNotEmpty) ...[
        const SizedBox(height: UdoTheme.space2),
        Wrap(
          spacing: UdoTheme.space2,
          children: [
            for (final vehicle in setup.vehicleTypes)
              ActionChip(
                label: Text(vehicle),
                onPressed: () => setState(() => _transport.text = vehicle),
              ),
          ],
        ),
      ],
      if (setup.enterKilometres) ...[
        const SizedBox(height: UdoTheme.space4),
        TextFormField(
          controller: _kilometres,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          decoration: InputDecoration(
            labelText: context.tr('Kilometres travelled (optional)'),
          ),
          validator: (value) {
            final text = (value ?? '').trim();
            if (text.isEmpty) return null;
            final km = double.tryParse(text);
            return !RegExp(r'^\d+(\.\d{1,2})?$').hasMatch(text) ||
                    km == null ||
                    km > 99999.99
                ? context.tr('Enter kilometres, for example 12.5.')
                : null;
          },
        ),
      ],
      const SizedBox(height: UdoTheme.space4),
      TextFormField(
        controller: _notes,
        maxLength: 2000,
        maxLines: 3,
        decoration: InputDecoration(
          labelText: context.tr('Notes (optional)'),
          counterText: '',
        ),
      ),
      if (_usesLocation) ...[
        const SizedBox(height: UdoTheme.space3),
        Text(
          context.tr('Your location is recorded once, when you save.'),
          style: const TextStyle(color: UdoTheme.muted),
        ),
      ],
      if (_error != null) ...[
        const SizedBox(height: UdoTheme.space4),
        UdoNotice(context.tr(_error!), isError: true),
      ],
      const SizedBox(height: UdoTheme.space4),
      FilledButton(
        onPressed: _saving ? null : _save,
        child: Text(
          context.tr(
            _saving
                ? 'Saving…'
                : _locationFailed
                ? 'Try again'
                : 'Save',
          ),
        ),
      ),
      if (_locationFailed && _usesLocation) ...[
        if (_locationResult != null &&
            (_locationResult!.canOpenLocationSettings ||
                _locationResult!.canOpenAppSettings)) ...[
          const SizedBox(height: UdoTheme.space2),
          TextButton.icon(
            onPressed: _locationResult!.canOpenLocationSettings
                ? openLocationSettings
                : openAppSettings,
            icon: const Icon(Icons.settings_outlined),
            label: Text(
              context.tr(
                _locationResult!.canOpenLocationSettings
                    ? 'Open location settings'
                    : 'Open app settings',
              ),
            ),
          ),
        ],
        const SizedBox(height: UdoTheme.space3),
        OutlinedButton(
          onPressed: _saving ? null : () => _save(withoutLocation: true),
          child: Text(context.tr('Save without location')),
        ),
      ],
    ];
  }
}
