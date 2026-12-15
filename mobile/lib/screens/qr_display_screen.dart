import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../api/udo_api.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';

class QrDisplayScreen extends StatefulWidget {
  const QrDisplayScreen({
    super.key,
    required this.api,
    required this.session,
    required this.visit,
    this.standName,
  });

  final UdoApi api;
  final StaffSession session;
  final VisitRecord? visit;
  final String? standName;

  @override
  State<QrDisplayScreen> createState() => _QrDisplayScreenState();
}

class _QrDisplayScreenState extends State<QrDisplayScreen> {
  QrTokenIssue? _qr;
  String? _error;
  bool _loading = true;
  bool _revoked = false;

  String get _standTitle =>
      widget.standName ??
      widget.visit?.standName ??
      (widget.visit == null
          ? 'All Auto Stands'
          : 'Auto Stand #${widget.visit!.standId}');

  @override
  void initState() {
    super.initState();
    _issueQr();
  }

  Future<void> _issueQr() async {
    setState(() {
      _loading = true;
      _error = null;
      _revoked = false;
    });

    try {
      final visit = widget.visit;
      final issued = visit == null
          ? await widget.api.issueGeneralQr(widget.session.token)
          : await widget.api.issueVisitQr(widget.session.token, visit.id);
      if (!mounted) return;
      setState(() => _qr = issued);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _revokeQr() async {
    final confirm = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Revoke QR code?'),
        content: const Text(
          'Drivers will no longer be able to submit leads using this QR link.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Revoke'),
          ),
        ],
      ),
    );

    if (confirm != true || !mounted) return;

    setState(() {
      _loading = true;
      _error = null;
    });

    try {
      final visit = widget.visit;
      if (visit == null) {
        await widget.api.revokeGeneralQr(widget.session.token);
      } else {
        await widget.api.revokeVisitQr(widget.session.token, visit.id);
      }
      if (!mounted) return;
      setState(() => _revoked = true);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _copyUrl(String url) async {
    await Clipboard.setData(ClipboardData(text: url));
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('QR link copied to clipboard.')),
    );
  }

  @override
  Widget build(BuildContext context) {
    final qr = _qr;

    return Scaffold(
      appBar: AppBar(
        title: Text(widget.visit == null ? 'General QR Code' : 'Visit QR Code'),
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
                  if (_loading && qr == null)
                    const Card(
                      child: Padding(
                        padding: EdgeInsets.all(UdoTheme.space8),
                        child: Center(child: CircularProgressIndicator()),
                      ),
                    )
                  else if (_error != null && qr == null)
                    ErrorStateCard(message: _error!, onRetry: _issueQr)
                  else if (qr != null) ...[
                    if (_error != null) ...[
                      UdoNotice(_error!, isError: true),
                      const SizedBox(height: UdoTheme.space3),
                    ],
                    if (_revoked) ...[
                      const UdoNotice(
                        'This QR code has been revoked. Reissue a fresh QR to continue.',
                        isError: true,
                      ),
                      const SizedBox(height: UdoTheme.space3),
                    ],
                    Card(
                      color: Colors.white,
                      child: Padding(
                        padding: const EdgeInsets.all(UdoTheme.space5),
                        child: Column(
                          children: [
                            Text(
                              'CAI Mahindra',
                              style: Theme.of(context).textTheme.titleMedium
                                  ?.copyWith(color: UdoTheme.accent),
                            ),
                            const SizedBox(height: 4),
                            Text(
                              _standTitle,
                              style: Theme.of(context).textTheme.headlineSmall,
                              textAlign: TextAlign.center,
                            ),
                            const SizedBox(height: UdoTheme.space4),
                            Container(
                              padding: const EdgeInsets.all(UdoTheme.space4),
                              decoration: BoxDecoration(
                                color: Colors.white,
                                borderRadius: BorderRadius.circular(
                                  UdoTheme.radius,
                                ),
                                border: Border.all(color: UdoTheme.line),
                              ),
                              child: QrImageView(
                                data: qr.qrUrl,
                                version: QrVersions.auto,
                                size: 240,
                                backgroundColor: Colors.white,
                                eyeStyle: const QrEyeStyle(
                                  eyeShape: QrEyeShape.square,
                                  color: Colors.black,
                                ),
                                dataModuleStyle: const QrDataModuleStyle(
                                  dataModuleShape: QrDataModuleShape.square,
                                  color: Colors.black,
                                ),
                              ),
                            ),
                            const SizedBox(height: UdoTheme.space4),
                            const Text(
                              'Ask the driver to scan this code to view the Mahindra UDO catalog on WhatsApp.',
                              textAlign: TextAlign.center,
                              style: TextStyle(color: UdoTheme.muted),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: UdoTheme.space4),
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(UdoTheme.space4),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            DetailRow(
                              label: 'Salesperson',
                              value: widget.session.name,
                            ),
                            const Divider(color: UdoTheme.line),
                            if (widget.visit case final visit?) ...[
                              DetailRow(
                                label: 'Stand ID',
                                value: visit.standId.toString(),
                              ),
                            ],
                            if (widget.visit?.startedAtIst
                                case final started?) ...[
                              const Divider(color: UdoTheme.line),
                              DetailRow(
                                label: 'Checked in (IST)',
                                value: started,
                              ),
                            ],
                            const Divider(color: UdoTheme.line),
                            DetailRow(label: 'QR ID', value: qr.publicId),
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'Issued (IST)',
                              value: qr.issuedAtIst ?? qr.issuedAt,
                            ),
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'Expires (IST)',
                              value: qr.expiresAtIst ?? qr.expiresAt,
                            ),
                            const Divider(color: UdoTheme.line),
                            DetailRow(
                              label: 'QR URL',
                              value: qr.qrUrl,
                              trailing: IconButton(
                                tooltip: 'Copy QR URL',
                                onPressed: () => _copyUrl(qr.qrUrl),
                                icon: const Icon(Icons.copy),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: UdoTheme.space4),
                    FilledButton.icon(
                      onPressed: _loading ? null : _issueQr,
                      icon: const Icon(Icons.refresh),
                      label: Text(
                        _loading ? 'Refreshing QR…' : 'Reissue fresh QR',
                      ),
                    ),
                    const SizedBox(height: UdoTheme.space3),
                    OutlinedButton.icon(
                      onPressed: (_loading || _revoked) ? null : _revokeQr,
                      icon: const Icon(Icons.block),
                      label: const Text('Revoke QR'),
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
