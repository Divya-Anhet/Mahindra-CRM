class StaffSession {
  const StaffSession({
    this.id,
    required this.token,
    required this.name,
    required this.mobile,
    required this.role,
  });

  factory StaffSession.fromJson(Map<String, dynamic> data) {
    final user = data['user'] as Map<String, dynamic>;
    return StaffSession(
      id: (user['id'] as num?)?.toInt(),
      token: data['token'] as String,
      name: user['name'] as String,
      mobile: user['mobile'] as String,
      role: user['role'] as String,
    );
  }

  final int? id;
  final String token;
  final String name;
  final String mobile;
  final String role;
}

class AutoStand {
  const AutoStand({
    required this.id,
    required this.name,
    required this.locality,
    required this.autoCount,
    required this.active,
    this.customerCount,
    this.lat,
    this.lng,
    this.notes,
    this.category,
    this.lastVisitAt,
  });

  factory AutoStand.fromJson(Map<String, dynamic> json) {
    return AutoStand(
      id: (json['id'] as num).toInt(),
      name: json['name'] as String,
      locality: json['locality'] as String,
      autoCount: (json['auto_count'] as num).toInt(),
      customerCount: (json['customer_count'] as num?)?.toInt(),
      active: json['active'] as bool? ?? true,
      lat: (json['lat'] as num?)?.toDouble(),
      lng: (json['lng'] as num?)?.toDouble(),
      notes: json['notes'] as String?,
      category: json['category'] as String?,
      lastVisitAt: json['last_visit_at'] as String?,
    );
  }

  final int id;
  final String name;
  final String locality;
  final int autoCount;
  final int? customerCount;
  final bool active;
  final double? lat;
  final double? lng;
  final String? notes;
  final String? category;
  final String? lastVisitAt;
}

class VisitRecord {
  const VisitRecord({
    required this.id,
    required this.salespersonId,
    required this.standId,
    required this.durationSeconds,
    required this.durationMinutes,
    required this.leadsCount,
    this.standName,
    this.standLocality,
    this.startedAt,
    this.endedAt,
    this.startedAtIst,
    this.endedAtIst,
    this.notes,
  });

  factory VisitRecord.fromJson(Map<String, dynamic> json) {
    final stand = json['stand'] as Map<String, dynamic>?;
    return VisitRecord(
      id: (json['id'] as num).toInt(),
      salespersonId: (json['salesperson_id'] as num).toInt(),
      standId: (json['stand_id'] as num).toInt(),
      standName: stand?['name'] as String?,
      standLocality: stand?['locality'] as String?,
      startedAt: json['started_at'] as String?,
      endedAt: json['ended_at'] as String?,
      startedAtIst: json['started_at_ist'] as String?,
      endedAtIst: json['ended_at_ist'] as String?,
      durationSeconds: (json['duration_seconds'] as num?)?.toInt() ?? 0,
      durationMinutes: (json['duration_minutes'] as num?)?.toInt() ?? 0,
      leadsCount: (json['leads_count'] as num?)?.toInt() ?? 0,
      notes: json['notes'] as String?,
    );
  }

  final int id;
  final int salespersonId;
  final int standId;
  final String? standName;
  final String? standLocality;
  final String? startedAt;
  final String? endedAt;
  final String? startedAtIst;
  final String? endedAtIst;
  final int durationSeconds;
  final int durationMinutes;
  final int leadsCount;
  final String? notes;

  bool get isOpen => endedAt == null;
}

class QrTokenIssue {
  const QrTokenIssue({
    required this.qrUrl,
    required this.publicId,
    required this.issuedAt,
    required this.expiresAt,
    this.issuedAtIst,
    this.expiresAtIst,
  });

  factory QrTokenIssue.fromJson(Map<String, dynamic> json) {
    return QrTokenIssue(
      qrUrl: json['qr_url'] as String,
      publicId: json['public_id'] as String,
      issuedAt: json['issued_at'] as String,
      expiresAt: json['expires_at'] as String,
      issuedAtIst: json['issued_at_ist'] as String?,
      expiresAtIst: json['expires_at_ist'] as String?,
    );
  }

  final String qrUrl;
  final String publicId;
  final String issuedAt;
  final String expiresAt;
  final String? issuedAtIst;
  final String? expiresAtIst;
}

