import 'dart:async';

import 'package:flutter/material.dart';

import '../api/udo_api.dart';
import '../services/staff_push.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import 'lead_detail_screen.dart';
import 'notification_screen.dart';
import 'qr_display_screen.dart';
import 'stand_detail_screen.dart';
import 'stand_map_screen.dart';

class HomeShell extends StatefulWidget {
  const HomeShell({
    super.key,
    required this.api,
    required this.session,
    required this.onSignedOut,
    this.leadsPollInterval = const Duration(seconds: 15),
  });

  final UdoApi api;
  final StaffSession session;
  final ValueChanged<String?> onSignedOut;
  final Duration? leadsPollInterval;

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  int _tabIndex = 0;

  // Stands state
  final _searchController = TextEditingController();
  String _standQuery = '';
  String? _selectedCategory;
  List<AutoStand> _stands = const [];
  int _standsPage = 1;
  int _standsLastPage = 1;
  int _standsRequest = 0;
  bool _standsLoading = true;
  String? _standsError;

  // Visits state
  List<VisitRecord> _visits = const [];
  int _visitsPage = 1;
  int _visitsLastPage = 1;
  int _visitsRequest = 0;
  bool _visitsLoading = true;
  String? _visitsError;

  // Leads state
  List<LeadRecord> _leads = const [];
  int _leadsPage = 1;
  int _leadsLastPage = 1;
  int _leadsRequest = 0;
  bool _leadsInFlight = false;
  bool _leadsLoading = true;
  String? _leadsError;
  Timer? _leadsTimer;

  final _push = StaffPush();
  int _unreadNotifications = 0;
  bool _loadingUnread = false;

  // Sign out state
  bool _signingOut = false;
  String? _profileError;

  @override
  void initState() {
    super.initState();
    _loadStands();
    _loadVisits();
    _loadLeads();
    _refreshUnread();
    unawaited(_push.start(widget.api, widget.session.token, _refreshUnread));

    final interval = widget.leadsPollInterval;
    if (interval != null) {
      _leadsTimer = Timer.periodic(interval, (_) {
        if (mounted && ModalRoute.isCurrentOf(context) == true) {
          _refreshUnread();
          if (_tabIndex == 2) _loadLeads(silent: true);
        }
      });
    }
  }

  @override
  void dispose() {
    _leadsTimer?.cancel();
    _push.dispose();
    _searchController.dispose();
    super.dispose();
  }

  void _handleApiError(UdoApiException error, void Function(String) assign) {
    if (error.status == 401) {
      widget.onSignedOut(error.message);
      return;
    }
    assign(error.message);
  }

  Future<void> _refreshUnread() async {
    if (!mounted || _loadingUnread) return;
    _loadingUnread = true;
    try {
      final count = await widget.api.fetchUnreadNotificationCount(
        widget.session.token,
      );
      if (mounted && count != _unreadNotifications) {
        setState(() => _unreadNotifications = count);
      }
    } on UdoApiException {
      // The inbox exposes errors if the badge refresh is temporarily unavailable.
    } finally {
      _loadingUnread = false;
    }
  }

  Future<void> _loadStands({int page = 1}) async {
    final request = ++_standsRequest;
    setState(() {
      _standsLoading = true;
      _standsError = null;
    });

    try {
      final result = await widget.api.fetchStands(
        widget.session.token,
        query: _standQuery,
        category: _selectedCategory,
        page: page,
      );
      if (!mounted || request != _standsRequest) return;
      setState(() {
        _stands = result.items;
        _standsPage = result.currentPage;
        _standsLastPage = result.lastPage;
      });
    } on UdoApiException catch (error) {
      if (!mounted || request != _standsRequest) return;
      setState(() => _handleApiError(error, (msg) => _standsError = msg));
    } finally {
      if (mounted && request == _standsRequest) {
        setState(() => _standsLoading = false);
      }
    }
  }

  Future<void> _searchStands() {
    _standQuery = _searchController.text.trim();
    return _loadStands();
  }

