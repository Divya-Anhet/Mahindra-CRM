import 'package:flutter/material.dart';

import '../ui/language.dart';

import '../api/udo_api.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';
import 'stand_detail_screen.dart';

class StandDiscoveryScreen extends StatefulWidget {
  const StandDiscoveryScreen({
    super.key,
    required this.api,
    required this.session,
  });

  final UdoApi api;
  final StaffSession session;

  @override
  State<StandDiscoveryScreen> createState() => _StandDiscoveryScreenState();
}

class _StandDiscoveryScreenState extends State<StandDiscoveryScreen> {
  final _searchController = TextEditingController();
  String _query = '';
  String? _category;
  int _page = 1;
  bool _sessionExpired = false;
  late Future<PaginatedResult<AutoStand>> _result = _fetch();

  void _notifySessionExpired(String message) {
    if (_sessionExpired) return;
    _sessionExpired = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) {
        popRouteIfCurrent(context, message);
      }
    });
  }

  Future<PaginatedResult<AutoStand>> _fetch() {
    final request = widget.api
        .fetchStands(
          widget.session.token,
          query: _query,
          category: _category,
          page: _page,
        )
        .catchError((Object error, StackTrace stackTrace) {
          if (error is UdoApiException && error.status == 401) {
            _notifySessionExpired(error.message);
          }
          Error.throwWithStackTrace(error, stackTrace);
        });
    // FutureBuilder renders the error, even if it arrived before the rebuild.
    request.ignore();
    return request;
  }

  void _search(String? category) {
    FocusScope.of(context).unfocus();
    setState(() {
      _query = _searchController.text.trim();
      _category = category;
      _page = 1;
      _result = _fetch();
    });
  }

  void _loadPage(int page) {
    setState(() {
      _page = page;
      _result = _fetch();
    });
  }

  Future<void> _openStand(AutoStand stand) async {
    final result = await Navigator.of(context).push<Object>(
      MaterialPageRoute<Object>(
        builder: (_) => StandDetailScreen(
          api: widget.api,
          session: widget.session,
          stand: stand,
        ),
      ),
    );
    if (!mounted) return;
    if (result is String) {
      popRouteIfCurrent(context, result);
      return;
    }
    _loadPage(_page);
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('Today’s stands'))),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 680),
            child: FutureBuilder<PaginatedResult<AutoStand>>(
              future: _result,
              builder: (context, snapshot) {
                final result = snapshot.data;
                return ListView(
                  padding: const EdgeInsets.all(UdoTheme.space4),
                  children: [
                    TextField(
                      controller: _searchController,
                      maxLength: 150,
                      textInputAction: TextInputAction.search,
                      onSubmitted: (_) => _search(_category),
                      decoration: InputDecoration(
                        labelText: context.tr(
                          'Search by stand name or locality',
                        ),
                        counterText: '',
                        suffixIcon: IconButton(
                          tooltip: context.tr('Search stands'),
                          onPressed: () => _search(_category),
                          icon: const Icon(Icons.search),
                        ),
                      ),
                    ),
                    const SizedBox(height: UdoTheme.space3),
                    Wrap(
                      spacing: UdoTheme.space2,
                      children: [
                        for (final (category, label) in [
                          (null, context.tr('All')),
                          ('hot', context.tr('Hot')),
                          ('warm', context.tr('Warm')),
                          ('weak', context.tr('Weak')),
                        ])
                          ChoiceChip(
                            label: Text(label),
                            selected: _category == category,
                            onSelected: (_) => _search(category),
                          ),
                      ],
                    ),
                    const SizedBox(height: UdoTheme.space3),
                    if (snapshot.connectionState != ConnectionState.done)
                      Center(child: CircularProgressIndicator())
                    else if (snapshot.hasError)
                      ErrorStateCard(
                        message: switch (snapshot.error) {
                          UdoApiException(:final message) => message,
                          _ => context.tr('Unable to load stands.'),
                        },
                        onRetry: () => _loadPage(_page),
                      )
                    else if (result != null) ...[
                      if (result.items.isEmpty)
                        EmptyStateCard(
                          icon: Icons.storefront_outlined,
                          title: context.tr('No stands found'),
                          message: context.tr(
                            'Try a different search or category.',
                          ),
                        ),
                      for (final stand in result.items)
                        Card(
                          child: ListTile(
                            title: Text(stand.name),
                            subtitle: Padding(
                              padding: const EdgeInsets.only(
                                top: UdoTheme.space2,
                              ),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(stand.locality),
                                  const SizedBox(height: UdoTheme.space2),
                                  CategoryBadge(category: stand.category),
                                  const SizedBox(height: UdoTheme.space2),
                                  Text(
                                    '${context.tr('Last visit')}: ${formatIstTimestamp(context, stand.lastVisitAt) ?? context.tr('Not recorded')}',
                                  ),
                                ],
                              ),
                            ),
                            trailing: const Icon(Icons.chevron_right),
                            onTap: () => _openStand(stand),
                          ),
                        ),
                      if (result.currentPage > 1 || result.hasMore)
                        Wrap(
                          alignment: WrapAlignment.center,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          children: [
                            IconButton(
                              tooltip: context.tr('Previous stands page'),
                              icon: const Icon(Icons.chevron_left),
                              onPressed: result.currentPage > 1
                                  ? () => _loadPage(result.currentPage - 1)
                                  : null,
                            ),
                            Text(
                              Localizations.localeOf(context).languageCode ==
                                      'en'
                                  ? 'Page ${result.currentPage} of ${result.lastPage}'
                                  : '${context.tr('Page')} ${result.currentPage} / ${result.lastPage}',
                            ),
                            IconButton(
                              tooltip: context.tr('Next stands page'),
                              icon: const Icon(Icons.chevron_right),
                              onPressed: result.hasMore
                                  ? () => _loadPage(result.currentPage + 1)
                                  : null,
                            ),
                          ],
                        ),
                    ],
                  ],
                );
              },
            ),
          ),
        ),
      ),
    );
  }
}
