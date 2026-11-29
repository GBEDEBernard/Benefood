import 'package:flutter_test/flutter_test.dart';

import 'package:beninfood/shared/models/address.dart';
import 'package:beninfood/shared/models/geo_reference.dart';
import 'package:beninfood/shared/models/vendor.dart';

void main() {
  test('address exposes a pinned position and recipient phone', () {
    final address = Address.fromJson({
      'id': 'addr-1',
      'full_address': 'Rue 12, Cadjèhoun',
      'landmark': 'Face à la pharmacie',
      'contact_phone': '+22997000123',
      'latitude': 6.3654321,
      'longitude': 2.3912345,
      'city': 'Cotonou',
    });

    expect(address.hasCoordinates, isTrue);
    expect(address.contactPhone, '+22997000123');
    expect(address.latitude, 6.3654321);
    expect(address.longitude, 2.3912345);
  });

  test('address without GPS is flagged as incomplete', () {
    final address = Address.fromJson({
      'id': 'addr-2',
      'full_address': 'Adresse historique',
    });

    expect(address.hasCoordinates, isFalse);
  });

  test('vendor parses shop and pickup coordinates', () {
    final vendor = Vendor.fromJson({
      'id': 'vendor-1',
      'business_name': 'Chez Awa',
      'latitude': 6.3684,
      'longitude': 2.4221,
      'pickup_latitude': 6.3700,
      'pickup_longitude': 2.4250,
    });

    expect(vendor.latitude, 6.3684);
    expect(vendor.longitude, 2.4221);
    expect(vendor.pickupLatitude, 6.3700);
    expect(vendor.pickupLongitude, 2.4250);
    expect(vendor.hasPickupPin, isTrue);
  });

  test('address has a position through an official place without GPS', () {
    final address = Address.fromJson({
      'id': 'addr-3',
      'needs_review': true,
      'precision_low': true,
      'place': {
        'pays': 'BJ',
        'commune_id': 20,
        'quartier_id': 1293,
        'quartier_nom': 'Godomey-Togoudo',
      },
    });

    expect(address.hasCoordinates, isFalse);
    expect(address.hasPlaceReference, isTrue);
    expect(address.hasPosition, isTrue);
    expect(address.isEstimated, isTrue);
  });

  test('address without coordinates nor official place has no position', () {
    final address = Address.fromJson({
      'id': 'addr-4',
      'city': 'Cotonou',
    });

    expect(address.hasPosition, isFalse);
    expect(address.isEstimated, isFalse);
  });

  test('vendor without coordinates advertises a missing pickup pin', () {
    final vendor = Vendor.fromJson({
      'id': 'vendor-2',
      'business_name': 'Chez sans pin',
      'city': 'Cotonou',
    });

    expect(vendor.hasPickupPin, isFalse);
  });

  test('reverse place exposes locality id and precision metadata', () {
    final place = GeoPlace.fromJson({
      'kind': 'division',
      'id': 148,
      'name': 'Godomey',
      'locality_kind': 'quartier',
      'path': ['Bénin', 'Atlantique', 'Abomey-Calavi', 'Godomey'],
      'distance_m': 12.5,
      'components': {
        'commune_id': 20,
        'commune': 'Abomey-Calavi',
        'locality_id': 1293,
        'locality': 'Godomey-Togoudo',
        'precision_level': 'locality',
        'precision_m': 25,
      },
    });

    expect(place.localityId, '1293');
    expect(place.isLocality, isFalse);
    expect(place.componentId('commune'), '20');
    expect(place.precisionLevel, 'locality');
    expect(place.precisionM, 25);
    expect(place.distanceM, 12.5);
  });
}
