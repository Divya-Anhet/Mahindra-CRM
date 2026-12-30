import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api/udo_api.dart';
import '../services/device.dart';
import '../ui/language.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_notice.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';
import 'record_work_screen.dart';

String _isoDate(DateTime date) => date.toIso8601String().substring(0, 10);

Future<void> openMap(double lat, double lng) async {
  await launchUrl(
    Uri.parse('https://www.google.com/maps/search/?api=1&query=$lat,$lng'),
    mode: LaunchMode.externalApplication,
  );
}

class CustomersScreen extends StatefulWidget {
  const CustomersScreen({super.key, required this.api, required this.token});

  final UdoApi api;
  final String token;

  @override
  State<CustomersScreen> createState() => _CustomersScreenState();
}

class _CustomersScreenState extends State<CustomersScreen> {
  final _search = TextEditingController();
  DateTimeRange? _dates;
  ({double lat, double lng})? _near;
  FieldSetup? _setup;
  bool _locating = false;
  String? _notice;
  LocationResult? _locationFailure;
  int _page = 1;
  late Future<PaginatedResult<CustomerRecord>> _result = _load()..ignore();

  @override
  void initState() {
    super.initState();
    _loadSetup();
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _loadSetup() async {
    try {
      final setup = await widget.api.fetchFieldSetup(widget.token);
      if (mounted) setState(() => _setup = setup);
    } on UdoApiException {
      // The list still works. Only the distance filter needs this.
    }
  }

  Future<PaginatedResult<CustomerRecord>> _load() async {
    try {
      return await widget.api.fetchCustomers(
        widget.token,
        page: _page,
        search: _search.text,
        from: _dates == null ? null : _isoDate(_dates!.start),
        to: _dates == null ? null : _isoDate(_dates!.end),
        near: _near,
      );
    } on UdoApiException catch (error) {
      if (mounted && error.status == 401) {
        popRouteIfCurrent(context, error.message);
      }
      rethrow;
    }
  }

  void _reload({int page = 1}) {
    setState(() {
      _page = page;
      _result = _load()..ignore();
    });
  }

  Future<void> _pickDates() async {
    final today = indiaWallTime(DateTime.now());
    final dates = await showDateRangePicker(
      context: context,
      initialDateRange: _dates,
      currentDate: DateTime(today.year, today.month, today.day),
      firstDate: DateTime(2020),
      lastDate: DateTime(today.year + 2),
    );
    if (dates == null || !mounted) return;
    _dates = dates;
    _reload();
  }

  Future<void> _toggleNear() async {
    if (_near != null) {
      _near = null;
      _locationFailure = null;
      _notice = null;
      _reload();
      return;
    }
    setState(() {
      _locating = true;
      _notice = null;
      _locationFailure = null;
    });
    final result = await requestCurrentLocation();
    if (!mounted) return;
    final position = result.position;
    setState(() {
      _locating = false;
      if (position == null) {
        _locationFailure = result;
        _notice = result.failure == LocationFailure.unavailable
            ? 'Turn on location to see customers near you.'
            : result.messageFor(contextLabel: 'see customers near you');
      }
    });
    if (position != null) {
      _near = position;
      _reload();
    }
  }

  Future<void> _open(CustomerRecord customer) async {
    final expired = await Navigator.of(context).push<String>(
      MaterialPageRoute(
        builder: (_) => CustomerDetailScreen(
          api: widget.api,
          token: widget.token,
          customerId: customer.id,
          name: customer.name,
        ),
      ),
    );
    if (!mounted) return;
    if (expired != null) {
      popRouteIfCurrent(context, expired);
    } else {
      _reload(page: _page);
    }
  }

  @override
  Widget build(BuildContext context) {
    final radius = _setup?.nearMeRadiusKm;
    final dates = _dates;
    final localizations = MaterialLocalizations.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('Customers'))),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(UdoTheme.space4),
          children: [
            TextField(
              controller: _search,
              textInputAction: TextInputAction.search,
              onSubmitted: (_) => _reload(),
              decoration: InputDecoration(
                labelText: context.tr('Name or mobile number'),
                suffixIcon: IconButton(
                  tooltip: context.tr('Search'),
                  icon: const Icon(Icons.search),
                  onPressed: _reload,
                ),
              ),
            ),
            const SizedBox(height: UdoTheme.space3),
            Wrap(
              spacing: UdoTheme.space2,
              runSpacing: UdoTheme.space2,
              children: [
                InputChip(
                  avatar: const Icon(Icons.date_range_outlined),
                  label: Text(
                    dates == null
                        ? context.tr('Allocated date')
                        : '${localizations.formatShortDate(dates.start)} – ${localizations.formatShortDate(dates.end)}',
                  ),
                  onPressed: _pickDates,
                  onDeleted: dates == null
                      ? null
                      : () {
                          _dates = null;
                          _reload();
                        },
                ),
                if (radius != null)
                  FilterChip(
                    label: Text(
                      _locating
                          ? context.tr('Getting location…')
                          : 'Within ${radius.toStringAsFixed(radius % 1 == 0 ? 0 : 1)} km',
                    ),
                    selected: _near != null,
                    onSelected: _locating ? null : (_) => _toggleNear(),
                  ),
              ],
            ),
            if (_notice != null) ...[
              const SizedBox(height: UdoTheme.space3),
              UdoNotice(context.tr(_notice!), isError: true),
              if (_locationFailure != null &&
                  (_locationFailure!.canOpenLocationSettings ||
                      _locationFailure!.canOpenAppSettings))
                Align(
                  alignment: Alignment.centerLeft,
                  child: TextButton.icon(
                    onPressed: _locationFailure!.canOpenLocationSettings
                        ? openLocationSettings
                        : openAppSettings,
                    icon: const Icon(Icons.settings_outlined),
                    label: Text(
                      context.tr(
                        _locationFailure!.canOpenLocationSettings
                            ? 'Open location settings'
                            : 'Open app settings',
                      ),
                    ),
                  ),
                ),
            ],
            const SizedBox(height: UdoTheme.space4),
            FutureBuilder<PaginatedResult<CustomerRecord>>(
              future: _result,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const Center(child: CircularProgressIndicator());
                }
                if (snapshot.hasError) {
                  final error = snapshot.error;
                  return ErrorStateCard(
                    message: error is UdoApiException
                        ? error.message
                        : context.tr('Unable to load customers.'),
                    onRetry: () => _reload(page: _page),
                  );
                }
                final page = snapshot.data!;
                if (page.items.isEmpty) {
                  return EmptyStateCard(
                    icon: Icons.contacts_outlined,
                    title: context.tr('No customers found'),
                    message:
                        'Change the search or filters, or ask your admin '
                        'to allocate customers to you.',
                  );
                }
                return Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    for (final customer in page.items)
                      Card(
                        margin: const EdgeInsets.only(bottom: UdoTheme.space3),
                        child: ListTile(
                          title: Text(customer.name),
                          subtitle: Text(
                            [
                              ?customer.mobile,
                              ?customer.standName,
                              if (customer.distanceKm != null)
                                '${customer.distanceKm!.toStringAsFixed(1)} km away',
                              formatIstTimestamp(
                                        context,
                                        customer.lastVisitAt,
                                      ) ==
                                      null
                                  ? context.tr('Not visited yet')
                                  : 'Last visit ${formatIstTimestamp(context, customer.lastVisitAt)}',
                            ].join(' · '),
                          ),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => _open(customer),
                        ),
                      ),
                    PageButtons(
                      page: _page,
                      lastPage: page.lastPage,
                      onChange: (value) => _reload(page: value),
                    ),
                  ],
                );
              },
            ),
          ],
        ),
      ),
    );
  }
}

