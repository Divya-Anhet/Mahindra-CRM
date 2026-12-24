import 'dart:math';

import 'package:flutter/material.dart';

import '../ui/language.dart';

import '../api/udo_api.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';

class ManualLeadScreen extends StatefulWidget {
  const ManualLeadScreen({
    super.key,
    required this.api,
    required this.token,
    required this.stands,
    this.vehicleBrands = const [],
    this.lead,
  });

  final UdoApi api;
  final String token;
  final List<DashboardStandOption> stands;
  final List<String> vehicleBrands;
  final LeadRecord? lead;

  @override
  State<ManualLeadScreen> createState() => _ManualLeadScreenState();
}

class _ManualLeadScreenState extends State<ManualLeadScreen> {
  final _form = GlobalKey<FormState>();
  final _details = <String, dynamic>{};
  late final String _submissionKey = _newSubmissionKey();
  late String _language = widget.lead?.language ?? 'en';
  late String _name = widget.lead?.name ?? '';
  late String _mobile = widget.lead?.waNumber ?? '';
  late String? _location = widget.lead?.locationDescription;
  late int? _standId = widget.lead?.standId;
  late String _followUp = widget.lead?.phoneFollowUpStatus ?? 'pending';
  static const _otherBrandValue = '__other__';
  String _selectedBrandChoice = '';
  String? _otherBrandText;
  String? _duplicatePlateWarning;
  String _lastCheckedPlate = '';
  bool _saving = false;
  String? _error;

  static const _options = {
    'owner_or_driver': (
      'Owner or driver',
      {'owner': 'Owner', 'driver': 'Driver'},
    ),
    'fuel_type': (
      'Engine / fuel type',
      {
        'petrol_cng': 'Petrol + CNG',
        'lpg': 'LPG',
        'diesel': 'Diesel',
        'ev': 'Electric Vehicle (EV)',
      },
    ),
    'usage': ('Usage', {'passenger': 'Passenger', 'cargo': 'Cargo'}),
    'condition': (
      'Vehicle condition',
      {'stock': 'As It Is (Stock)', 'modified': 'Modified'},
    ),
    'purchase_preference': (
      'Purchase preference',
      {'exchange': 'Exchange', 'buy_new': 'Buy New'},
    ),
    'payment_preference': (
      'Payment preference',
      {'finance': 'Finance assistance', 'cash': 'Cash in Hand'},
    ),
  };

  @override
  void initState() {
    super.initState();
    _details.addAll(widget.lead?.driverVehicleDetails ?? {});
    final initialBrand = (_details['brand'] as String?)?.trim() ?? '';
    if (widget.vehicleBrands.isNotEmpty && initialBrand.isNotEmpty) {
      if (widget.vehicleBrands.contains(initialBrand)) {
        _selectedBrandChoice = initialBrand;
      } else {
        _selectedBrandChoice = _otherBrandValue;
        _otherBrandText = initialBrand;
      }
    }
  }

