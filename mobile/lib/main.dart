import 'package:flutter/material.dart';

import 'api/udo_api.dart';
import 'screens/staff_screen.dart';
import 'ui/udo_theme.dart';

void main() {
  runApp(const UdoApp(api: UdoApi(String.fromEnvironment('UDO_API_BASE_URL'))));
}

class UdoApp extends StatelessWidget {
  const UdoApp({super.key, required this.api});

  final UdoApi api;

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      locale: const Locale('en'),
      title: 'CAI Mahindra UDO',
      debugShowCheckedModeBanner: false,
      theme: UdoTheme.light(),
      home: StaffScreen(api: api),
    );
  }
}