class QrCodeMetadata {
  const QrCodeMetadata({
    required this.publicId,
    required this.revoked,
    this.issuedAt,
    this.expiresAt,
    this.issuedAtIst,
    this.expiresAtIst,
    this.revokedAt,
    this.revokedReason,
  });

  factory QrCodeMetadata.fromJson(Map<String, dynamic> json) {
    return QrCodeMetadata(
      publicId: json['public_id'] as String,
      revoked: json['revoked'] as bool? ?? false,
      issuedAt: json['issued_at'] as String?,
      expiresAt: json['expires_at'] as String?,
      issuedAtIst: json['issued_at_ist'] as String?,
      expiresAtIst: json['expires_at_ist'] as String?,
      revokedAt: json['revoked_at'] as String?,
      revokedReason: json['revoked_reason'] as String?,
    );
  }

  final String publicId;
  final bool revoked;
  final String? issuedAt;
  final String? expiresAt;
  final String? issuedAtIst;
  final String? expiresAtIst;
  final String? revokedAt;
  final String? revokedReason;
}

class TestDriveInfo {
  const TestDriveInfo({
    required this.id,
    this.showroomName,
    this.showroomAddress,
    this.date,
    this.timeSlot,
    this.confirmationStatus,
    this.attendance,
    this.bookedAt,
    this.attendedAt,
  });

  factory TestDriveInfo.fromJson(Map<String, dynamic> json) {
    final showroom = json['showroom'] as Map<String, dynamic>?;
    return TestDriveInfo(
      id: (json['id'] as num).toInt(),
      showroomName: showroom?['name'] as String?,
      showroomAddress: showroom?['address'] as String?,
      date: json['date'] as String?,
      timeSlot: json['time_slot'] as String?,
      confirmationStatus: json['confirmation_status'] as String?,
      attendance: json['attendance'] as String?,
      bookedAt: json['booked_at'] as String?,
      attendedAt: json['attended_at'] as String?,
    );
  }

  final int id;
  final String? showroomName;
  final String? showroomAddress;
  final String? date;
  final String? timeSlot;
  final String? confirmationStatus;
  final String? attendance;
  final String? bookedAt;
  final String? attendedAt;
}

class LeadRecord {
  const LeadRecord({
    this.classificationLabel,
    this.driverVehicleDetails,
    this.locationDescription,
    this.coordinates,
    this.phoneFollowUpStatus,
    required this.id,
    required this.name,
    required this.waNumber,
    required this.language,
    required this.source,
    required this.status,
    this.standId,
    this.standName,
    this.standLocality,
    this.salespersonId,
    this.visitId,
    this.modelName,
    this.referrerName,
    this.testDrive,
    this.messageStatus,
    this.messagePurpose,
    this.consentGrantedAtIst,
    this.consentWithdrawnAtIst,
    this.lastActivityAt,
    this.createdAt,
  });

  factory LeadRecord.fromJson(Map<String, dynamic> json) {
    final stand = json['stand'] as Map<String, dynamic>?;
    final model = json['model'] as Map<String, dynamic>?;
    final drive = json['test_drive'] as Map<String, dynamic>?;
    final latitude = _leadCoordinate(json['latitude'], 90);
    final longitude = _leadCoordinate(json['longitude'], 180);
    return LeadRecord(
      classificationLabel: json['classification_label'] as String?,
      driverVehicleDetails: (json['driver_vehicle_details'] as Map?)
          ?.cast<String, dynamic>(),
      locationDescription: switch (json['location_description']) {
        final String description when description.trim().isNotEmpty =>
          description.trim(),
        _ => null,
      },
      coordinates: latitude != null && longitude != null
          ? (latitude: latitude, longitude: longitude)
          : null,
      phoneFollowUpStatus: json['phone_follow_up_status'] as String?,
      id: (json['id'] as num).toInt(),
      name: json['name'] as String,
      waNumber: json['wa_number'] as String? ?? 'Unavailable',
      language: json['language'] as String? ?? 'en',
      source: json['source'] as String? ?? 'qr',
      status: json['status'] as String? ?? 'new',
      standId: (json['stand_id'] as num?)?.toInt(),
      standName: stand?['name'] as String?,
      standLocality: stand?['locality'] as String?,
      salespersonId: (json['salesperson_id'] as num?)?.toInt(),
      visitId: (json['visit_id'] as num?)?.toInt(),
      modelName: model?['display_name'] as String?,
      referrerName: json['referrer_name'] as String?,
      testDrive: drive != null ? TestDriveInfo.fromJson(drive) : null,
      messageStatus: json['message_status'] as String?,
      messagePurpose: json['message_purpose'] as String?,
      consentGrantedAtIst: json['consent_granted_at_ist'] as String?,
      consentWithdrawnAtIst: json['consent_withdrawn_at_ist'] as String?,
      lastActivityAt: json['last_activity_at'] as String?,
      createdAt: json['created_at'] as String?,
    );
  }

