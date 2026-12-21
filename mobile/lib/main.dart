import 'package:flutter/material.dart';

import 'package:flutter_localizations/flutter_localizations.dart';

import 'ui/language.dart';
import 'api/udo_api.dart';
import 'screens/staff_screen.dart';
import 'ui/udo_theme.dart';

void main() {
  runApp(const UdoApp(api: UdoApi(String.fromEnvironment('UDO_API_BASE_URL'))));
}

class UdoApp extends StatefulWidget {
  const UdoApp({super.key, required this.api});

  final UdoApi api;

  @override
  State<UdoApp> createState() => _UdoAppState();
}

class _UdoAppState extends State<UdoApp> {
  String code = 'en';
  bool changed = false;

  @override
  void initState() {
    super.initState();
    _restore();
  }

  Future<void> _restore() async {
    try {
      final saved = await AppLanguage.storage.read(key: AppLanguage.keyName);
      if (mounted &&
          !changed &&
          saved != null &&
          languageNames.containsKey(saved)) {
        setState(() => code = saved);
      }
    } on Exception {
      /* Use the default when secure storage is unavailable. */
    }
  }

  Future<void> _change(String next) async {
    changed = true;
    setState(() => code = next);
    try {
      await AppLanguage.storage.write(key: AppLanguage.keyName, value: next);
    } on Exception {
      /* Keep the selection for this session. */
    }
  }

  @override
  Widget build(BuildContext context) {
    return AppLanguage(
      change: _change,
      child: MaterialApp(
        locale: Locale(code),
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        supportedLocales: languageNames.keys.map((key) => Locale(key)),
        title: 'CAI Mahindra UDO',
        debugShowCheckedModeBanner: false,
        theme: UdoTheme.light(),
        home: StaffScreen(api: widget.api),
      ),
    );
  }
}