class PageButtons extends StatelessWidget {
  const PageButtons({
    super.key,
    required this.page,
    required this.lastPage,
    required this.onChange,
  });

  final int page;
  final int lastPage;
  final ValueChanged<int> onChange;

  @override
  Widget build(BuildContext context) {
    if (page == 1 && lastPage <= 1) return const SizedBox.shrink();
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: [
        TextButton(
          onPressed: page > 1 ? () => onChange(page - 1) : null,
          child: Text(context.tr('Previous')),
        ),
        Text('$page / $lastPage'),
        TextButton(
          onPressed: page < lastPage ? () => onChange(page + 1) : null,
          child: Text(context.tr('Next')),
        ),
      ],
    );
  }
}

class CustomerDetailScreen extends StatefulWidget {
  const CustomerDetailScreen({
    super.key,
    required this.api,
    required this.token,
    required this.customerId,
    required this.name,
  });

  final UdoApi api;
  final String token;
  final int customerId;
  final String name;

  @override
  State<CustomerDetailScreen> createState() => _CustomerDetailScreenState();
}

class _CustomerDetailScreenState extends State<CustomerDetailScreen> {
  late Future<CustomerRecord> _customer = _load()..ignore();

  Future<CustomerRecord> _load() async {
    try {
      return await widget.api.fetchCustomer(widget.token, widget.customerId);
    } on UdoApiException catch (error) {
      if (mounted && error.status == 401) {
        popRouteIfCurrent(context, error.message);
      }
      rethrow;
    }
  }