  final int id;
  final String name;
  final String waNumber;
  final String language;
  final String source;
  final String status;
  final int? standId;
  final String? standName;
  final String? standLocality;
  final int? salespersonId;
  final int? visitId;
  final String? modelName;
  final String? referrerName;
  final TestDriveInfo? testDrive;
  final String? messageStatus;
  final String? messagePurpose;
  final String? consentGrantedAtIst;
  final String? consentWithdrawnAtIst;
  final String? lastActivityAt;
  final String? createdAt;
  final String? classificationLabel;
  final Map<String, dynamic>? driverVehicleDetails;
  final String? locationDescription;
  final ({double latitude, double longitude})? coordinates;
  final String? phoneFollowUpStatus;

  static double? _leadCoordinate(Object? input, double limit) {
    final value = switch (input) {
      final num number => number.toDouble(),
      final String text => double.tryParse(text),
      _ => null,
    };
    return value != null && value.isFinite && value.abs() <= limit
        ? value
        : null;
  }
}

class FollowUpTask {
  const FollowUpTask({
    required this.id,
    required this.subject,
    required this.status,
    required this.escalated,
    required this.canEscalate,
    this.requiresOutcome = false,
    this.leadName,
    this.dueAt,
    this.remarks,
  });

  factory FollowUpTask.fromJson(Map<String, dynamic> json) => FollowUpTask(
    id: (json['id'] as num).toInt(),
    subject: json['subject'] as String,
    status: json['status'] as String,
    escalated: json['escalated_at'] != null,
    canEscalate:
        json['can_escalate'] as bool? ??
        (json['manager_id'] != null && json['escalated_at'] == null),
    requiresOutcome:
        json['requires_outcome'] == true ||
        (json['automation_key'] as String? ?? '').startsWith(
          'customer_request:',
        ),
    leadName: (json['lead'] as Map?)?['name'] as String?,
    dueAt: DateTime.tryParse(json['due_at'] as String? ?? ''),
    remarks: json['remarks'] as String?,
  );

  final int id;
  final String subject;
  final String status;
  final bool escalated;
  final bool canEscalate;
  final bool requiresOutcome;
  final String? leadName;
  final DateTime? dueAt;
  final String? remarks;
}

class PaginatedResult<T> {
  const PaginatedResult({
    required this.items,
    required this.currentPage,
    required this.lastPage,
    required this.total,
  });

  final List<T> items;
  final int currentPage;
  final int lastPage;
  final int total;

  bool get hasMore => currentPage < lastPage;
}

class WhatsAppFollowUpTask {
  const WhatsAppFollowUpTask({
    required this.id,
    required this.leadId,
    required this.purpose,
  });

  factory WhatsAppFollowUpTask.fromJson(Map<String, dynamic> json) =>
      WhatsAppFollowUpTask(
        id: json['id'] as int,
        leadId: json['lead_id'] as int,
        purpose: json['purpose'] as String,
      );

  final int id;
  final int leadId;
  final String purpose;

  String get title => switch (purpose) {
    'purchase_interest' => 'Purchase follow-up',
    'test_drive_response' => 'Test drive follow-up',
    'finance_assistance' => 'Finance follow-up',
    _ => 'WhatsApp follow-up',
  };
}

class StaffNotification {
  const StaffNotification({
    required this.id,
    required this.leadId,
    required this.type,
    required this.subject,
    required this.createdAt,
    required this.isRead,
    this.callbackPhone,
  });

