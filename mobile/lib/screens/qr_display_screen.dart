import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../api/udo_api.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';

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
  final _scanKey = GlobalKey();
  final _detailsKey = GlobalKey();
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
    });

    try {
      final visit = widget.visit;
      final issued = visit == null
          ? await widget.api.issueGeneralQr(widget.session.token)
          : await widget.api.issueVisitQr(widget.session.token, visit.id);
      if (!mounted) return;
      final reissued = _qr != null;
      setState(() {
        _qr = issued;
        _revoked = false;
      });
      if (reissued) _scrollTo(_scanKey);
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

  void _scrollTo(GlobalKey key) {
    if (key.currentContext case final target?) {
      Scrollable.ensureVisible(
        target,
        duration: const Duration(milliseconds: 250),
        alignmentPolicy: ScrollPositionAlignmentPolicy.explicit,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final qr = _qr;

    return Scaffold(
      backgroundColor: Colors.white,
      appBar: AppBar(
        title: Text(widget.visit == null ? 'General QR Code' : 'Visit QR Code'),
      ),
      body: SafeArea(
        child: LayoutBuilder(
          builder: (context, viewport) {
            if (qr == null) {
              return Padding(
                padding: const EdgeInsets.all(UdoTheme.space4),
                child: _loading
                    ? const Center(child: CircularProgressIndicator())
                    : ErrorStateCard(message: _error!, onRetry: _issueQr),
              );
            }

            return SingleChildScrollView(
              child: Column(
                children: [
                  ConstrainedBox(
                    key: _scanKey,
                    constraints: BoxConstraints(minHeight: viewport.maxHeight),
                    child: Padding(
                      padding: const EdgeInsets.all(UdoTheme.space4),
                      child: Column(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          Text(
                            'CAI Mahindra',
                            style: Theme.of(context).textTheme.titleMedium
                                ?.copyWith(color: UdoTheme.accent),
                          ),
                          Text(
                            _standTitle,
                            style: Theme.of(context).textTheme.headlineSmall,
                            textAlign: TextAlign.center,
                          ),
                          const SizedBox(height: UdoTheme.space2),
                          if (_error != null) UdoNotice(_error!, isError: true),
                          if (_revoked)
                            const UdoNotice(
                              'This QR code has been revoked. Reissue a fresh QR to continue.',
                              isError: true,
                            )
                          else if (_loading)
                            const CircularProgressIndicator()
                          else ...[
                            _ScanCode(
                              url: qr.qrUrl,
                              size: math.min(
                                math.max(
                                  0.0,
                                  viewport.maxWidth - 2 * UdoTheme.space4,
                                ),
                                viewport.maxHeight * 0.76,
                              ),
                            ),
                            const Text(
                              'Ask the driver to scan this code.',
                              textAlign: TextAlign.center,
                            ),
                          ],
                          TextButton.icon(
                            onPressed: () => _scrollTo(_detailsKey),
                            icon: const Icon(Icons.keyboard_arrow_down),
                            label: const Text('QR details'),
                          ),
                        ],
                      ),
                    ),
                  ),
                  Padding(
                    padding: const EdgeInsets.all(UdoTheme.space4),
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 520),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          Card(
                            key: _detailsKey,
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
                                  if ((widget.visit?.startedAtIst ??
                                          formatIstTimestamp(
                                            context,
                                            widget.visit?.startedAt,
                                          ))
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
                                    value:
                                        qr.issuedAtIst ??
                                        formatIstTimestamp(
                                          context,
                                          qr.issuedAt,
                                        ) ??
                                        'Not recorded',
                                  ),
                                  const Divider(color: UdoTheme.line),
                                  DetailRow(
                                    label: 'Expires (IST)',
                                    value:
                                        qr.expiresAtIst ??
                                        formatIstTimestamp(
                                          context,
                                          qr.expiresAt,
                                        ) ??
                                        'Not recorded',
                                  ),
                                  const Divider(color: UdoTheme.line),
                                  DetailRow(
                                    label: 'QR URL',
                                    value: qr.qrUrl,
                                    trailing: IconButton(
                                      tooltip: 'Copy QR URL',
                                      onPressed: _loading || _revoked
                                          ? null
                                          : () => _copyUrl(qr.qrUrl),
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
                            onPressed: (_loading || _revoked)
                                ? null
                                : _revokeQr,
                            icon: const Icon(Icons.block),
                            label: const Text('Revoke QR'),
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ),
            );
          },
        ),
      ),
    );
  }
}

class _ScanCode extends StatelessWidget {
  const _ScanCode({required this.url, required this.size});

  final String url;
  final double size;

  @override
  Widget build(BuildContext context) {
    final qr = QrValidator.validate(data: url).qrCode;
    if (qr == null) {
      return const UdoNotice('Unable to display this QR code.', isError: true);
    }
    // Four white modules on each edge, independent of the QR version or screen size.
    final quietZone = size * 4 / (qr.moduleCount + 8);
    return QrImageView.withQr(
      qr: qr,
      size: size,
      padding: EdgeInsets.all(quietZone),
      backgroundColor: Colors.white,
      semanticsLabel: 'Registration QR code',
      eyeStyle: const QrEyeStyle(
        eyeShape: QrEyeShape.square,
        color: Colors.black,
      ),
      dataModuleStyle: const QrDataModuleStyle(
        dataModuleShape: QrDataModuleShape.square,
        color: Colors.black,
      ),
    );
  }
}