  void _reload() {
    setState(() {
      _customer = _load()..ignore();
    });
  }

  Future<void> _recordVisit() async {
    final result = await Navigator.of(context).push<Object>(
      MaterialPageRoute(
        builder: (_) => RecordWorkScreen(
          api: widget.api,
          token: widget.token,
          customerId: widget.customerId,
          customerName: widget.name,
        ),
      ),
    );
    if (!mounted) return;
    if (result is String) {
      popRouteIfCurrent(context, result);
    } else if (result == true) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.tr('Visit saved.'))));
      _reload();
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(widget.name)),
      body: SafeArea(
        child: FutureBuilder<CustomerRecord>(
          future: _customer,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              final error = snapshot.error;
              return Padding(
                padding: const EdgeInsets.all(UdoTheme.space4),
                child: ErrorStateCard(
                  message: error is UdoApiException
                      ? error.message
                      : context.tr('Unable to load this customer.'),
                  onRetry: _reload,
                ),
              );
            }
            final customer = snapshot.data!;
            return ListView(
              padding: const EdgeInsets.all(UdoTheme.space4),
              children: [
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(UdoTheme.space4),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        for (final (label, value) in [
                          ('Mobile number', customer.mobile),
                          ('Address', customer.address),
                          ('Auto stand', customer.standName),
                          ('Allocated for', customer.allocatedFor),
                        ])
                          if (value != null)
                            DetailRow(label: context.tr(label), value: value),
                      ],
                    ),
                  ),
                ),
                const SizedBox(height: UdoTheme.space4),
                FilledButton.icon(
                  onPressed: _recordVisit,
                  icon: const Icon(Icons.add_location_alt_outlined),
                  label: Text(context.tr('Record visit')),
                ),
                const SizedBox(height: UdoTheme.space5),
                Text(
                  context.tr('Visit history'),
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                const SizedBox(height: UdoTheme.space2),
                if (customer.visits.isEmpty)
                  EmptyStateCard(
                    icon: Icons.history,
                    title: context.tr('No visits yet'),
                    message: 'Visits you record will appear here.',
                  )
                else
                  for (final visit in customer.visits)
                    Card(
                      margin: const EdgeInsets.only(bottom: UdoTheme.space3),
                      child: ListTile(
                        title: Text(visit.visitedAtIst),
                        subtitle: Text(
                          [
                            ?visit.salespersonName,
                            if (visit.lat == null)
                              context.tr('Location not recorded'),
                            ?visit.notes,
                          ].join(' · '),
                        ),
                        trailing: visit.lat == null || visit.lng == null
                            ? null
                            : IconButton(
                                tooltip: context.tr('View on map'),
                                icon: const Icon(Icons.map_outlined),
                                onPressed: () =>
                                    openMap(visit.lat!, visit.lng!),
                              ),
                      ),
                    ),
              ],
            );
          },
        ),
      ),
    );
  }
}
