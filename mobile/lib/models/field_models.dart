import 'dart:typed_data';

class CoverageFigure {
  const CoverageFigure({required this.label, required this.value, this.target});

  factory CoverageFigure.fromJson(Map<String, dynamic> json) => CoverageFigure(
    label: json['label'] as String,
    value: (json['value'] as num).toInt(),
    target: (json['target'] as num?)?.toInt(),
  );

  final String label;
  final int value;
  final int? target;
}

class CustomerVisitRecord {
  const CustomerVisitRecord({
    required this.id,
    required this.visitedAtIst,
    this.salespersonName,
    this.lat,
    this.lng,
    this.notes,
  });

  factory CustomerVisitRecord.fromJson(Map<String, dynamic> json) =>
      CustomerVisitRecord(
        id: (json['id'] as num).toInt(),
        visitedAtIst: json['visited_at_ist'] as String? ?? '',
        salespersonName: (json['salesperson'] as Map?)?['name'] as String?,
        lat: (json['lat'] as num?)?.toDouble(),
        lng: (json['lng'] as num?)?.toDouble(),
        notes: json['notes'] as String?,
      );

  final int id;
  final String visitedAtIst;
  final String? salespersonName;
  final double? lat;
  final double? lng;
  final String? notes;
}

class CustomerRecord {
  const CustomerRecord({
    required this.id,
    required this.name,
    this.mobile,
    this.address,
    this.standName,
    this.allocatedFor,
    this.lastVisitAt,
    this.distanceKm,
    this.visits = const [],
  });

  factory CustomerRecord.fromJson(Map<String, dynamic> json) => CustomerRecord(
    id: (json['id'] as num).toInt(),
    name: json['name'] as String,
    mobile: json['mobile'] as String?,
    address: json['address'] as String?,
    standName: (json['stand'] as Map?)?['name'] as String?,
    allocatedFor: json['allocated_for'] as String?,
    lastVisitAt: json['last_visit_at'] as String?,
    distanceKm: (json['distance_km'] as num?)?.toDouble(),
    visits: (json['visits'] as List<dynamic>? ?? const [])
        .map(
          (visit) =>
              CustomerVisitRecord.fromJson(visit as Map<String, dynamic>),
        )
        .toList(growable: false),
  );

  final int id;
  final String name;
  final String? mobile;
  final String? address;
  final String? standName;
  final String? allocatedFor;
  final String? lastVisitAt;
  final double? distanceKm;
  final List<CustomerVisitRecord> visits;
}

/// The options an admin has switched on in Targets & rules.
class FieldSetup {
  const FieldSetup({
    this.attendanceMarkedAt,
    this.attendanceBlocker,
    this.showroomName,
    this.locationEnabled = false,
    this.visitRequiresLocation = false,
    this.nearMeRadiusKm,
    this.workTypes = const {},
    this.enterKilometres = false,
    this.vehicleTypes = const [],
    this.requiredProof = const [],
  });

  factory FieldSetup.fromJson(Map<String, dynamic> json) => FieldSetup(
    attendanceMarkedAt:
        (json['attendance'] as Map?)?['marked_at_ist'] as String?,
    attendanceBlocker: json['attendance_blocker'] as String?,
    showroomName: (json['showroom'] as Map?)?['name'] as String?,
    locationEnabled: json['location_enabled'] as bool? ?? false,
    visitRequiresLocation: json['visit_requires_location'] as bool? ?? false,
    nearMeRadiusKm: (json['near_me_radius_km'] as num?)?.toDouble(),
    workTypes: Map<String, String>.from(json['work_types'] as Map),
    enterKilometres: json['enter_kilometres'] as bool? ?? false,
    vehicleTypes: List<String>.from(json['vehicle_types'] as List),
    requiredProof: List<String>.from(json['required_proof'] as List),
  );

  final String? attendanceMarkedAt;
  final String? attendanceBlocker;
  final String? showroomName;
  final bool locationEnabled;
  final bool visitRequiresLocation;
  final double? nearMeRadiusKm;
  final Map<String, String> workTypes;
  final bool enterKilometres;
  final List<String> vehicleTypes;
  final List<String> requiredProof;
}

class TravelClaimRecord {
  const TravelClaimRecord({
    required this.status,
    required this.statusLabel,
    required this.amount,
    this.decisionReason,
  });

  factory TravelClaimRecord.fromJson(Map<String, dynamic> json) =>
      TravelClaimRecord(
        status: json['status'] as String,
        statusLabel: json['status_label'] as String,
        amount: json['amount'] as String,
        decisionReason: json['decision_reason'] as String?,
      );

  final String status;
  final String statusLabel;
  final String amount;
  final String? decisionReason;
}

class WorkActivityRecord {
  const WorkActivityRecord({
    required this.id,
    required this.typeLabel,
    required this.happenedAtIst,
    this.transport,
    this.customerName,
    this.kilometres,
    this.lat,
    this.lng,
    this.notes,
    this.canClaim = false,
    this.claim,
  });

  factory WorkActivityRecord.fromJson(Map<String, dynamic> json) =>
      WorkActivityRecord(
        id: (json['id'] as num).toInt(),
        typeLabel: json['type_label'] as String,
        happenedAtIst: json['happened_at_ist'] as String? ?? '',
        transport: json['transport'] as String?,
        customerName: (json['customer'] as Map?)?['name'] as String?,
        kilometres: (json['kilometres'] as num?)?.toDouble(),
        lat: (json['lat'] as num?)?.toDouble(),
        lng: (json['lng'] as num?)?.toDouble(),
        notes: json['notes'] as String?,
        canClaim: json['can_claim'] as bool? ?? false,
        claim: json['claim'] == null
            ? null
            : TravelClaimRecord.fromJson(json['claim'] as Map<String, dynamic>),
      );

  final int id;
  final String typeLabel;
  final String happenedAtIst;
  final String? transport;
  final String? customerName;
  final double? kilometres;
  final double? lat;
  final double? lng;
  final String? notes;
  final bool canClaim;
  final TravelClaimRecord? claim;
}

class ProofFile {
  const ProofFile({
    required this.name,
    required this.mimeType,
    required this.bytes,
  });

  final String name;
  final String mimeType;
  final Uint8List bytes;
}
