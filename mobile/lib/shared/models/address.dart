import 'geo_reference.dart';
import 'place_selection.dart';

class Address {
  const Address({
    required this.id,
    this.label,
    this.zoneId,
    this.fullAddress,
    this.landmark,
    this.contactPhone,
    this.latitude,
    this.longitude,
    this.city,
    this.area,
    this.geo,
    this.place,
    this.needsReview = false,
    this.precisionLow = false,
    this.precisionM,
    this.coordinateSource,
    this.isDefault = false,
    this.createdAt,
    this.updatedAt,
  });

  final String id;
  final String? label;
  final String? zoneId;
  final String? fullAddress;
  final String? landmark;
  final String? contactPhone;
  final double? latitude;
  final double? longitude;
  final String? city;
  final String? area;
  final GeoReferenceSelection? geo;
  final PlaceSelection? place;

  /// Ancienne position non vérifiée : le serveur utilise alors le centre
  /// officiel du lieu structuré et signale un « tarif estimé ».
  final bool needsReview;
  final bool precisionLow;
  final double? precisionM;
  final String? coordinateSource;
  final bool isDefault;
  final String? createdAt;
  final String? updatedAt;

  bool get hasCoordinates => latitude != null && longitude != null;

  bool get hasPlaceReference => place?.hasReference ?? false;

  /// Une adresse est facturable dès qu'un repère exact ou un lieu officiel
  /// est disponible : le serveur résout alors le centre administratif.
  bool get hasPosition => hasCoordinates || hasPlaceReference;

  bool get isEstimated => needsReview || precisionLow;

  factory Address.fromJson(Map<String, dynamic> json) => Address(
        id: _s(json['id']),
        label: json['label'] is String ? json['label'] as String : null,
        zoneId: json['zone_id'] is String ? json['zone_id'] as String : null,
        fullAddress: json['full_address'] is String ? json['full_address'] as String : null,
        landmark: json['landmark'] is String ? json['landmark'] as String : null,
        contactPhone: json['contact_phone'] is String ? json['contact_phone'] as String : null,
        latitude: _d(json['latitude']),
        longitude: _d(json['longitude']),
        city: json['city'] is String ? json['city'] as String : null,
        area: json['area'] is String ? json['area'] as String : null,
        geo: GeoReferenceSelection.fromApiPayload(json),
        place: json['place'] is Map
            ? PlaceSelection.fromJson(Map<String, dynamic>.from(json['place'] as Map))
            : null,
        needsReview: json['needs_review'] == true,
        precisionLow: json['precision_low'] == true,
        precisionM: _d(json['precision_m']),
        coordinateSource:
            json['coordinate_source'] is String ? json['coordinate_source'] as String : null,
        isDefault: json['is_default'] == true,
        createdAt: json['created_at'] is String ? json['created_at'] as String : null,
        updatedAt: json['updated_at'] is String ? json['updated_at'] as String : null,
      );
}

String _s(dynamic value, [String fallback = '']) => value is String ? value : fallback;

double? _d(dynamic value) {
  if (value is num) {
    return value.toDouble();
  }
  if (value is String) {
    return double.tryParse(value);
  }
  return null;
}