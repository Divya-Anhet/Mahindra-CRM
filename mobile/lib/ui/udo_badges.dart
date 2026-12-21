import 'package:flutter/material.dart';

import 'language.dart';

import 'udo_notice.dart';
import 'udo_theme.dart';

class UdoBadge extends StatelessWidget {
  const UdoBadge({
    super.key,
    required this.label,
    required this.foreground,
    required this.background,
  });

  final String label;
  final Color foreground;
  final Color background;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(
        color: background,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Text(
        context.tr(label),
        style: TextStyle(
          color: foreground,
          fontSize: 12,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}

class CategoryBadge extends StatelessWidget {
  const CategoryBadge({super.key, required this.category});

  final String? category;

  @override
  Widget build(BuildContext context) {
    return switch (category?.toLowerCase()) {
      'hot' => UdoBadge(
        label: 'Hot',
        foreground: UdoTheme.accentHover,
        background: UdoTheme.accentSoft,
      ),
      'warm' => UdoBadge(
        label: 'Warm',
        foreground: UdoTheme.warning,
        background: UdoTheme.warningSurface,
      ),
      'weak' => UdoBadge(
        label: 'Weak',
        foreground: UdoTheme.muted,
        background: UdoTheme.canvas,
      ),
      _ => UdoBadge(
        label: 'Unrated',
        foreground: UdoTheme.muted,
        background: UdoTheme.canvas,
      ),
    };
  }
}

class LeadStatusBadge extends StatelessWidget {
  const LeadStatusBadge({super.key, required this.status});

  final String status;

  @override
  Widget build(BuildContext context) {
    final (label, fg, bg) = switch (status) {
      'new' => ('New', UdoTheme.ink, UdoTheme.canvas),
      'whatsapp_sent' => (
        'WhatsApp sent',
        UdoTheme.warning,
        UdoTheme.warningSurface,
      ),
      'model_selected' => (
        'Model selected',
        UdoTheme.warning,
        UdoTheme.warningSurface,
      ),
      'catalog_sent' => (
        'Catalog sent',
        UdoTheme.warning,
        UdoTheme.warningSurface,
      ),
      'test_drive_requested' => (
        'Drive requested',
        UdoTheme.warning,
        UdoTheme.warningSurface,
      ),
      'test_drive_scheduled' => (
        'Drive scheduled',
        UdoTheme.positive,
        UdoTheme.positiveSurface,
      ),
      'test_drive_completed' => (
        'Drive completed',
        UdoTheme.positive,
        UdoTheme.positiveSurface,
      ),
      'purchased' => ('Purchased', UdoTheme.positive, UdoTheme.positiveSurface),
      'test_drive_declined' => (
        'Drive declined',
        UdoTheme.muted,
        UdoTheme.canvas,
      ),
      'no_show' => ('No show', UdoTheme.accentHover, UdoTheme.accentSoft),
      'lost' => ('Lost', UdoTheme.accentHover, UdoTheme.accentSoft),
      _ => (status, UdoTheme.muted, UdoTheme.canvas),
    };

    return UdoBadge(label: label, foreground: fg, background: bg);
  }
}

class EmptyStateCard extends StatelessWidget {
  const EmptyStateCard({
    super.key,
    required this.icon,
    required this.title,
    required this.message,
  });

  final IconData icon;
  final String title;
  final String message;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(UdoTheme.space6),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(icon, size: 36, color: UdoTheme.muted),
            const SizedBox(height: UdoTheme.space3),
            Text(
              title,
              style: Theme.of(context).textTheme.titleMedium,
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: UdoTheme.space2),
            Text(
              context.tr(message),
              style: const TextStyle(color: UdoTheme.muted),
              textAlign: TextAlign.center,
            ),
          ],
        ),
      ),
    );
  }
}

class ErrorStateCard extends StatelessWidget {
  const ErrorStateCard({
    super.key,
    required this.message,
    required this.onRetry,
  });

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(UdoTheme.space5),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            UdoNotice(message, isError: true),
            const SizedBox(height: UdoTheme.space4),
            OutlinedButton.icon(
              onPressed: onRetry,
              icon: const Icon(Icons.refresh),
              label: Text(context.tr('Retry')),
            ),
          ],
        ),
      ),
    );
  }
}

class DetailRow extends StatelessWidget {
  const DetailRow({
    super.key,
    required this.label,
    required this.value,
    this.trailing,
  });

  final String label;
  final String value;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: UdoTheme.space2),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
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
                Text(value, style: const TextStyle(fontSize: 15)),
              ],
            ),
          ),
          ?trailing,
        ],
      ),
    );
  }
}
