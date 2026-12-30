import 'dart:io';

import 'package:cai_mahindra_udo/api/udo_api.dart';
import 'package:cai_mahindra_udo/screens/customers_screen.dart';
import 'package:cai_mahindra_udo/screens/manual_lead_screen.dart';
import 'package:cai_mahindra_udo/screens/my_day_screen.dart';
import 'package:cai_mahindra_udo/screens/stand_detail_screen.dart';
import 'package:cai_mahindra_udo/screens/stand_discovery_screen.dart';
import 'package:cai_mahindra_udo/screens/tasks_screen.dart';
import 'package:cai_mahindra_udo/ui/udo_theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

class _FieldApi extends UdoApi {
  _FieldApi() : super('https://staff.example.test');

  Map<String, dynamic> setup = {
    'attendance': null,
    'attendance_blocker': null,
    'showroom': {'id': 1, 'name': 'Fixture Showroom'},
    'location_enabled': true,
    'visit_requires_location': true,
    'near_me_radius_km': 2,
    'work_types': {
      'showroom': 'Showroom',
      'field_work': 'Field work',
      'test_drive': 'Test drive',
      'other': 'Other',
    },
    'enter_kilometres': true,
    'claims_open': true,
    'vehicle_types': ['Car'],
    'required_proof': ['odometer_photo'],
  };
  UdoApiException? attendanceError;
  int attendanceAttempts = 0;
  final customerQueries =
      <({String? from, ({double lat, double lng})? near})>[];
  final visits = <Map<String, dynamic>>[];
  final activities = <Map<String, dynamic>>[];
  Map<String, ProofFile>? claimProofs;
  String? claimedVehicle;
  Map<String, dynamic>? lastTaskUpdate;
  List<Map<String, dynamic>>? customActivities;

  @override
  Future<PaginatedResult<FollowUpTask>> fetchTasks(
    String token, {
    int page = 1,
    String? status,
  }) async => PaginatedResult(
    items: [
      FollowUpTask.fromJson({
        'id': 9,
        'subject': 'Customer asked for a follow-up',
        'status': 'pending',
        'requires_outcome': true,
        'lead': {'name': 'Arun'},
      }),
    ],
    currentPage: 1,
    lastPage: 1,
    total: 1,
  );

  @override
  Future<void> updateTask(
    String token,
    int taskId,
    Map<String, dynamic> input,
  ) async {
    lastTaskUpdate = {'id': taskId, ...input};
  }

  @override
  Future<FieldSetup> fetchFieldSetup(String token) async =>
      FieldSetup.fromJson(setup);

  @override
  Future<void> markAttendance(
    String token,
    ({double lat, double lng}) position,
  ) async {
    attendanceAttempts++;
    if (attendanceError case final error?) throw error;
    setup['attendance'] = {
      'marked_at_ist': '24 Dec 2026, 09:30 AM IST',
      'distance_metres': 42,
    };
  }

  @override
  Future<PaginatedResult<VisitRecord>> fetchVisits(
    String token, {
    int page = 1,
    int? standId,
  }) async =>
      PaginatedResult(items: const [], currentPage: 1, lastPage: 1, total: 0);

  @override
  Future<PaginatedResult<WorkActivityRecord>> fetchWorkActivities(
    String token, {
    int page = 1,
  }) async => PaginatedResult(
    items:
        (customActivities ??
                [
                  {
                    'id': 4,
                    'type_label': 'Test drive',
                    'happened_at_ist': '24 Dec 2026, 10:00 AM IST',
                    'can_claim': true,
                    'transport': 'car',
                    'kilometres': 10,
                    'claim': {
                      'amount': '40.00',
                      'status': 'rejected',
                      'status_label': 'Rejected',
                      'decision_reason': 'Photo is unclear',
                    },
                  },
                ])
            .map(WorkActivityRecord.fromJson)
            .toList(),
    currentPage: 1,
    lastPage: 1,
    total: 1,
  );

  @override
  Future<void> recordWorkActivity(
    String token,
    Map<String, dynamic> input,
  ) async => activities.add(input);

  @override
  Future<void> submitTravelClaim(
    String token,
    int activityId, {
    required String vehicleType,
    required Map<String, ProofFile> proofs,
  }) async {
    claimedVehicle = vehicleType;
    claimProofs = proofs;
  }

