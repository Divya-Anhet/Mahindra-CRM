import 'dart:async';

import 'package:cai_mahindra_udo/api/udo_api.dart';
import 'package:cai_mahindra_udo/main.dart';
import 'package:cai_mahindra_udo/screens/stand_map_screen.dart';
import 'package:cai_mahindra_udo/ui/udo_theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:qr_flutter/qr_flutter.dart';

class FakeUdoApi extends UdoApi {
  FakeUdoApi() : super('https://staff.example.test');

  String? revokedToken;
  int? revokedVisitId;
  int? endedVisitId;
  String? lastStandQuery;
  String? lastStandCategory;
  bool paginateStands = false;
  Future<StaffSession>? nextSignIn;
  LeadRecord? updatedLead;
  List<StaffNotification> notifications = const [];
  final readNotices = <int>{};

  @override
  Future<StaffSession> signIn(String mobile, String password) async {
    final response = nextSignIn;
    if (response != null) {
      nextSignIn = null;
      return response;
    }

    return StaffSession(
      token: 'test-token',
      name: 'Field Staff',
      mobile: mobile,
      role: 'salesperson',
    );
  }

  @override
  Future<void> signOut(String token) async {
    revokedToken = token;
  }

  @override
  Future<int> fetchUnreadNotificationCount(String token) async => notifications
      .where((item) => !item.isRead && !readNotices.contains(item.id))
      .length;

  @override
  Future<PaginatedResult<StaffNotification>> fetchNotifications(
    String token, {
    int page = 1,
  }) async => PaginatedResult(
    items: [
      for (final item in notifications)
        StaffNotification(
          id: item.id,
          leadId: item.leadId,
          type: item.type,
          subject: item.subject,
          createdAt: item.createdAt,
          isRead: item.isRead || readNotices.contains(item.id),
        ),
    ],
    currentPage: 1,
    lastPage: 1,
    total: notifications.length,
  );

  @override
  Future<void> readNotification(String token, int id) async {
    readNotices.add(id);
  }

  @override
  Future<PaginatedResult<AutoStand>> fetchStands(
    String token, {
    String? query,
    String? category,
    int page = 1,
  }) async {
    lastStandQuery = query;
    lastStandCategory = category;

    if (paginateStands && page == 2) {
      return const PaginatedResult<AutoStand>(
        items: [
          AutoStand(
            id: 2,
            name: 'Second-page auto stand',
            locality: 'Demo locality',
            autoCount: 3,
            active: true,
          ),
        ],
        currentPage: 2,
        lastPage: 2,
        total: 2,
      );
    }

    return PaginatedResult<AutoStand>(
      items: const [
        AutoStand(
          id: 1,
          name: 'Marathahalli Auto Stand',
          locality: 'Marathahalli',
          autoCount: 12,
          active: true,
          category: 'hot',
          notes: 'Near Outer Ring Road junction',
        ),
      ],
      currentPage: 1,
      lastPage: paginateStands ? 2 : 1,
      total: paginateStands ? 2 : 1,
    );
  }

  @override
  Future<VisitRecord> startOrGetVisit(
    String token,
    int standId, {
    String? notes,
    int? observedCount,
    double? latitude,
    double? longitude,
  }) async {
    return VisitRecord(
      id: 10,
      salespersonId: 4,
      standId: standId,
      standName: 'Marathahalli Auto Stand',
      standLocality: 'Marathahalli',
      startedAt: '2026-12-04T05:30:00+00:00',
      startedAtIst: '04 Dec 2026, 11:00 AM IST',
      durationSeconds: 120,
      durationMinutes: 2,
      leadsCount: 1,
      notes: notes,
    );
  }

  @override
  Future<PaginatedResult<VisitRecord>> fetchVisits(
    String token, {
    int page = 1,
  }) async {
    return const PaginatedResult<VisitRecord>(
      items: [
        VisitRecord(
          id: 10,
          salespersonId: 4,
          standId: 1,
          standName: 'Marathahalli Auto Stand',
          standLocality: 'Marathahalli',
          startedAt: '2026-12-04T05:30:00+00:00',
          startedAtIst: '04 Dec 2026, 11:00 AM IST',
          durationSeconds: 120,
          durationMinutes: 2,
          leadsCount: 1,
        ),
      ],
      currentPage: 1,
      lastPage: 1,
      total: 1,
    );
  }

