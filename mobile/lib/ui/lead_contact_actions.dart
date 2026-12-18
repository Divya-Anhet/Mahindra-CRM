import 'package:flutter/material.dart';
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
  });

  final LeadRecord lead;
  final UdoApi api;
  final String token;

  @override
  State<LeadContactActions> createState() => _LeadContactActionsState();
}

class _LeadContactActionsState extends State<LeadContactActions> {
  bool _opening = false;

  Future<void> _open(_ContactMethod method, String number) async {
    if (_opening) return;
    final lead = widget.lead;
    setState(() => _opening = true);
    try {
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text('${method.confirmLabel}?'),
          content: Text('${lead.name}\n$number'),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              onPressed: () => Navigator.of(context).pop(true),
              child: Text(method.confirmLabel),
            ),
          ],
        ),
      );
      if (confirmed != true || !mounted) return;

      // A list row can outlive a consent, ownership or phone number change.
      final latest = await widget.api.fetchLead(widget.token, lead.id);
      if (!mounted || ModalRoute.isCurrentOf(context) != true) return;
      if (visibleLeadPhone(latest) != number ||
          isLeadContactBlocked(latest) ||
          (method == _ContactMethod.whatsapp && !_allowsWhatsApp(latest))) {
        _notify('Contact details or permissions changed. Refresh the lead.');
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
          .showSnackBar(SnackBar(content: Text(message)));
    }
  }

  @override
  Widget build(BuildContext context) {
    final lead = widget.lead;
    final number = visibleLeadPhone(lead);
    final blocked = isLeadContactBlocked(lead);
    if (number == null && !blocked) return const SizedBox.shrink();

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
                    onPressed: blocked || number == null || _opening
                        ? null
                        : () => _open(method, number),
                    icon: Icon(method.icon),
                    label: Text(method.label),
                  ),
            ],
          ),
          if (blocked)
            Text(
              lead.consentWithdrawnAtIst != null
                  ? 'Contact is unavailable because consent was withdrawn.'
                  : 'Contact is unavailable because this lead is closed.',
            ),
        ],
      ),
    );
  }
}