  Future<void> _loadVisits({int? page}) async {
    final request = ++_visitsRequest;
    setState(() {
      _visitsLoading = true;
      _visitsError = null;
    });

    try {
      final result = await widget.api.fetchVisits(
        widget.session.token,
        page: page ?? _visitsPage,
      );
      if (!mounted || request != _visitsRequest) return;
      setState(() {
        _visits = result.items;
        _visitsPage = result.currentPage;
        _visitsLastPage = result.lastPage;
      });
    } on UdoApiException catch (error) {
      if (!mounted || request != _visitsRequest) return;
      setState(() => _handleApiError(error, (msg) => _visitsError = msg));
    } finally {
      if (mounted && request == _visitsRequest) {
        setState(() => _visitsLoading = false);
      }
    }
  }

  Future<void> _loadLeads({int? page, bool silent = false}) async {
    if (silent && _leadsInFlight) return;
    final request = ++_leadsRequest;
    _leadsInFlight = true;
    if (!silent) {
      setState(() {
        _leadsLoading = true;
        _leadsError = null;
      });
    }

    try {
      final result = await widget.api.fetchLeads(
        widget.session.token,
        page: page ?? _leadsPage,
      );
      if (!mounted || request != _leadsRequest) return;
      setState(() {
        _leads = result.items;
        _leadsPage = result.currentPage;
        _leadsLastPage = result.lastPage;
        _leadsError = null;
      });
    } on UdoApiException catch (error) {
      if (!mounted || request != _leadsRequest) return;
      setState(() => _handleApiError(error, (msg) => _leadsError = msg));
    } finally {
      if (mounted && request == _leadsRequest) {
        _leadsInFlight = false;
        setState(() => _leadsLoading = false);
      }
    }
  }

