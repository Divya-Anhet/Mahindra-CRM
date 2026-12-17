import 'dart:async';

import 'package:cai_mahindra_udo/api/udo_api.dart';
import 'package:cai_mahindra_udo/main.dart';
import 'package:cai_mahindra_udo/screens/lead_detail_screen.dart';
import 'package:cai_mahindra_udo/screens/manual_lead_screen.dart';
import 'package:cai_mahindra_udo/screens/stand_map_screen.dart';
import 'package:cai_mahindra_udo/ui/udo_theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:qr_flutter/qr_flutter.dart';

class FakeUdoApi extends UdoApi {
  FakeUdoApi() : super('https://staff.example.test');

  String? revokedToken;
  int? revokedVisitId;
  int? issuedVisitId;
  int? visitStandFilter;
  int? leadStandFilter;
  bool visitHasEnded = false;
  int? checkedInStandId;
  Future<StaffSession>? nextSignIn;
  UdoApiException? restoreError;
  final restoredTokens = <String>[];
  LeadRecord? updatedLead;
  List<StaffNotification> notifications = const [];
  final readNotices = <int>{};
  bool duplicatePlateResult = false;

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
  Future<StaffSession> restoreSession(String token) async {
    restoredTokens.add(token);
    if (restoreError case final error?) throw error;
    return StaffSession(
      token: token,
      name: 'Field Staff',
      mobile: '+919000000001',
      role: 'salesperson',
    );
  }

  @override
  Future<SalespersonDashboard> fetchDashboard(
    String token, {
    int? standId,
  }) async => SalespersonDashboard.fromJson({
    'stand_id': standId,
    'stands': [
      {'id': 1, 'name': 'Marathahalli Auto Stand', 'locality': 'Marathahalli'},
      {'id': 2, 'name': 'Central Auto Stand', 'locality': 'Central'},
    ],
  });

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
  Future<bool> checkDuplicateRegistrationNumber(
    String token,
    String registrationNumber, {
    int? ignoreLeadId,
  }) async => duplicatePlateResult;

  @override
  Future<void> readNotification(String token, int id) async {
    readNotices.add(id);
  }

  @override
  Future<AutoStand> fetchStand(String token, int standId) async => AutoStand(
    id: standId,
    name: 'Marathahalli Auto Stand',
    locality: 'Marathahalli',
    autoCount: 12,
    active: true,
    category: 'hot',
  );

