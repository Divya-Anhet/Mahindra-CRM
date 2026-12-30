import 'dart:async';

import 'package:cai_mahindra_udo/api/udo_api.dart';
import 'package:cai_mahindra_udo/main.dart';
import 'package:cai_mahindra_udo/screens/lead_detail_screen.dart';
import 'package:cai_mahindra_udo/screens/manual_lead_screen.dart';
import 'package:cai_mahindra_udo/screens/notification_screen.dart';
import 'package:cai_mahindra_udo/screens/qr_display_screen.dart';
import 'package:cai_mahindra_udo/screens/stand_detail_screen.dart';
import 'package:cai_mahindra_udo/screens/stand_discovery_screen.dart';
import 'package:cai_mahindra_udo/screens/stand_map_screen.dart';
import 'package:cai_mahindra_udo/ui/udo_badges.dart';
import 'package:cai_mahindra_udo/ui/udo_theme.dart';
import 'package:cai_mahindra_udo/ui/udo_time.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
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
  Future<void>? pendingNotificationRefresh;
  Future<int>? pendingUnreadCount;
  Future<void>? pendingTaskSave;
  bool duplicatePlateResult = false;
  final standRequests = <({String? query, String? category, int page})>[];
  Future<PaginatedResult<AutoStand>> Function(String?, String?, int)?
  standResponse;
  UdoApiException? scopedVisitError;
  final scopedVisitRequests = <int>[];
  String? leadActivity = '2026-12-04T23:00:00+00:00';
  LeadRecord? listedLead;
  bool emptyLeads = false;
  int leadReads = 0;
  UdoApiException? leadReadError;
  DateTime? taskDueAt;
  FollowUpTask? assignedTask;
  String? taskFilter;
  UdoApiException? taskLoadError;
  UdoApiException? taskSaveError;
  int qrIssues = 0;
  UdoApiException? issueQrError;

  @override
  Future<StaffSession> signIn(String mobile, String password) async {
    final response = nextSignIn;
    if (response != null) {
      nextSignIn = null;
      return response;
    }

    return StaffSession(
      id: 7,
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
  Future<int> fetchUnreadNotificationCount(String token) async {
    if (pendingUnreadCount case final pending?) return pending;
    return notifications
        .where((item) => !item.isRead && !readNotices.contains(item.id))
        .length;
  }

  @override
  Future<PaginatedResult<StaffNotification>> fetchNotifications(
    String token, {
    int page = 1,
  }) async {
    await pendingNotificationRefresh;
    return PaginatedResult(
      items: [
        for (final item in notifications)
          StaffNotification(
            id: item.id,
            leadId: item.leadId,
            type: item.type,
            subject: item.subject,
            createdAt: item.createdAt,
            isRead: item.isRead || readNotices.contains(item.id),
            callbackPhone: item.callbackPhone,
          ),
      ],
      currentPage: 1,
      lastPage: 1,
      total: notifications.length,
    );
  }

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
  Future<PaginatedResult<AutoStand>> fetchStands(
    String token, {
    String? query,
    String? category,
    int page = 1,
  }) async {
    standRequests.add((query: query, category: category, page: page));
    return standResponse!(query, category, page);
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
    if (standId != null) {
      scopedVisitRequests.add(standId);
      if (scopedVisitError case final error?) throw error;
    }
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
  int? submittedLeadId;
  Map<String, dynamic>? submittedTask;

  @override
  Future<LeadRecord> saveManualLead(
    String token,
    Map<String, dynamic> input, {
    int? leadId,
  }) async {
    submittedLead = input;
    submittedLeadId = leadId;
    return LeadRecord(
      id: leadId ?? 100,
      name: input['name'] as String,
      waNumber:
          input['wa_number'] as String? ??
          updatedLead?.waNumber ??
          'Unavailable',
      salespersonId: updatedLead?.salespersonId,
      phoneFollowUpStatus: input['phone_follow_up_status'] as String?,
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
    taskFilter = status;
    if (taskLoadError case final error?) throw error;
    return PaginatedResult(
      items: [
        assignedTask ??
            FollowUpTask(
              id: 10,
              subject: 'Call demo driver',
              status: 'pending',
              escalated: false,
              canEscalate: true,
              dueAt: taskDueAt,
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
    if (taskSaveError case final error?) throw error;
    await pendingTaskSave;
    submittedTask = input;
  }

  @override
  Future<QrTokenIssue> issueGeneralQr(String token) async {
    issuedGeneralQr = true;
    qrIssues++;
    if (issueQrError case final error?) throw error;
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
    qrIssues++;
    if (issueQrError case final error?) throw error;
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
  String? lastLeadClassification;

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
    lastLeadClassification = classification;
    if (emptyLeads || (standId != null && standId != 1)) {
      return const PaginatedResult<LeadRecord>(
        items: [],
        currentPage: 1,
        lastPage: 1,
        total: 0,
      );
    }
    return PaginatedResult<LeadRecord>(
      items: [
        listedLead ??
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
              lastActivityAt: leadActivity,
              testDrive: const TestDriveInfo(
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
    leadReads++;
    expect(token, 'test-token');
    expect(leadId, 99);
    if (leadReadError case final error?) throw error;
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

  testWidgets(
    'staff sign-in and profile stay in English with a legacy language preference',
    (tester) async {
      FlutterSecureStorage.setMockInitialValues({'udo.appLanguage': 'ta'});
      final api = FakeUdoApi();
      await _signInAsTestStaff(tester, api);
      await tester.tap(find.byTooltip('Profile'));
      await tester.pumpAndSettle();
      expect(find.text('Sign out'), findsOneWidget);
      expect(find.byType(DropdownButtonFormField<String>), findsNothing);
      expect(api.submittedLead, isNull);
    },
  );

  testWidgets('translates classification and phone follow-up in lead detail', (
    tester,
  ) async {
    final lead = LeadRecord.fromJson({
      'id': 99,
      'name': 'Example Driver',
      'classification_label': 'Booked',
      'phone_follow_up_status': 'no_answer',
    });
    final api = FakeUdoApi()..updatedLead = lead;
    await tester.pumpWidget(
      MaterialApp(
        locale: const Locale('ta'),
        supportedLocales: const [Locale('en'), Locale('ta')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: LeadDetailScreen(
          api: api,
          token: 'test-token',
          lead: lead,
          staffId: 4,
          pollInterval: null,
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('முன்பதிவு'), findsOneWidget);
    expect(find.text('பதில் இல்லை'), findsOneWidget);
    expect(find.text('Booked'), findsNothing);
    expect(find.text('no answer'), findsNothing);
  });

  testWidgets('edits an owned phone follow-up without unmasking its number', (
    tester,
  ) async {
    final lead = LeadRecord.fromJson({
      'id': 99,
      'name': 'Phone follow-up driver',
      'language': 'hi',
      'wa_number': '+91********06',
      'source': 'manual',
      'stand_id': 81,
      'stand': {'id': 81, 'name': 'Former stand'},
      'salesperson_id': 4,
      'phone_follow_up_status': 'pending',
    });
    final api = FakeUdoApi()..updatedLead = lead;
    Widget detail(int staffId) => MaterialApp(
      home: LeadDetailScreen(
        staffId: staffId,
        lead: lead,
        api: api,
        token: 'test-token',
        pollInterval: null,
      ),
    );
    await tester.pumpWidget(detail(5));
    await tester.pumpAndSettle();
    expect(find.byTooltip('Edit phone lead'), findsNothing);
    await tester.pumpWidget(detail(4));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(OutlinedButton, 'Call'), findsNothing);
    expect(find.byTooltip('Copy number'), findsNothing);
    await tester.tap(find.byTooltip('Edit phone lead'));
    await tester.pumpAndSettle();
    // The active stand list no longer includes this lead's original stand.
    expect(find.text('Former stand'), findsOneWidget);
    final followUp = find.widgetWithText(
      DropdownButtonFormField<String>,
      'Phone follow-up',
    );
    await tester.ensureVisible(followUp);
    await tester.tap(followUp);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Contacted').last);
    await tester.pumpAndSettle();
    final save = find.widgetWithText(FilledButton, 'Save lead');
    await tester.ensureVisible(save);
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(api.submittedLeadId, 99);
    expect(api.submittedLead, isNot(contains('language')));
    expect(api.submittedLead?['phone_follow_up_status'], 'contacted');
    expect(api.submittedLead, isNot(contains('stand_id')));
    expect(api.submittedLead, isNot(contains('wa_number')));
    expect(api.submittedLead, isNot(contains('submission_key')));
    expect(find.text('+91********06'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Call'), findsNothing);
  });

  testWidgets(
    'displays GPS-only leads and prefers a valid manual description',
    (tester) async {
      const identity = {'id': 99, 'name': 'Location test driver'};
      final cases = <(Map<String, Object?>, String, String?)>[
        (
          {'latitude': 11.0023, 'longitude': 76.9921},
          'GPS location recorded',
          '11.002300, 76.992100',
        ),
        ({'location_description': 'Test locality'}, 'Test locality', null),
        (
          {
            'latitude': 11.0023,
            'longitude': 76.9921,
            'location_description': 'Test locality',
          },
          'Test locality',
          '11.002300, 76.992100',
        ),
        (
          {'latitude': '0', 'longitude': '-180', 'location_description': '  '},
          'GPS location recorded',
          '0.000000, -180.000000',
        ),
        ({'latitude': 11.0023}, 'Unrecorded', null),
        ({'latitude': 91, 'longitude': 76}, 'Unrecorded', null),
        ({'latitude': 'NaN', 'longitude': 76}, 'Unrecorded', null),
        ({'latitude': 11, 'longitude': 'Infinity'}, 'Unrecorded', null),
        (
          {'latitude': 11, 'longitude': 181, 'location_description': 9},
          'Unrecorded',
          null,
        ),
        (
          {'longitude': 76, 'location_description': 'Test locality'},
          'Test locality',
          null,
        ),
      ];

      for (final (index, (fields, expected, gps)) in cases.indexed) {
        final lead = LeadRecord.fromJson({...identity, ...fields});
        final api = FakeUdoApi()..updatedLead = lead;
        await tester.pumpWidget(
          MaterialApp(
            home: LeadDetailScreen(
              key: ValueKey(index),
              lead: lead,
              api: api,
              token: 'test-token',
              pollInterval: null,
            ),
          ),
        );
        await tester.pumpAndSettle();
        final location = find.widgetWithText(DetailRow, 'Location');
        expect(
          find.descendant(of: location, matching: find.text(expected)),
          findsOneWidget,
        );
        final coordinates = find.widgetWithText(DetailRow, 'Coordinates');
        if (gps == null) {
          expect(coordinates, findsNothing);
        } else {
          expect(find.text(gps), findsOneWidget);
          expect(
            find.descendant(of: coordinates, matching: find.text(gps)),
            findsOneWidget,
          );
        }
        expect(tester.takeException(), isNull);
      }
    },
  );

  testWidgets('retries immediate task failures and clears a revoked session', (
    tester,
  ) async {
    final api = FakeUdoApi()
      ..taskLoadError = const UdoApiException('Task network unavailable.', 503);
    await _signInAsTestStaff(tester, api);
    await tester.drag(find.byType(ListView).first, const Offset(0, -440));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Tasks'));
    await tester.pumpAndSettle();
    expect(find.text('Task network unavailable.'), findsOneWidget);
    await tester.tap(find.text('Retry'));
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);

    api.taskLoadError = const UdoApiException('Staff session expired.', 401);
    await tester.tap(find.text('Retry'));
    await tester.pumpAndSettle();
    expect(find.text('Staff session expired.'), findsOneWidget);
    expect(find.widgetWithText(FilledButton, 'Sign in'), findsOneWidget);
    expect(
      await const FlutterSecureStorage().read(
        key: 'udo.session:https://staff.example.test',
      ),
      isNull,
    );
  });

  testWidgets('returns to sign-in when task update detects an expired token', (
    tester,
  ) async {
    final api = FakeUdoApi()
      ..taskSaveError = const UdoApiException('Staff session expired.', 401);
    await _signInAsTestStaff(tester, api);
    await tester.drag(find.byType(ListView).first, const Offset(0, -440));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Tasks'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Call demo driver'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField), 'Follow up tomorrow.');
    await tester.tap(find.widgetWithText(FilledButton, 'Save'));
    await tester.pumpAndSettle();
    expect(find.text('Staff session expired.'), findsOneWidget);
    expect(find.widgetWithText(FilledButton, 'Sign in'), findsOneWidget);
    expect(api.submittedTask, isNull);
  });

  testWidgets(
    'two expired requests dismiss the open task editor and clear the stored session',
    (tester) async {
      final unread = Completer<int>();
      final save = Completer<void>();
      final api = FakeUdoApi()
        ..pendingUnreadCount = unread.future
        ..pendingTaskSave = save.future;
      await _signInAsTestStaff(tester, api);
      await tester.drag(find.byType(ListView).first, const Offset(0, -440));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Tasks'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Call demo driver'));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextFormField), 'Customer called.');
      await tester.tap(find.widgetWithText(FilledButton, 'Save'));
      await tester.pump();
      const revoked = UdoApiException('Session expired.', 401);
      unread.completeError(revoked);
      save.completeError(revoked);
      await tester.pumpAndSettle();
      expect(find.widgetWithText(FilledButton, 'Sign in'), findsOneWidget);
      expect(find.text('Call demo driver'), findsNothing);
      expect(api.submittedTask, isNull);
      expect(
        await const FlutterSecureStorage().read(
          key: 'udo.session:https://staff.example.test',
        ),
        isNull,
      );
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'formats India midnight for API timestamps with different offsets',
    (tester) async {
      await tester.pumpWidget(
        MaterialApp(
          home: Builder(
            builder: (context) {
              expect(
                formatIstTimestamp(context, '2026-12-31T18:29:59Z'),
                'Dec 31, 2026, 11:59 PM IST',
              );
              expect(
                formatIstTimestamp(context, '2026-12-31T10:30:00-08:00'),
                'Jan 1, 2027, 12:00 AM IST',
              );
              expect(
                formatIstTimestamp(context, '2026-12-31T18:30:00'),
                isNull,
              );
              return const SizedBox.shrink();
            },
          ),
        ),
      );
    },
  );

  testWidgets('keeps tasks and notifications on the India day after midnight', (
    tester,
  ) async {
    await tester.binding.setSurfaceSize(const Size(420, 900));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    final instant = DateTime.parse('2026-12-31T18:30:00Z');
    final api = FakeUdoApi()
      ..taskDueAt = instant
      ..notifications = [
        StaffNotification(
          id: 1,
          leadId: 99,
          type: 'lead_created',
          subject: 'New lead',
          createdAt: instant,
          isRead: false,
        ),
      ];
    await _signInAsTestStaff(tester, api);
    final tasks = find.text('Tasks');
    await tester.drag(find.byType(ListView).first, const Offset(0, -440));
    await tester.pumpAndSettle();
    await tester.ensureVisible(tasks);
    await tester.pumpAndSettle();
    await tester.tap(tasks);
    await tester.pumpAndSettle();
    expect(api.taskFilter, 'today');
    expect(find.textContaining('Jan 1, 2027, 12:00 AM IST'), findsOneWidget);
    await tester.tap(find.text('Call demo driver'));
    await tester.pumpAndSettle();
    expect(
      find.widgetWithText(OutlinedButton, 'Jan 1, 2027, 12:00 AM IST'),
      findsOneWidget,
    );
    await tester.tap(find.text('Cancel'));
    await tester.pumpAndSettle();
    await tester.pageBack();
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('Notifications'));
    await tester.pumpAndSettle();
    expect(find.text('Jan 1, 2027, 12:00 AM IST'), findsOneWidget);
  });

  testWidgets(
    'opens only confirmed dialer and WhatsApp handoffs from My Leads',
    (tester) async {
      await tester.binding.setSurfaceSize(const Size(420, 900));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      final launches = <String>[];
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        const MethodChannel('plugins.flutter.io/url_launcher'),
        (call) async {
          expect(call.method, 'launch');
          expect(call.arguments['useWebView'], isFalse);
          launches.add(call.arguments['url'] as String);
          return true;
        },
      );
      final api = FakeUdoApi()
        ..listedLead = LeadRecord.fromJson({
          'id': 99,
          'name': 'Ramesh Driver',
          'wa_number': '+919000000010',
          'last_activity_at': '2026-12-31T18:30:00Z',
        });
      await _signInAsTestStaff(tester, api);
      await tester.tap(find.text('My leads'));
      await tester.pumpAndSettle();
      expect(
        find.text('Last activity: Jan 1, 2027, 12:00 AM IST'),
        findsOneWidget,
      );

      final call = find.widgetWithText(OutlinedButton, 'Call');
      await tester.ensureVisible(call);
      await tester.tap(call);
      await tester.pumpAndSettle();
      expect(launches, isEmpty);
      await tester.tap(find.text('Cancel'));
      await tester.pumpAndSettle();
      expect(launches, isEmpty);

      await tester.tap(call);
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Open dialer'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(OutlinedButton, 'Open WhatsApp'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Open WhatsApp'));
      await tester.pumpAndSettle();
      expect(launches, ['tel:+919000000010', 'https://wa.me/919000000010']);
      expect(find.text('My leads'), findsWidgets);

      // A stale row must not open a chat once the driver opts out.
      api.updatedLead = LeadRecord.fromJson({
        'id': 99,
        'name': 'Ramesh Driver',
        'wa_number': '+919000000010',
        'consent_withdrawn_at_ist': '01 Jan 2027, 1:00 AM IST',
      });
      await tester.tap(find.widgetWithText(OutlinedButton, 'Open WhatsApp'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Open WhatsApp'));
      await tester.pumpAndSettle();
      expect(launches, hasLength(2));
      expect(
        find.text('Contact details or permissions changed. Refresh the lead.'),
        findsOneWidget,
      );

      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();
      api.leadReadError = const UdoApiException(
        'This lead is unavailable.',
        404,
      );
      await tester.tap(call);
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Open dialer'));
      await tester.pumpAndSettle();
      expect(launches, hasLength(2));
      expect(find.text('This lead is unavailable.'), findsOneWidget);
    },
  );

  testWidgets(
    'masked My Leads actions confirm and recheck the assigned contact',
    (tester) async {
      await tester.binding.setSurfaceSize(const Size(420, 920));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      final launches = <String>[];
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        const MethodChannel('plugins.flutter.io/url_launcher'),
        (call) async {
          launches.add(call.arguments['url'] as String);
          return true;
        },
      );
      LeadRecord contact(
        String number, {
        int owner = 7,
        bool withdrawn = false,
        bool manual = false,
      }) => LeadRecord.fromJson({
        'id': 99,
        'name': 'Test Driver',
        'wa_number': number,
        'salesperson_id': owner,
        'source': manual ? 'manual' : 'qr',
        if (!manual) 'consent_granted_at_ist': '19 Dec 2026',
        if (withdrawn) 'consent_withdrawn_at_ist': '20 Dec 2026',
      });
      const masked = '+91********10';
      const full = '+919000000010';
      final api = FakeUdoApi()
        ..listedLead = contact(masked)
        ..updatedLead = contact(full);
      await _signInAsTestStaff(tester, api);
      await tester.tap(find.text('My leads'));
      await tester.pumpAndSettle();
      Future<void> act(String label, String confirmation) async {
        final button = find.widgetWithText(OutlinedButton, label);
        await tester.ensureVisible(button);
        await tester.tap(button);
        await tester.pumpAndSettle();
        expect(find.textContaining(full), findsNothing);
        await tester.tap(
          find.widgetWithText(
            confirmation == 'Cancel' ? TextButton : FilledButton,
            confirmation,
          ),
        );
        await tester.pumpAndSettle();
      }

      await act('Call', 'Cancel');
      expect(api.leadReads, 0);
      expect(launches, isEmpty);
      await act('Call', 'Open dialer');
      await act('Open WhatsApp', 'Open WhatsApp');
      expect(launches, ['tel:$full', 'https://wa.me/919000000010']);
      expect(find.textContaining(full), findsNothing);
      for (final unavailable in [
        contact(masked),
        contact(full, withdrawn: true),
        contact(full, owner: 8),
        contact('+919000000011'),
        contact(full, manual: true),
      ]) {
        api.updatedLead = unavailable;
        await act('Open WhatsApp', 'Open WhatsApp');
        expect(launches, hasLength(2));
        await tester.pump(const Duration(seconds: 5));
        await tester.pumpAndSettle();
      }
      api.listedLead = contact(masked, manual: true);
      api.updatedLead = contact(full, manual: true);
      await tester.tap(find.byTooltip('Refresh leads'));
      await tester.pumpAndSettle();
      expect(
        find.widgetWithText(OutlinedButton, 'Open WhatsApp'),
        findsNothing,
      );
      await act('Call', 'Open dialer');
      expect(launches, hasLength(3));
      expect(launches.last, 'tel:$full');
    },
  );

  testWidgets('keeps masked numbers and unconsented phone-only leads safe', (
    tester,
  ) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);
    await tester.tap(find.text('My leads'));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(OutlinedButton, 'Call'), findsNothing);
    expect(find.widgetWithText(OutlinedButton, 'Open WhatsApp'), findsNothing);

    for (final number in [null, '+91900CALL01']) {
      api.listedLead = LeadRecord.fromJson({
        'id': 99,
        'name': 'Ramesh Driver',
        'wa_number': number,
      });
      await tester.tap(find.byTooltip('Refresh leads'));
      await tester.pumpAndSettle();
      expect(find.widgetWithText(OutlinedButton, 'Call'), findsNothing);
      expect(
        find.widgetWithText(OutlinedButton, 'Open WhatsApp'),
        findsNothing,
      );
    }

    api.listedLead = LeadRecord.fromJson({
      'id': 99,
      'name': 'Ramesh Driver',
      'wa_number': '+919000000010',
      'source': 'manual',
    });
    await tester.tap(find.byTooltip('Refresh leads'));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(OutlinedButton, 'Call'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Open WhatsApp'), findsNothing);
    await tester.tap(find.text('Ramesh Driver'));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(OutlinedButton, 'Call'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Open WhatsApp'), findsNothing);
  });

  testWidgets('fits both QR types to the viewport and keeps their quiet zone', (
    tester,
  ) async {
    final api = FakeUdoApi();
    const session = StaffSession(
      token: 'test-token',
      name: 'Field Staff',
      mobile: '+919000000001',
      role: 'salesperson',
    );
    const visit = VisitRecord(
      id: 10,
      salespersonId: 4,
      standId: 1,
      durationSeconds: 0,
      durationMinutes: 0,
      leadsCount: 0,
    );
    addTearDown(() => tester.binding.setSurfaceSize(null));

    for (final (size, record) in [
      (const Size(320, 570), null),
      (const Size(412, 780), visit),
      (const Size(780, 412), visit),
    ]) {
      await tester.binding.setSurfaceSize(size);
      await tester.pumpWidget(
        MaterialApp(
          home: QrDisplayScreen(
            key: ValueKey(size),
            api: api,
            session: session,
            visit: record,
          ),
        ),
      );
      await tester.pumpAndSettle();
      final code = find.byType(QrImageView);
      final view = tester.widget<QrImageView>(code);
      final encoded = QrValidator.validate(
        data: record == null
            ? 'https://staff.example.test/p/q/general-sample'
            : 'https://staff.example.test/p/q/sample-token-123',
      ).qrCode!;
      expect(
        view.padding.left,
        closeTo(view.size! * 4 / (encoded.moduleCount + 8), 0.01),
      );
      expect(view.backgroundColor, Colors.white);
      expect(tester.getSize(code).width, greaterThan(240));
      expect((Offset.zero & size).contains(tester.getTopLeft(code)), isTrue);
      expect(
        (Offset.zero & size).contains(tester.getBottomRight(code)),
        isTrue,
      );
      expect(tester.takeException(), isNull);
    }

    expect(api.qrIssues, 3);
    expect(api.issuedGeneralQr, isTrue);
    expect(api.issuedVisitId, 10);
    await tester.ensureVisible(find.text('QR details'));
    await tester.tap(find.text('QR details'));
    await tester.pumpAndSettle();
    expect(find.text('Field Staff'), findsOneWidget);
    final revoke = find.text('Revoke QR');
    await tester.ensureVisible(revoke);
    await tester.tap(revoke);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Revoke'));
    await tester.pumpAndSettle();
    expect(api.revokedVisitId, 10);
    expect(find.byType(QrImageView), findsNothing);

    final reissue = find.text('Reissue fresh QR');
    api.issueQrError = const UdoApiException('Could not reissue QR.', 503);
    await tester.ensureVisible(reissue);
    await tester.tap(reissue);
    await tester.pumpAndSettle();
    expect(find.text('Could not reissue QR.'), findsOneWidget);
    expect(find.byType(QrImageView), findsNothing);

    api.issueQrError = null;
    await tester.ensureVisible(reissue);
    await tester.tap(reissue);
    await tester.pumpAndSettle();
    expect(api.qrIssues, 5);
    expect(find.byType(QrImageView), findsOneWidget);
  });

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

  testWidgets(
    'empty My Leads distinguishes classification and dashboard filters from first use',
    (tester) async {
      final api = FakeUdoApi()..emptyLeads = true;
      await _signInAsTestStaff(tester, api);
      await tester.tap(find.text('My leads').last);
      await tester.pumpAndSettle();
      expect(find.text('No leads captured yet'), findsOneWidget);
      await tester.tap(find.byType(DropdownButtonFormField<String>));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Retail').last);
      await tester.pumpAndSettle();
      expect(find.text('No matching leads'), findsOneWidget);
      expect(find.text('No leads captured yet'), findsNothing);
      await tester.tap(find.text('Dashboard').last);
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(
        find.text('Booked Test Drive (Today)'),
        150,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.tap(find.text('Booked Test Drive (Today)'));
      await tester.pumpAndSettle();
      expect(api.lastDashboardFilter, 'today_drives');
      expect(api.lastLeadClassification, isNull);
      expect(find.text('No matching leads'), findsOneWidget);
      expect(find.text('No leads captured yet'), findsNothing);
    },
  );

  Future<void> selectRetailAndReturnToDashboard(
    WidgetTester tester,
    FakeUdoApi api,
  ) async {
    await tester.tap(find.text('My leads').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Retail').last);
    await tester.pumpAndSettle();
    expect(api.lastLeadClassification, 'R');
    await tester.tap(find.byTooltip('Refresh leads'));
    await tester.pumpAndSettle();
    expect(api.lastLeadClassification, 'R');
    await tester.tap(find.text('Dashboard').last);
    await tester.pumpAndSettle();
  }

  testWidgets(
    'dashboard totals clear stale classification and keep stand and metric',
    (tester) async {
      final api = FakeUdoApi();
      await _signInAsTestStaff(tester, api);
      await selectRetailAndReturnToDashboard(tester, api);
      await tester.tap(find.text('Total Leads'));
      await tester.pumpAndSettle();
      expect(api.lastLeadClassification, isNull);
      expect(api.lastDashboardFilter, isNull);
      expect(find.text('All classifications').hitTestable(), findsOneWidget);

      await selectRetailAndReturnToDashboard(tester, api);
      await tester.tap(find.text('All Auto Stands'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Central Auto Stand').last);
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(
        find.text('Total Referrals'),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.tap(find.text('Total Referrals'));
      await tester.pumpAndSettle();
      expect(api.lastLeadClassification, isNull);
      expect(api.lastDashboardFilter, 'referrals');
      expect(api.leadStandFilter, 2);
      expect(find.text('All classifications').hitTestable(), findsOneWidget);
    },
  );

  testWidgets('captures a phone lead from the dashboard', (tester) async {
    final api = FakeUdoApi();
    await _signInAsTestStaff(tester, api);
    await selectRetailAndReturnToDashboard(tester, api);

    await tester.drag(find.byType(ListView).first, const Offset(0, -480));
    await tester.pumpAndSettle();
    final manual = find.text('Add manual lead').last;
    await tester.ensureVisible(manual);
    await tester.tap(manual);
    await tester.pumpAndSettle();

    final language = find.widgetWithText(
      DropdownButtonFormField<String>,
      'Driver language',
    );
    await tester.ensureVisible(language);
    await tester.tap(language);
    await tester.pumpAndSettle();
    await tester.tap(find.text('தமிழ்').last);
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
    expect(api.submittedLead?['language'], 'ta');
    expect(api.submittedLead?['wa_number'], '9876543210');
    expect(api.submittedLead?['consent'], isNull);
    expect(find.text('My leads'), findsWidgets);
    expect(api.lastLeadClassification, isNull);
    expect(api.lastDashboardFilter, isNull);
    expect(api.leadStandFilter, isNull);
    expect(find.text('All classifications').hitTestable(), findsOneWidget);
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

  testWidgets('offers escalation when the task API resolves a manager', (
    tester,
  ) async {
    final api = FakeUdoApi()
      ..assignedTask = FollowUpTask.fromJson({
        'id': 10,
        'subject': 'Call demo driver',
        'status': 'pending',
        'manager_id': null,
        'can_escalate': true,
      });
    await _signInAsTestStaff(tester, api);
    await tester.drag(find.byType(ListView).first, const Offset(0, -480));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Tasks'));
    await tester.tap(find.text('Tasks'));
    await tester.pumpAndSettle();

    await tester.tap(find.text('Call demo driver'));
    await tester.pumpAndSettle();
    final escalation = find.widgetWithText(
      CheckboxListTile,
      'Escalate to manager',
    );
    await tester.ensureVisible(escalation);
    await tester.tap(escalation);
    await tester.enterText(
      find.byType(TextFormField),
      'Driver requested a callback.',
    );
    await tester.tap(find.widgetWithText(FilledButton, 'Save'));
    await tester.pumpAndSettle();

    expect(api.submittedTask?['escalate'], isTrue);
    expect(api.submittedTask?['remarks'], 'Driver requested a callback.');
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

  testWidgets(
    'discovers stands by name or locality and category from Dashboard',
    (tester) async {
      const hotStand = AutoStand(
        id: 1,
        name: 'East Gate',
        locality: 'Avinashi',
        autoCount: 14,
        active: true,
        category: 'hot',
        lastVisitAt: '2026-12-04T23:00:00Z',
      );
      const weakStand = AutoStand(
        id: 2,
        name: 'Market Gate',
        locality: 'Avinashi',
        autoCount: 2,
        active: true,
        category: 'weak',
      );
      final api = FakeUdoApi()
        ..standResponse = (query, category, page) async {
          final items = switch (category) {
            'hot' => [hotStand],
            'weak' => [weakStand],
            _ => [hotStand, weakStand],
          };
          return PaginatedResult(
            items: items,
            currentPage: page,
            lastPage: 1,
            total: items.length,
          );
        };
      await _signInAsTestStaff(tester, api);
      await tester.ensureVisible(find.byTooltip('Browse stands'));
      await tester.tap(find.byTooltip('Browse stands'));
      await tester.pumpAndSettle();
      expect(find.text('Today’s stands'), findsOneWidget);
      expect(find.text('Avinashi'), findsNWidgets(2));
      expect(find.text('Last visit: Dec 5, 2026, 4:30 AM IST'), findsOneWidget);
      expect(find.text('Last visit: Not recorded'), findsOneWidget);

      await tester.enterText(find.byType(TextField), '  Avinashi  ');
      await tester.tap(find.byTooltip('Search stands'));
      await tester.pumpAndSettle();
      expect(api.standRequests.last, (
        query: 'Avinashi',
        category: null,
        page: 1,
      ));
      await tester.tap(find.widgetWithText(ChoiceChip, 'Hot'));
      await tester.pumpAndSettle();
      expect(api.standRequests.last, (
        query: 'Avinashi',
        category: 'hot',
        page: 1,
      ));
      expect(find.text('Market Gate'), findsNothing);
      await tester.tap(find.widgetWithText(ChoiceChip, 'Warm'));
      await tester.pumpAndSettle();
      expect(api.standRequests.last, (
        query: 'Avinashi',
        category: 'warm',
        page: 1,
      ));
      await tester.tap(find.widgetWithText(ChoiceChip, 'Weak'));
      await tester.pumpAndSettle();
      expect(api.standRequests.last, (
        query: 'Avinashi',
        category: 'weak',
        page: 1,
      ));
      expect(find.text('East Gate'), findsNothing);

      await tester.tap(find.text('Market Gate'));
      await tester.pumpAndSettle();
      expect(find.byType(StandDetailScreen), findsOneWidget);
      expect(api.scopedVisitRequests.last, 2);
      final standScroll = find
          .descendant(
            of: find.byType(StandDetailScreen),
            matching: find.byType(Scrollable),
          )
          .first;
      await tester.scrollUntilVisible(
        find.text('No visits yet'),
        180,
        scrollable: standScroll,
      );
      expect(find.text('No visits yet'), findsOneWidget);
      await tester.pageBack();
      await tester.pumpAndSettle();
      expect(find.text('Market Gate'), findsOneWidget);
      expect(api.standRequests.last.category, 'weak');
      await tester.pageBack();
      await tester.pumpAndSettle();
      expect(find.text('All Auto Stands'), findsOneWidget);
    },
  );

  testWidgets(
    'keeps stand filters on pagination and retry and ignores stale results',
    (tester) async {
      const stand = AutoStand(
        id: 1,
        name: 'East Gate',
        locality: 'Avinashi',
        autoCount: 14,
        active: true,
        category: 'hot',
      );
      final delayed = Completer<PaginatedResult<AutoStand>>();
      var failed = false;
      final api = FakeUdoApi()
        ..standResponse = (query, category, page) async {
          if (category == 'weak') return delayed.future;
          if (page == 2 && !failed) {
            failed = true;
            throw const UdoApiException('Network unavailable');
          }
          return PaginatedResult(
            items: query == 'missing' ? [] : [stand],
            currentPage: page,
            lastPage: query == 'missing' ? 1 : 2,
            total: query == 'missing' ? 0 : 21,
          );
        };
      await _signInAsTestStaff(tester, api);
      await tester.ensureVisible(find.byTooltip('Browse stands'));
      await tester.tap(find.byTooltip('Browse stands'));
      await tester.pumpAndSettle();
      expect(find.byType(StandDiscoveryScreen), findsOneWidget);
      await tester.enterText(find.byType(TextField), 'East');
      await tester.tap(find.widgetWithText(ChoiceChip, 'Weak'));
      await tester.pump();
      await tester.tap(find.widgetWithText(ChoiceChip, 'Hot'));
      await tester.pumpAndSettle();
      delayed.complete(
        const PaginatedResult(items: [], currentPage: 1, lastPage: 1, total: 0),
      );
      await tester.pumpAndSettle();
      expect(find.text('East Gate'), findsOneWidget);

      await tester.ensureVisible(find.byTooltip('Next stands page'));
      await tester.tap(find.byTooltip('Next stands page'));
      await tester.pumpAndSettle();
      expect(find.text('Network unavailable'), findsOneWidget);
      await tester.tap(find.text('Retry'));
      await tester.pumpAndSettle();
      expect(api.standRequests.last, (query: 'East', category: 'hot', page: 2));
      expect(find.text('Page 2 of 2'), findsOneWidget);
      await tester.enterText(find.byType(TextField), 'missing');
      await tester.testTextInput.receiveAction(TextInputAction.search);
      await tester.pumpAndSettle();
      expect(api.standRequests.last, (
        query: 'missing',
        category: 'hot',
        page: 1,
      ));
      expect(find.text('No stands found'), findsOneWidget);
    },
  );

  testWidgets(
    'loads stand-scoped recent visits with retry and refreshes after QR check-in',
    (tester) async {
      final api = FakeUdoApi()
        ..scopedVisitError = const UdoApiException(
          'Visits temporarily unavailable',
        );
      await _signInAsTestStaff(tester, api);
      await tester.tap(find.text('All Auto Stands'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Marathahalli Auto Stand').last);
      await tester.pumpAndSettle();
      await tester.tap(find.text('View stand details'));
      await tester.pumpAndSettle();
      expect(api.scopedVisitRequests, [1]);
      expect(find.text('Check in & Show QR'), findsOneWidget);
      final standScroll = find
          .descendant(
            of: find.byType(StandDetailScreen),
            matching: find.byType(Scrollable),
          )
          .first;
      await tester.scrollUntilVisible(
        find.text('Retry'),
        180,
        scrollable: standScroll,
      );
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.text('Retry'));
      await tester.pumpAndSettle();
      expect(find.text('Visits temporarily unavailable'), findsOneWidget);
      api.scopedVisitError = null;
      await tester.tap(find.text('Retry'));
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(
        find.text('2 min · 1 lead captured'),
        160,
        scrollable: standScroll,
      );
      expect(find.text('Recent visits'), findsOneWidget);
      expect(find.text('1 visit'), findsOneWidget);
      expect(find.text('04 Dec 2026, 11:00 AM IST'), findsOneWidget);
      expect(api.scopedVisitRequests, [1, 1]);

      await tester.ensureVisible(find.text('Check in & Show QR'));
      await tester.tap(find.text('Check in & Show QR'));
      await tester.pumpAndSettle();
      expect(find.byType(QrImageView), findsOneWidget);
      await tester.pageBack();
      await tester.pumpAndSettle();
      expect(api.scopedVisitRequests, [1, 1, 1]);
    },
  );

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
    expect(
      find.text('Last activity: Dec 5, 2026, 4:30 AM IST'),
      findsOneWidget,
    );

    await tester.tap(find.text('Ramesh Driver'));
    await tester.pumpAndSettle();
    expect(find.text('Last activity'), findsOneWidget);
    expect(find.text('Dec 5, 2026, 4:30 AM IST'), findsOneWidget);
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
        'last_activity_at': '2026-12-06T18:00:00+05:30',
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
      expect(find.text('Dec 6, 2026, 6:00 PM IST'), findsOneWidget);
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

  testWidgets('shows a fallback for missing and malformed lead activity', (
    tester,
  ) async {
    final api = FakeUdoApi()..leadActivity = null;
    await _signInAsTestStaff(tester, api);
    await tester.tap(find.text('My leads'));
    await tester.pumpAndSettle();
    expect(find.text('Last activity: Not recorded'), findsOneWidget);
    api.leadActivity = 'invalid timestamp';
    await tester.tap(find.text('Ramesh Driver'));
    await tester.pumpAndSettle();
    final activity = find.widgetWithText(DetailRow, 'Last activity');
    expect(
      find.descendant(of: activity, matching: find.text('Not recorded')),
      findsOneWidget,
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

  testWidgets('localizes booking and callback subjects from the inbox API', (
    tester,
  ) async {
    final api = FakeUdoApi()
      ..notifications = const [
        StaffNotification(
          id: 1,
          leadId: 99,
          type: "test_drive_scheduled",
          subject: "Test drive booked",
          createdAt: null,
          isRead: false,
        ),
        StaffNotification(
          id: 2,
          leadId: 99,
          type: "chat_sales",
          subject: "Customer asked to speak to Sales",
          createdAt: null,
          isRead: false,
        ),
        StaffNotification(
          id: 3,
          leadId: 99,
          type: "service_callback",
          subject: "Service callback requested via WhatsApp",
          createdAt: null,
          isRead: false,
        ),
        StaffNotification(
          id: 4,
          leadId: 99,
          type: "service_callback",
          subject: "Service callback requested via website",
          createdAt: null,
          isRead: false,
        ),
      ];
    const subjects = {
      "ta": [
        "சோதனை ஓட்டம் முன்பதிவு செய்யப்பட்டது",
        "வாடிக்கையாளர் விற்பனைக் குழுவுடன் பேசக் கேட்டுள்ளார்",
        "WhatsApp மூலம் சேவை அழைப்புக் கோரிக்கை",
        "இணையதளம் மூலம் சேவை அழைப்புக் கோரிக்கை",
      ],
      "kn": [
        "ಟೆಸ್ಟ್ ಡ್ರೈವ್ ಬುಕ್ ಮಾಡಲಾಗಿದೆ",
        "ಗ್ರಾಹಕರು ಮಾರಾಟ ತಂಡದೊಂದಿಗೆ ಮಾತನಾಡಲು ಕೇಳಿದ್ದಾರೆ",
        "WhatsApp ಮೂಲಕ ಸೇವಾ ಮರುಕರೆ ಕೋರಿಕೆ",
        "ವೆಬ್‌ಸೈಟ್ ಮೂಲಕ ಸೇವಾ ಮರುಕರೆ ಕೋರಿಕೆ",
      ],
      "hi": [
        "टेस्ट ड्राइव बुक हो गई",
        "ग्राहक बिक्री टीम से बात करना चाहता है",
        "WhatsApp से सेवा कॉलबैक का अनुरोध",
        "वेबसाइट से सेवा कॉलबैक का अनुरोध",
      ],
    };
    for (final entry in subjects.entries) {
      await tester.pumpWidget(
        MaterialApp(
          locale: Locale(entry.key),
          supportedLocales: const [
            Locale('en'),
            Locale('ta'),
            Locale('kn'),
            Locale('hi'),
          ],
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          home: NotificationScreen(api: api, token: 'test-token'),
        ),
      );
      await tester.pumpAndSettle();
      for (final subject in entry.value) {
        expect(find.text(subject), findsOneWidget);
      }
      expect(find.text('Test drive booked'), findsNothing);
    }
  });

  testWidgets('localizes assigned and pending follow-up notifications', (
    tester,
  ) async {
    final api = FakeUdoApi()
      ..notifications = const [
        StaffNotification(
          id: 1,
          leadId: 99,
          type: 'task_assigned',
          subject: 'New follow-up task assigned',
          createdAt: null,
          isRead: false,
        ),
        StaffNotification(
          id: 2,
          leadId: 99,
          type: 'task_d1',
          subject: 'D+1 follow-up is pending',
          createdAt: null,
          isRead: false,
        ),
      ];
    const subjects = {
      'en': ['New follow-up task assigned', 'D+1 follow-up is pending'],
      'ta': [
        'புதிய தொடர் தொடர்புப் பணி ஒதுக்கப்பட்டது',
        'அடுத்த நாள் தொடர் தொடர்பு நிலுவையில் உள்ளது',
      ],
      'kn': ['ಹೊಸ ಅನುಸರಣಾ ಕೆಲಸವನ್ನು ನಿಯೋಜಿಸಲಾಗಿದೆ', 'ಮರುದಿನದ ಅನುಸರಣೆ ಬಾಕಿ ಇದೆ'],
      'hi': ['नया फ़ॉलो-अप कार्य सौंपा गया है', 'अगले दिन का फ़ॉलो-अप बाकी है'],
    };
    for (final entry in subjects.entries) {
      await tester.pumpWidget(
        MaterialApp(
          locale: Locale(entry.key),
          supportedLocales: const [
            Locale('en'),
            Locale('ta'),
            Locale('kn'),
            Locale('hi'),
          ],
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          home: NotificationScreen(api: api, token: 'test-token'),
        ),
      );
      await tester.pumpAndSettle();
      for (final subject in entry.value) {
        expect(find.text(subject), findsOneWidget);
      }
    }
  });

  testWidgets(
    'keeps follow-up rows attached to their notifications while refreshing',
    (tester) async {
      final refresh = Completer<void>();
      final api = FakeUdoApi()
        ..notifications = [
          for (var id = 1; id <= 3; id++)
            StaffNotification(
              id: id,
              leadId: 96 + id,
              type: 'task_assigned',
              subject: 'Follow-up $id',
              createdAt: null,
              isRead: false,
            ),
        ];
      await tester.pumpWidget(
        MaterialApp(
          home: NotificationScreen(api: api, token: 'test-token'),
        ),
      );
      await tester.pumpAndSettle();

      final rows = [
        for (var id = 1; id <= 3; id++)
          find.widgetWithText(ListTile, 'Follow-up $id'),
      ];
      final originalRows = [for (final row in rows) tester.element(row)];

      await tester.tap(rows[2]);
      await tester.pumpAndSettle();
      expect(api.readNotices, {3});
      expect(
        tester.widget<LeadDetailScreen>(find.byType(LeadDetailScreen)).lead.id,
        99,
      );

      api.pendingNotificationRefresh = refresh.future;
      await tester.pageBack();
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.byType(LinearProgressIndicator), findsOneWidget);
      for (var index = 0; index < rows.length; index++) {
        expect(tester.element(rows[index]), same(originalRows[index]));
      }

      refresh.complete();
      await tester.pumpAndSettle();
      for (var index = 0; index < rows.length; index++) {
        final icon = index == 2
            ? Icons.notifications_outlined
            : Icons.notifications_active_outlined;
        expect(
          find.descendant(of: rows[index], matching: find.byIcon(icon)),
          findsOneWidget,
        );
      }
    },
  );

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

  testWidgets('shows assigned service callback phone and marks it read', (
    tester,
  ) async {
    final api = FakeUdoApi()
      ..notifications = [
        StaffNotification.fromJson({
          'id': 3,
          'lead_id': null,
          'type': 'service_callback',
          'subject': 'Service callback requested',
          'callback_phone': '+919876560053',
        }),
        StaffNotification.fromJson({
          'id': 4,
          'lead_id': null,
          'type': 'chat_sales',
          'subject': 'Customer asked to speak to Sales',
          'callback_phone': '+919876560054',
        }),
      ];
    await _signInAsTestStaff(tester, api);
    await tester.tap(find.byTooltip('Notifications'));
    await tester.pumpAndSettle();
    expect(find.text('+919876560053'), findsOneWidget);
    expect(find.byTooltip('Call service customer'), findsOneWidget);
    expect(find.text('+919876560054'), findsOneWidget);
    expect(find.byTooltip('Call sales customer'), findsOneWidget);
    await tester.tap(find.text('Service callback requested'));
    await tester.pumpAndSettle();
    expect(api.readNotices, {3});
    expect(find.text('+919876560053'), findsOneWidget);
    await tester.tap(find.text('Customer asked to speak to Sales'));
    await tester.pumpAndSettle();
    expect(api.readNotices, {3, 4});
    expect(find.text('+919876560054'), findsOneWidget);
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

  for (final option in {'Central Auto Stand': 2, 'Unassigned': null}.entries) {
    testWidgets('phone lead edits send an explicit change to ${option.key}', (
      tester,
    ) async {
      final api = FakeUdoApi();
      final dashboard = await api.fetchDashboard('test-token');
      await tester.pumpWidget(
        MaterialApp(
          home: ManualLeadScreen(
            api: api,
            token: 'test-token',
            stands: dashboard.stands,
            lead: LeadRecord.fromJson({
              'id': 99,
              'name': 'Existing driver',
              'source': 'manual',
              'wa_number': '+91********06',
              'stand_id': 81,
              'stand': {'id': 81, 'name': 'Former stand'},
            }),
          ),
        ),
      );
      final stand = find.byType(DropdownButtonFormField<int>);
      await tester.ensureVisible(stand);
      await tester.tap(stand);
      await tester.pumpAndSettle();
      await tester.tap(find.text(option.key).last);
      await tester.pumpAndSettle();
      final save = find.widgetWithText(FilledButton, 'Save lead');
      await tester.ensureVisible(save);
      await tester.tap(save);
      await tester.pumpAndSettle();
      expect(api.submittedLeadId, 99);
      expect(api.submittedLead, containsPair('stand_id', option.value));
    });
  }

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
