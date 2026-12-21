import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'translations.dart';

const languageNames = {
  'en': 'English',
  'ta': 'தமிழ்',
  'kn': 'ಕನ್ನಡ',
  'hi': 'हिन्दी',
};

extension UdoTranslation on BuildContext {
  String tr(String source) {
    final code = Localizations.maybeLocaleOf(this)?.languageCode;
    return translations[code]?[source] ?? source;
  }
}

class AppLanguage extends InheritedWidget {
  const AppLanguage({super.key, required super.child, required this.change});
  final ValueChanged<String> change;
  @override
  bool updateShouldNotify(AppLanguage oldWidget) => change != oldWidget.change;
  static const keyName = 'udo.appLanguage';
  static const storage = FlutterSecureStorage();
}

class LanguagePicker extends StatelessWidget {
  const LanguagePicker({super.key, this.value, this.onChanged});
  final String? value;
  final ValueChanged<String>? onChanged;

  @override
  Widget build(BuildContext context) {
    final change =
        onChanged ??
        context.dependOnInheritedWidgetOfExactType<AppLanguage>()?.change;
    if (change == null) return const SizedBox.shrink();
    final code = value ?? Localizations.localeOf(context).languageCode;
    return DropdownButtonFormField<String>(
      initialValue: languageNames.containsKey(code) ? code : 'en',
      isExpanded: true,
      decoration: InputDecoration(
        labelText: context.tr(value == null ? 'Language' : 'Driver language'),
        prefixIcon: const Icon(Icons.language),
      ),
      items: [
        for (final entry in languageNames.entries)
          DropdownMenuItem(value: entry.key, child: Text(entry.value)),
      ],
      onChanged: (selected) {
        if (selected != null) change(selected);
      },
    );
  }
}