  @override
  Future<VisitRecord> startOrGetVisit(
    String token,
    int standId, {
    String? notes,
    int? observedCount,
    double? latitude,
    double? longitude,
  }) async {
    checkedInStandId = standId;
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
    int? standId,
  }) async {
    visitStandFilter = standId;
    if (standId != null && standId != 1) {
      return const PaginatedResult<VisitRecord>(
        items: [],
        currentPage: 1,
        lastPage: 1,
        total: 0,
      );
    }
    return PaginatedResult<VisitRecord>(
      items: [
        VisitRecord(
          id: 10,
          salespersonId: 4,
          standId: 1,
          standName: 'Marathahalli Auto Stand',
          standLocality: 'Marathahalli',
          startedAt: '2026-12-04T05:30:00+00:00',
          startedAtIst: '04 Dec 2026, 11:00 AM IST',
          endedAt: visitHasEnded ? '2026-12-04T06:00:00+00:00' : null,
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

  bool issuedGeneralQr = false;
  Map<String, dynamic>? submittedLead;
  Map<String, dynamic>? submittedTask;

  @override
  Future<LeadRecord> saveManualLead(
    String token,
    Map<String, dynamic> input, {
    int? leadId,
  }) async {
    submittedLead = input;
    return LeadRecord(
      id: leadId ?? 100,
      name: input['name'] as String,
      waNumber: input['wa_number'] as String,
      language: 'en',
      source: 'manual',
      status: 'new',
    );
  }

  @override
  Future<PaginatedResult<FollowUpTask>> fetchTasks(
    String token, {
    required String status,
    required int page,
  }) async {
    return const PaginatedResult(
      items: [
        FollowUpTask(
          id: 10,
          subject: 'Call demo driver',
          status: 'pending',
          escalated: false,
          canEscalate: true,
        ),
      ],
      currentPage: 1,
      lastPage: 1,
      total: 1,
    );
  }

  @override
  Future<void> updateTask(
    String token,
    int id,
    Map<String, dynamic> input,
  ) async {
    submittedTask = input;
  }

  @override
  Future<QrTokenIssue> issueGeneralQr(String token) async {
    issuedGeneralQr = true;
    return const QrTokenIssue(
      qrUrl: 'https://staff.example.test/p/q/general-sample',
      publicId: '01M8XW6KHMR72B1FXZY7RR0XZQ',
      issuedAt: '2026-12-04T05:31:00+00:00',
      expiresAt: '2026-12-04T18:29:59+00:00',
    );
  }

  @override
  Future<QrTokenIssue> issueVisitQr(String token, int visitId) async {
    issuedVisitId = visitId;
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

  String? lastDashboardFilter;

  @override
  Future<PaginatedResult<LeadRecord>> fetchLeads(
    String token, {
    int page = 1,
    int? standId,
    String? classification,
    String? dashboardFilter,
  }) async {
    leadStandFilter = standId;
    lastDashboardFilter = dashboardFilter;
    if (standId != null && standId != 1) {
      return const PaginatedResult<LeadRecord>(
        items: [],
        currentPage: 1,
        lastPage: 1,
        total: 0,
      );
    }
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
  await tester.pumpAndSettle();
  final fields = find.byType(TextFormField);
  await tester.enterText(fields.at(0), '9000000001');
  await tester.enterText(fields.at(1), 'test-password-only');
  await tester.tap(find.text('Sign in'));
  await tester.pumpAndSettle();
}

void main() {
  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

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
    await tester.pumpAndSettle();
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

    expect(find.text('Dashboard'), findsOneWidget);
    await tester.tap(find.byTooltip('Profile'));
    await tester.pumpAndSettle();

    expect(find.text('Field Staff'), findsOneWidget);
    expect(find.text('+919000000001'), findsOneWidget);
    expect(find.text('Salesperson'), findsOneWidget);

    await tester.tap(find.text('Sign out'));
    await tester.pumpAndSettle();
    expect(api.revokedToken, 'test-token');
    expect(find.text('Sign-in'), findsOneWidget);
  });

  testWidgets(
    'restores an encrypted sign-in after restart and clears it on sign-out',
    (tester) async {
      final api = FakeUdoApi();
      await _signInAsTestStaff(tester, api);
      const storage = FlutterSecureStorage();
      expect((await storage.readAll()).values, ['test-token']);

      await tester.pumpWidget(const SizedBox.shrink());
      await tester.pumpWidget(UdoApp(api: api));
      await tester.pumpAndSettle();
      expect(api.restoredTokens, ['test-token']);
      expect(find.text('Dashboard'), findsOneWidget);
      expect(find.byType(TextFormField), findsNothing);

      await tester.tap(find.byTooltip('Profile'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Sign out'));
      await tester.pumpAndSettle();
      expect(api.revokedToken, 'test-token');
      expect(await storage.readAll(), isEmpty);

      await tester.pumpWidget(const SizedBox.shrink());
      await tester.pumpWidget(UdoApp(api: api));
      await tester.pumpAndSettle();
      expect(find.text('Sign-in'), findsOneWidget);
      expect(api.restoredTokens, ['test-token']);
    },
  );

  testWidgets(
    'keeps the saved sign-in on network errors and clears revoked tokens',
    (tester) async {
      final api = FakeUdoApi();
      await _signInAsTestStaff(tester, api);
      await tester.pumpWidget(const SizedBox.shrink());
      api.restoreError = const UdoApiException('Connection unavailable.');
      await tester.pumpWidget(UdoApp(api: api));
      await tester.pumpAndSettle();
      expect(find.text('Connection unavailable.'), findsOneWidget);
      const storage = FlutterSecureStorage();
      expect((await storage.readAll()).values, ['test-token']);

      api.restoreError = const UdoApiException('Please sign in again.', 401);
      await tester.tap(find.text('Retry'));
      await tester.pumpAndSettle();
      expect(find.text('Sign-in'), findsOneWidget);
      expect(await storage.readAll(), isEmpty);
    },
  );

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
    await tester.pumpAndSettle();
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

  testWidgets(
    'issues a general QR from the same dashboard button without starting a visit',
    (tester) async {
      final api = FakeUdoApi();
      await _signInAsTestStaff(tester, api);

      final dashboard = find.byType(ListView).first;
      final button = find.text('Show QR Code');
      await tester.drag(dashboard, const Offset(0, -450));
      await tester.pumpAndSettle();
      await tester.ensureVisible(button);
      await tester.tap(button);
      await tester.pumpAndSettle();

      expect(api.issuedGeneralQr, isTrue);
      expect(api.checkedInStandId, isNull);
      expect(api.issuedVisitId, isNull);
      expect(find.text('General QR Code'), findsOneWidget);
      expect(find.byType(QrImageView), findsOneWidget);
    },
  );

  testWidgets('captures a phone lead from the dashboard', (tester) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);

    await tester.drag(find.byType(ListView).first, const Offset(0, -480));
    await tester.pumpAndSettle();
    final manual = find.text('Add manual lead').last;
    await tester.ensureVisible(manual);
    await tester.tap(manual);
    await tester.pumpAndSettle();

    final fields = find.byType(TextFormField);
    await tester.enterText(fields.at(0), 'Demo Manual');
    await tester.enterText(fields.at(1), '9876543210');
    FocusManager.instance.primaryFocus?.unfocus();
    await tester.pumpAndSettle();
    final save = find.widgetWithText(FilledButton, 'Save lead');
    await tester.scrollUntilVisible(
      save,
      300,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.tap(save);
    await tester.pumpAndSettle();

    expect(api.submittedLead?['name'], 'Demo Manual');
    expect(api.submittedLead?['wa_number'], '9876543210');
    expect(api.submittedLead?['consent'], isNull);
    expect(find.text('My leads'), findsWidgets);
  });

  testWidgets(
    'spaces manual lead inputs and reveals validation on a narrow screen',
    (tester) async {
      tester.view
        ..devicePixelRatio = 1
        ..physicalSize = const Size(320, 640);
      tester.platformDispatcher.textScaleFactorTestValue = 1.6;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);

      final api = FakeUdoApi();
      await tester.pumpWidget(
        MaterialApp(
          theme: UdoTheme.light(),
          home: ManualLeadScreen(
            api: api,
            token: 'test-token',
            stands: const [],
          ),
        ),
      );

      for (final heading in [
        'Driver details',
        'Location',
        'Existing vehicle',
        'Purchase preferences',
      ]) {
        expect(find.text(heading), findsOneWidget);
      }
      final fields = find.byType(TextFormField);
      expect(
        tester.getTopLeft(fields.at(1)).dy -
            tester.getBottomLeft(fields.at(0)).dy,
        greaterThanOrEqualTo(UdoTheme.space3),
      );

      final save = find.widgetWithText(FilledButton, 'Save lead');
      await tester.ensureVisible(save);
      await tester.pumpAndSettle();
      expect(save.hitTestable(), findsOneWidget);
      await tester.tap(save);
      await tester.pumpAndSettle();

      expect(find.text('Enter the driver name.').hitTestable(), findsOneWidget);
      expect(api.submittedLead, isNull);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets('requires remarks before saving a pending task', (tester) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);
    await tester.drag(find.byType(ListView).first, const Offset(0, -480));
    await tester.pumpAndSettle();
    final tasks = find.text('Tasks');
    await tester.ensureVisible(tasks);
    await tester.tap(tasks);
    await tester.pumpAndSettle();

    await tester.tap(find.text('Call demo driver'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Save'));
    await tester.pumpAndSettle();
    expect(find.text('Enter remarks for this task.'), findsOneWidget);
    await tester.enterText(
      find.byType(TextFormField),
      'Call again this evening.',
    );
    await tester.tap(find.widgetWithText(FilledButton, 'Save'));
    await tester.pumpAndSettle();

    expect(api.submittedTask?['status'], 'pending');
    expect(api.submittedTask?['remarks'], 'Call again this evening.');
  });

  testWidgets('selects a dashboard stand and shows the visit QR', (
    tester,
  ) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);
    expect(find.text('Stands'), findsNothing);

    await tester.tap(find.text('All Auto Stands'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Marathahalli Auto Stand').last);
    await tester.pumpAndSettle();

    await tester.tap(find.text('View stand details'));
    await tester.pumpAndSettle();
    expect(find.text('12 autos'), findsOneWidget);
    await tester.pageBack();
    await tester.pumpAndSettle();

    final dashboard = find.byType(ListView).first;
    final showQr = find.text('Show QR Code');
    await tester.drag(dashboard, const Offset(0, -450));
    await tester.pumpAndSettle();
    await tester.ensureVisible(showQr);
    await tester.tap(showQr);
    await tester.pumpAndSettle();

    expect(api.checkedInStandId, 1);
    expect(find.byType(QrImageView), findsOneWidget);
    expect(find.text('01M8XW6KHMR72B1FXZY7RR0XZP'), findsOneWidget);
    expect(find.text('04 Dec 2026, 11:01 AM IST'), findsOneWidget);
  });

  testWidgets('filters visits with a dropdown and opens QR from a visit row', (
    tester,
  ) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);
    await tester.tap(find.text('Visits'));
    await tester.pumpAndSettle();
    expect(find.text('Open visit'), findsNothing);
    expect(find.text('End visit'), findsNothing);
    expect(find.byType(TextField), findsNothing);

    await tester.tap(find.byType(DropdownButtonFormField<int?>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Central Auto Stand').last);
    await tester.pumpAndSettle();
    expect(api.visitStandFilter, 2);
    expect(find.text('No matching visits'), findsOneWidget);

    await tester.tap(find.byType(DropdownButtonFormField<int?>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Marathahalli Auto Stand').last);
    await tester.pumpAndSettle();
    expect(api.visitStandFilter, 1);

    final visit = find.widgetWithText(ListTile, 'Marathahalli Auto Stand');
    await tester.tap(visit);
    await tester.pumpAndSettle();
    expect(find.byType(QrImageView), findsOneWidget);
    expect(api.issuedVisitId, 10);
    expect(api.checkedInStandId, 1);

    await tester.pageBack();
    api.checkedInStandId = null;
    api.visitHasEnded = true;
    await tester.pumpAndSettle();
    final visitsTab = find.descendant(
      of: find.byType(NavigationBar),
      matching: find.text('Visits'),
    );
    await tester.tap(visitsTab);
    await tester.pumpAndSettle();
    await tester.tap(visit);
    await tester.pumpAndSettle();
    expect(api.checkedInStandId, 1);
    expect(find.byType(QrImageView), findsOneWidget);
  });

  testWidgets('uses dashboard stand for its My Leads shortcut only', (
    tester,
  ) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);

    await tester.tap(find.text('All Auto Stands'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Central Auto Stand').last);
    await tester.pumpAndSettle();
    await tester.drag(find.byType(ListView).first, const Offset(0, -450));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('My Leads'));
    await tester.tap(find.text('My Leads'));
    await tester.pumpAndSettle();
    expect(api.leadStandFilter, 2);
    expect(find.text('No matching leads'), findsOneWidget);

    final leadsTab = find.descendant(
      of: find.byType(NavigationBar),
      matching: find.text('My leads'),
    );
    await tester.tap(leadsTab);
    await tester.pumpAndSettle();
    expect(api.leadStandFilter, isNull);
    expect(find.text('Ramesh Driver'), findsOneWidget);

    await tester.tap(find.byType(DropdownButtonFormField<int?>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Marathahalli Auto Stand').last);
    await tester.pumpAndSettle();
    expect(api.leadStandFilter, 1);
    expect(find.text('Ramesh Driver'), findsOneWidget);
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

  testWidgets('views the leads list and lead detail', (tester) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);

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

  testWidgets('shows the lead source and recorded coordinates', (tester) async {
    final lead = LeadRecord.fromJson({
      'id': 99,
      'name': 'Synthetic Driver',
      'source': 'whatsapp',
      'latitude': '11.012345',
      'longitude': 76.123456,
    });
    final api = FakeUdoApi()..updatedLead = lead;
    await tester.pumpWidget(
      MaterialApp(
        home: LeadDetailScreen(
          lead: lead,
          api: api,
          token: 'test-token',
          pollInterval: null,
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('WhatsApp chatbot'), findsOneWidget);
    expect(find.text('Stand QR'), findsNothing);
    await tester.ensureVisible(find.text('Coordinates'));
    expect(find.text('GPS location recorded'), findsOneWidget);
    expect(find.text('11.012345, 76.123456'), findsOneWidget);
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

  testWidgets('opens the dialer and WhatsApp for a consented lead', (
    tester,
  ) async {
    final urls = <String>[];
    const channel = MethodChannel('plugins.flutter.io/url_launcher');
    final messenger =
        TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    messenger.setMockMethodCallHandler(channel, (call) async {
      expect(call.method, 'launch');
      urls.add(call.arguments['url'] as String);
      return true;
    });
    addTearDown(() => messenger.setMockMethodCallHandler(channel, null));

    final lead = LeadRecord.fromJson({
      'id': 99,
      'name': 'Contactable driver',
      'source': 'qr',
      'wa_number': '+919000000010',
      'consent_granted_at_ist': '06 Dec 2026, 5:00 PM IST',
    });
    final api = FakeUdoApi()..updatedLead = lead;
    await tester.pumpWidget(
      MaterialApp(
        home: LeadDetailScreen(
          lead: lead,
          api: api,
          token: 'test-token',
          pollInterval: null,
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('+919000000010'), findsOneWidget);
    await tester.ensureVisible(find.text('Call'));
    await tester.tap(find.text('Call'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Open WhatsApp'));
    await tester.tap(find.text('Open WhatsApp'));
    await tester.pumpAndSettle();
    expect(urls, ['tel:+919000000010', 'https://wa.me/919000000010']);

    api.updatedLead = LeadRecord.fromJson({
      'id': 99,
      'name': 'Phone follow-up driver',
      'source': 'manual',
      'wa_number': '+919000000010',
    });
    await tester.tap(find.byTooltip('Refresh lead'));
    await tester.pumpAndSettle();
    expect(find.text('Open WhatsApp'), findsNothing);
    expect(
      tester
          .widget<OutlinedButton>(find.widgetWithText(OutlinedButton, 'Call'))
          .onPressed,
      isNotNull,
    );
  });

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
    await tester.pumpAndSettle();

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
    expect(find.text('Dashboard'), findsOneWidget);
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
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Sign in'));
    await tester.pumpAndSettle();
    expect(find.text('Sign in').hitTestable(), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('spaces quick actions and stacks them with larger text', (
    tester,
  ) async {
    tester.view
      ..devicePixelRatio = 1
      ..physicalSize = const Size(393, 852);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);

    await _signInAsTestStaff(tester, FakeUdoApi());
    await tester.scrollUntilVisible(
      find.text('Quick Actions'),
      240,
      scrollable: find.byType(Scrollable).first,
    );
    final qr = find.widgetWithText(FilledButton, 'Show QR Code');
    final leads = find.widgetWithText(OutlinedButton, 'My Leads');
    final manual = find.widgetWithText(OutlinedButton, 'Add manual lead');
    final tasks = find.widgetWithText(OutlinedButton, 'Tasks');
    final qrRect = tester.getRect(qr);
    final leadsRect = tester.getRect(leads);
    final manualRect = tester.getRect(manual);
    expect(qrRect.top, closeTo(leadsRect.top, 0.5));
    expect(leadsRect.left - qrRect.right, closeTo(UdoTheme.space3, 0.5));
    expect(manualRect.top - qrRect.bottom, closeTo(UdoTheme.space3, 0.5));
    expect(qrRect.height, greaterThanOrEqualTo(UdoTheme.targetSize));
    expect(tester.getRect(tasks).top, closeTo(manualRect.top, 0.5));

    tester.view.physicalSize = const Size(360, 740);
    tester.platformDispatcher.textScaleFactorTestValue = 1.3;
    await tester.pumpAndSettle();
    final dashboardScroll = find.byType(Scrollable).first;
    tester.state<ScrollableState>(dashboardScroll).position.jumpTo(0);
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(
      find.text('Quick Actions'),
      240,
      scrollable: dashboardScroll,
    );

    for (final (above, below) in [
      (qr, leads),
      (leads, manual),
      (manual, tasks),
    ]) {
      expect(
        tester.getRect(above).left,
        closeTo(tester.getRect(below).left, 0.5),
      );
      expect(
        tester.getRect(below).top - tester.getRect(above).bottom,
        closeTo(UdoTheme.space3, 0.5),
      );
    }
    expect(tester.takeException(), isNull);
  });

  testWidgets('keeps the updated tabs usable on a narrow screen', (
    tester,
  ) async {
    tester.view
      ..devicePixelRatio = 1
      ..physicalSize = const Size(360, 740);
    tester.platformDispatcher.textScaleFactorTestValue = 1.3;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);

    await _signInAsTestStaff(tester, FakeUdoApi());
    final navigation = tester.widget<NavigationBar>(find.byType(NavigationBar));
    expect(
      navigation.destinations.map(
        (item) => (item as NavigationDestination).label,
      ),
      ['Dashboard', 'Visits', 'My leads'],
    );
    for (final (tab, label) in [
      ('Visits', 'Marathahalli Auto Stand'),
      ('My leads', 'Ramesh Driver'),
    ]) {
      final destination = find.descendant(
        of: find.byType(NavigationBar),
        matching: find.text(tab),
      );
      await tester.tap(destination);
      await tester.pumpAndSettle();
      expect(find.text(label).hitTestable(), findsOneWidget);
      expect(tester.takeException(), isNull);
    }

    final profile = find.descendant(
      of: find.byType(AppBar),
      matching: find.byTooltip('Profile'),
    );
    expect(
      tester.getCenter(profile).dx,
      greaterThan(tester.getCenter(find.byTooltip('Notifications')).dx),
    );
    await tester.tap(profile);
    await tester.pumpAndSettle();
    expect(find.text('Mobile number').hitTestable(), findsOneWidget);
    await tester.pageBack();
    await tester.pumpAndSettle();
    expect(find.text('Ramesh Driver').hitTestable(), findsOneWidget);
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

  testWidgets(
    'supports configured vehicle brand dropdown and preserves historical unlisted brands',
    (tester) async {
      final api = FakeUdoApi();
      final legacyLead = LeadRecord.fromJson({
        'id': 44,
        'name': 'Historical Driver',
        'wa_number': '+919876543299',
        'source': 'manual',
        'status': 'new',
        'driver_vehicle_details': {'brand': 'Legacy Unlisted Brand'},
      });

      await tester.pumpWidget(
        MaterialApp(
          theme: UdoTheme.light(),
          home: ManualLeadScreen(
            api: api,
            token: 'test-token',
            stands: const [
              DashboardStandOption(
                id: 1,
                name: 'Marathahalli Auto Stand',
                locality: 'Marathahalli',
              ),
            ],
            vehicleBrands: const ['Bajaj', 'Piaggio'],
            lead: legacyLead,
          ),
        ),
      );

      expect(find.text('Other (specify)'), findsOneWidget);
      expect(find.text('Legacy Unlisted Brand'), findsOneWidget);

      await tester.ensureVisible(find.text('Save lead'));
      await tester.tap(find.text('Save lead'));
      await tester.pumpAndSettle();

      expect(
        (api.submittedLead?['driver_vehicle_details']
            as Map<String, dynamic>?)?['brand'],
        'Legacy Unlisted Brand',
      );
    },
  );

  testWidgets(
    'shows non-blocking duplicate registration plate notice and allows saving',
    (tester) async {
      final api = FakeUdoApi()..duplicatePlateResult = true;

      await tester.pumpWidget(
        MaterialApp(
          theme: UdoTheme.light(),
          home: ManualLeadScreen(
            api: api,
            token: 'test-token',
            stands: const [
              DashboardStandOption(
                id: 1,
                name: 'Marathahalli Auto Stand',
                locality: 'Marathahalli',
              ),
            ],
          ),
        ),
      );

      await tester.enterText(
        find.widgetWithText(TextFormField, 'Driver name'),
        'Second Driver',
      );
      await tester.enterText(
        find.widgetWithText(TextFormField, 'Mobile number'),
        '9876543288',
      );
      final plateField = find.widgetWithText(
        TextFormField,
        'Vehicle registration number',
      );
      await tester.ensureVisible(plateField);
      await tester.enterText(plateField, 'KA01AB1234');
      await tester.testTextInput.receiveAction(TextInputAction.next);
      FocusManager.instance.primaryFocus?.unfocus();
      await tester.pumpAndSettle();

      expect(
        find.textContaining('already appears on an existing enquiry'),
        findsOneWidget,
      );

      await tester.ensureVisible(find.text('Save lead'));
      await tester.tap(find.text('Save lead'));
      await tester.pumpAndSettle();

      expect(api.submittedLead?['name'], 'Second Driver');
      expect(
        (api.submittedLead?['driver_vehicle_details']
            as Map<String, dynamic>?)?['registration_number'],
        'KA01AB1234',
      );
    },
  );
}