  factory StaffNotification.fromJson(Map<String, dynamic> json) =>
      StaffNotification(
        id: (json['id'] as num).toInt(),
        leadId: (json['lead_id'] as num?)?.toInt(),
        type: json['type'] as String,
        subject: json['subject'] as String,
        createdAt: DateTime.tryParse(json['created_at'] as String? ?? ''),
        isRead: json['read_at'] != null,
        callbackPhone: json['callback_phone'] as String?,
      );

  final int id;
  final int? leadId;
  final String type;
  final String subject;
  final DateTime? createdAt;
  final bool isRead;
  final String? callbackPhone;
}

class DashboardStandOption {
  const DashboardStandOption({
    required this.id,
    required this.name,
    required this.locality,
  });

  factory DashboardStandOption.fromJson(Map<String, dynamic> json) =>
      DashboardStandOption(
        id: (json['id'] as num).toInt(),
        name: json['name'] as String,
        locality: json['locality'] as String? ?? '',
      );

  final int id;
  final String name;
  final String locality;
}

class SalespersonDashboard {
  const SalespersonDashboard({
    required this.standId,
    required this.totalLeads,
    required this.todayLeads,
    required this.todayTestDrives,
    required this.upcomingTestDrives,
    required this.totalReferrals,
    required this.todayLabel,
    required this.updatedAtIst,
    required this.stands,
    this.vehicleBrands = const [],
    this.fieldCoverage = const [],
  });

  factory SalespersonDashboard.fromJson(Map<String, dynamic> json) {
    final rawStands = json['stands'] as List<dynamic>? ?? const [];
    final rawBrands = json['vehicle_brands'] as List<dynamic>? ?? const [];
    return SalespersonDashboard(
      standId: (json['stand_id'] as num?)?.toInt(),
      totalLeads: (json['total_leads'] as num?)?.toInt() ?? 0,
      todayLeads: (json['today_leads'] as num?)?.toInt() ?? 0,
      todayTestDrives: (json['today_test_drives'] as num?)?.toInt() ?? 0,
      upcomingTestDrives: (json['upcoming_test_drives'] as num?)?.toInt() ?? 0,
      totalReferrals: (json['total_referrals'] as num?)?.toInt() ?? 0,
      todayLabel: json['today_label'] as String? ?? 'Today',
      updatedAtIst: json['updated_at_ist'] as String? ?? '',
      stands: rawStands
          .map(
            (item) =>
                DashboardStandOption.fromJson(item as Map<String, dynamic>),
          )
          .toList(growable: false),
      vehicleBrands: rawBrands
          .whereType<String>()
          .map((item) => item.trim())
          .where((item) => item.isNotEmpty)
          .toList(growable: false),
      fieldCoverage: (json['field_coverage'] as List<dynamic>? ?? const [])
          .map((item) => CoverageFigure.fromJson(item as Map<String, dynamic>))
          .toList(growable: false),
    );
  }

  final int? standId;
  final int totalLeads;
  final int todayLeads;
  final int todayTestDrives;
  final int upcomingTestDrives;
  final int totalReferrals;
  final String todayLabel;
  final String updatedAtIst;
  final List<DashboardStandOption> stands;
  final List<String> vehicleBrands;
  final List<CoverageFigure> fieldCoverage;
}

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
          (item) => CustomerVisitRecord.fromJson(item as Map<String, dynamic>),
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

/// The options the admin has switched on for field work.
class FieldSetup {
  const FieldSetup({
    required this.workTypes,
    this.attendanceMarkedAt,
    this.attendanceDistanceMetres,
    this.attendanceBlocker,
    this.showroomName,
    this.showroomLat,
    this.showroomLng,
    this.attendanceRadiusMetres,
    this.locationEnabled = false,
    this.visitRequiresLocation = false,
    this.nearMeRadiusKm,
    this.enterKilometres = false,
    this.claimsOpen = false,
    this.vehicleTypes = const [],
    this.requiredProof = const [],
  });

