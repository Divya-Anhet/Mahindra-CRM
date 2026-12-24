import 'package:cai_mahindra_udo/api/udo_api.dart';
import 'package:cai_mahindra_udo/screens/customers_screen.dart';
import 'package:cai_mahindra_udo/screens/my_day_screen.dart';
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
    setup['attendance'] = {'marked_at_ist': '24 Dec 2026, 09:30 AM IST'};
  }

  @override
  Future<PaginatedResult<WorkActivityRecord>> fetchWorkActivities(
    String token, {
    int page = 1,
  }) async => PaginatedResult(
    items: [
      WorkActivityRecord.fromJson({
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
      }),
    ],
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
    expect((activityId, vehicleType), (4, 'Car'));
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

  Future<void> pump(WidgetTester tester, Widget screen) async {
    tester.view
      ..devicePixelRatio = 1
      ..physicalSize = const Size(393, 1400);
    addTearDown(tester.view.reset);
    final messenger = tester.binding.defaultBinaryMessenger;
    messenger.setMockMethodCallHandler(location, (_) async => position);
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

  setUp(() => position = {'lat': 11.0, 'lng': 77.0});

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

  testWidgets('records a visit and warns when location is unavailable', (
    tester,
  ) async {
    position = null;
    final api = _FieldApi();
    await pump(tester, CustomersScreen(api: api, token: 't'));
    await tap(tester, 'Example Customer');
    await tap(tester, 'Record visit');
    await tester.enterText(
      find.widgetWithText(TextFormField, 'Notes (optional)'),
      'Met at the stand',
    );
    await tap(tester, 'Save');
    expect(find.textContaining('will not count'), findsOneWidget);
    expect(api.visits, isEmpty);
    await tap(tester, 'Save without location');
    expect(api.visits.single['notes'], 'Met at the stand');
    expect(find.textContaining('Location not recorded'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
