import 'package:flutter/material.dart';

abstract final class UdoTheme {
  static const accent = Color(0xffbd1732);
  static const accentHover = Color(0xffa11229);
  static const accentSoft = Color(0xfffff0f2);
  static const ink = Color(0xff222327);
  static const muted = Color(0xff5b5e66);
  static const frame = Color(0xff202126);
  static const surface = Colors.white;
  static const canvas = Color(0xfff5f5f6);
  static const line = Color(0xffdedfe3);
  static const controlLine = Color(0xff8b8d95);
  static const positive = Color(0xff235d44);
  static const positiveSurface = Color(0xffedf7f0);
  static const warning = Color(0xff744800);
  static const warningSurface = Color(0xfffff3d9);

  static const space2 = 8.0;
  static const space3 = 12.0;
  static const space4 = 16.0;
  static const space5 = 20.0;
  static const space6 = 24.0;
  static const space8 = 32.0;
  static const radius = 12.0;
  static const targetSize = 48.0;

  static const _panelShape = RoundedRectangleBorder(
    borderRadius: BorderRadius.all(Radius.circular(radius)),
    side: BorderSide(color: line),
  );
  static const _controlShape = RoundedRectangleBorder(
    borderRadius: BorderRadius.all(Radius.circular(space2)),
  );

  static ThemeData light() {
    final colors = ColorScheme.fromSeed(seedColor: accent).copyWith(
      primary: accent,
      onPrimary: surface,
      primaryContainer: accentSoft,
      onPrimaryContainer: accentHover,
      surface: surface,
      onSurface: ink,
      onSurfaceVariant: muted,
      outline: controlLine,
      outlineVariant: line,
      error: accentHover,
      errorContainer: accentSoft,
      onErrorContainer: accentHover,
    );
    final base = ThemeData(useMaterial3: true, colorScheme: colors);
    return base.copyWith(
      scaffoldBackgroundColor: canvas,
      textTheme: base.textTheme
          .copyWith(
            headlineSmall: const TextStyle(
              fontSize: 26,
              fontWeight: FontWeight.w800,
              letterSpacing: -.65,
            ),
            titleMedium: const TextStyle(
              fontSize: 17,
              fontWeight: FontWeight.w700,
            ),
            bodyMedium: const TextStyle(fontSize: 15, height: 1.45),
          )
          .apply(bodyColor: ink, displayColor: ink),
      appBarTheme: const AppBarTheme(
        backgroundColor: surface,
        foregroundColor: ink,
        surfaceTintColor: Colors.transparent,
        scrolledUnderElevation: 0,
        centerTitle: false,
        shape: Border(bottom: BorderSide(color: line)),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          minimumSize: const Size(targetSize, targetSize),
          shape: _controlShape,
          textStyle: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          minimumSize: const Size(targetSize, targetSize),
          foregroundColor: ink,
          side: const BorderSide(color: controlLine),
          shape: _controlShape,
          textStyle: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700),
        ),
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: surface,
        border: _border(controlLine),
        enabledBorder: _border(controlLine),
        focusedBorder: _border(accent, width: 2),
        errorBorder: _border(accentHover, width: 2),
        focusedErrorBorder: _border(accentHover, width: 2),
        helperStyle: const TextStyle(color: muted),
        errorMaxLines: 3,
        contentPadding: const EdgeInsets.symmetric(
          horizontal: space4,
          vertical: space4,
        ),
      ),
      cardTheme: const CardThemeData(
        color: surface,
        elevation: 0,
        margin: EdgeInsets.zero,
        shape: _panelShape,
      ),
      dialogTheme: const DialogThemeData(
        backgroundColor: surface,
        surfaceTintColor: Colors.transparent,
        shape: _panelShape,
      ),
      dataTableTheme: const DataTableThemeData(
        headingRowColor: WidgetStatePropertyAll(canvas),
        headingTextStyle: TextStyle(color: muted, fontWeight: FontWeight.w700),
        dataTextStyle: TextStyle(color: ink),
        dividerThickness: 1,
      ),
      chipTheme: base.chipTheme.copyWith(
        backgroundColor: canvas,
        selectedColor: accentSoft,
        labelStyle: const TextStyle(color: ink),
        side: const BorderSide(color: line),
      ),
    );
  }

  static OutlineInputBorder _border(Color color, {double width = 1}) {
    return OutlineInputBorder(
      borderRadius: const BorderRadius.all(Radius.circular(space2)),
      borderSide: BorderSide(color: color, width: width),
    );
  }
}

/// Pops this route only while it is still the active top non-root route.
/// Prevents late async completions or simultaneous 401 responses from popping
/// the root sign-in route after `StaffScreen._handleSignedOut` runs `popUntil`.
void popRouteIfCurrent<T>(BuildContext context, [T? result]) {
  final route = ModalRoute.of(context);
  if (route != null && route.isActive && route.isCurrent && !route.isFirst) {
    Navigator.of(context).pop<T>(result);
  }
}