  String _newSubmissionKey() {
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

  Future<void> _checkRegistrationPlate(String rawValue) async {
    final normalized = rawValue.trim().toUpperCase().replaceAll(
      RegExp(r'[\s-]+'),
      '',
    );
    if (normalized.isEmpty) {
      _lastCheckedPlate = '';
      if (_duplicatePlateWarning != null && mounted) {
        setState(() => _duplicatePlateWarning = null);
      }
      return;
    }
    if (normalized == _lastCheckedPlate) return;
    _lastCheckedPlate = normalized;
    final duplicate = await widget.api.checkDuplicateRegistrationNumber(
      widget.token,
      rawValue,
      ignoreLeadId: widget.lead?.id,
    );
    if (!mounted || normalized != _lastCheckedPlate) return;
    setState(() {
      _duplicatePlateWarning = duplicate
          ? context.tr(
              'Note: This registration number already appears on an existing enquiry. You can still save if another driver uses this vehicle.',
            )
          : null;
    });
  }

  Future<void> _save() async {
    final form = _form.currentState!;
    final invalid = form.validateGranularly();
    if (invalid.isNotEmpty) {
      final firstField = invalid.first;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (firstField.mounted) {
          Scrollable.ensureVisible(firstField.context, alignment: 0.15);
        }
      });
      return;
    }
    form.save();
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final lead = await widget.api.saveManualLead(widget.token, {
        'name': _name,
        if (widget.lead == null || _language != widget.lead!.language)
          'language': _language,
        if (widget.lead == null) ...{
          'wa_number': _mobile,
          'submission_key': _submissionKey,
        },
        // A historical stand can be inactive. Only validate a new assignment.
        if (widget.lead == null || _standId != widget.lead!.standId)
          'stand_id': _standId,
        'location_description': _location?.trim(),
        'driver_vehicle_details': _details,
        if (widget.lead != null) 'phone_follow_up_status': _followUp,
      }, leadId: widget.lead?.id);
      if (mounted) Navigator.of(context).pop(lead);
    } on UdoApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Widget _field(String field, String label, {bool number = false}) {
    return TextFormField(
      initialValue: _details[field]?.toString(),
      decoration: InputDecoration(labelText: context.tr(label)),
      keyboardType: number ? TextInputType.number : TextInputType.text,
      textInputAction: TextInputAction.next,
      validator: (value) {
        if (!number || value == null || value.trim().isEmpty) return null;
        final age = int.tryParse(value.trim());
        return age == null || age < (field == 'driver_age' ? 1 : 0) || age > 125
            ? context.tr('Enter a valid age.')
            : null;
      },
      onSaved: (value) {
        final text = value?.trim() ?? '';
        _details[field] = text.isEmpty
            ? null
            : (number ? int.parse(text) : text);
      },
    );
  }

  Widget _choice(String field) {
    final (label, options) = _options[field]!;
    return DropdownButtonFormField<String>(
      initialValue: _details[field] as String? ?? '',
      isExpanded: true,
      decoration: InputDecoration(labelText: context.tr(label)),
      items: [
        DropdownMenuItem(
          value: '',
          child: Text(context.tr('Select an option')),
        ),
        for (final option in options.entries)
          DropdownMenuItem(
            value: option.key,
            child: Text(context.tr(option.value)),
          ),
      ],
      onChanged: (value) => _details[field] = value == '' ? null : value,
    );
  }

  Widget _brandField() {
    if (widget.vehicleBrands.isEmpty) {
      return _field('brand', context.tr('Current vehicle brand'));
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      spacing: UdoTheme.space3,
      children: [
        DropdownButtonFormField<String>(
          initialValue: _selectedBrandChoice,
          isExpanded: true,
          decoration: InputDecoration(
            labelText: context.tr('Current vehicle brand'),
          ),
          items: [
            DropdownMenuItem(
              value: '',
              child: Text(context.tr('Select a brand')),
            ),
            for (final brand in widget.vehicleBrands)
              DropdownMenuItem(value: brand, child: Text(brand)),
            DropdownMenuItem(
              value: _otherBrandValue,
              child: Text(context.tr('Other (specify)')),
            ),
          ],
          onChanged: (value) {
            setState(() {
              _selectedBrandChoice = value ?? '';
              if (_selectedBrandChoice == _otherBrandValue) {
                final text = _otherBrandText?.trim() ?? '';
                _details['brand'] = text.isEmpty ? null : text;
              } else {
                _details['brand'] = _selectedBrandChoice.isEmpty
                    ? null
                    : _selectedBrandChoice;
              }
            });
          },
          onSaved: (value) {
            final choice = value ?? '';
            if (choice != _otherBrandValue) {
              _details['brand'] = choice.isEmpty ? null : choice;
            }
          },
        ),
        if (_selectedBrandChoice == _otherBrandValue)
          TextFormField(
            initialValue: _otherBrandText,
            decoration: InputDecoration(
              labelText: context.tr('Specify vehicle brand'),
              counterText: '',
            ),
            maxLength: 100,
            textInputAction: TextInputAction.next,
            onChanged: (value) => _otherBrandText = value,
            onSaved: (value) {
              final text = value?.trim() ?? '';
              _details['brand'] = text.isEmpty ? null : text;
            },
          ),
      ],
    );
  }

  Widget _section(String title, List<Widget> fields, {String? description}) {
    final typography = Theme.of(context).textTheme;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(UdoTheme.space4),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          spacing: UdoTheme.space4,
          children: [
            Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              spacing: UdoTheme.space2,
              children: [
                Semantics(
                  header: true,
                  child: Text(title, style: typography.titleMedium),
                ),
                if (description != null)
                  Text(
                    description,
                    style: typography.bodySmall?.copyWith(
                      color: UdoTheme.muted,
                    ),
                  ),
              ],
            ),
            ...fields,
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final edit = widget.lead != null;
    final standOptions = {
      for (final stand in widget.stands) stand.id: stand.name,
      if (_standId != null &&
          !widget.stands.any((stand) => stand.id == _standId))
        _standId!: widget.lead?.standName ?? context.tr('Selected auto stand'),
    };

    return Scaffold(
      appBar: AppBar(
        title: Text(
          edit ? context.tr('Edit phone lead') : context.tr('Add manual lead'),
        ),
      ),
      body: SafeArea(
        child: Form(
          key: _form,
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(UdoTheme.space4),
            child: Center(
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 600),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  spacing: UdoTheme.space5,
                  children: [
                    _section(
                      context.tr('Driver details'),
                      [
                        DriverLanguagePicker(
                          value: _language,
                          onChanged: (value) => _language = value,
                        ),
                        TextFormField(
                          initialValue: _name,
                          decoration: InputDecoration(
                            labelText: context.tr('Driver name'),
                            counterText: '',
                          ),
                          maxLength: 150,
                          textInputAction: TextInputAction.next,
                          validator: (value) => (value ?? '').trim().isEmpty
                              ? context.tr('Enter the driver name.')
                              : null,
                          onSaved: (value) => _name = value!.trim(),
                        ),
                        TextFormField(
                          initialValue: _mobile,
                          decoration: InputDecoration(
                            labelText: context.tr('Mobile number'),
                          ),
                          keyboardType: TextInputType.phone,
                          textInputAction: TextInputAction.next,
                          readOnly: edit,
                          validator: (value) =>
                              !edit && (value ?? '').trim().isEmpty
                              ? context.tr('Enter the mobile number.')
                              : null,
                          onSaved: edit
                              ? null
                              : (value) => _mobile = value!.trim(),
                        ),
                        _field(
                          'driver_age',
                          context.tr('Driver age'),
                          number: true,
                        ),
                        _choice('owner_or_driver'),
                      ],
                      description: edit
                          ? context.tr('Driver name is required.')
                          : context.tr(
                              'Driver name and mobile number are required.',
                            ),
                    ),
                    _section(context.tr('Location'), [
                      DropdownButtonFormField<int>(
                        initialValue: _standId ?? 0,
                        isExpanded: true,
                        decoration: InputDecoration(
                          labelText: context.tr('Auto stand'),
                        ),
                        items: [
                          DropdownMenuItem(
                            value: 0,
                            child: Text(context.tr('Unassigned')),
                          ),
                          for (final stand in standOptions.entries)
                            DropdownMenuItem(
                              value: stand.key,
                              child: Text(
                                stand.value,
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                        ],
                        onChanged: (value) => setState(
                          () => _standId = value == 0 ? null : value,
                        ),
                      ),
                      TextFormField(
                        initialValue: _location,
                        decoration: InputDecoration(
                          labelText: context.tr('Location description'),
                          counterText: '',
                        ),
                        maxLength: 255,
                        textInputAction: TextInputAction.next,
                        onSaved: (value) => _location = value,
                      ),
                    ]),
                    _section(context.tr('Existing vehicle'), [
                      Focus(
                        onFocusChange: (hasFocus) {
                          if (!hasFocus) {
                            _checkRegistrationPlate(
                              (_details['registration_number'] as String?) ??
                                  '',
                            );
                          }
                        },
                        child: TextFormField(
                          initialValue: _details['registration_number']
                              ?.toString(),
                          decoration: InputDecoration(
                            labelText: context.tr(
                              'Vehicle registration number',
                            ),
                          ),
                          textInputAction: TextInputAction.next,
                          onChanged: (value) =>
                              _details['registration_number'] = value.trim(),
                          onSaved: (value) {
                            final text = value?.trim() ?? '';
                            _details['registration_number'] = text.isEmpty
                                ? null
                                : text;
                          },
                        ),
                      ),
                      if (_duplicatePlateWarning != null)
                        UdoNotice(_duplicatePlateWarning!),
                      _brandField(),
                      _field(
                        'vehicle_age',
                        context.tr('Existing vehicle age (years)'),
                        number: true,
                      ),
                      _choice('fuel_type'),
                      _choice('usage'),
                      _choice('condition'),
                    ]),
                    _section(context.tr('Purchase preferences'), [
                      _choice('purchase_preference'),
                      _choice('payment_preference'),
                    ]),
                    if (edit)
                      _section(context.tr('Follow-up'), [
                        DropdownButtonFormField<String>(
                          initialValue: _followUp,
                          isExpanded: true,
                          decoration: InputDecoration(
                            labelText: context.tr('Phone follow-up'),
                          ),
                          items: [
                            DropdownMenuItem(
                              value: 'pending',
                              child: Text(context.tr('Pending')),
                            ),
                            DropdownMenuItem(
                              value: 'contacted',
                              child: Text(context.tr('Contacted')),
                            ),
                            DropdownMenuItem(
                              value: 'no_answer',
                              child: Text(context.tr('No answer')),
                            ),
                          ],
                          onChanged: (value) => _followUp = value ?? 'pending',
                        ),
                      ]),
                    if (_error != null) UdoNotice(_error!, isError: true),
                    FilledButton(
                      onPressed: _saving ? null : _save,
                      child: Text(
                        _saving
                            ? context.tr('Saving…')
                            : context.tr('Save lead'),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
