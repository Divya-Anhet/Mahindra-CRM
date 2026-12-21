import 'package:flutter/material.dart';

import 'language.dart';

import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api/udo_api.dart';
import 'udo_theme.dart';

enum _ContactMethod {
  call('Call', 'Open dialer', Icons.call_outlined),
  whatsapp('Open WhatsApp', 'Open WhatsApp', Icons.chat_outlined);

  const _ContactMethod(this.label, this.confirmLabel, this.icon);

  final String label;
  final String confirmLabel;
  final IconData icon;
}

String? visibleLeadPhone(LeadRecord lead) =>
    RegExp(r'^\+[1-9][0-9]{7,14}$').hasMatch(lead.waNumber)
    ? lead.waNumber
    : null;

bool isLeadContactBlocked(LeadRecord lead) =>
    lead.status == 'lost' || lead.consentWithdrawnAtIst != null;

bool _allowsWhatsApp(LeadRecord lead) =>
    (lead.source != 'manual' && lead.source != 'website') ||
    lead.consentGrantedAtIst != null;

class LeadContactActions extends StatefulWidget {
  const LeadContactActions({
    super.key,
    required this.lead,
    required this.api,
    required this.token,
    this.listOwnerId,
  });

  final LeadRecord lead;
  final UdoApi api;
  final String token;
  final int? listOwnerId;

  @override
  State<LeadContactActions> createState() => _LeadContactActionsState();
}

class _LeadContactActionsState extends State<LeadContactActions> {
  bool _opening = false;

  bool _canResolveMasked(LeadRecord lead) =>
      widget.listOwnerId != null &&
      widget.listOwnerId == lead.salespersonId &&
      RegExp(r'^\+91\*{8}[0-9]{2}$').hasMatch(lead.waNumber) &&
      (lead.source == 'manual' ||
          lead.source == 'website' ||
          lead.consentGrantedAtIst != null);

  Future<void> _open(_ContactMethod method) async {
    if (_opening) return;
    final lead = widget.lead;
    final masked = _canResolveMasked(lead);
    setState(() => _opening = true);
    try {
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text('${context.tr(method.confirmLabel)}?'),
          content: Text('${lead.name}\n${lead.waNumber}'),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(false),
              child: Text(context.tr('Cancel')),
            ),
            FilledButton(
              onPressed: () => Navigator.of(context).pop(true),
              child: Text(context.tr(method.confirmLabel)),
            ),
          ],
        ),
      );
      if (confirmed != true || !mounted) return;

      // A list row can outlive a consent, ownership or phone number change.
      final latest = await widget.api.fetchLead(widget.token, lead.id);
      if (!mounted || ModalRoute.isCurrentOf(context) != true) return;
      // Never put the resolved number into the list, dialog or widget state.
      final number = visibleLeadPhone(latest);
      if (latest.id != lead.id ||
          latest.salespersonId != lead.salespersonId ||
          number == null ||
          (masked
              ? !RegExp(r'^\+91[6-9][0-9]{9}$').hasMatch(number) ||
                    !number.endsWith(
                      lead.waNumber.substring(lead.waNumber.length - 2),
                    ) ||
                    (method == _ContactMethod.whatsapp &&
                        latest.consentGrantedAtIst == null)
              : number != lead.waNumber) ||
          isLeadContactBlocked(latest) ||
          (method == _ContactMethod.whatsapp && !_allowsWhatsApp(latest))) {
        _notify(
          context.tr(
            'Contact details or permissions changed. Refresh the lead.',
          ),
        );
        return;
      }

      final uri = switch (method) {
        _ContactMethod.call => Uri(scheme: 'tel', path: number),
        _ContactMethod.whatsapp => Uri.https('wa.me', number.substring(1)),
      };
      if (!await launchUrl(uri, mode: LaunchMode.externalApplication)) {
        _notify('No app could open this contact.');
      }
    } on UdoApiException catch (error) {
      _notify(error.message);
    } on PlatformException {
      _notify('No app could open this contact.');
    } finally {
      if (mounted) setState(() => _opening = false);
    }
  }

  void _notify(String message) {
    if (mounted) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.tr(message))));
    }
  }

  @override
  Widget build(BuildContext context) {
    final lead = widget.lead;
    final available = visibleLeadPhone(lead) != null || _canResolveMasked(lead);
    final blocked = isLeadContactBlocked(lead);
    if (!available && !blocked) return const SizedBox.shrink();

    return Padding(
      padding: const EdgeInsets.only(top: UdoTheme.space2),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Wrap(
            spacing: UdoTheme.space2,
            runSpacing: UdoTheme.space2,
            children: [
              for (final method in _ContactMethod.values)
                if (method != _ContactMethod.whatsapp || _allowsWhatsApp(lead))
                  OutlinedButton.icon(
                    onPressed: blocked || !available || _opening
                        ? null
                        : () => _open(method),
                    icon: Icon(method.icon),
                    label: Text(context.tr(method.label)),
                  ),
            ],
          ),
          if (blocked)
            Text(
              lead.consentWithdrawnAtIst != null
                  ? context.tr(
                      'Contact is unavailable because consent was withdrawn.',
                    )
                  : context.tr(
                      'Contact is unavailable because this lead is closed.',
                    ),
            ),
        ],
      ),
    );
  }
}