  Future<void> _endVisit(VisitRecord visit) async {
    try {
      await widget.api.endVisit(widget.session.token, visit.id);
      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(const SnackBar(content: Text('Visit ended.')));
      await _loadVisits();
    } on UdoApiException catch (error) {
      if (!mounted) return;
      if (error.status == 401) {
        widget.onSignedOut(error.message);
        return;
      }
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(error.message)));
    }
  }

  Future<void> _signOut() async {
    if (_signingOut) return;
    setState(() {
      _signingOut = true;
      _profileError = null;
    });

    try {
      await widget.api.signOut(widget.session.token);
      if (!mounted) return;
      widget.onSignedOut(null);
    } on UdoApiException catch (error) {
      if (!mounted) return;
      setState(() {
        _profileError = error.message;
        _signingOut = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final destinations = const [
      NavigationDestination(
        icon: Icon(Icons.storefront_outlined),
        selectedIcon: Icon(Icons.storefront),
        label: 'Stands',
      ),
      NavigationDestination(
        icon: Icon(Icons.qr_code_scanner_outlined),
        selectedIcon: Icon(Icons.qr_code_scanner),
        label: 'Visits',
      ),
      NavigationDestination(
        icon: Icon(Icons.people_outline),
        selectedIcon: Icon(Icons.people),
        label: 'My leads',
      ),
      NavigationDestination(
        icon: Icon(Icons.person_outline),
        selectedIcon: Icon(Icons.person),
        label: 'Profile',
      ),
    ];

    return Scaffold(
      appBar: AppBar(
        title: const Text(
          'CAI Mahindra',
          style: TextStyle(fontWeight: FontWeight.w800),
        ),
        actions: [
          IconButton(
            tooltip: 'Notifications',
            icon: Badge(
              isLabelVisible: _unreadNotifications > 0,
              label: Text(
                _unreadNotifications > 99 ? '99+' : '$_unreadNotifications',
              ),
              child: const Icon(Icons.notifications_outlined),
            ),
            onPressed: () async {
              final expired = await Navigator.of(context).push<String>(
                MaterialPageRoute(
                  builder: (_) => NotificationScreen(
                    api: widget.api,
                    token: widget.session.token,
                  ),
                ),
              );
              if (!mounted) return;
              if (expired != null) {
                widget.onSignedOut(expired);
              } else {
                _refreshUnread();
              }
            },
          ),
          const Padding(
            padding: EdgeInsets.symmetric(horizontal: UdoTheme.space5),
            child: Center(
              child: Text(
                'UDO',
                style: TextStyle(
                  color: UdoTheme.accent,
                  letterSpacing: 1.5,
                  fontWeight: FontWeight.w800,
                ),
              ),
            ),
          ),
        ],
      ),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 680),
            child: IndexedStack(
              index: _tabIndex,
              children: [
                _buildStandsTab(),
                _buildVisitsTab(),
                _buildLeadsTab(),
                _buildProfileTab(),
              ],
            ),
          ),
        ),
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tabIndex,
        onDestinationSelected: (index) {
          setState(() => _tabIndex = index);
          if (index == 1) _loadVisits();
          if (index == 2) _loadLeads();
        },
        destinations: destinations,
      ),
    );
  }

  Widget _buildStandsTab() {
    return RefreshIndicator(
      onRefresh: () => _loadStands(page: _standsPage),
      child: ListView(
        padding: const EdgeInsets.all(UdoTheme.space4),
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  "Today's stands",
                  style: Theme.of(context).textTheme.headlineSmall,
                ),
              ),
              IconButton(
                tooltip: 'Stand map',
                icon: const Icon(Icons.map_outlined),
                onPressed: _standsLoading || _stands.isEmpty
                    ? null
                    : _openStandMap,
              ),
            ],
          ),
          const SizedBox(height: UdoTheme.space3),
          Row(
            children: [
              Expanded(
                child: TextField(
                  controller: _searchController,
                  textInputAction: TextInputAction.search,
                  onSubmitted: (_) => _searchStands(),
                  decoration: InputDecoration(
                    hintText: 'Search stand or locality',
                    prefixIcon: const Icon(Icons.search),
                    suffixIcon: _searchController.text.isNotEmpty
                        ? IconButton(
                            tooltip: 'Clear search',
                            onPressed: () {
                              _searchController.clear();
                              _searchStands();
                            },
                            icon: const Icon(Icons.clear),
                          )
                        : null,
                  ),
                ),
              ),
              const SizedBox(width: UdoTheme.space2),
              FilledButton(onPressed: _searchStands, child: const Text('Go')),
            ],
          ),
          const SizedBox(height: UdoTheme.space3),
          Wrap(
            spacing: UdoTheme.space2,
            runSpacing: UdoTheme.space2,
            children: [
              for (final entry in <(String?, String)>[
                (null, 'All'),
                ('hot', 'Hot'),
                if (const bool.fromEnvironment('UDO_WARM_CATEGORY_ENABLED'))
                  ('warm', 'Warm'),
                ('weak', 'Weak'),
              ])
                FilterChip(
                  label: Text(entry.$2),
                  selected: _selectedCategory == entry.$1,
                  onSelected: (_) {
                    setState(() => _selectedCategory = entry.$1);
                    _searchStands();
                  },
                ),
            ],
          ),
          const SizedBox(height: UdoTheme.space4),
          if (_standsLoading && _stands.isEmpty)
            const Padding(
              padding: EdgeInsets.all(UdoTheme.space8),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (_standsError != null)
            ErrorStateCard(message: _standsError!, onRetry: _loadStands)
          else if (_stands.isEmpty)
            const EmptyStateCard(
              icon: Icons.storefront_outlined,
              title: 'No stands found',
              message: 'Try clearing your search or category filter.',
            )
          else
            for (final stand in _stands) ...[
              Card(
                child: InkWell(
                  borderRadius: BorderRadius.circular(UdoTheme.radius),
                  onTap: () => _openStand(stand),
                  child: Padding(
                    padding: const EdgeInsets.all(UdoTheme.space4),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Expanded(
                              child: Text(
                                stand.name,
                                style: Theme.of(context).textTheme.titleMedium,
                              ),
                            ),
                            const SizedBox(width: UdoTheme.space2),
                            CategoryBadge(category: stand.category),
                          ],
                        ),
                        const SizedBox(height: 4),
                        Text(
                          '${stand.locality} · ${stand.autoCount} autos',
                          style: const TextStyle(color: UdoTheme.muted),
                        ),
                        if (stand.lastVisitAt != null) ...[
                          const SizedBox(height: 6),
                          Text(
                            'Last visit: ${stand.lastVisitAt}',
                            style: const TextStyle(
                              fontSize: 12,
                              color: UdoTheme.muted,
                            ),
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
              ),
              const SizedBox(height: UdoTheme.space3),
            ],
          _PageControls(
            name: 'stands',
            page: _standsPage,
            lastPage: _standsLastPage,
            loading: _standsLoading,
            onChange: (page) => _loadStands(page: page),
          ),
        ],
      ),
    );
  }

  Future<void> _openStandMap() async {
    final stand = await Navigator.of(context).push<AutoStand>(
      MaterialPageRoute<AutoStand>(
        builder: (_) => StandMapScreen(stands: _stands),
      ),
    );
    if (mounted && stand != null) await _openStand(stand);
  }

  Future<void> _openStand(AutoStand stand) async {
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => StandDetailScreen(
          api: widget.api,
          session: widget.session,
          stand: stand,
        ),
      ),
    );
    if (mounted) await _loadVisits();
  }

  Widget _buildVisitsTab() {
    return RefreshIndicator(
      onRefresh: _loadVisits,
      child: ListView(
        padding: const EdgeInsets.all(UdoTheme.space4),
        children: [
          Text(
            'Visit history',
            style: Theme.of(context).textTheme.headlineSmall,
          ),
          const SizedBox(height: UdoTheme.space4),
          if (_visitsLoading && _visits.isEmpty)
            const Padding(
              padding: EdgeInsets.all(UdoTheme.space8),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (_visitsError != null)
            ErrorStateCard(message: _visitsError!, onRetry: _loadVisits)
          else if (_visits.isEmpty)
            const EmptyStateCard(
              icon: Icons.qr_code_scanner_outlined,
              title: 'No visits yet',
              message: 'Open a stand from Today\'s stands to check in and display a QR code.',
            )
          else
            for (final visit in _visits) ...[
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(UdoTheme.space4),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(
                              visit.standName ?? 'Stand #${visit.standId}',
                              style: Theme.of(context).textTheme.titleMedium,
                            ),
                          ),
                          UdoBadge(
                            label: visit.isOpen ? 'Open visit' : 'Ended',
                            foreground: visit.isOpen
                                ? UdoTheme.positive
                                : UdoTheme.muted,
                            background: visit.isOpen
                                ? UdoTheme.positiveSurface
                                : UdoTheme.canvas,
                          ),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text(
                        '${visit.standLocality ?? ''} · ${visit.leadsCount} leads · ${visit.durationMinutes} min',
                        style: const TextStyle(color: UdoTheme.muted),
                      ),
                      if (visit.startedAtIst != null) ...[
                        const SizedBox(height: 4),
                        Text(
                          'Started: ${visit.startedAtIst}',
                          style: const TextStyle(
                            fontSize: 12,
                            color: UdoTheme.muted,
                          ),
                        ),
                      ],
                      if (visit.isOpen) ...[
                        const SizedBox(height: UdoTheme.space3),
                        Row(
                          children: [
                            Expanded(
                              child: FilledButton.icon(
                                onPressed: () {
                                  Navigator.of(context).push(
                                    MaterialPageRoute<void>(
                                      builder: (_) => QrDisplayScreen(
                                        api: widget.api,
                                        session: widget.session,
                                        visit: visit,
                                      ),
                                    ),
                                  );
                                },
                                icon: const Icon(Icons.qr_code_2),
                                label: const Text('Show QR'),
                              ),
                            ),
                            const SizedBox(width: UdoTheme.space2),
                            OutlinedButton(
                              onPressed: () => _endVisit(visit),
                              child: const Text('End visit'),
                            ),
                          ],
                        ),
                      ],
                    ],
                  ),
                ),
              ),
              const SizedBox(height: UdoTheme.space3),
            ],
          _PageControls(
            name: 'visits',
            page: _visitsPage,
            lastPage: _visitsLastPage,
            loading: _visitsLoading,
            onChange: (page) => _loadVisits(page: page),
          ),
        ],
      ),
    );
  }

  Widget _buildLeadsTab() {
    return RefreshIndicator(
      onRefresh: () => _loadLeads(),
      child: ListView(
        padding: const EdgeInsets.all(UdoTheme.space4),
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  'My leads',
                  style: Theme.of(context).textTheme.headlineSmall,
                ),
              ),
              IconButton(
                tooltip: 'Refresh leads',
                onPressed: () => _loadLeads(),
                icon: const Icon(Icons.refresh),
              ),
            ],
          ),
          if (widget.leadsPollInterval case final interval?)
            Text(
              'Auto-refreshes every ${interval.inSeconds} seconds while open.',
              style: const TextStyle(fontSize: 12, color: UdoTheme.muted),
            ),
          const SizedBox(height: UdoTheme.space4),
          if (_leadsLoading && _leads.isEmpty)
            const Padding(
              padding: EdgeInsets.all(UdoTheme.space8),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (_leadsError != null)
            ErrorStateCard(message: _leadsError!, onRetry: _loadLeads)
          else if (_leads.isEmpty)
            const EmptyStateCard(
              icon: Icons.people_outline,
              title: 'No leads captured yet',
              message: 'Leads captured through your visit QR codes will appear here.',
            )
          else
            for (final lead in _leads) ...[
              Card(
                child: InkWell(
                  borderRadius: BorderRadius.circular(UdoTheme.radius),
                  onTap: () async {
                    final sessionError = await Navigator.of(context)
                        .push<String>(
                          MaterialPageRoute<String>(
                            builder: (_) => LeadDetailScreen(
                              lead: lead,
                              api: widget.api,
                              token: widget.session.token,
                              pollInterval: widget.leadsPollInterval,
                            ),
                          ),
                        );
                    if (!mounted) return;
                    if (sessionError != null) {
                      widget.onSignedOut(sessionError);
                      return;
                    }
                    await _loadLeads(silent: true);
                  },
                  child: Padding(
                    padding: const EdgeInsets.all(UdoTheme.space4),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Expanded(
                              child: Text(
                                lead.name,
                                style: Theme.of(context).textTheme.titleMedium,
                              ),
                            ),
                            const SizedBox(width: UdoTheme.space2),
                            LeadStatusBadge(status: lead.status),
                          ],
                        ),
                        const SizedBox(height: 4),
                        Text(
                          [
                            lead.waNumber,
                            if (lead.standName != null) lead.standName!,
                          ].join(' · '),
                          style: const TextStyle(color: UdoTheme.muted),
                        ),
                        if (lead.testDrive?.date != null) ...[
                          const SizedBox(height: 6),
                          Text(
                            'Test drive: ${lead.testDrive!.date} ${lead.testDrive!.timeSlot ?? ''}',
                            style: const TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w600,
                              color: UdoTheme.positive,
                            ),
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
              ),
              const SizedBox(height: UdoTheme.space3),
            ],
          _PageControls(
            name: 'leads',
            page: _leadsPage,
            lastPage: _leadsLastPage,
            loading: _leadsLoading,
            onChange: (page) => _loadLeads(page: page),
          ),
        ],
      ),
    );
  }

  Widget _buildProfileTab() {
    final session = widget.session;

    return ListView(
      padding: const EdgeInsets.all(UdoTheme.space4),
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.all(UdoTheme.space5),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  session.name,
                  style: Theme.of(context).textTheme.headlineSmall,
                ),
                const SizedBox(height: UdoTheme.space4),
                DetailRow(
                  label: 'Role',
                  value: session.role == 'admin'
                      ? 'Admin / manager'
                      : 'Salesperson',
                ),
                const Divider(color: UdoTheme.line),
                DetailRow(label: 'Mobile number', value: session.mobile),
                const Divider(color: UdoTheme.line),
                DetailRow(label: 'API server', value: widget.api.baseUrl),
                const SizedBox(height: UdoTheme.space5),
                if (_profileError != null) ...[
                  UdoNotice(_profileError!, isError: true),
                  const SizedBox(height: UdoTheme.space4),
                ],
                OutlinedButton.icon(
                  onPressed: _signingOut ? null : _signOut,
                  icon: _signingOut
                      ? const SizedBox(
                          width: 18,
                          height: 18,
                          child: CircularProgressIndicator(strokeWidth: 2),
                        )
                      : const Icon(Icons.logout),
                  label: Text(_signingOut ? 'Signing out…' : 'Sign out'),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}

class _PageControls extends StatelessWidget {
  const _PageControls({
    required this.name,
    required this.page,
    required this.lastPage,
    required this.loading,
    required this.onChange,
  });

  final String name;
  final int page;
  final int lastPage;
  final bool loading;
  final ValueChanged<int> onChange;

  @override
  Widget build(BuildContext context) {
    if (page == 1 && lastPage <= 1) return const SizedBox.shrink();
    return Row(
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        IconButton(
          tooltip: 'Previous $name page',
          onPressed: loading || page <= 1
              ? null
              : () => onChange(page > lastPage ? lastPage : page - 1),
          icon: const Icon(Icons.chevron_left),
        ),
        Text('Page $page of $lastPage'),
        IconButton(
          tooltip: 'Next $name page',
          onPressed: loading || page >= lastPage
              ? null
              : () => onChange(page + 1),
          icon: const Icon(Icons.chevron_right),
        ),
      ],
    );
  }
}
