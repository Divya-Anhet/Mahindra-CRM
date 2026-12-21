import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

import '../ui/language.dart';

import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:url_launcher/url_launcher.dart';

import '../models/udo_models.dart';
import '../ui/udo_badges.dart';
import '../ui/udo_theme.dart';
import '../ui/udo_time.dart';

class StandMapScreen extends StatefulWidget {
  const StandMapScreen({
    super.key,
    required this.stands,
    this.tileUrl = const String.fromEnvironment(
      'UDO_MAP_TILE_URL',
      defaultValue: kDebugMode
          ? 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
          : '',
    ),
  });

  final List<AutoStand> stands;
  final String tileUrl;

  @override
  State<StandMapScreen> createState() => _StandMapScreenState();
}

class _StandMapScreenState extends State<StandMapScreen> {
  late final _pins = <({AutoStand stand, LatLng point})>[
    for (final stand in widget.stands)
      if (_point(stand) case final point?) (stand: stand, point: point),
  ];
  AutoStand? _selected;
  bool _tilesUnavailable = false;

  static LatLng? _point(AutoStand stand) {
    final lat = stand.lat;
    final lng = stand.lng;
    if (!stand.active ||
        lat == null ||
        lng == null ||
        !lat.isFinite ||
        !lng.isFinite ||
        lat.abs() > 85.05 ||
        lng.abs() > 180) {
      return null;
    }
    return LatLng(lat, lng);
  }

  bool get _tilesConfigured {
    final uri = Uri.tryParse(widget.tileUrl);
    return uri?.scheme == 'https' &&
        uri!.host.isNotEmpty &&
        uri.userInfo.isEmpty &&
        const ['{z}', '{x}', '{y}'].every(widget.tileUrl.contains);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(context.tr('Stand map'))),
      body: SafeArea(
        child: _pins.isEmpty
            ? Padding(
                padding: EdgeInsets.all(UdoTheme.space4),
                child: EmptyStateCard(
                  icon: Icons.location_off_outlined,
                  title: context.tr('No mapped stands on this page'),
                  message: context.tr(
                    'Select a stand from the list. Map pins need saved stand coordinates.',
                  ),
                ),
              )
            : Column(
                children: [
                  Expanded(
                    flex: 3,
                    child: _tilesConfigured
                        ? _buildMap()
                        : Center(
                            child: Text(
                              context.tr('Map provider setup pending.'),
                            ),
                          ),
                  ),
                  if (_tilesUnavailable)
                    Padding(
                      padding: EdgeInsets.all(UdoTheme.space2),
                      child: Text(
                        context.tr(
                          'Map tiles couldn’t load. Stand details are still available.',
                        ),
                      ),
                    ),
                  if (_selected case final stand?)
                    Card(
                      margin: const EdgeInsets.all(UdoTheme.space2),
                      child: ListTile(
                        title: Text(stand.name),
                        subtitle: Text(_standSummary(context, stand)),
                        trailing: CategoryBadge(category: stand.category),
                        onTap: () => Navigator.of(context).pop(stand),
                      ),
                    ),
                  Expanded(
                    flex: 2,
                    child: ListView.builder(
                      itemCount: _pins.length,
                      itemBuilder: (context, index) {
                        final stand = _pins[index].stand;
                        return ListTile(
                          title: Text(stand.name),
                          subtitle: Text(_standSummary(context, stand)),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => Navigator.of(context).pop(stand),
                        );
                      },
                    ),
                  ),
                ],
              ),
      ),
    );
  }

  Widget _buildMap() {
    final points = _pins.map((pin) => pin.point).toList(growable: false);
    return FlutterMap(
      options: MapOptions(
        initialCenter: points.first,
        initialZoom: 15,
        initialCameraFit: points.every((point) => point == points.first)
            ? null
            : CameraFit.coordinates(
                coordinates: points,
                padding: const EdgeInsets.all(40),
                maxZoom: 15,
              ),
        maxZoom: 19,
      ),
      children: [
        TileLayer(
          urlTemplate: widget.tileUrl,
          userAgentPackageName: 'com.anhet.cai_mahindra_udo',
          errorTileCallback: (_, _, _) {
            if (_tilesUnavailable) return;
            WidgetsBinding.instance.addPostFrameCallback((_) {
              if (mounted && !_tilesUnavailable) {
                setState(() => _tilesUnavailable = true);
              }
            });
          },
        ),
        MarkerLayer(
          markers: [
            for (final pin in _pins)
              Marker(
                point: pin.point,
                width: UdoTheme.targetSize,
                height: UdoTheme.targetSize,
                alignment: Alignment.topCenter,
                child: IconButton(
                  tooltip: pin.stand.name,
                  onPressed: () => setState(() => _selected = pin.stand),
                  icon: const Icon(Icons.location_on),
                  iconSize: 32,
                  color: switch (pin.stand.category) {
                    'hot' => UdoTheme.accent,
                    'warm' => UdoTheme.warning,
                    'weak' => UdoTheme.positive,
                    _ => UdoTheme.muted,
                  },
                ),
              ),
          ],
        ),
        Align(
          alignment: Alignment.bottomRight,
          child: TextButton(
            style: TextButton.styleFrom(backgroundColor: UdoTheme.surface),
            onPressed: () async {
              final opened = await launchUrl(
                Uri.parse('https://www.openstreetmap.org/copyright'),
              );
              if (!opened && mounted) {
                ScaffoldMessenger.of(context).showSnackBar(
                  SnackBar(
                    content: Text(context.tr('Couldn’t open map credits.')),
                  ),
                );
              }
            },
            child: Text(
              String.fromEnvironment(
                'UDO_MAP_ATTRIBUTION',
                defaultValue: '© OpenStreetMap contributors',
              ),
            ),
          ),
        ),
      ],
    );
  }

  String _standSummary(BuildContext context, AutoStand stand) {
    final date = formatIstTimestamp(context, stand.lastVisitAt);
    return [
      stand.locality,
      if (date != null) '${context.tr('Last visit')} $date',
    ].join(' · ');
  }
}
