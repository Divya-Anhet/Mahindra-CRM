import 'package:flutter/material.dart';

import '../ui/language.dart';

import 'package:url_launcher/url_launcher.dart';

import '../api/udo_api.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';
import 'lead_detail_screen.dart';
import 'whatsapp_follow_up_screen.dart';

class NotificationScreen extends StatefulWidget {
  const NotificationScreen({
    super.key,
    required this.api,
    required this.token,
    this.staffId,
  });

  final UdoApi api;
  final String token;
  final int? staffId;

  @override
  State<NotificationScreen> createState() => _NotificationScreenState();
}

class _NotificationScreenState extends State<NotificationScreen> {
  List<StaffNotification> _items = const [];
  int _nextPage = 1;
  bool _hasMore = true;
  bool _loading = false;
  bool _opening = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load(refresh: true);
  }

  Future<void> _load({bool refresh = false}) async {
    if (_loading) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final result = await widget.api.fetchNotifications(
        widget.token,
        page: refresh ? 1 : _nextPage,
      );
      if (!mounted) return;
      setState(() {
        _items = [if (!refresh) ..._items, ...result.items];
        _hasMore = result.currentPage < result.lastPage;
        _nextPage = result.currentPage + 1;
      });
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        popRouteIfCurrent(context, error.message);
        return;
      }
      setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _open(StaffNotification item) async {
    if (_opening) return;
    setState(() => _opening = true);
    try {
      await widget.api.readNotification(widget.token, item.id);
      if (!mounted) return;
      final leadId = item.leadId;
      if (leadId != null &&
          item.type != 'bonus_pending' &&
          item.type != 'service_callback') {
        final lead = await widget.api.fetchLead(widget.token, leadId);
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
        if (!mounted) return;
        if (expired != null) {
          popRouteIfCurrent(context, expired);
          return;
        }
      }
      await _load(refresh: true);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        popRouteIfCurrent(context, error.message);
        return;
      }
      setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _opening = false);
    }
  }

  Future<void> _call(String number) async {
    final opened = await launchUrl(
      Uri(scheme: 'tel', path: number),
      mode: LaunchMode.externalApplication,
    );
    if (!opened && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(context.tr('No app could open this contact.'))),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(context.tr('Notifications')),
        actions: [
          TextButton(
            onPressed: () async {
              final expired = await Navigator.of(context).push<String>(
                MaterialPageRoute(
                  builder: (_) => WhatsAppFollowUpScreen(
                    api: widget.api,
                    token: widget.token,
                    staffId: widget.staffId,
                  ),
                ),
              );
              if (mounted && expired != null) {
                Navigator.of(this.context).pop(expired);
              }
            },
            child: Text(context.tr('Follow-ups')),
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () => _load(refresh: true),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            if (_loading) LinearProgressIndicator(),
            if (_error != null) ...[
              Padding(
                padding: const EdgeInsets.all(16),
                child: UdoNotice(_error!, isError: true),
              ),
              TextButton(
                onPressed: () => _load(refresh: true),
                child: Text(context.tr('Retry')),
              ),
            ],
            if (!_loading && _error == null && _items.isEmpty)
              ListTile(title: Text(context.tr('No notifications yet.'))),
            for (final item in _items)
              ListTile(
                key: ValueKey(item.id),
                leading: Icon(
                  item.isRead
                      ? Icons.notifications_outlined
                      : Icons.notifications_active_outlined,
                  semanticLabel: item.isRead
                      ? context.tr('Read')
                      : context.tr('Unread'),
                ),
                title: Text(context.tr(item.subject)),
                subtitle: item.createdAt == null && item.callbackPhone == null
                    ? null
                    : Text(
                        [
                          if (item.createdAt != null)
                            formatIstDateTime(context, item.createdAt!),
                          if (item.callbackPhone != null) item.callbackPhone!,
                        ].join('\n'),
                      ),
                trailing: item.callbackPhone == null
                    ? null
                    : IconButton(
                        tooltip: item.type == 'chat_sales'
                            ? context.tr('Call sales customer')
                            : context.tr('Call service customer'),
                        icon: const Icon(Icons.phone_outlined),
                        onPressed: () => _call(item.callbackPhone!),
                      ),
                enabled: !_opening,
                onTap: () => _open(item),
              ),
            if (_items.isNotEmpty && _hasMore)
              TextButton(
                onPressed: _loading ? null : () => _load(),
                child: Text(context.tr('Load more')),
              ),
          ],
        ),
      ),
    );
  }
}
