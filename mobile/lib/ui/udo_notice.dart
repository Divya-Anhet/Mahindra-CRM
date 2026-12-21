import 'package:flutter/material.dart';

import 'language.dart';

import 'udo_theme.dart';

class UdoNotice extends StatelessWidget {
  const UdoNotice(this.message, {super.key, this.isError = false});

  final String message;
  final bool isError;

  @override
  Widget build(BuildContext context) {
    final foreground = isError ? UdoTheme.accentHover : UdoTheme.warning;

    return Semantics(
      liveRegion: true,
      child: Container(
        padding: const EdgeInsets.all(UdoTheme.space3),
        decoration: BoxDecoration(
          color: isError ? UdoTheme.accentSoft : UdoTheme.warningSurface,
          border: Border.all(color: foreground.withValues(alpha: .35)),
          borderRadius: BorderRadius.circular(UdoTheme.space2),
        ),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            ExcludeSemantics(
              child: Icon(
                isError ? Icons.error_outline : Icons.info_outline,
                color: foreground,
                size: 20,
              ),
            ),
            const SizedBox(width: UdoTheme.space2),
            Expanded(
              child: Text(
                context.tr(message),
                style: TextStyle(color: foreground),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
