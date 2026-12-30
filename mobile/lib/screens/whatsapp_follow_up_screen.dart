import 'package:flutter/material.dart';

import '../ui/language.dart';

import '../api/udo_api.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import 'lead_detail_screen.dart';

class WhatsAppFollowUpScreen extends StatefulWidget {
  const WhatsAppFollowUpScreen({
    super.key,
    required this.api,
    required this.token,
    this.staffId,
  });

  final UdoApi api;
  final String token;
  final int? staffId;

  @override
  State<WhatsAppFollowUpScreen> createState() => _WhatsAppFollowUpScreenState();
}

class _WhatsAppFollowUpScreenState extends State<WhatsAppFollowUpScreen> {
  PaginatedResult<WhatsAppFollowUpTask>? _result;
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _run(Future<void> Function() operation) async {
    if (_busy) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await operation();
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        popRouteIfCurrent(context, error.message);
      } else {
        setState(() => _error = error.message);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _fetch(int page) async {
    final result = await widget.api.fetchWhatsAppFollowUps(
      widget.token,
      page: page,
    );
    if (mounted) setState(() => _result = result);
  }

  Future<void> _load([int page = 1]) => _run(() => _fetch(page));

  Future<void> _complete(WhatsAppFollowUpTask task) => _run(() async {
    await widget.api.completeWhatsAppFollowUp(widget.token, task.id);
    final result = _result;
    final page = result?.currentPage ?? 1;
    await _fetch(page > 1 && result?.items.length == 1 ? page - 1 : page);
  });

  Future<void> _open(WhatsAppFollowUpTask task) => _run(() async {
    final lead = await widget.api.fetchLead(widget.token, task.leadId);
    if (!mounted) return;
    final expired = await Navigator.of(context).push<String>(
      MaterialPageRoute(
        builder: (_) => LeadDetailScreen(
          lead: lead,
          api: widget.api,
          token: widget.token,
          staffId: widget.staffId,
          pollInterval: const Duration(seconds: 15),
        ),
      ),
    );
    if (mounted && expired != null) popRouteIfCurrent(context, expired);
  });

  @override
  Widget build(BuildContext context) {
    final result = _result;
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('WhatsApp follow-ups'))),
      body: RefreshIndicator(
        onRefresh: () => _load(result?.currentPage ?? 1),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            if (_busy) LinearProgressIndicator(),
            if (_error != null) ...[
              Padding(
                padding: const EdgeInsets.all(16),
                child: UdoNotice(_error!, isError: true),
              ),
              TextButton(
                onPressed: _busy ? null : () => _load(),
                child: Text(context.tr('Retry')),
              ),
            ],
            if (result != null && result.items.isEmpty && !_busy)
              ListTile(title: Text(context.tr('No pending follow-ups.'))),
            if (result != null) ...[
              for (final task in result.items)
                ListTile(
                  key: ValueKey(task.id),
                  title: Text(context.tr(task.title)),
                  subtitle: Text(context.tr('Open lead')),
                  onTap: _busy ? null : () => _open(task),
                  trailing: TextButton(
                    onPressed: _busy ? null : () => _complete(task),
                    child: Text(context.tr('Complete')),
                  ),
                ),
              if (result.lastPage > 1)
                Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    TextButton(
                      onPressed: _busy || result.currentPage <= 1
                          ? null
                          : () => _load(result.currentPage - 1),
                      child: Text(context.tr('Previous')),
                    ),
                    TextButton(
                      onPressed: _busy || result.currentPage >= result.lastPage
                          ? null
                          : () => _load(result.currentPage + 1),
                      child: Text(context.tr('Next')),
                    ),
                  ],
                ),
            ],
          ],
        ),
      ),
    );
  }
}
