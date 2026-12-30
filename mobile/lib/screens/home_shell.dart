import 'dart:async';

import 'package:flutter/material.dart';

import '../ui/language.dart';

import '../api/udo_api.dart';
import '../services/staff_push.dart';
import '../ui/lead_contact_actions.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';
import 'customers_screen.dart';
import 'lead_detail_screen.dart';
import 'manual_lead_screen.dart';
import 'my_day_screen.dart';
import 'notification_screen.dart';
import 'qr_display_screen.dart';
import 'stand_detail_screen.dart';
import 'stand_discovery_screen.dart';
import 'tasks_screen.dart';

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
  static const _dashboardTab = 0;
  static const _visitsTab = 1;
  static const _leadsTab = 2;

  int _tabIndex = _dashboardTab;

  // Dashboard state
  int? _selectedDashboardStandId;
  SalespersonDashboard? _dashboard;
  bool _dashboardLoading = true;
  String? _dashboardError;
  int _dashboardRequest = 0;
  bool _openingQr = false;
  bool _openingStand = false;

  // Visits state
  int? _visitStandId;
  List<VisitRecord> _visits = const [];
  int _visitsPage = 1;
  int _visitsLastPage = 1;
  int _visitsRequest = 0;
  bool _visitsLoading = true;
  String? _visitsError;

  // Leads state
  int? _leadStandId;
  String? _leadClassification;
  String? _leadDashboardFilter;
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

  @override
  void initState() {
    super.initState();
    _loadDashboard();
    _loadVisits();
    _loadLeads();
    _refreshUnread();
    unawaited(_push.start(widget.api, widget.session.token, _refreshUnread));

    final interval = widget.leadsPollInterval;
    if (interval != null) {
      _leadsTimer = Timer.periodic(interval, (_) {
        if (mounted && ModalRoute.isCurrentOf(context) == true) {
          _refreshUnread();
          if (_tabIndex == _dashboardTab) _loadDashboard(silent: true);
          if (_tabIndex == _leadsTab) _loadLeads(silent: true);
        }
      });
    }
  }

  @override
  void dispose() {
    _leadsTimer?.cancel();
    _push.dispose();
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
    } on UdoApiException catch (error) {
      if (mounted && error.status == 401) {
        widget.onSignedOut(error.message);
      }
      // The inbox exposes non-auth errors if the badge refresh is temporarily unavailable.
    } finally {
      _loadingUnread = false;
    }
  }

  Future<void> _loadDashboard({bool silent = false}) async {
    if (silent && _dashboardLoading) return;
    final request = ++_dashboardRequest;
    if (!silent) {
      setState(() {
        _dashboardLoading = true;
        _dashboardError = null;
      });
    }

    try {
      final data = await widget.api.fetchDashboard(
        widget.session.token,
        standId: _selectedDashboardStandId,
      );
      if (!mounted || request != _dashboardRequest) return;
      final selectedStandId = _selectedDashboardStandId;
      if (selectedStandId != null &&
          !data.stands.any((stand) => stand.id == selectedStandId)) {
        _selectedDashboardStandId = null;
        await _loadDashboard();
        return;
      }
      setState(() {
        _dashboard = data;
        _dashboardError = null;
      });
    } on UdoApiException catch (error) {
      if (!mounted || request != _dashboardRequest) return;
      setState(() => _handleApiError(error, (msg) => _dashboardError = msg));
    } finally {
      if (mounted && request == _dashboardRequest && !silent) {
        setState(() => _dashboardLoading = false);
      }
    }
  }

  Future<void> _openQr(int? standId) async {
    if (_openingQr) return;

    setState(() => _openingQr = true);
    try {
      final visit = standId == null
          ? null
          : await widget.api.startOrGetVisit(widget.session.token, standId);
      if (!mounted) return;
      final result = await Navigator.of(context).push<Object>(
        MaterialPageRoute<Object>(
          builder: (_) => QrDisplayScreen(
            api: widget.api,
            session: widget.session,
            visit: visit,
          ),
        ),
      );
      if (!mounted) return;
      if (result is String) {
        widget.onSignedOut(result);
        return;
      }
      _loadDashboard(silent: true);
      _loadVisits();
    } on UdoApiException catch (error) {
      if (mounted) _showDashboardActionError(error);
    } finally {
      if (mounted) setState(() => _openingQr = false);
    }
  }

  Future<void> _addManualLead() async {
    final result = await Navigator.of(context).push<Object>(
      MaterialPageRoute<Object>(
        builder: (_) => ManualLeadScreen(
          api: widget.api,
          token: widget.session.token,
          stands: _dashboard?.stands ?? const [],
          vehicleBrands: _dashboard?.vehicleBrands ?? const [],
        ),
      ),
    );
    if (!mounted || result == null) return;
    if (result is String) {
      widget.onSignedOut(result);
      return;
    }
    if (result is! LeadRecord) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(context.tr('Lead saved.'))));
    _showLeads();
    unawaited(_loadDashboard(silent: true));
  }

  Future<void> _openDashboardStand() async {
    final standId = _selectedDashboardStandId;
    if (standId == null || _openingStand) return;

    setState(() => _openingStand = true);
    try {
      final stand = await widget.api.fetchStand(widget.session.token, standId);
      if (!mounted) return;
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
        widget.onSignedOut(result);
        return;
      }
      _loadVisits();
    } on UdoApiException catch (error) {
      if (mounted) _showDashboardActionError(error);
    } finally {
      if (mounted) setState(() => _openingStand = false);
    }
  }

  void _showDashboardActionError(UdoApiException error) {
    _handleApiError(error, (message) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.tr(message))));
    });
  }

  Future<void> _openTasks() async {
    final expired = await Navigator.of(context).push<String>(
      MaterialPageRoute(
        builder: (_) =>
            TasksScreen(api: widget.api, token: widget.session.token),
      ),
    );
    if (mounted && expired != null) widget.onSignedOut(expired);
  }

  Future<void> _openFieldScreen(Widget screen) async {
    final expired = await Navigator.of(context)
        .push<String>(MaterialPageRoute(builder: (_) => screen));
    if (!mounted) return;
    if (expired != null) {
      widget.onSignedOut(expired);
    } else {
      unawaited(_loadDashboard(silent: true));
    }
  }

  Future<void> _browseStands() async {
    final result = await Navigator.of(context).push<Object>(
      MaterialPageRoute<Object>(
        builder: (_) =>
            StandDiscoveryScreen(api: widget.api, session: widget.session),
      ),
    );
    if (!mounted) return;
    if (result is String) {
      widget.onSignedOut(result);
      return;
    }
    _loadDashboard(silent: true);
    _loadVisits();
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
        standId: _visitStandId,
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
        standId: _leadStandId,
        classification: _leadClassification,
        dashboardFilter: _leadDashboardFilter,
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

  void _showLeads({
    int? standId,
    String? dashboardFilter,
    String? classification,
  }) {
    setState(() {
      _tabIndex = _leadsTab;
      _leadStandId = standId;
      _leadDashboardFilter = dashboardFilter;
      _leadClassification = classification;
    });
    _loadLeads(page: 1);
  }

  Future<void> _openProfile() async {
    final signedOut = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) =>
            _ProfileScreen(api: widget.api, session: widget.session),
      ),
    );
    if (mounted && signedOut == true) widget.onSignedOut(null);
  }

  @override
  Widget build(BuildContext context) {
    final destinations = [
      NavigationDestination(
        icon: Icon(Icons.dashboard_outlined),
        selectedIcon: Icon(Icons.dashboard),
        label: context.tr('Dashboard'),
      ),
      NavigationDestination(
        icon: Icon(Icons.history_outlined),
        selectedIcon: Icon(Icons.history),
        label: context.tr('Visits'),
      ),
      NavigationDestination(
        icon: Icon(Icons.people_outline),
        selectedIcon: Icon(Icons.people),
        label: context.tr('My leads'),
      ),
    ];

    return Scaffold(
      appBar: AppBar(
        title: Text(
          'CAI Mahindra',
          style: TextStyle(fontWeight: FontWeight.w800),
        ),
        actions: [
          IconButton(
            tooltip: context.tr('Notifications'),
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
                    staffId: widget.session.id,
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
            padding: EdgeInsets.symmetric(horizontal: UdoTheme.space2),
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
          IconButton(
            tooltip: context.tr('Profile'),
            icon: const Icon(Icons.account_circle_outlined),
            onPressed: _openProfile,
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
                _buildDashboardTab(),
                _buildVisitsTab(),
                _buildLeadsTab(),
              ],
            ),
          ),
        ),
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tabIndex,
        onDestinationSelected: (index) {
          if (index == _leadsTab) {
            _showLeads(classification: _leadClassification);
            return;
          }
          setState(() => _tabIndex = index);
          if (index == _dashboardTab) _loadDashboard(silent: true);
          if (index == _visitsTab) _loadVisits();
        },
        destinations: destinations,
      ),
    );
  }

  String _greetingText() {
    final hour = indiaWallTime(DateTime.now()).hour;
    if (hour < 12) return context.tr('Good Morning,');
    if (hour < 17) return context.tr('Good Afternoon,');
    return context.tr('Good Evening,');
  }

  Widget _buildDashboardTab() {
    final dash = _dashboard;
    final stands = dash?.stands ?? const <DashboardStandOption>[];
    final selectedStandId = _selectedDashboardStandId;

    return RefreshIndicator(
      onRefresh: () => _loadDashboard(),
      child: ListView(
        padding: const EdgeInsets.all(UdoTheme.space4),
        children: [
          _DashboardHeader(
            title: widget.session.name,
            eyebrow: _greetingText(),
            subtitle: widget.session.role == 'admin'
                ? context.tr('Admin / Manager')
                : context.tr('Sales Executive'),
          ),
          const SizedBox(height: UdoTheme.space3),
          Card(
            child: Padding(
              padding: const EdgeInsets.symmetric(
                horizontal: UdoTheme.space3,
                vertical: 4,
              ),
              child: Row(
                children: [
                  Expanded(
                    child: DropdownButtonFormField<int?>(
                      key: ValueKey(_selectedDashboardStandId),
                      initialValue: _selectedDashboardStandId,
                      isExpanded: true,
                      decoration: InputDecoration(
                        labelText: context.tr('Select Auto Stand'),
                        prefixIcon: Icon(
                          Icons.location_on_outlined,
                          color: Color(0xff1d72f3),
                        ),
                        border: InputBorder.none,
                        enabledBorder: InputBorder.none,
                        focusedBorder: InputBorder.none,
                        contentPadding: EdgeInsets.symmetric(vertical: 8),
                      ),
                      items: [
                        DropdownMenuItem<int?>(
                          value: null,
                          child: Text(context.tr('All Auto Stands')),
                        ),
                        for (final s in stands)
                          DropdownMenuItem<int?>(
                            value: s.id,
                            child: Text(
                              s.name,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                      ],
                      onChanged: (value) {
                        setState(() => _selectedDashboardStandId = value);
                        _loadDashboard();
                      },
                    ),
                  ),
                  IconButton(
                    tooltip: context.tr('Browse stands'),
                    onPressed: _browseStands,
                    icon: const Icon(Icons.search),
                  ),
                ],
              ),
            ),
          ),
          if (_selectedDashboardStandId != null)
            Align(
              alignment: Alignment.centerLeft,
              child: TextButton.icon(
                onPressed: _openingStand ? null : _openDashboardStand,
                icon: const Icon(Icons.storefront_outlined),
                label: Text(context.tr('View stand details')),
              ),
            ),
          const SizedBox(height: UdoTheme.space3),
          Card(
            child: Padding(
              padding: const EdgeInsets.symmetric(
                horizontal: UdoTheme.space4,
                vertical: UdoTheme.space2,
              ),
              child: Row(
                children: [
                  const Icon(
                    Icons.calendar_today_outlined,
                    size: 16,
                    color: Color(0xff1d72f3),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      dash?.todayLabel ?? context.tr('Today'),
                      style: const TextStyle(fontWeight: FontWeight.w600),
                    ),
                  ),
                  if (dash != null && dash.updatedAtIst.isNotEmpty)
                    Text(
                      '${context.tr('Updated')} ${dash.updatedAtIst}',
                      style: const TextStyle(
                        fontSize: 12,
                        color: UdoTheme.muted,
                      ),
                    ),
                  IconButton(
                    tooltip: context.tr('Refresh dashboard'),
                    onPressed: _dashboardLoading
                        ? null
                        : () => _loadDashboard(),
                    icon: const Icon(Icons.refresh, size: 18),
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: UdoTheme.space3),
          if (_dashboardLoading && dash == null)
            const Padding(
              padding: EdgeInsets.all(UdoTheme.space8),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (_dashboardError != null && dash == null)
            ErrorStateCard(message: _dashboardError!, onRetry: _loadDashboard)
          else if (dash != null) ...[
            Row(
              children: [
                Expanded(
                  child: InkWell(
                    borderRadius: BorderRadius.circular(UdoTheme.radius),
                    onTap: () => _showLeads(standId: selectedStandId),
                    child: _DashKpiCard(
                      label: context.tr('Total Leads'),
                      value: '${dash.totalLeads}',
                      icon: Icons.groups_outlined,
                      bg: const Color(0xffeef5ff),
                      fg: const Color(0xff1d72f3),
                    ),
                  ),
                ),
                const SizedBox(width: UdoTheme.space3),
                Expanded(
                  child: InkWell(
                    borderRadius: BorderRadius.circular(UdoTheme.radius),
                    onTap: () => _showLeads(
                      standId: selectedStandId,
                      dashboardFilter: 'today',
                    ),
                    child: _DashKpiCard(
                      label: context.tr("Today's Leads"),
                      value: '${dash.todayLeads}',
                      icon: Icons.event_available_outlined,
                      bg: const Color(0xffecfbf1),
                      fg: const Color(0xff16a34a),
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: UdoTheme.space3),
            Row(
              children: [
                Expanded(
                  child: InkWell(
                    borderRadius: BorderRadius.circular(UdoTheme.radius),
                    onTap: () => _showLeads(
                      standId: selectedStandId,
                      dashboardFilter: 'today_drives',
                    ),
                    child: _DashKpiCard(
                      label: context.tr('Booked Test Drive (Today)'),
                      value: '${dash.todayTestDrives}',
                      icon: Icons.directions_car_outlined,
                      bg: const Color(0xfff5efff),
                      fg: const Color(0xff7c3aed),
                    ),
                  ),
                ),
                const SizedBox(width: UdoTheme.space3),
                Expanded(
                  child: InkWell(
                    borderRadius: BorderRadius.circular(UdoTheme.radius),
                    onTap: () => _showLeads(
                      standId: selectedStandId,
                      dashboardFilter: 'upcoming_drives',
                    ),
                    child: _DashKpiCard(
                      label: context.tr('Next Booked'),
                      value: '${dash.upcomingTestDrives}',
                      icon: Icons.schedule_outlined,
                      bg: const Color(0xfffff5e8),
                      fg: const Color(0xffd97706),
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: UdoTheme.space3),
            InkWell(
              borderRadius: BorderRadius.circular(UdoTheme.radius),
              onTap: () => _showLeads(
                standId: selectedStandId,
                dashboardFilter: 'referrals',
              ),
              child: _DashKpiCard(
                label: context.tr('Total Referrals'),
                value: '${dash.totalReferrals}',
                icon: Icons.group_add_outlined,
                bg: const Color(0xfffff0f4),
                fg: UdoTheme.accent,
                trailing: const Icon(
                  Icons.chevron_right,
                  color: UdoTheme.muted,
                ),
              ),
            ),
            if (dash.fieldCoverage.isNotEmpty) ...[
              const SizedBox(height: UdoTheme.space5),
              Text(
                context.tr('Field coverage'),
                style: Theme.of(context).textTheme.titleMedium,
              ),
              const SizedBox(height: UdoTheme.space2),
              Card(
                child: Column(
                  children: [
                    for (final (index, figure)
                        in dash.fieldCoverage.indexed) ...[
                      if (index > 0)
                        const Divider(height: 1, color: UdoTheme.line),
                      ListTile(
                        title: Text(context.tr(figure.label)),
                        trailing: Text(
                          figure.target == null
                              ? '${figure.value}'
                              : '${figure.value} of ${figure.target}',
                          style: const TextStyle(
                            fontWeight: FontWeight.w800,
                            fontSize: 16,
                          ),
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ],
            const SizedBox(height: UdoTheme.space5),
            Text(
              context.tr('Quick Actions'),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: UdoTheme.space3),
            LayoutBuilder(
              builder: (context, constraints) {
                const gap = UdoTheme.space3;
                final textScale =
                    MediaQuery.textScalerOf(context).scale(15) / 15;
                final twoColumns =
                    constraints.maxWidth >= 336 * textScale + gap;
                final width = twoColumns
                    ? (constraints.maxWidth - gap) / 2
                    : constraints.maxWidth;
                const minimumSize = Size(0, 56);
                const padding = EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 12,
                );
                final secondaryStyle = OutlinedButton.styleFrom(
                  minimumSize: minimumSize,
                  padding: padding,
                );

                return Wrap(
                  spacing: gap,
                  runSpacing: gap,
                  children: [
                    SizedBox(
                      width: width,
                      child: FilledButton.icon(
                        onPressed: _openingQr
                            ? null
                            : () => _openQr(selectedStandId),
                        style: FilledButton.styleFrom(
                          backgroundColor: const Color(0xff1d72f3),
                          minimumSize: minimumSize,
                          padding: padding,
                        ),
                        icon: const Icon(Icons.qr_code_2),
                        label: Text(
                          _openingQr
                              ? context.tr('Opening QR...')
                              : context.tr('Show QR Code'),
                        ),
                      ),
                    ),
                    SizedBox(
                      width: width,
                      child: OutlinedButton.icon(
                        onPressed: () => _showLeads(standId: selectedStandId),
                        style: secondaryStyle,
                        icon: const Icon(Icons.people_outline),
                        label: Text(context.tr('My Leads')),
                      ),
                    ),
                    SizedBox(
                      width: width,
                      child: OutlinedButton.icon(
                        onPressed: _addManualLead,
                        style: secondaryStyle,
                        icon: const Icon(Icons.person_add_alt),
                        label: Text(context.tr('Add manual lead')),
                      ),
                    ),
                    SizedBox(
                      width: width,
                      child: OutlinedButton.icon(
                        onPressed: _openTasks,
                        style: secondaryStyle,
                        icon: const Icon(Icons.task_alt),
                        label: Text(context.tr('Tasks')),
                      ),
                    ),
                    SizedBox(
                      width: width,
                      child: OutlinedButton.icon(
                        onPressed: () => _openFieldScreen(
                          CustomersScreen(
                            api: widget.api,
                            token: widget.session.token,
                          ),
                        ),
                        style: secondaryStyle,
                        icon: const Icon(Icons.contacts_outlined),
                        label: Text(context.tr('Customers')),
                      ),
                    ),
                    SizedBox(
                      width: width,
                      child: OutlinedButton.icon(
                        onPressed: () => _openFieldScreen(
                          MyDayScreen(
                            api: widget.api,
                            token: widget.session.token,
                          ),
                        ),
                        style: secondaryStyle,
                        icon: const Icon(Icons.today_outlined),
                        label: Text(context.tr('My day')),
                      ),
                    ),
                  ],
                );
              },
            ),
            const SizedBox(height: UdoTheme.space5),
            Text(
              context.tr("Today's Activity"),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: UdoTheme.space2),
            Card(
              child: Column(
                children: [
                  ListTile(
                    onTap: () => _showLeads(
                      standId: selectedStandId,
                      dashboardFilter: 'today',
                    ),
                    leading: const Icon(
                      Icons.check_circle_outline,
                      color: Color(0xff16a34a),
                    ),
                    title: Text(context.tr('Leads Added')),
                    trailing: Text(
                      '${dash.todayLeads}',
                      style: const TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 16,
                      ),
                    ),
                  ),
                  const Divider(height: 1, color: UdoTheme.line),
                  ListTile(
                    onTap: () => _showLeads(
                      standId: selectedStandId,
                      dashboardFilter: 'today_drives',
                    ),
                    leading: const Icon(
                      Icons.directions_car_outlined,
                      color: Color(0xff1d72f3),
                    ),
                    title: Text(context.tr('Test Drives Booked')),
                    trailing: Text(
                      '${dash.todayTestDrives}',
                      style: const TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 16,
                      ),
                    ),
                  ),
                  const Divider(height: 1, color: UdoTheme.line),
                  ListTile(
                    onTap: () => _showLeads(
                      standId: selectedStandId,
                      dashboardFilter: 'upcoming_drives',
                    ),
                    leading: const Icon(
                      Icons.event_note_outlined,
                      color: Color(0xff7c3aed),
                    ),
                    title: Text(context.tr('Next Bookings')),
                    trailing: Text(
                      '${dash.upcomingTestDrives}',
                      style: const TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 16,
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }

  String _dashboardFilterLabel(String filter) => switch (filter) {
    'today' => context.tr("Today's leads"),
    'today_drives' => context.tr('Booked test drive (today)'),
    'upcoming_drives' => context.tr('Next booked'),
    'referrals' => context.tr('Referrals'),
    _ => filter,
  };

  Widget _buildVisitsTab() {
    return RefreshIndicator(
      onRefresh: _loadVisits,
      child: ListView(
        padding: const EdgeInsets.all(UdoTheme.space4),
        children: [
          _DashboardHeader(title: context.tr('Visits'), icon: Icons.history),
          const SizedBox(height: UdoTheme.space3),
          _StandFilter(
            selectedStandId: _visitStandId,
            stands: _dashboard?.stands ?? const [],
            onChanged: (standId) {
              setState(() => _visitStandId = standId);
              _loadVisits(page: 1);
            },
          ),
          const SizedBox(height: UdoTheme.space4),
          if (_visitsLoading)
            const Padding(
              padding: EdgeInsets.all(UdoTheme.space8),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (_visitsError != null)
            ErrorStateCard(message: _visitsError!, onRetry: _loadVisits)
          else if (_visits.isEmpty)
            EmptyStateCard(
              icon: Icons.history_outlined,
              title: _visitStandId == null
                  ? context.tr('No visits yet')
                  : context.tr('No matching visits'),
              message: _visitStandId == null
                  ? context.tr(
                      'Select an auto stand on the dashboard to check in.',
                    )
                  : context.tr(
                      'Select another auto stand or choose All Auto Stands.',
                    ),
            )
          else
            for (final visit in _visits)
              Card(
                margin: const EdgeInsets.only(bottom: UdoTheme.space3),
                child: ListTile(
                  contentPadding: const EdgeInsets.all(UdoTheme.space4),
                  leading: const _DashboardTileIcon(
                    icon: Icons.location_on_outlined,
                  ),
                  title: Text(
                    visit.standName ??
                        '${context.tr('Stand')} #${visit.standId}',
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  subtitle: Text(
                    [
                      ?visit.standLocality,
                      ?(visit.startedAtIst ??
                          formatIstTimestamp(context, visit.startedAt)),
                      '${visit.leadsCount} ${context.tr('leads')}',
                      '${visit.durationMinutes} ${context.tr('min')}',
                    ].join(' · '),
                  ),
                  trailing: const Icon(
                    Icons.qr_code_2,
                    color: _DashboardTileIcon.foreground,
                  ),
                  onTap: _openingQr ? null : () => _openQr(visit.standId),
                ),
              ),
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
    final filtered =
        _leadStandId != null ||
        _leadClassification != null ||
        _leadDashboardFilter != null;
    return RefreshIndicator(
      onRefresh: () => _loadLeads(),
      child: ListView(
        padding: const EdgeInsets.all(UdoTheme.space4),
        children: [
          _DashboardHeader(
            title: context.tr('My leads'),
            icon: Icons.groups_outlined,
            subtitle: widget.leadsPollInterval == null
                ? null
                : Localizations.localeOf(context).languageCode == 'en'
                ? 'Auto-refreshes every ${widget.leadsPollInterval!.inSeconds} seconds while open.'
                : '${context.tr('Refresh interval')} ${widget.leadsPollInterval!.inSeconds} ${context.tr('seconds')}',
            trailing: IconButton(
              tooltip: context.tr('Refresh leads'),
              color: Colors.white,
              onPressed: _loadLeads,
              icon: const Icon(Icons.refresh),
            ),
          ),
          const SizedBox(height: UdoTheme.space3),
          DropdownButtonFormField<String>(
            key: ValueKey(_leadClassification),
            initialValue: _leadClassification ?? '',
            isExpanded: true,
            decoration: InputDecoration(
              labelText: context.tr('Lead classification'),
            ),
            items: [
              DropdownMenuItem(
                value: '',
                child: Text(
                  context.tr('All classifications'),
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              DropdownMenuItem(value: 'E', child: Text(context.tr('Enquiry'))),
              DropdownMenuItem(
                value: 'T',
                child: Text(context.tr('Test Drive')),
              ),
              DropdownMenuItem(value: 'B', child: Text(context.tr('Booked'))),
              DropdownMenuItem(value: 'R', child: Text(context.tr('Retail'))),
            ],
            onChanged: (classification) {
              setState(
                () => _leadClassification = classification == ''
                    ? null
                    : classification,
              );
              _loadLeads(page: 1);
            },
          ),
          const SizedBox(height: UdoTheme.space3),
          _StandFilter(
            selectedStandId: _leadStandId,
            stands: _dashboard?.stands ?? const [],
            onChanged: (standId) {
              setState(() => _leadStandId = standId);
              _loadLeads(page: 1);
            },
          ),
          if (_leadDashboardFilter != null) ...[
            const SizedBox(height: UdoTheme.space3),
            Align(
              alignment: Alignment.centerLeft,
              child: InputChip(
                label: Text(_dashboardFilterLabel(_leadDashboardFilter!)),
                onDeleted: () {
                  setState(() => _leadDashboardFilter = null);
                  _loadLeads(page: 1);
                },
              ),
            ),
          ],
          const SizedBox(height: UdoTheme.space4),
          if (_leadsLoading)
            const Padding(
              padding: EdgeInsets.all(UdoTheme.space8),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (_leadsError != null)
            ErrorStateCard(message: _leadsError!, onRetry: _loadLeads)
          else if (_leads.isEmpty)
            EmptyStateCard(
              icon: Icons.people_outline,
              title: filtered
                  ? context.tr('No matching leads')
                  : context.tr('No leads captured yet'),
              message: filtered
                  ? context.tr(
                      'Change or clear the selected filters to see other leads.',
                    )
                  : context.tr(
                      'Your QR, referral and manual leads will appear here.',
                    ),
            )
          else
            for (final lead in _leads) ...[
              Card(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    InkWell(
                      borderRadius: BorderRadius.circular(UdoTheme.radius),
                      onTap: () async {
                        final sessionError = await Navigator.of(context)
                            .push<String>(
                              MaterialPageRoute<String>(
                                builder: (_) => LeadDetailScreen(
                                  lead: lead,
                                  api: widget.api,
                                  token: widget.session.token,
                                  staffId: widget.session.id,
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
                              children: [
                                const _DashboardTileIcon(
                                  icon: Icons.person_outline,
                                ),
                                const SizedBox(width: UdoTheme.space3),
                                Expanded(
                                  child: Text(
                                    lead.name,
                                    style: Theme.of(context)
                                        .textTheme
                                        .titleMedium,
                                  ),
                                ),
                                const Icon(
                                  Icons.chevron_right,
                                  color: _DashboardTileIcon.foreground,
                                ),
                              ],
                            ),
                            const SizedBox(height: UdoTheme.space2),
                            LeadStatusBadge(status: lead.status),
                            const SizedBox(height: 4),
                            Text(
                              [
                                lead.waNumber,
                                if (lead.standName != null) lead.standName!,
                              ].join(' · '),
                              style: const TextStyle(color: UdoTheme.muted),
                            ),
                            Text(
                              '${context.tr('Last activity')}: ${formatIstTimestamp(context, lead.lastActivityAt) ?? context.tr('Not recorded')}',
                              style: const TextStyle(color: UdoTheme.muted),
                            ),
                            if (lead.testDrive?.date != null) ...[
                              const SizedBox(height: 6),
                              Text(
                                '${context.tr('Test drive')}: ${formatIndiaSlot(lead.testDrive!.date, lead.testDrive!.timeSlot)}',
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
                    Padding(
                      padding: const EdgeInsets.fromLTRB(
                        UdoTheme.space4,
                        0,
                        UdoTheme.space4,
                        UdoTheme.space3,
                      ),
                      child: LeadContactActions(
                        key: ValueKey(lead.id),
                        lead: lead,
                        listOwnerId: widget.session.id,
                        api: widget.api,
                        token: widget.session.token,
                      ),
                    ),
                  ],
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
}

class _ProfileScreen extends StatefulWidget {
  const _ProfileScreen({required this.api, required this.session});

  final UdoApi api;
  final StaffSession session;

  @override
  State<_ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends State<_ProfileScreen> {
  bool _signingOut = false;
  String? _profileError;

  Future<void> _signOut() async {
    if (_signingOut) return;
    setState(() {
      _signingOut = true;
      _profileError = null;
    });

    try {
      await widget.api.signOut(widget.session.token);
      if (mounted) Navigator.of(context).pop(true);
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
    final session = widget.session;

    return PopScope(
      canPop: !_signingOut,
      child: Scaffold(
        appBar: AppBar(title: Text(context.tr('Profile'))),
        body: SafeArea(
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 680),
              child: ListView(
                padding: const EdgeInsets.all(UdoTheme.space4),
                children: [
                  _DashboardHeader(
                    title: session.name,
                    icon: Icons.person_outline,
                  ),
                  const SizedBox(height: UdoTheme.space3),
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(UdoTheme.space4),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          ListTile(
                            contentPadding: EdgeInsets.zero,
                            leading: const _DashboardTileIcon(
                              icon: Icons.badge_outlined,
                            ),
                            title: Text(context.tr('Role')),
                            subtitle: Text(
                              session.role == 'admin'
                                  ? context.tr('Admin / manager')
                                  : context.tr('Salesperson'),
                            ),
                          ),
                          const Divider(height: 1, color: UdoTheme.line),
                          ListTile(
                            contentPadding: EdgeInsets.zero,
                            leading: const _DashboardTileIcon(
                              icon: Icons.phone_outlined,
                            ),
                            title: Text(context.tr('Mobile number')),
                            subtitle: Text(session.mobile),
                          ),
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
                                    child: CircularProgressIndicator(
                                      strokeWidth: 2,
                                    ),
                                  )
                                : const Icon(Icons.logout),
                            label: Text(
                              _signingOut
                                  ? context.tr('Signing out…')
                                  : context.tr('Sign out'),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _DashboardHeader extends StatelessWidget {
  const _DashboardHeader({
    required this.title,
    this.eyebrow,
    this.subtitle,
    this.icon,
    this.trailing,
  });

  final String title;
  final String? eyebrow;
  final String? subtitle;
  final IconData? icon;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(UdoTheme.space5),
      decoration: BoxDecoration(
        gradient: const LinearGradient(
          colors: [Color(0xff1e3a8a), Color(0xff2563eb)],
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
        ),
        borderRadius: BorderRadius.circular(UdoTheme.radius),
      ),
      child: Row(
        children: [
          if (icon case final headerIcon?) ...[
            _DashboardTileIcon(icon: headerIcon, onHeader: true),
            const SizedBox(width: UdoTheme.space3),
          ],
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (eyebrow case final label?) ...[
                  Text(
                    context.tr(label),
                    style: const TextStyle(color: Colors.white70, fontSize: 13),
                  ),
                  const SizedBox(height: 2),
                ],
                Semantics(
                  header: true,
                  child: Text(
                    title,
                    style: const TextStyle(
                      color: Colors.white,
                      fontSize: 22,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
                if (subtitle case final detail?) ...[
                  const SizedBox(height: 2),
                  Text(
                    detail,
                    style: const TextStyle(color: Colors.white, fontSize: 13),
                  ),
                ],
              ],
            ),
          ),
          ?trailing,
        ],
      ),
    );
  }
}

class _DashboardTileIcon extends StatelessWidget {
  const _DashboardTileIcon({required this.icon, this.onHeader = false});

  static const foreground = Color(0xff1d72f3);
  final IconData icon;
  final bool onHeader;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(UdoTheme.space2),
      decoration: BoxDecoration(
        color: onHeader ? Colors.white24 : const Color(0xffeef5ff),
        borderRadius: BorderRadius.circular(UdoTheme.space2),
      ),
      child: Icon(icon, color: onHeader ? Colors.white : foreground),
    );
  }
}

class _StandFilter extends StatelessWidget {
  const _StandFilter({
    required this.selectedStandId,
    required this.stands,
    required this.onChanged,
  });

  final int? selectedStandId;
  final List<DashboardStandOption> stands;
  final ValueChanged<int?> onChanged;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.symmetric(
          horizontal: UdoTheme.space3,
          vertical: 4,
        ),
        child: DropdownButtonFormField<int?>(
          key: ValueKey(selectedStandId),
          initialValue: selectedStandId,
          isExpanded: true,
          decoration: InputDecoration(
            labelText: context.tr('Auto stand'),
            prefixIcon: Icon(
              Icons.location_on_outlined,
              color: _DashboardTileIcon.foreground,
            ),
            border: InputBorder.none,
            enabledBorder: InputBorder.none,
          ),
          items: [
            DropdownMenuItem<int?>(
              value: null,
              child: Text(context.tr('All Auto Stands')),
            ),
            if (selectedStandId != null &&
                !stands.any((stand) => stand.id == selectedStandId))
              DropdownMenuItem<int?>(
                value: selectedStandId,
                child: Text('${context.tr('Stand')} #$selectedStandId'),
              ),
            for (final stand in stands)
              DropdownMenuItem<int?>(
                value: stand.id,
                child: Text(stand.name, overflow: TextOverflow.ellipsis),
              ),
          ],
          onChanged: onChanged,
        ),
      ),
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
          tooltip: Localizations.localeOf(context).languageCode == 'en'
              ? 'Previous $name page'
              : context.tr('Previous'),
          onPressed: loading || page <= 1
              ? null
              : () => onChange(page > lastPage ? lastPage : page - 1),
          icon: const Icon(Icons.chevron_left),
        ),
        Text(
          Localizations.localeOf(context).languageCode == 'en'
              ? 'Page $page of $lastPage'
              : '${context.tr('Page')} $page / $lastPage',
        ),
        IconButton(
          tooltip: Localizations.localeOf(context).languageCode == 'en'
              ? 'Next $name page'
              : context.tr('Next'),
          onPressed: loading || page >= lastPage
              ? null
              : () => onChange(page + 1),
          icon: const Icon(Icons.chevron_right),
        ),
      ],
    );
  }
}

class _DashKpiCard extends StatelessWidget {
  const _DashKpiCard({
    required this.label,
    required this.value,
    required this.icon,
    required this.bg,
    required this.fg,
    this.trailing,
  });

  final String label;
  final String value;
  final IconData icon;
  final Color bg;
  final Color fg;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(UdoTheme.space4),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(UdoTheme.radius),
        border: Border.all(color: fg.withValues(alpha: 0.16)),
      ),
      child: Row(
        children: [
          Container(
            width: 40,
            height: 40,
            decoration: BoxDecoration(
              color: Colors.white.withValues(alpha: 0.85),
              borderRadius: BorderRadius.circular(10),
            ),
            child: Icon(icon, color: fg, size: 22),
          ),
          const SizedBox(width: UdoTheme.space3),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  context.tr(label),
                  style: const TextStyle(
                    fontSize: 12,
                    fontWeight: FontWeight.w600,
                    color: UdoTheme.muted,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  value,
                  style: const TextStyle(
                    fontSize: 22,
                    fontWeight: FontWeight.w800,
                    color: UdoTheme.ink,
                  ),
                ),
              ],
            ),
          ),
          ?trailing,
        ],
      ),
    );
  }
}
