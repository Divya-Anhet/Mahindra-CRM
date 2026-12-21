import 'package:flutter/material.dart';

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

class DriverLanguagePicker extends StatelessWidget {
  const DriverLanguagePicker({
    super.key,
    required this.value,
    required this.onChanged,
  });
  final String value;
  final ValueChanged<String> onChanged;

  @override
  Widget build(BuildContext context) {
    return DropdownButtonFormField<String>(
      initialValue: languageNames.containsKey(value) ? value : 'en',
      isExpanded: true,
      decoration: InputDecoration(
        labelText: 'Driver language',
        prefixIcon: const Icon(Icons.language),
      ),
      items: [
        for (final entry in languageNames.entries)
          DropdownMenuItem(value: entry.key, child: Text(entry.value)),
      ],
      onChanged: (selected) {
        if (selected != null) onChanged(selected);
      },
    );
  }
}