  factory FieldSetup.fromJson(Map<String, dynamic> json) {
    final showroom = json['showroom'] as Map?;
    return FieldSetup(
      workTypes: (json['work_types'] as Map).cast<String, String>(),
      attendanceMarkedAt:
          (json['attendance'] as Map?)?['marked_at_ist'] as String?,
      attendanceDistanceMetres:
          ((json['attendance'] as Map?)?['distance_metres'] as num?)?.toInt(),
      attendanceBlocker: json['attendance_blocker'] as String?,
      showroomName: showroom?['name'] as String?,
      showroomLat: (showroom?['lat'] as num?)?.toDouble(),
      showroomLng: (showroom?['lng'] as num?)?.toDouble(),
      attendanceRadiusMetres: (json['attendance_radius_metres'] as num?)
          ?.toInt(),
      locationEnabled: json['location_enabled'] == true,
      visitRequiresLocation: json['visit_requires_location'] == true,
      nearMeRadiusKm: (json['near_me_radius_km'] as num?)?.toDouble(),
      enterKilometres: json['enter_kilometres'] == true,
      claimsOpen: json['claims_open'] == true,
      vehicleTypes: (json['vehicle_types'] as List<dynamic>).cast<String>(),
      requiredProof: (json['required_proof'] as List<dynamic>).cast<String>(),
    );
  }

  final Map<String, String> workTypes;
  final String? attendanceMarkedAt;
  final int? attendanceDistanceMetres;
  final String? attendanceBlocker;
  final String? showroomName;
  final double? showroomLat;
  final double? showroomLng;
  final int? attendanceRadiusMetres;
  final bool locationEnabled;
  final bool visitRequiresLocation;
  final double? nearMeRadiusKm;
  final bool enterKilometres;
  final bool claimsOpen;
  final List<String> vehicleTypes;
  final List<String> requiredProof;

  bool get hasShowroomGeofence =>
      showroomLat != null &&
      showroomLng != null &&
      attendanceRadiusMetres != null;
}

class TravelClaimRecord {
  const TravelClaimRecord({
    required this.amount,
    required this.status,
    required this.statusLabel,
    this.decisionReason,
  });

  factory TravelClaimRecord.fromJson(Map<String, dynamic> json) =>
      TravelClaimRecord(
        amount: json['amount'] as String,
        status: json['status'] as String,
        statusLabel: json['status_label'] as String,
        decisionReason: json['decision_reason'] as String?,
      );

  final String amount;
  final String status;
  final String statusLabel;
  final String? decisionReason;
}

class WorkActivityRecord {
  const WorkActivityRecord({
    required this.id,
    required this.typeLabel,
    required this.happenedAtIst,
    required this.canClaim,
    this.transport,
    this.customerName,
    this.kilometres,
    this.lat,
    this.lng,
    this.notes,
    this.claim,
    this.claimBlocker,
    this.claimVehicleTypes,
    this.claimRequiredProof,
    this.claimRatePerKm,
  });

  factory WorkActivityRecord.fromJson(Map<String, dynamic> json) {
    final policy = json['claim_policy'] as Map?;
    return WorkActivityRecord(
      id: (json['id'] as num).toInt(),
      typeLabel: json['type_label'] as String,
      happenedAtIst: json['happened_at_ist'] as String? ?? '',
      canClaim: json['can_claim'] == true,
      transport: json['transport'] as String?,
      customerName: (json['customer'] as Map?)?['name'] as String?,
      kilometres: (json['kilometres'] as num?)?.toDouble(),
      lat: (json['lat'] as num?)?.toDouble(),
      lng: (json['lng'] as num?)?.toDouble(),
      notes: json['notes'] as String?,
      claim: json['claim'] == null
          ? null
          : TravelClaimRecord.fromJson(json['claim'] as Map<String, dynamic>),
      claimBlocker: json['claim_blocker'] as String?,
      claimVehicleTypes: (policy?['vehicle_types'] as List<dynamic>?)
          ?.cast<String>(),
      claimRequiredProof: (policy?['required_proof'] as List<dynamic>?)
          ?.cast<String>(),
      claimRatePerKm: policy?['rate_per_km']?.toString(),
    );
  }

  final int id;
  final String typeLabel;
  final String happenedAtIst;
  final bool canClaim;
  final String? transport;
  final String? customerName;
  final double? kilometres;
  final double? lat;
  final double? lng;
  final String? notes;
  final TravelClaimRecord? claim;
  final String? claimBlocker;
  final List<String>? claimVehicleTypes;
  final List<String>? claimRequiredProof;
  final String? claimRatePerKm;
}

class ProofFile {
  const ProofFile({
    required this.name,
    required this.mimeType,
    required this.bytes,
  });

  final String name;
  final String mimeType;
  final List<int> bytes;
}
