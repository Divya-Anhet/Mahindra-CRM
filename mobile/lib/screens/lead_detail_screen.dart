import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../api/udo_api.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_theme.dart';

class LeadDetailScreen extends StatelessWidget {
  const LeadDetailScreen({super.key, required this.lead});

  final LeadRecord lead;

  Future<void> _copyNumber(BuildContext context) async {
    await Clipboard.setData(ClipboardData(text: lead.waNumber));
    if (!context.mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('Number copied to clipboard.')),
    );
  }

  @override
  Widget build(BuildContext context) {
    final drive = lead.testDrive;

    return Scaffold(
      appBar: AppBar(title: Text(lead.name)),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(UdoTheme.space4),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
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
                            label: 'WhatsApp number',
                            value: lead.waNumber,
                            trailing: IconButton(
                              tooltip: 'Copy number',
                              onPressed: () => _copyNumber(context),
                              icon: const Icon(Icons.copy),
                            ),
                          ),
                          const Divider(color: UdoTheme.line),
                          DetailRow(
                            label: 'Source',
                            value: lead.source == 'referral'
                                ? 'Referral link'
                                : 'Stand QR',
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
                          if (lead.consentGrantedAtIst != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'Consent granted (IST)',
                              value: lead.consentGrantedAtIst!,
                            ),
                          ],
                          if (lead.messageStatus != null) ...[
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'Latest WhatsApp status',
                              value: lead.messageStatus!,
                            ),
                          ],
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
}
