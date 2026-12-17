import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api/udo_api.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_theme.dart';
import 'manual_lead_screen.dart';

class LeadDetailScreen extends StatefulWidget {
  const LeadDetailScreen({
    super.key,
    required this.lead,
    required this.api,
    required this.token,
    required this.pollInterval,
  });

  final LeadRecord lead;
  final UdoApi api;
  final String token;
  final Duration? pollInterval;

  @override
  State<LeadDetailScreen> createState() => _LeadDetailScreenState();
}

class _LeadDetailScreenState extends State<LeadDetailScreen> {
  late LeadRecord _lead = widget.lead;
  Timer? _poll;
  bool _refreshing = false;
  bool _unavailable = false;
  String? _error;

  Future<void> _openContact(Uri uri) async {
    try {
      if (await launchUrl(uri, mode: LaunchMode.externalApplication)) return;
    } on PlatformException {
      // Android can throw when no installed app handles the link.
    }
    if (mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('No app could open this contact.')),
      );
    }
  }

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
        if (ModalRoute.isCurrentOf(context) == true) {
          _poll?.cancel();
          Navigator.of(context).pop(error.message);
        }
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
        title: const Text('Lead location'),
        content: TextFormField(
          initialValue: description,
          decoration: const InputDecoration(
            labelText: 'Auto stand or locality',
          ),
          maxLength: 255,
          onChanged: (value) => description = value,
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(description.trim()),
            child: const Text('Save'),
          ),
        ],
      ),
    );
    if (updated == null || !mounted) return;
    try {
      await widget.api.updateLeadLocation(widget.token, _lead.id, updated);
      if (mounted) unawaited(_refresh());
    } on UdoApiException catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(error.message)));
      }
    }
  }

  Future<void> _copyNumber(BuildContext context) async {
    await Clipboard.setData(ClipboardData(text: _lead.waNumber));
    if (!context.mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('Number copied to clipboard.')),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (_unavailable) {
      return Scaffold(
        appBar: AppBar(title: const Text('Lead details')),
        body: const SafeArea(
          child: Center(child: Text('This lead is no longer available.')),
        ),
      );
    }

    final lead = _lead;
    final drive = lead.testDrive;
    final latitude = lead.latitude;
    final longitude = lead.longitude;
    final hasCoordinates = latitude != null && longitude != null;
    final hasFullNumber = RegExp(r'^\+[1-9][0-9]{7,14}$')
        .hasMatch(lead.waNumber);
    final phoneOnly = lead.source == 'manual' || lead.source == 'website';
    final contactBlocked =
        lead.status == 'lost' || lead.consentWithdrawnAtIst != null;

    return Scaffold(
      appBar: AppBar(
        title: Text(lead.name),
        actions: [
          if (phoneOnly && hasFullNumber && !contactBlocked)
            IconButton(
              tooltip: 'Edit phone lead',
              icon: const Icon(Icons.edit_outlined),
              onPressed: () async {
                try {
                  final dashboard = await widget.api.fetchDashboard(
                    widget.token,
                  );
                  if (!context.mounted) return;
                  final updated = await Navigator.of(context).push<LeadRecord>(
                    MaterialPageRoute(
                      builder: (_) => ManualLeadScreen(
                        api: widget.api,
                        token: widget.token,
                        stands: dashboard.stands,
                        vehicleBrands: dashboard.vehicleBrands,
                        lead: _lead,
                      ),
                    ),
                  );
                  if (mounted && updated != null) {
                    setState(() => _lead = updated);
                  }
                } on UdoApiException catch (error) {
                  if (context.mounted) {
                    ScaffoldMessenger.of(context)
                        .showSnackBar(SnackBar(content: Text(error.message)));
                  }
                }
              },
            ),
          IconButton(
            tooltip: 'Refresh lead',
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
                                ? 'Mobile number'
                                : 'WhatsApp number',
                            value: lead.waNumber,
                            trailing: hasFullNumber && !contactBlocked
                                ? IconButton(
                                    tooltip: 'Copy number',
                                    onPressed: () => _copyNumber(context),
                                    icon: const Icon(Icons.copy),
                                  )
                                : null,
                          ),
                          const Divider(color: UdoTheme.line),
                          DetailRow(
                            label: 'Source',
                            value: switch (lead.source) {
                              'referral' => 'Referral link',
                              'general_qr' => 'General QR',
                              'manual' => 'Manual entry',
                              'website' => 'Website sales enquiry',
                              'whatsapp' => 'WhatsApp chatbot',
                              'qr' => 'Stand QR',
                              _ => 'Unknown source',
                            },
                          ),
                          if (lead.classificationLabel case final label?)
                            DetailRow(label: 'Classification', value: label),
                          if (lead.phoneFollowUpStatus case final status?)
                            DetailRow(
                              label: 'Phone follow-up',
                              value: status.replaceAll('_', ' '),
                            ),
                          DetailRow(
                            label: 'Location',
                            value:
                                lead.locationDescription ??
                                (hasCoordinates
                                    ? 'GPS location recorded'
                                    : 'Unrecorded'),
                            trailing: contactBlocked
                                ? null
                                : IconButton(
                                    tooltip: 'Edit location',
                                    onPressed: _editLocation,
                                    icon: const Icon(
                                      Icons.edit_location_alt_outlined,
                                    ),
                                  ),
                          ),
                          if (hasCoordinates)
                            DetailRow(
                              label: 'Coordinates',
                              value:
                                  '${latitude.toStringAsFixed(6)}, ${longitude.toStringAsFixed(6)}',
                            ),
                          if (lead.standName != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'Source stand',
                              value: lead.standLocality != null
                                  ? '${lead.standName} (${lead.standLocality})'
                                  : lead.standName!,
                            ),
                          ],
                          if (lead.modelName != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'Model interest',
                              value: lead.modelName!,
                            ),
                          ],
                          if (lead.referrerName != null)
                            DetailRow(
                              label: 'Referred by',
                              value: lead.referrerName!,
                            ),
                          if (hasFullNumber || contactBlocked) ...[
                            Wrap(
                              spacing: 12,
                              children: [
                                OutlinedButton.icon(
                                  onPressed: contactBlocked
                                      ? null
                                      : () => _openContact(
                                          Uri(
                                            scheme: 'tel',
                                            path: lead.waNumber,
                                          ),
                                        ),
                                  icon: const Icon(Icons.call_outlined),
                                  label: const Text('Call'),
                                ),
                                if (!phoneOnly ||
                                    lead.consentGrantedAtIst != null)
                                  OutlinedButton.icon(
                                    onPressed:
                                        contactBlocked ||
                                            lead.consentGrantedAtIst == null
                                        ? null
                                        : () => _openContact(
                                            Uri.https(
                                              'wa.me',
                                              lead.waNumber.substring(1),
                                            ),
                                          ),
                                    icon: const Icon(Icons.chat_outlined),
                                    label: const Text('Open WhatsApp'),
                                  ),
                              ],
                            ),
                            if (contactBlocked)
                              Text(
                                lead.consentWithdrawnAtIst != null
                                    ? 'Contact is unavailable because consent was withdrawn.'
                                    : 'Contact is unavailable because this lead is closed.',
                              ),
                          ],
                          if (lead.consentGrantedAtIst != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'Consent granted (IST)',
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
                            'WhatsApp automation',
                            style: Theme.of(context).textTheme.titleMedium,
                          ),
                          const SizedBox(height: UdoTheme.space3),
                          if (lead.consentWithdrawnAtIst != null)
                            DetailRow(
                              label: 'Opted out (IST)',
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
                              'Test drive booking',
                              style: Theme.of(context).textTheme.titleMedium,
                            ),
                            const SizedBox(height: UdoTheme.space3),
                            if (drive.date == null || drive.timeSlot == null)
                              const Text('Awaiting slot assignment'),
                            if (drive.showroomName != null)
                              DetailRow(
                                label: 'Showroom',
                                value: drive.showroomName!,
                              ),
                            if (drive.date != null ||
                                drive.timeSlot != null) ...[
                              const Divider(color: UdoTheme.line),
                              DetailRow(
                                label: 'Slot',
                                value: [
                                  if (drive.date != null) drive.date!,
                                  if (drive.timeSlot != null) drive.timeSlot!,
                                ].join(' · '),
                              ),
                            ],
                            if (drive.attendance != null) ...[
                              const Divider(color: UdoTheme.line),
                              DetailRow(
                                label: 'Attendance',
                                value: drive.attendance!,
                              ),
                            ],
                            if (drive.confirmationStatus != null) ...[
                              const Divider(color: UdoTheme.line),
                              DetailRow(
                                label: 'WhatsApp confirmation',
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
    'first_contact' => 'Welcome message',
    'catalog' || 'catalog_pdf' || 'catalog_image' => 'UDO catalog',
    'test_drive_question' => 'Test-drive invitation',
    'test_drive_confirmation' => 'Test-drive confirmation',
    'decline_thanks' => 'Thank-you message',
    'faq_reply' => 'FAQ reply',
    _ => 'Latest message',
  };

  String _deliveryStatus(String? status) => switch (status) {
    'queued' => 'Queued',
    'sent' => 'Sent',
    'delivered' => 'Delivered',
    'read' => 'Read',
    'failed' => 'Failed',
    null => 'No delivery status yet',
    _ => 'Status unavailable',
  };
}
