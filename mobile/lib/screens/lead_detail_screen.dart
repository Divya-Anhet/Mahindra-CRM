import 'dart:async';

import 'package:flutter/material.dart';

import '../ui/language.dart';

import 'package:flutter/services.dart';

import '../api/udo_api.dart';
import '../ui/lead_contact_actions.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';
import 'manual_lead_screen.dart';

class LeadDetailScreen extends StatefulWidget {
  const LeadDetailScreen({
    super.key,
    required this.lead,
    required this.api,
    required this.token,
    required this.pollInterval,
    this.staffId,
  });

  final LeadRecord lead;
  final UdoApi api;
  final String token;
  final Duration? pollInterval;
  final int? staffId;

  @override
  State<LeadDetailScreen> createState() => _LeadDetailScreenState();
}

class _LeadDetailScreenState extends State<LeadDetailScreen> {
  late LeadRecord _lead = widget.lead;
  Timer? _poll;
  bool _refreshing = false;
  bool _unavailable = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    unawaited(_refresh());
    final interval = widget.pollInterval;
    if (interval != null) {
      _poll = Timer.periodic(interval, (_) {
        final lifecycle = WidgetsBinding.instance.lifecycleState;
        if (ModalRoute.isCurrentOf(context) == true &&
            (lifecycle == null || lifecycle == AppLifecycleState.resumed)) {
          unawaited(_refresh());
        }
      });
    }
  }

  @override
  void dispose() {
    _poll?.cancel();
    super.dispose();
  }

  Future<void> _refresh() async {
    if (_refreshing || _unavailable) return;
    setState(() => _refreshing = true);
    try {
      final latest = await widget.api.fetchLead(widget.token, widget.lead.id);
      if (!mounted) return;
      setState(() {
        _lead = latest;
        _error = null;
      });
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        _poll?.cancel();
        popRouteIfCurrent(context, error.message);
        return;
      }
      setState(() {
        _error = error.message;
        _unavailable = error.status == 403 || error.status == 404;
        if (_unavailable) _poll?.cancel();
      });
    } finally {
      if (mounted) setState(() => _refreshing = false);
    }
  }

  Future<void> _editLocation() async {
    var description = _lead.locationDescription ?? '';
    final updated = await showDialog<String>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(context.tr('Lead location')),
        content: TextFormField(
          initialValue: description,
          decoration: InputDecoration(
            labelText: context.tr('Auto stand or locality'),
          ),
          maxLength: 255,
          onChanged: (value) => description = value,
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: Text(context.tr('Cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(description.trim()),
            child: Text(context.tr('Save')),
          ),
        ],
      ),
    );
    if (updated == null || !mounted) return;
    try {
      await widget.api.updateLeadLocation(widget.token, _lead.id, updated);
      if (mounted) unawaited(_refresh());
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        _poll?.cancel();
        popRouteIfCurrent(context, error.message);
        return;
      }
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.tr(error.message))));
    }
  }

  Future<void> _copyNumber(BuildContext context) async {
    await Clipboard.setData(ClipboardData(text: _lead.waNumber));
    if (!context.mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(context.tr('Number copied to clipboard.'))),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (_unavailable) {
      return Scaffold(
        appBar: AppBar(title: Text(context.tr('Lead details'))),
        body: SafeArea(
          child: Center(
            child: Text(context.tr('This lead is no longer available.')),
          ),
        ),
      );
    }

    final lead = _lead;
    final drive = lead.testDrive;
    final coordinates = lead.coordinates;
    final location =
        lead.locationDescription ??
        (coordinates == null
            ? context.tr('Unrecorded')
            : context.tr('GPS location recorded'));
    final hasFullNumber = visibleLeadPhone(lead) != null;
    final phoneOnly = lead.source == 'manual' || lead.source == 'website';
    final contactBlocked = isLeadContactBlocked(lead);
    final ownsLead =
        widget.staffId != null && widget.staffId == lead.salespersonId;

    return Scaffold(
      appBar: AppBar(
        title: Text(lead.name),
        actions: [
          if (phoneOnly && ownsLead && !contactBlocked)
            IconButton(
              tooltip: context.tr('Edit phone lead'),
              icon: const Icon(Icons.edit_outlined),
              onPressed: () async {
                try {
                  final dashboard = await widget.api.fetchDashboard(
                    widget.token,
                  );
                  if (!context.mounted ||
                      _unavailable ||
                      _lead.salespersonId != widget.staffId ||
                      isLeadContactBlocked(_lead)) {
                    return;
                  }
                  final result = await Navigator.of(context).push<Object>(
                    MaterialPageRoute<Object>(
                      builder: (_) => ManualLeadScreen(
                        api: widget.api,
                        token: widget.token,
                        stands: dashboard.stands,
                        vehicleBrands: dashboard.vehicleBrands,
                        lead: _lead,
                      ),
                    ),
                  );
                  if (!context.mounted) return;
                  if (result is String) {
                    _poll?.cancel();
                    popRouteIfCurrent(context, result);
                    return;
                  }
                  if (result is LeadRecord) {
                    setState(() => _lead = result);
                  }
                } on UdoApiException catch (error) {
                  if (!context.mounted) return;
                  if (error.status == 401) {
                    if (ModalRoute.isCurrentOf(context) == true) {
                      _poll?.cancel();
                      Navigator.of(context).pop(error.message);
                    }
                    return;
                  }
                  ScaffoldMessenger.of(context).showSnackBar(
                    SnackBar(content: Text(context.tr(error.message))),
                  );
                }
              },
            ),
          IconButton(
            tooltip: context.tr('Refresh lead'),
            onPressed: _refreshing ? null : _refresh,
            icon: const Icon(Icons.refresh),
          ),
        ],
      ),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(UdoTheme.space4),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (_error != null) ...[
                    ErrorStateCard(message: _error!, onRetry: _refresh),
                    const SizedBox(height: UdoTheme.space4),
                  ],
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
                                  lead.name,
                                  style: Theme.of(context)
                                      .textTheme
                                      .headlineSmall,
                                ),
                              ),
                              const SizedBox(width: UdoTheme.space2),
                              LeadStatusBadge(status: lead.status),
                            ],
                          ),
                          const SizedBox(height: UdoTheme.space3),
                          DetailRow(
                            label: phoneOnly
                                ? context.tr('Mobile number')
                                : context.tr('WhatsApp number'),
                            value: lead.waNumber,
                            trailing: hasFullNumber && !contactBlocked
                                ? IconButton(
                                    tooltip: context.tr('Copy number'),
                                    onPressed: () => _copyNumber(context),
                                    icon: const Icon(Icons.copy),
                                  )
                                : null,
                          ),
                          const Divider(color: UdoTheme.line),
                          DetailRow(
                            label: context.tr('Driver language'),
                            value:
                                languageNames[lead.language] ?? lead.language,
                          ),
                          DetailRow(
                            label: context.tr('Source'),
                            value: switch (lead.source) {
                              'referral' => context.tr('Referral link'),
                              'general_qr' => context.tr('General QR'),
                              'manual' => context.tr('Manual entry'),
                              'website' => context.tr('Website sales enquiry'),
                              'whatsapp' => context.tr('WhatsApp chatbot'),
                              'qr' => context.tr('Stand QR'),
                              _ => context.tr('Unknown source'),
                            },
                          ),
                          DetailRow(
                            label: context.tr('Last activity'),
                            value:
                                formatIstTimestamp(
                                  context,
                                  lead.lastActivityAt,
                                ) ??
                                context.tr('Not recorded'),
                          ),
                          if (lead.classificationLabel case final label?)
                            DetailRow(
                              label: context.tr('Classification'),
                              value: context.tr(label),
                            ),
                          if (lead.phoneFollowUpStatus case final status?)
                            DetailRow(
                              label: context.tr('Phone follow-up'),
                              value: context.tr(status).replaceAll('_', ' '),
                            ),
                          DetailRow(
                            label: context.tr('Location'),
                            value: location,
                            trailing: contactBlocked
                                ? null
                                : IconButton(
                                    tooltip: context.tr('Edit location'),
                                    onPressed: _editLocation,
                                    icon: const Icon(
                                      Icons.edit_location_alt_outlined,
                                    ),
                                  ),
                          ),
                          if (coordinates != null)
                            DetailRow(
                              label: context.tr('Coordinates'),
                              value:
                                  '${coordinates.latitude.toStringAsFixed(6)}, ${coordinates.longitude.toStringAsFixed(6)}',
                            ),
                          if (lead.standName != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: context.tr('Source stand'),
                              value: lead.standLocality != null
                                  ? '${lead.standName} (${lead.standLocality})'
                                  : lead.standName!,
                            ),
                          ],
                          if (lead.modelName != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: context.tr('Model interest'),
                              value: lead.modelName!,
                            ),
                          ],
                          if (lead.referrerName != null)
                            DetailRow(
                              label: context.tr('Referred by'),
                              value: lead.referrerName!,
                            ),
                          LeadContactActions(
                            key: ValueKey(lead.id),
                            lead: lead,
                            api: widget.api,
                            token: widget.token,
                          ),
                          if (lead.consentGrantedAtIst != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: context.tr('Consent granted (IST)'),
                              value: lead.consentGrantedAtIst!,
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
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            context.tr('WhatsApp automation'),
                            style: Theme.of(context).textTheme.titleMedium,
                          ),
                          const SizedBox(height: UdoTheme.space3),
                          if (lead.consentWithdrawnAtIst != null)
                            DetailRow(
                              label: context.tr('Opted out (IST)'),
                              value: lead.consentWithdrawnAtIst!,
                            ),
                          DetailRow(
                            label: _messagePurpose(lead.messagePurpose),
                            value: _deliveryStatus(lead.messageStatus),
                          ),
                        ],
                      ),
                    ),
                  ),
                  if (drive != null) ...[
                    const SizedBox(height: UdoTheme.space4),
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(UdoTheme.space5),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              context.tr('Test drive booking'),
                              style: Theme.of(context).textTheme.titleMedium,
                            ),
                            const SizedBox(height: UdoTheme.space3),
                            if (drive.date == null || drive.timeSlot == null)
                              Text(context.tr('Awaiting slot assignment')),
                            if (drive.showroomName != null)
                              DetailRow(
                                label: context.tr('Showroom'),
                                value: drive.showroomName!,
                              ),
                            if (drive.date != null ||
                                drive.timeSlot != null) ...[
                              const Divider(color: UdoTheme.line),
                              DetailRow(
                                label: context.tr('Slot'),
                                value: formatIndiaSlot(
                                  drive.date,
                                  drive.timeSlot,
                                  separator: ' · ',
                                ),
                              ),
                            ],
                            if (drive.attendance != null) ...[
                              const Divider(color: UdoTheme.line),
                              DetailRow(
                                label: context.tr('Attendance'),
                                value: drive.attendance!,
                              ),
                            ],
                            if (drive.confirmationStatus != null) ...[
                              const Divider(color: UdoTheme.line),
                              DetailRow(
                                label: context.tr('WhatsApp confirmation'),
                                value: _deliveryStatus(
                                  drive.confirmationStatus,
                                ),
                              ),
                            ],
                          ],
                        ),
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }

  String _messagePurpose(String? purpose) => switch (purpose) {
    'first_contact' => context.tr('Welcome message'),
    'catalog' || 'catalog_pdf' || 'catalog_image' => context.tr('UDO catalog'),
    'test_drive_question' => context.tr('Test-drive invitation'),
    'test_drive_confirmation' => context.tr('Test-drive confirmation'),
    'decline_thanks' => context.tr('Thank-you message'),
    'faq_reply' => context.tr('FAQ reply'),
    _ => context.tr('Latest message'),
  };

  String _deliveryStatus(String? status) => switch (status) {
    'queued' => context.tr('Queued'),
    'sent' => context.tr('Sent'),
    'delivered' => context.tr('Delivered'),
    'read' => context.tr('Read'),
    'failed' => context.tr('Failed'),
    null => context.tr('No delivery status yet'),
    _ => context.tr('Status unavailable'),
  };
}