  @override
  Future<VisitRecord> endVisit(
    String token,
    int visitId, {
    String? notes,
  }) async {
    endedVisitId = visitId;
    return const VisitRecord(
      id: 10,
      salespersonId: 4,
      standId: 1,
      standName: 'Marathahalli Auto Stand',
      standLocality: 'Marathahalli',
      startedAt: '2026-12-04T05:30:00+00:00',
      endedAt: '2026-12-04T06:00:00+00:00',
      startedAtIst: '04 Dec 2026, 11:00 AM IST',
      endedAtIst: '04 Dec 2026, 11:30 AM IST',
      durationSeconds: 1800,
      durationMinutes: 30,
      leadsCount: 1,
    );
  }

  @override
  Future<QrTokenIssue> issueVisitQr(String token, int visitId) async {
    return const QrTokenIssue(
      qrUrl: 'https://staff.example.test/p/q/sample-token-123',
      publicId: '01M8XW6KHMR72B1FXZY7RR0XZP',
      issuedAt: '2026-12-04T05:31:00+00:00',
      expiresAt: '2026-12-04T18:29:59+00:00',
      issuedAtIst: '04 Dec 2026, 11:01 AM IST',
      expiresAtIst: '04 Dec 2026, 11:59 PM IST',
    );
  }

  @override
  Future<int> revokeVisitQr(
    String token,
    int visitId, {
    String reason = 'manual_revoke',
  }) async {
    revokedVisitId = visitId;
    return 1;
  }

  @override
  Future<PaginatedResult<LeadRecord>> fetchLeads(
    String token, {
    int page = 1,
  }) async {
    return const PaginatedResult<LeadRecord>(
      items: [
        LeadRecord(
          id: 99,
          name: 'Ramesh Driver',
          waNumber: '+9198******10',
          language: 'en',
          source: 'qr',
          status: 'test_drive_scheduled',
          standId: 1,
          standName: 'Marathahalli Auto Stand',
          standLocality: 'Marathahalli',
          modelName: 'Mahindra UDO',
          messageStatus: 'sent',
          consentGrantedAtIst: '04 Dec 2026, 11:05 AM IST',
          testDrive: TestDriveInfo(
            id: 5,
            showroomName: 'Mahindra Motors - Marathahalli',
            date: '2026-12-05',
            timeSlot: '11:00 AM',
          ),
        ),
      ],
      currentPage: 1,
      lastPage: 1,
      total: 1,
    );
  }

  @override
  Future<LeadRecord> fetchLead(String token, int leadId) async {
    expect(token, 'test-token');
    expect(leadId, 99);
    return updatedLead ?? (await fetchLeads(token)).items.single;
  }
}