  @override
  Future<PaginatedResult<CustomerRecord>> fetchCustomers(
    String token, {
    int page = 1,
    String? search,
    String? from,
    String? to,
    ({double lat, double lng})? near,
  }) async {
    customerQueries.add((from: from, near: near));
    return PaginatedResult(
      items: [await fetchCustomer(token, 1)],
      currentPage: 1,
      lastPage: 1,
      total: 1,
    );
  }

  @override
  Future<CustomerRecord> fetchCustomer(String token, int id) async =>
      CustomerRecord.fromJson({
        'id': 1,
        'name': 'Example Customer',
        'mobile': '+919876500001',
        'visits': [
          for (final (index, visit) in visits.indexed)
            {
              'id': index,
              'visited_at_ist': '24 Dec 2026, 11:00 AM IST',
              'salesperson': {'name': 'Field Staff'},
              'notes': visit['notes'],
            },
        ],
      });

  @override
  Future<void> recordCustomerVisit(
    String token,
    int customerId,
    Map<String, dynamic> input,
  ) async => visits.add(input);
}

void main() {
  const location = MethodChannel('udo/visit_location');
  const proof = MethodChannel('udo/proof_file');
  Map<String, double>? position;
  PlatformException? locationException;
  final locationCalls = <MethodCall>[];

  Future<void> pump(WidgetTester tester, Widget screen) async {
    tester.view
      ..devicePixelRatio = 1
      ..physicalSize = const Size(393, 1400);
    addTearDown(tester.view.reset);
    final messenger = tester.binding.defaultBinaryMessenger;
    messenger.setMockMethodCallHandler(location, (call) async {
      locationCalls.add(call);
      if (call.method == 'openLocationSettings' ||
          call.method == 'openAppSettings') {
        return true;
      }
      if (locationException != null) throw locationException!;
      return position;
    });
    messenger.setMockMethodCallHandler(
      proof,
      (_) async => {
        'name': 'odometer.jpg',
        'mimeType': 'image/jpeg',
        'bytes': Uint8List.fromList([1, 2, 3]),
      },
    );
    addTearDown(() => messenger.setMockMethodCallHandler(location, null));
    addTearDown(() => messenger.setMockMethodCallHandler(proof, null));
    await tester.pumpWidget(MaterialApp(theme: UdoTheme.light(), home: screen));
    await tester.pumpAndSettle();
  }

  Future<void> tap(WidgetTester tester, String label) async {
    await tester.tap(find.text(label));
    await tester.pumpAndSettle();
  }

  setUp(() {
    position = {'lat': 11.0, 'lng': 77.0};
    locationException = null;
    locationCalls.clear();
  });

  testWidgets('explains a failed attendance check and allows a retry', (
    tester,
  ) async {
    final api = _FieldApi()
      ..attendanceError = const UdoApiException(
        'You are 5.6 km from Fixture Showroom.',
        422,
      );
    await pump(tester, MyDayScreen(api: api, token: 't'));
    await tap(tester, 'Mark attendance');
    expect(find.text('You are 5.6 km from Fixture Showroom.'), findsOneWidget);
    position = null;
    await tap(tester, 'Try again');
    expect(find.textContaining('Turn on location'), findsOneWidget);
    expect(api.attendanceAttempts, 1);

    position = {'lat': 11.0, 'lng': 77.0};
    api.attendanceError = null;
    await tap(tester, 'Try again');
    expect(find.text('Marked at 24 Dec 2026, 09:30 AM IST'), findsOneWidget);
  });

  testWidgets('asks for transport only for showroom and test drives', (
    tester,
  ) async {
    final api = _FieldApi();
    await pump(tester, MyDayScreen(api: api, token: 't'));
    await tap(tester, 'Add activity');
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Showroom').last);
    await tester.pumpAndSettle();
    await tap(tester, 'Save');
    expect(find.text('Enter the mode of transport.'), findsOneWidget);
    await tap(tester, 'Car');
    await tap(tester, 'Save');
    expect(api.activities.single['type'], 'showroom');
    expect(api.activities.single['transport'], 'Car');
    expect(api.activities.single.containsKey('lat'), isFalse);
  });

  testWidgets('sends a travel claim again with its proof', (tester) async {
    final api = _FieldApi();
    await pump(tester, MyDayScreen(api: api, token: 't'));
    expect(find.text('Photo is unclear'), findsOneWidget);
    await tap(tester, 'Claim again');
    await tap(tester, 'Odometer photo');
    expect(find.text('odometer.jpg'), findsOneWidget);
    await tap(tester, 'Send for approval');
    expect(api.claimProofs!['odometer_photo']!.bytes, [1, 2, 3]);
    expect(find.text('Travel claim sent for approval.'), findsOneWidget);
  });

  testWidgets('filters by date without GPS and by distance with it', (
    tester,
  ) async {
    position = null;
    final api = _FieldApi();
    await pump(tester, CustomersScreen(api: api, token: 't'));
    await tap(tester, 'Within 2 km');
    expect(
      find.text('Turn on location to see customers near you.'),
      findsOneWidget,
    );
    expect(api.customerQueries, hasLength(1));

    // Flutter's date range header needs more room with the square test font.
    tester.view.physicalSize = const Size(600, 1400);
    await tap(tester, 'Allocated date');
    await tester.tap(find.text('10').first);
    await tester.pumpAndSettle();
    await tester.tap(find.text('12').first);
    await tester.pumpAndSettle();
    await tap(tester, 'Save');
    expect(api.customerQueries.last.from, endsWith('-10'));
    expect(api.customerQueries.last.near, isNull);

    position = {'lat': 11.0, 'lng': 77.0};
    await tap(tester, 'Within 2 km');
    expect(api.customerQueries.last.near, (lat: 11.0, lng: 77.0));
  });

  for (final mode in ['Two-wheeler', 'Four-wheeler']) {
    testWidgets(
      'records a customer visit using default $mode when vehicle types are unconfigured',
      (tester) async {
        final api = _FieldApi();
        api.setup['vehicle_types'] = <String>[];
        await pump(tester, CustomersScreen(api: api, token: 't'));
        await tap(tester, 'Example Customer');
        await tap(tester, 'Record visit');
        await tester.tap(find.byType(DropdownButtonFormField<String>));
        await tester.pumpAndSettle();
        expect(find.text('Two-wheeler'), findsOneWidget);
        expect(find.text('Four-wheeler'), findsOneWidget);
        await tap(tester, mode);
        await tap(tester, 'Save');
        expect(api.visits.single['transport'], mode);
        expect(api.visits.single['lat'], 11.0);
        expect(api.visits.single['lng'], 77.0);
      },
    );
  }

  testWidgets(
    'DEF-10: customer visit transport dropdown uses admin-configured vehicle types',
    (tester) async {
      final api = _FieldApi();
      api.setup['vehicle_types'] = ['Car', 'Auto'];
      await pump(tester, CustomersScreen(api: api, token: 't'));
      await tap(tester, 'Example Customer');
      await tap(tester, 'Record visit');
      await tester.tap(find.byType(DropdownButtonFormField<String>));
      await tester.pumpAndSettle();
      expect(find.text('Car'), findsOneWidget);
      expect(find.text('Auto'), findsOneWidget);
      expect(find.text('Two-wheeler'), findsNothing);
      await tap(tester, 'Auto');
      await tap(tester, 'Save');
      expect(api.visits.single['transport'], 'Auto');
    },
  );

  testWidgets('records a visit and warns when location is unavailable', (
    tester,
  ) async {
    position = null;
    final api = _FieldApi();
    api.setup['vehicle_types'] = <String>[];
    await pump(tester, CustomersScreen(api: api, token: 't'));
    await tap(tester, 'Example Customer');
    await tap(tester, 'Record visit');
    final transport = find.byType(DropdownButtonFormField<String>);
    await tester.tap(transport);
    await tester.pumpAndSettle();
    await tap(tester, 'Two-wheeler');
    await tester.tap(transport);
    await tester.pumpAndSettle();
    await tap(tester, 'Not specified');
    await tester.enterText(
      find.widgetWithText(TextFormField, 'Notes (optional)'),
      'Met at the stand',
    );
    await tap(tester, 'Save');
    expect(find.textContaining('will not count'), findsOneWidget);
    expect(api.visits, isEmpty);
    await tap(tester, 'Save without location');
    expect(api.visits.single['notes'], 'Met at the stand');
    expect(api.visits.single.containsKey('transport'), isFalse);
    expect(find.textContaining('Location not recorded'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
    'explains GPS off, precise location needed, and opens settings for showroom attendance',
    (tester) async {
      final api = _FieldApi();
      await pump(tester, MyDayScreen(api: api, token: 't'));
      expect(
        find.textContaining('Signing in from home does not mark attendance'),
        findsOneWidget,
      );

      locationException = PlatformException(code: 'services_disabled');
      await tap(tester, 'Mark attendance');
      expect(locationCalls.first.arguments, equals({'requirePrecise': true}));
      expect(find.textContaining('Location is turned off'), findsOneWidget);
      await tap(tester, 'Open location settings');
      expect(
        locationCalls.map((c) => c.method),
        contains('openLocationSettings'),
      );

      locationException = PlatformException(code: 'precise_required');
      await tap(tester, 'Try again');
      expect(find.textContaining('Precise location is needed'), findsOneWidget);
      await tap(tester, 'Open app settings');
      expect(locationCalls.map((c) => c.method), contains('openAppSettings'));

      locationException = null;
      await tap(tester, 'Try again');
      expect(find.text('Marked at 24 Dec 2026, 09:30 AM IST'), findsOneWidget);
      expect(find.textContaining('42 m from showroom'), findsOneWidget);
    },
  );

  testWidgets(
    'enforces showroom circular geofence and rejects mock locations before posting attendance',
    (tester) async {
      final api = _FieldApi();
      api.setup['showroom'] = {
        'id': 1,
        'name': 'Fixture Showroom',
        'lat': 11.0,
        'lng': 77.0,
      };
      api.setup['attendance_radius_metres'] = 100;

      // From home (~5.6 km away): blocked locally by geofence check without calling the server.
      position = {'lat': 11.05, 'lng': 77.0};
      await pump(tester, MyDayScreen(api: api, token: 't'));
      expect(
        find.text('Geofence: within 100 m of Fixture Showroom'),
        findsOneWidget,
      );
      expect(find.text('View showroom'), findsOneWidget);
      expect(find.textContaining('Move within 100 m'), findsOneWidget);
      await tap(tester, 'Mark attendance');
      expect(api.attendanceAttempts, 0);
      expect(
        find.text(
          'You are 5.6 km from Fixture Showroom. Attendance needs you within 100 m. Move closer and try again.',
        ),
        findsOneWidget,
      );

      // Mock GPS app detected: blocked without calling the server.
      locationException = PlatformException(code: 'mock_location');
      await tap(tester, 'Try again');
      expect(api.attendanceAttempts, 0);
      expect(find.textContaining('Mock location is turned on'), findsOneWidget);

      // Inside showroom geofence (~33 m away): passes local geofence and succeeds on server.
      locationException = null;
      position = {'lat': 11.0003, 'lng': 77.0};
      await tap(tester, 'Try again');
      expect(api.attendanceAttempts, 1);
      expect(find.text('Marked at 24 Dec 2026, 09:30 AM IST'), findsOneWidget);
    },
  );

  testWidgets(
    'stand detail displays customer count and follows admin location setting',
    (tester) async {
      final api = _FieldApi();
      final stand = AutoStand.fromJson({
        'id': 7,
        'name': 'Market Stand',
        'locality': 'Central',
        'auto_count': 15,
        'customer_count': 42,
        'active': true,
        'category': 'hot',
      });
      const session = StaffSession(
        token: 't',
        name: 'Field Staff',
        mobile: '+919000000001',
        role: 'salesperson',
      );
      await pump(
        tester,
        StandDetailScreen(api: api, session: session, stand: stand),
      );
      expect(find.text('42'), findsOneWidget);
      expect(find.text('Add location'), findsOneWidget);
    },
  );

  testWidgets(
    'hides geofence badge and view showroom button when showroom is unconfigured or inactive',
    (tester) async {
      final api = _FieldApi();
      api.setup['attendance_blocker'] =
          'You are not assigned to an active showroom. Ask your admin.';
      api.setup['showroom'] = {
        'id': 1,
        'name': 'Inactive Showroom',
        'lat': null,
        'lng': null,
      };
      api.setup['attendance_radius_metres'] = 100;

      await pump(tester, MyDayScreen(api: api, token: 't'));
      expect(
        find.text(
          'You are not assigned to an active showroom. Ask your admin.',
        ),
        findsOneWidget,
      );
      expect(find.textContaining('Geofence:'), findsNothing);
      expect(find.text('View showroom'), findsNothing);
      expect(find.text('Mark attendance'), findsNothing);
    },
  );

  testWidgets(
    'standalone field work does not capture location while test drive does',
    (tester) async {
      final api = _FieldApi();
      await pump(tester, MyDayScreen(api: api, token: 't'));
      await tap(tester, 'Add activity');
      await tester.tap(find.byType(DropdownButtonFormField<String>));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Field work').last);
      await tester.pumpAndSettle();
      expect(find.textContaining('Your location is recorded'), findsNothing);
      await tap(tester, 'Save');
      expect(locationCalls, isEmpty);
      expect(api.activities.single['type'], 'field_work');
      expect(api.activities.single.containsKey('lat'), isFalse);

      await tap(tester, 'Add activity');
      await tester.tap(find.byType(DropdownButtonFormField<String>));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Test drive').last);
      await tester.pumpAndSettle();
      expect(find.textContaining('Your location is recorded'), findsOneWidget);
      await tap(tester, 'Car');
      await tap(tester, 'Save');
      expect(locationCalls, isNotEmpty);
      expect(api.activities.last['type'], 'test_drive');
      expect(api.activities.last['lat'], 11.0);
    },
  );

  testWidgets(
    'historical travel claim uses trip-date vehicle types and proof requirements',
    (tester) async {
      final api = _FieldApi();
      // Current setup changed to Car + odometer_photo, while historical Dec activity used Two-wheeler + receipt at ₹4.00/km.
      api.setup['vehicle_types'] = ['Car'];
      api.setup['required_proof'] = ['odometer_photo'];
      api.customActivities = [
        {
          'id': 9,
          'type_label': 'Test drive',
          'happened_at_ist': '20 Dec 2026, 10:00 AM IST',
          'can_claim': true,
          'transport': 'Two-wheeler',
          'kilometres': 15,
          'claim_policy': {
            'vehicle_types': ['Two-wheeler'],
            'required_proof': ['receipt'],
            'km_method': 'entered',
            'rate_per_km': '4.00',
          },
        },
      ];

      await pump(tester, MyDayScreen(api: api, token: 't'));
      await tap(tester, 'Claim travel');
      expect(find.textContaining('Rate on trip date: ₹4.00'), findsOneWidget);
      expect(find.text('Odometer photo (optional)'), findsOneWidget);
      expect(find.text('Receipt or ticket'), findsOneWidget);
      await tap(tester, 'Receipt or ticket');
      await tap(tester, 'Send for approval');
      expect(api.claimedVehicle, 'Two-wheeler');
      expect(api.claimProofs!.containsKey('receipt'), isTrue);
    },
  );

  testWidgets('customer follow-up request requires an outcome before closing', (
    tester,
  ) async {
    final api = _FieldApi();
    await pump(tester, TasksScreen(api: api, token: 't'));
    await tap(tester, 'Customer asked for a follow-up');
    await tester.tap(find.byType(DropdownButtonFormField<String>).last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Completed').last);
    await tester.pumpAndSettle();
    await tap(tester, 'Save');
    expect(
      find.text('Record the follow-up outcome before closing this task.'),
      findsOneWidget,
    );
    expect(api.lastTaskUpdate, isNull);

    await tester.enterText(
      find.widgetWithText(TextFormField, 'Outcome / remarks'),
      'Customer booked test drive',
    );
    await tap(tester, 'Save');
    expect(api.lastTaskUpdate?['status'], 'completed');
    expect(api.lastTaskUpdate?['remarks'], 'Customer booked test drive');
  });

  testWidgets(
    'DEF-14: surfaces claim_blocker on MyDayScreen when claim button is hidden',
    (tester) async {
      final api = _FieldApi();
      api.customActivities = [
        {
          'id': 11,
          'type_label': 'Field work',
          'happened_at_ist': '30 Dec 2026, 10:15 AM IST',
          'can_claim': false,
          'claim_blocker': 'No kilometres were entered for this trip.',
        },
      ];
      await pump(tester, MyDayScreen(api: api, token: 't'));
      expect(
        find.text('No kilometres were entered for this trip.'),
        findsOneWidget,
      );
      expect(find.text('Claim travel'), findsNothing);
    },
  );

  testWidgets(
    'DEF-11: StandDiscoveryScreen and ManualLeadScreen pop session expiry on 401',
    (tester) async {
      final api = _UnauthorizedFieldApi();
      String? expiredMessage;
      const session = StaffSession(
        token: 'expired',
        name: 'Field Staff',
        mobile: '+919000000001',
        role: 'salesperson',
      );

      await pump(
        tester,
        Builder(
          builder: (context) => Scaffold(
            body: Column(
              children: [
                ElevatedButton(
                  onPressed: () async {
                    final res = await Navigator.of(context).push<Object>(
                      MaterialPageRoute<Object>(
                        builder: (_) =>
                            StandDiscoveryScreen(api: api, session: session),
                      ),
                    );
                    if (res is String) expiredMessage = res;
                  },
                  child: const Text('Open stands'),
                ),
                ElevatedButton(
                  onPressed: () async {
                    final res = await Navigator.of(context).push<Object>(
                      MaterialPageRoute<Object>(
                        builder: (_) => ManualLeadScreen(
                          api: api,
                          token: 'expired',
                          stands: const [],
                        ),
                      ),
                    );
                    if (res is String) expiredMessage = res;
                  },
                  child: const Text('Open manual lead'),
                ),
              ],
            ),
          ),
        ),
      );

      await tap(tester, 'Open stands');
      expect(expiredMessage, 'Please sign in again to continue.');

      expiredMessage = null;
      await tap(tester, 'Open manual lead');
      await tester.enterText(
        find.widgetWithText(TextFormField, 'Driver name'),
        'Ramesh',
      );
      await tester.enterText(
        find.widgetWithText(TextFormField, 'Mobile number'),
        '9876543210',
      );
      await tester.ensureVisible(find.text('Save lead'));
      await tester.pumpAndSettle();
      await tap(tester, 'Save lead');
      expect(expiredMessage, 'Please sign in again to continue.');
    },
  );

  test('DEF-14: UdoApi preserves safe server messages on 403/503 and hides SQL traces', () async {
    await HttpOverrides.runWithHttpOverrides(() async {
      final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
      addTearDown(server.close);
      var call = 0;
      server.listen((request) async {
        call++;
        if (call == 1) {
          request.response
            ..statusCode = HttpStatus.forbidden
            ..headers.contentType = ContentType.json
            ..write(
              '{"message":"SQLSTATE[42S02]: Table not found in /var/www/vendor/laravel.php"}',
            );
        } else if (call == 2) {
          request.response
            ..statusCode = HttpStatus.forbidden
            ..headers.contentType = ContentType.json
            ..write(
              '{"message":"You cannot update another salesperson\'s task."}',
            );
        } else if (call == 3) {
          request.response
            ..statusCode = HttpStatus.serviceUnavailable
            ..headers.contentType = ContentType.json
            ..write('{"message":"Travel claims are temporarily closed."}');
        } else {
          request.response
            ..statusCode = call == 4 ? 401 : 500
            ..headers.contentType = ContentType.json
            ..write(
              call == 4
                  ? '{"message":{"reason":"expired"}}'
                  : '{"message":"backend service on private-host failed"}',
            );
        }
        await request.response.close();
      });

      final api = UdoApi('http://127.0.0.1:${server.port}');
      await expectLater(
        () => api.fetchStand('t', 1),
        throwsA(
          isA<UdoApiException>()
              .having((e) => e.status, 'status', 403)
              .having(
                (e) => e.message,
                'message',
                'This account cannot access this action.',
              ),
        ),
      );
      await expectLater(
        () => api.fetchStand('t', 1),
        throwsA(
          isA<UdoApiException>().having(
            (e) => e.message,
            'message',
            "You cannot update another salesperson's task.",
          ),
        ),
      );
      await expectLater(
        () => api.fetchStand('t', 1),
        throwsA(
          isA<UdoApiException>().having(
            (e) => e.message,
            'message',
            'Travel claims are temporarily closed.',
          ),
        ),
      );
      for (final expected in [
        'Please sign in again to continue.',
        'The request could not be completed.',
      ]) {
        await expectLater(
          api.fetchStand('t', 1),
          throwsA(
            isA<UdoApiException>().having(
              (e) => e.message,
              'message',
              expected,
            ),
          ),
        );
      }
    }, _RealHttpOverrides());
  });
}

class _RealHttpOverrides extends HttpOverrides {}

class _UnauthorizedFieldApi extends _FieldApi {
  @override
  Future<PaginatedResult<AutoStand>> fetchStands(
    String token, {
    String? query,
    String? category,
    int page = 1,
  }) async =>
      throw const UdoApiException('Please sign in again to continue.', 401);

  @override
  Future<LeadRecord> saveManualLead(
    String token,
    Map<String, dynamic> input, {
    int? leadId,
  }) async =>
      throw const UdoApiException('Please sign in again to continue.', 401);
}