Future<void> _signInAsTestStaff(WidgetTester tester, FakeUdoApi api) async {
  await tester.pumpWidget(UdoApp(api: api));
  final fields = find.byType(TextFormField);
  await tester.enterText(fields.at(0), '9000000001');
  await tester.enterText(fields.at(1), 'test-password-only');
  await tester.tap(find.text('Sign in'));
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('shows pending configuration when no server URL is set', (
    tester,
  ) async {
    await tester.pumpWidget(const UdoApp(api: UdoApi('')));
    expect(find.text('Sign-in is pending configuration.'), findsOneWidget);
    expect(find.byType(TextFormField), findsNothing);
  });

  testWidgets('validates credentials and signs staff in and out', (
    tester,
  ) async {
    final api = FakeUdoApi();
    await tester.pumpWidget(UdoApp(api: api));
    expect(
      tester.widget<Text>(find.text('Sign-in')).style?.color,
      UdoTheme.ink,
    );
    expect(
      find.text('Sign in with your mobile number and password.'),
      findsOneWidget,
    );
    expect(find.text('SALESPERSON WORKSPACE'), findsNothing);

    await tester.tap(find.text('Sign in'));
    await tester.pumpAndSettle();
    expect(
      find.text(
        'Enter a 10-digit Indian mobile number or include the country code.',
      ),
      findsOneWidget,
    );

    final fields = find.byType(TextFormField);
    await tester.enterText(fields.at(0), '9000000001');
    await tester.enterText(fields.at(1), 'test-password-only');
    await tester.ensureVisible(find.text('Sign in'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Sign in'));
    await tester.pumpAndSettle();

    expect(find.text("Today's stands"), findsOneWidget);
    await tester.tap(find.text('Profile'));
    await tester.pumpAndSettle();

    expect(find.text('Field Staff'), findsOneWidget);
    expect(find.text('+919000000001'), findsOneWidget);
    expect(find.text('Salesperson'), findsOneWidget);

    await tester.tap(find.text('Sign out'));
    await tester.pumpAndSettle();
    expect(api.revokedToken, 'test-token');
    expect(find.text('Sign-in'), findsOneWidget);
  });

  testWidgets('rejects an admin session returned by an older server', (
    tester,
  ) async {
    final api = FakeUdoApi();
    api.nextSignIn = Future.value(
      const StaffSession(
        token: 'legacy-test-token',
        name: 'Admin Fixture',
        role: 'admin',
        mobile: '+919000000002',
      ),
    );
    await _signInAsTestStaff(tester, api);
    expect(find.text('Sign-in'), findsOneWidget);
    expect(find.text('Invalid mobile number or password.'), findsOneWidget);
    expect(find.text('My leads'), findsNothing);
  });

  testWidgets('shows the credential error for a forbidden sign-in', (
    tester,
  ) async {
    final api = FakeUdoApi();
    final response = Completer<StaffSession>();
    api.nextSignIn = response.future;
    await tester.pumpWidget(UdoApp(api: api));
    final fields = find.byType(TextFormField);
    await tester.enterText(fields.at(0), '9000000001');
    await tester.enterText(fields.at(1), 'test-password-only');
    await tester.tap(find.text('Sign in'));
    await tester.pump();
    response.completeError(
      const UdoApiException('This account cannot access this action.', 403),
    );
    await tester.pumpAndSettle();

    expect(find.text('Invalid mobile number or password.'), findsOneWidget);
    expect(find.text('This account cannot access this action.'), findsNothing);
  });

  testWidgets('checks in to a stand and displays visit QR code', (
    tester,
  ) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);

    expect(find.text('Marathahalli Auto Stand'), findsWidgets);
    await tester.tap(find.text('Marathahalli Auto Stand').first);
    await tester.pumpAndSettle();

    expect(find.text('12 autos'), findsOneWidget);
    await tester.ensureVisible(find.text('Check in & Show QR'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Check in & Show QR'));
    await tester.pumpAndSettle();

    expect(find.byType(QrImageView), findsOneWidget);
    expect(find.text('01M8XW6KHMR72B1FXZY7RR0XZP'), findsOneWidget);
    expect(find.text('04 Dec 2026, 11:01 AM IST'), findsOneWidget);
  });

  testWidgets('opens a stand on the next page and resets paging on search', (
    tester,
  ) async {
    final api = FakeUdoApi()..paginateStands = true;
    await _signInAsTestStaff(tester, api);
    final next = find.byTooltip('Next stands page');
    await tester.ensureVisible(next);
    await tester.tap(next);
    await tester.pumpAndSettle();
    expect(find.text('Page 2 of 2'), findsOneWidget);
    expect(find.text('Second-page auto stand'), findsOneWidget);

    await tester.tap(find.text('Second-page auto stand'));
    await tester.pumpAndSettle();
    expect(find.text('Check in & Show QR'), findsOneWidget);
    await tester.pageBack();
    await tester.pumpAndSettle();
    final search = find.byType(TextField);
    await tester.ensureVisible(search);
    await tester.enterText(search, 'Marathahalli');
    await tester.tap(find.text('Go'));
    await tester.pumpAndSettle();
    expect(api.lastStandQuery, 'Marathahalli');
    expect(find.text('Page 1 of 2'), findsOneWidget);
  });

  testWidgets('offers the mapped stand list while map tiles are unconfigured', (
    tester,
  ) async {
    const mapped = AutoStand(
      id: 1,
      name: 'Mapped stand',
      locality: 'Demo locality',
      autoCount: 12,
      active: true,
      category: 'hot',
      lat: 11.01,
      lng: 76.97,
    );
    const unmapped = AutoStand(
      id: 2,
      name: 'Unmapped stand',
      locality: 'Demo locality',
      autoCount: 3,
      active: true,
    );
    AutoStand? selected;
    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => TextButton(
            child: const Text('Open map'),
            onPressed: () async {
              selected = await Navigator.of(context).push<AutoStand>(
                MaterialPageRoute<AutoStand>(
                  builder: (_) => const StandMapScreen(
                    stands: [mapped, unmapped],
                    tileUrl: '',
                  ),
                ),
              );
            },
          ),
        ),
      ),
    );
    await tester.tap(find.text('Open map'));
    await tester.pumpAndSettle();
    expect(find.text('Map provider setup pending.'), findsOneWidget);
    expect(find.text('Unmapped stand'), findsNothing);
    await tester.tap(find.text('Mapped stand'));
    await tester.pumpAndSettle();
    expect(selected, same(mapped));
  });

  testWidgets('views leads list, lead detail, and visit history', (
    tester,
  ) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);

    await tester.tap(find.text('Visits'));
    await tester.pumpAndSettle();
    expect(find.text('Open visit'), findsOneWidget);
    await tester.tap(find.text('End visit'));
    await tester.pumpAndSettle();
    expect(api.endedVisitId, 10);

    await tester.tap(find.text('My leads'));
    await tester.pumpAndSettle();
    expect(find.text('Ramesh Driver'), findsOneWidget);
    expect(find.text('Drive scheduled'), findsOneWidget);

    await tester.tap(find.text('Ramesh Driver'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Test drive booking'));
    await tester.pumpAndSettle();
    expect(find.text('Test drive booking'), findsOneWidget);
    expect(find.text('Mahindra Motors - Marathahalli'), findsOneWidget);
  });

  testWidgets(
    'refreshes WhatsApp delivery and consent while lead detail is open',
    (tester) async {
      final api = FakeUdoApi();
      await _signInAsTestStaff(tester, api);
      await tester.tap(find.text('My leads'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Ramesh Driver'));
      await tester.pumpAndSettle();
      expect(find.byTooltip('Copy number'), findsNothing);
      await tester.ensureVisible(find.text('WhatsApp automation'));
      expect(find.text('Sent'), findsOneWidget);

      api.updatedLead = LeadRecord.fromJson({
        'id': 99,
        'name': 'Ramesh Driver',
        'wa_number': '+9198******10',
        'status': 'lost',
        'message_purpose': 'test_drive_confirmation',
        'message_status': 'delivered',
        'consent_withdrawn_at_ist': '06 Dec 2026, 6:00 PM IST',
        'test_drive': {
          'id': 5,
          'date': '2026-12-05',
          'time_slot': '11:00 AM',
          'confirmation_status': 'read',
        },
      });

      await tester.pump(const Duration(seconds: 15));
      await tester.pumpAndSettle();
      expect(find.text('Test-drive confirmation'), findsOneWidget);
      expect(find.text('Delivered'), findsOneWidget);
      expect(find.text('Opted out (IST)'), findsOneWidget);
      expect(
        find.text('Contact is unavailable because consent was withdrawn.'),
        findsOneWidget,
      );
      for (final action in ['Call', 'Open WhatsApp']) {
        expect(
          tester
              .widget<OutlinedButton>(
                find.widgetWithText(OutlinedButton, action),
              )
              .onPressed,
          isNull,
        );
      }
      await tester.ensureVisible(find.text('WhatsApp confirmation'));
      expect(find.text('Read'), findsOneWidget);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );

  testWidgets('disables contact with lost leads without a withdrawal date', (
    tester,
  ) async {
    final api = FakeUdoApi();
    api.updatedLead = LeadRecord.fromJson({
      'id': 99,
      'name': 'Ramesh Driver',
      'wa_number': '+919000000010',
      'status': 'lost',
    });
    await _signInAsTestStaff(tester, api);
    await tester.tap(find.text('My leads'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Ramesh Driver'));
    await tester.pumpAndSettle();
    await tester.pump(const Duration(seconds: 15));
    await tester.pumpAndSettle();

    expect(find.byTooltip('Copy number'), findsNothing);
    expect(
      find.text('Contact is unavailable because this lead is closed.'),
      findsOneWidget,
    );
    for (final action in ['Call', 'Open WhatsApp']) {
      expect(
        tester
            .widget<OutlinedButton>(find.widgetWithText(OutlinedButton, action))
            .onPressed,
        isNull,
      );
    }
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('shows unread alerts and opens the related lead', (tester) async {
    final api = FakeUdoApi()
      ..notifications = const [
        StaffNotification(
          id: 2,
          leadId: 99,
          type: 'test_drive_scheduled',
          subject: 'Test drive booked',
          createdAt: null,
          isRead: false,
        ),
        StaffNotification(
          id: 1,
          leadId: 99,
          type: 'lead_created',
          subject: 'New lead',
          createdAt: null,
          isRead: false,
        ),
      ];
    await _signInAsTestStaff(tester, api);

    final badge = find.descendant(
      of: find.byTooltip('Notifications'),
      matching: find.byType(Badge),
    );
    expect(tester.widget<Badge>(badge).isLabelVisible, isTrue);
    expect(
      find.descendant(of: badge, matching: find.text('2')),
      findsOneWidget,
    );

    await tester.tap(find.byTooltip('Notifications'));
    await tester.pumpAndSettle();
    expect(find.text('New lead'), findsOneWidget);
    await tester.tap(find.text('Test drive booked'));
    await tester.pumpAndSettle();

    expect(api.readNotices, {2});
    expect(find.text('Test drive booking'), findsOneWidget);

    await tester.pageBack();
    await tester.pumpAndSettle();
    await tester.pageBack();
    await tester.pumpAndSettle();
    expect(
      find.descendant(of: badge, matching: find.text('1')),
      findsOneWidget,
    );
  });

  testWidgets('shows busy and network failure states, then allows retry', (
    tester,
  ) async {
    final response = Completer<StaffSession>();
    final api = FakeUdoApi()..nextSignIn = response.future;
    await tester.pumpWidget(UdoApp(api: api));

    final fields = find.byType(TextFormField);
    await tester.enterText(fields.at(0), '+919000000001');
    await tester.enterText(fields.at(1), 'test-password-only');
    await tester.tap(find.byTooltip('Show password'));
    await tester.pumpAndSettle();
    expect(find.byTooltip('Hide password'), findsOneWidget);

    await tester.tap(find.text('Sign in'));
    await tester.pump();
    expect(find.text('Signing in…'), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
    final busyButton = find.ancestor(
      of: find.text('Signing in…'),
      matching: find.byWidgetPredicate((widget) => widget is FilledButton),
    );
    expect(tester.widget<FilledButton>(busyButton).onPressed, isNull);

    response.completeError(
      const UdoApiException('Could not connect to the staff API.'),
    );
    await tester.pumpAndSettle();
    expect(find.text('Could not connect to the staff API.'), findsOneWidget);
    await tester.ensureVisible(find.text('Sign in'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Sign in'));
    await tester.pumpAndSettle();
    expect(find.text("Today's stands"), findsOneWidget);
  });

  testWidgets('keeps sign-in reachable on a narrow screen with larger text', (
    tester,
  ) async {
    tester.view
      ..devicePixelRatio = 1
      ..physicalSize = const Size(320, 640);
    tester.platformDispatcher.textScaleFactorTestValue = 1.6;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);

    await tester.pumpWidget(UdoApp(api: FakeUdoApi()));
    await tester.ensureVisible(find.text('Sign in'));
    await tester.pumpAndSettle();
    expect(find.text('Sign in').hitTestable(), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  test('normalizes 10-digit Indian mobile inputs and rejects invalid ones', () {
    expect(UdoApi.normalizeStaffMobile('9876543210'), '+919876543210');
    expect(UdoApi.normalizeStaffMobile('098765 43210'), '+919876543210');
    expect(UdoApi.normalizeStaffMobile('91-98765-43210'), '+919876543210');
    expect(UdoApi.normalizeStaffMobile('+447911123456'), '+447911123456');
    expect(UdoApi.normalizeStaffMobile('1234567890'), isNull);
    expect(UdoApi.normalizeStaffMobile(''), isNull);
  });
}
