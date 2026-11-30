import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:geolocator/geolocator.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:beninfood/core/config/app_config.dart';
import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/core/i18n/app_localizations.dart';
import 'package:beninfood/core/services/location_service.dart';
import 'package:beninfood/shared/models/geo_reference.dart';
import 'package:beninfood/shared/models/place_selection.dart';
import 'package:beninfood/shared/widgets/city_area_picker.dart';

class _NoopTokenStore implements TokenStore {
  @override
  Future<String?> readToken() async => null;

  @override
  Future<String?> readRefreshToken() async => null;

  @override
  Future<void> write(Map<String, dynamic> authPayload) async {}

  @override
  Future<void> clear() async {}
}

const _headers = {'content-type': 'application/json'};

Map<String, dynamic> _division(
  int id,
  int parentId,
  String level,
  String name,
) => {
  'id': id,
  'country_id': 1,
  'parent_id': parentId,
  'level': level,
  'code': null,
  'name': name,
  'path': ['Bénin', 'Département', name],
  'label': 'Bénin / $name',
};

MarketplaceApi _api() {
  final client = MockClient((request) async {
    final query = request.url.queryParameters;
    final body = <String, dynamic>{};

    if (request.url.path.endsWith('/geo/countries')) {
      body['data'] = [
        {
          'id': 1,
          'code': 'BJ',
          'name': 'Bénin',
          'hierarchy': [
            {'slug': 'department', 'label': 'Département'},
            {'slug': 'commune', 'label': 'Commune'},
            {'slug': 'arrondissement', 'label': 'Arrondissement'},
          ],
          'locality_label': 'Village / quartier',
        },
      ];
    } else if (request.url.path.endsWith('/geo/divisions')) {
      final divisions = switch (query['level']) {
        'department' => [
          _division(1, 1, 'department', 'Littoral'),
          _division(2, 1, 'department', 'Zou'),
        ],
        'commune' when query['parent_id'] == '1' => [
          _division(10, 1, 'commune', 'Cotonou'),
        ],
        'commune' when query['parent_id'] == '2' => [
          _division(11, 2, 'commune', 'Abomey-Calavi'),
        ],
        'arrondissement' => [_division(100, 10, 'arrondissement', 'Fidjrossè')],
        _ => const <Map<String, dynamic>>[],
      };
      body['data'] = divisions;
      body['meta'] = {
        'current_page': 1,
        'last_page': 1,
        'per_page': 100,
        'total': divisions.length,
      };
    } else if (request.url.path.endsWith('/geo/localities')) {
      body['data'] = [
        {
          'id': 1000,
          'country_id': 1,
          'division_id': 100,
          'code': null,
          'name': 'Cadjèhoun-Gare',
          'kind': 'quartier',
          'latitude': 6.36,
          'longitude': 2.4,
        },
      ];
      body['meta'] = {
        'current_page': 1,
        'last_page': 1,
        'per_page': 100,
        'total': 1,
      };
    } else if (request.url.path.endsWith('/geo/search')) {
      body['data'] = [
        {
          'kind': 'locality',
          'id': 1000,
          'name': 'Calavi',
          'label': 'Calavi, Abomey-Calavi, Atlantique',
          'path': ['Bénin', 'Atlantique', 'Abomey-Calavi', 'Calavi'],
          'components': {'country': 'Bénin', 'commune': 'Abomey-Calavi'},
        },
      ];
    } else {
      return http.Response(
        jsonEncode({'message': 'Not found'}),
        404,
        headers: _headers,
      );
    }

    return http.Response(jsonEncode(body), 200, headers: _headers);
  });

  return MarketplaceApi(
    ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: client,
      baseUrl: 'http://api.test',
    ),
  );
}

/// API de test avec un `/geo/reverse` contrôlable (jamais de /locations).
MarketplaceApi _apiWithReverse(
  List<Map<String, dynamic>> reverseCalls, {
  double latitude = 6.36,
  double longitude = 2.40,
  String? locationSource,
  String kind = 'locality',
  List<Map<String, dynamic>>? candidates,
}) {
  final client = MockClient((request) async {
    final query = request.url.queryParameters;
    final body = <String, dynamic>{};

    if (request.url.path.endsWith('/geo/countries')) {
      body['data'] = [
        {
          'id': 1,
          'code': 'BJ',
          'name': 'Bénin',
          'hierarchy': [
            {'slug': 'department', 'label': 'Département'},
            {'slug': 'commune', 'label': 'Commune'},
            {'slug': 'arrondissement', 'label': 'Arrondissement'},
          ],
          'locality_label': 'Village / quartier',
        },
      ];
    } else if (request.url.path.endsWith('/geo/divisions')) {
      final divisions = switch (query['level']) {
        'department' => [
          _division(1, 1, 'department', 'Littoral'),
        ],
        'commune' => [_division(10, 1, 'commune', 'Cotonou')],
        'arrondissement' => [_division(100, 10, 'arrondissement', 'Fidjrossè')],
        _ => const <Map<String, dynamic>>[],
      };
      body['data'] = divisions;
      body['meta'] = {
        'current_page': 1,
        'last_page': 1,
        'per_page': 100,
        'total': divisions.length,
      };
    } else if (request.url.path.endsWith('/geo/localities')) {
      body['data'] = [
        {
          'id': 2000,
          'country_id': 1,
          'division_id': 100,
          'code': null,
          'name': 'Cadjèhoun',
          'kind': 'quartier',
          'latitude': latitude,
          'longitude': longitude,
        },
        {
          'id': 2001,
          'country_id': 1,
          'division_id': 100,
          'code': null,
          'name': 'Village Lointain',
          'kind': 'village',
          'latitude': 8.8,
          'longitude': 2.9,
        },
      ];
      body['meta'] = {
        'current_page': 1,
        'last_page': 1,
        'per_page': 100,
        'total': 2,
      };
    } else if (request.url.path.endsWith('/geo/reverse')) {
      final sent = jsonDecode(request.body) as Map<String, dynamic>;
      reverseCalls.add(sent);
      body['data'] = {
        'kind': kind,
        'id': 2000,
        'name': 'Cadjèhoun',
        'label': 'Cadjèhoun, Fidjrossè, Cotonou',
        'path': ['Bénin', 'Littoral', 'Cotonou', 'Fidjrossè', 'Cadjèhoun'],
        'latitude': latitude,
        'longitude': longitude,
        'location_source': ?locationSource,
        'components': {
          'country': 'Bénin',
          'country_code': 'BJ',
          'country_id': 1,
          'department': 'Littoral',
          'department_id': 1,
          'commune': 'Cotonou',
          'commune_id': 10,
          'arrondissement': 'Fidjrossè',
          'arrondissement_id': 100,
        },
        'candidates': ?candidates,
      };
    } else {
      return http.Response(
        jsonEncode({'message': 'Not found'}),
        404,
        headers: _headers,
      );
    }

    return http.Response(jsonEncode(body), 200, headers: _headers);
  });

  return MarketplaceApi(
    ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: client,
      baseUrl: 'http://api.test',
    ),
  );
}

class _FakeGeolocator extends GeolocatorPlatform {
  _FakeGeolocator({
    required this.position,
    this.serviceEnabled = true,
    this.permission = LocationPermission.always,
  });

  final Position? position;
  final bool serviceEnabled;
  final LocationPermission permission;

  @override
  Future<bool> isLocationServiceEnabled() async => serviceEnabled;

  @override
  Future<LocationPermission> checkPermission() async => permission;

  @override
  Future<LocationPermission> requestPermission() async => permission;

  @override
  Future<Position?> getLastKnownPosition({
    bool forceLocationManager = false,
  }) async =>
      position;

  @override
  Future<Position> getCurrentPosition({LocationSettings? locationSettings}) async {
    final value = position;
    if (value == null) {
      throw StateError('position indisponible');
    }
    return value;
  }

  @override
  Future<bool> openAppSettings() async => true;

  @override
  Future<bool> openLocationSettings() async => true;
}

Position _position({
  double latitude = 6.36,
  double longitude = 2.40,
  double accuracy = 25,
  bool isMocked = false,
}) =>
    Position(
      latitude: latitude,
      longitude: longitude,
      timestamp: DateTime(2026, 11, 27, 12),
      accuracy: accuracy,
      altitude: 0,
      altitudeAccuracy: 0,
      heading: 0,
      headingAccuracy: 0,
      speed: 0,
      speedAccuracy: 0,
      isMocked: isMocked,
    );

Future<void> _selectChip(WidgetTester tester, String label) async {
  final finder = find.widgetWithText(ChoiceChip, label);
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

/// La carte du pin occupe 180 px : avec la vue de test par défaut (800x600),
/// le sélecteur hiérarchique déborde et les boutons de validation sortent de
/// l'écran. On utilise une vue plus haute pour les scénarios GPS.
Future<void> _useTallView(WidgetTester tester) async {
  tester.view.physicalSize = const Size(1000, 1200);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pump();
}

void main() {
  testWidgets(
    'sélecteur : cascade stricte, une seule coche et lieu structuré',
    (tester) async {
      final marketplace = _api();
      final city = TextEditingController();
      final area = TextEditingController();
      final address = TextEditingController();

      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: SingleChildScrollView(
                child: Column(
                  children: [
                    CityAreaPickerField(
                      marketplace: marketplace,
                      cityController: city,
                      areaController: area,
                      addressController: address,
                    ),
                    TextField(
                      controller: address,
                      decoration: const InputDecoration(
                        labelText: 'Adresse (domicile)',
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      );

      await tester.tap(find.byType(InputDecorator).first);
      await tester.pumpAndSettle();

      expect(find.text('Littoral'), findsOneWidget);
      expect(find.text('Zou'), findsOneWidget);
      // Aucun niveau inférieur n'est chargé avant le choix du parent.
      expect(find.text('Cotonou'), findsNothing);
      expect(
        tester
            .widget<ChoiceChip>(find.widgetWithText(ChoiceChip, 'Littoral'))
            .selected,
        isFalse,
      );

      await _selectChip(tester, 'Littoral');
      expect(find.text('Cotonou'), findsOneWidget);
      expect(find.text('Abomey-Calavi'), findsNothing);
      expect(
        tester
            .widget<ChoiceChip>(find.widgetWithText(ChoiceChip, 'Littoral'))
            .selected,
        isTrue,
      );
      expect(
        tester
            .widget<ChoiceChip>(find.widgetWithText(ChoiceChip, 'Zou'))
            .selected,
        isFalse,
      );

      await _selectChip(tester, 'Cotonou');
      expect(find.text('Fidjrossè'), findsOneWidget);
      expect(find.text('Cadjèhoun-Gare'), findsNothing);

      await _selectChip(tester, 'Fidjrossè');
      expect(find.text('Cadjèhoun-Gare'), findsOneWidget);

      final localityFinder = find.text('Cadjèhoun-Gare');
      await tester.ensureVisible(localityFinder);
      await tester.pumpAndSettle();
      await tester.tap(localityFinder);
      await tester.pumpAndSettle();
      // Le choix ne referme pas la fiche : la validation le fait.
      expect(find.text('Valider ce lieu'), findsOneWidget);
      expect(city.text, isEmpty);

      await tester.ensureVisible(find.text('Valider ce lieu'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Valider ce lieu'));
      await tester.pumpAndSettle();

      expect(find.text('Valider ce lieu'), findsNothing);
      expect(city.text, 'Cadjèhoun-Gare, Fidjrossè, Cotonou');
      expect(
        address.text,
        'Cadjèhoun-Gare, Fidjrossè, Cotonou, Littoral, Bénin',
      );
    },
  );

  testWidgets('erreur /geo/countries : jamais de repli sur /locations seedé', (
    tester,
  ) async {
    final calls = <String>[];
    final client = MockClient((request) async {
      calls.add(request.url.path);
      if (request.url.path.endsWith('/geo/countries')) {
        return http.Response(
          jsonEncode({
            'errors': [
              {'message': 'server error'},
            ],
          }),
          500,
          headers: _headers,
        );
      }
      if (request.url.path.endsWith('/locations')) {
        return http.Response(
          jsonEncode({
            'data': [
              {
                'city': 'Abomey-Calavi',
                'neighborhoods': [
                  {'name': 'Calavi-Centre', 'latitude': 6.5, 'longitude': 2.4},
                ],
              },
            ],
          }),
          200,
          headers: _headers,
        );
      }
      return http.Response(
        jsonEncode({'message': 'Not found'}),
        404,
        headers: _headers,
      );
    });
    final marketplace = MarketplaceApi(
      ApiClient(
        tokenStore: _NoopTokenStore(),
        httpClient: client,
        baseUrl: 'http://api.test',
      ),
    );

    await tester.pumpWidget(
      AppLocalizations(
        languageCode: 'fr',
        child: MaterialApp(
          home: Scaffold(
            body: CityAreaPickerField(
              marketplace: marketplace,
              cityController: TextEditingController(),
              areaController: TextEditingController(),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.byType(InputDecorator));
    await tester.pumpAndSettle();

    expect(find.text('Impossible de charger les lieux.'), findsOneWidget);
    expect(find.text('Réessayer'), findsOneWidget);
    expect(find.text('Abomey-Calavi'), findsNothing);
    expect(find.text('Calavi-Centre'), findsNothing);
    expect(calls.where((path) => path.endsWith('/locations')), isEmpty);
  });

  testWidgets('recherche « calavi » trouve Calavi après debounce', (
    tester,
  ) async {
    final marketplace = _api();

    await tester.pumpWidget(
      AppLocalizations(
        languageCode: 'fr',
        child: MaterialApp(
          home: Scaffold(
            body: Padding(
              padding: const EdgeInsets.all(20),
              child: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
              ),
            ),
          ),
        ),
      ),
    );

    await tester.tapAt(const Offset(100, 50));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byWidgetPredicate(
        (widget) =>
            widget is TextField &&
            widget.decoration?.hintText == 'Rechercher un lieu officiel…',
      ),
      'calavi',
    );
    await tester.pump(const Duration(milliseconds: 350));
    await tester.pumpAndSettle();

    expect(find.text('Calavi'), findsOneWidget);
  });

  test('IDs numériques : parsing et libellés structurés', () {
    final commune = GeoDivision.fromJson({
      'id': 20,
      'country_id': 1,
      'parent_id': 8,
      'level': 'commune',
      'name': 'Abomey-Calavi',
    });
    final arrondissement = GeoDivision.fromJson({
      'id': 151,
      'country_id': 1,
      'parent_id': 20,
      'level': 'arrondissement',
      'name': 'Calavi',
    });
    final locality = GeoLocality.fromJson({
      'id': 3006,
      'country_id': 1,
      'division_id': 151,
      'name': 'Agamandin',
    });

    expect(commune.id, '20');
    expect(commune.parentId, '8');
    expect(locality.id, '3006');
    expect(locality.divisionId, '151');

    final place = PlaceSelection.fromHierarchy(
      pays: 'BJ',
      paysNom: 'Bénin',
      levels: const ['department', 'commune', 'arrondissement'],
      divisions: [
        GeoDivision.fromJson({
          'id': 8,
          'country_id': 1,
          'level': 'department',
          'name': 'Atlantique',
        }),
        commune,
        arrondissement,
      ],
      locality: locality,
    );

    expect(place.displayLabel, 'Agamandin, Calavi, Abomey-Calavi');
    expect(
      place.fullAddress,
      'Agamandin, Calavi, Abomey-Calavi, Atlantique, Bénin',
    );
    expect(place.toJson()['commune_id'], '20');
    expect(place.toJson()['quartier_id'], '3006');
  });

  group('partie 3 — pin GPS / position simulée', () {
    setUp(() {
      GeolocatorPlatform.instance = _FakeGeolocator(position: _position());
    });

    test('helpers : bornes, précision, distance et source simulée', () {
      expect(isBeninPosition(6.2, 1.6), isTrue);
      expect(isBeninPosition(9.4, 3.8), isTrue);
      expect(isBeninPosition(6.19, 2.4), isFalse);
      expect(isBeninPosition(6.36, 3.81), isFalse);
      expect(isImprecisePosition(100), isFalse);
      expect(isImprecisePosition(101), isTrue);
      expect(isImprecisePosition(null), isFalse);
      expect(pinPlaceDistanceMeters(6.36, 2.4, 6.36, 2.4), closeTo(0, 1));
      expect(
        pinPlaceDistanceMeters(6.36, 2.4, 7.36, 2.4),
        greaterThan(100000),
      );
      expect(isMockLocationSource('mock'), isTrue);
      expect(isMockLocationSource('gps'), isFalse);
      expect(apiLocationSource('mock'), 'manual');
      expect(
        pinPlaceMismatchThresholdMeters('village'),
        AppConfig.pinPlaceMismatchRuralMeters,
      );
      expect(
        pinPlaceMismatchThresholdMeters('quartier'),
        AppConfig.pinPlaceMismatchUrbanMeters,
      );
      expect(
        locationFailureMessage(
          LocationFailure.permissionDenied,
          permanentlyDenied: true,
        ),
        contains('définitivement'),
      );
      expect(
        locationFailureMessage(LocationFailure.unavailable),
        contains('12 secondes'),
      );
    });

    testWidgets('bouton GPS uniquement si includeGps', (tester) async {
      await _useTallView(tester);
      final marketplace = _api();
      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      expect(find.text('Utiliser ma position actuelle'), findsNothing);

      await tester.pumpWidget(
        const SizedBox.shrink(),
      );
      await tester.pumpAndSettle();
      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
                includeGps: true,
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      expect(find.text('Utiliser ma position actuelle'), findsOneWidget);
    });

    testWidgets('reverse officiel : pin préremplit la commune et garde ses '
        'coordonnées', (tester) async {
      await _useTallView(tester);
      final reverseCalls = <Map<String, dynamic>>[];
      final marketplace = _apiWithReverse(
        reverseCalls,
        latitude: 6.361,
        longitude: 2.401,
      );
      CityAreaSelection? selection;
      final city = TextEditingController();
      final area = TextEditingController();

      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: city,
                areaController: area,
                includeGps: true,
                onChanged: (value) => selection = value,
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Utiliser ma position actuelle'));
      await tester.pumpAndSettle();

      expect(reverseCalls, hasLength(1));
      expect(reverseCalls.first['latitude'], 6.36);
      expect(reverseCalls.first['longitude'], 2.4);
      expect(
        find.widgetWithText(ChoiceChip, 'Cotonou'),
        findsOneWidget,
        reason: 'la commune du reverse doit être pré-remplie',
      );
      expect(
        tester.widget<ChoiceChip>(find.widgetWithText(ChoiceChip, 'Cotonou')).selected,
        isTrue,
      );
      expect(find.text('Valider ce lieu'), findsOneWidget);

      await tester.tap(find.text('Valider ce lieu'));
      await tester.pumpAndSettle();

      final result = selection;
      expect(result, isNotNull);
      expect(result!.latitude, 6.36);
      expect(result.longitude, 2.4);
      expect(result.coordinateSource, 'gps');
      expect(result.precisionM, 25);
      expect(result.place?.communeId, '10');
      expect(result.geo?.source, 'gps');
      expect(city.text, contains('Cadjèhoun'));
    });

    testWidgets('reverse multi-candidats : le plus proche est présélectionné '
        'et un autre peut être confirmé', (tester) async {
      await _useTallView(tester);
      final reverseCalls = <Map<String, dynamic>>[];
      Map<String, dynamic> candidate(String id, String name) => {
            'kind': 'locality',
            'id': id,
            'name': name,
            'label': '$name, Fidjrossè, Cotonou',
            'path': ['Bénin', 'Littoral', 'Cotonou', 'Fidjrossè', name],
            'latitude': 6.361,
            'longitude': 2.401,
            'distance_m': id == '2002' ? 12 : 180,
            'components': {
              'country': 'Bénin',
              'country_code': 'BJ',
              'country_id': 1,
              'department': 'Littoral',
              'department_id': 1,
              'commune': 'Cotonou',
              'commune_id': 10,
              'arrondissement': 'Fidjrossè',
              'arrondissement_id': 100,
              'quartier': name,
              'quartier_id': id,
            },
          };

      final marketplace = _apiWithReverse(
        reverseCalls,
        latitude: 6.361,
        longitude: 2.401,
        candidates: [
          candidate('2002', 'Cadjèhoun-Gare Annexe'),
          candidate('2003', 'Cadjèhoun-Gare'),
        ],
      );
      CityAreaSelection? selection;

      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
                includeGps: true,
                onChanged: (value) => selection = value,
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Utiliser ma position actuelle'));
      await tester.pumpAndSettle();

      expect(find.text('Position à confirmer'), findsOneWidget);
      expect(
        tester
            .widget<ChoiceChip>(
              find.widgetWithText(ChoiceChip, 'Cadjèhoun-Gare Annexe'),
            )
            .selected,
        isTrue,
        reason: 'le premier candidat (le plus proche) est présélectionné',
      );

      await tester.tap(find.widgetWithText(ChoiceChip, 'Cadjèhoun-Gare'));
      await tester.pumpAndSettle();
      expect(
        tester
            .widget<ChoiceChip>(
              find.widgetWithText(ChoiceChip, 'Cadjèhoun-Gare'),
            )
            .selected,
        isTrue,
      );

      await tester.tap(find.text('Confirmer'));
      await tester.pumpAndSettle();
      expect(find.text('Position à confirmer'), findsNothing);

      await tester.ensureVisible(find.text('Valider ce lieu'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Valider ce lieu'));
      await tester.pumpAndSettle();

      final result = selection;
      expect(result, isNotNull);
      expect(result!.place?.quartierId, '2003');
      expect(result.latitude, 6.36);
      expect(result.longitude, 2.4);
    });

    testWidgets('précision faible : avertissement avec réessai / ajustement du pin', (
      tester,
    ) async {
      await _useTallView(tester);
      GeolocatorPlatform.instance = _FakeGeolocator(
        position: _position(accuracy: AppConfig.gpsMaxAccuracyMeters + 1.0),
      );
      final marketplace = _apiWithReverse(
        <Map<String, dynamic>>[],
        latitude: 6.361,
        longitude: 2.401,
      );

      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
                includeGps: true,
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Utiliser ma position actuelle'));
      await tester.pumpAndSettle();

      expect(find.text('Position peu précise'), findsOneWidget);
      expect(find.text('Ajuster le pin'), findsWidgets);
      expect(find.text('Réessayer'), findsWidgets);
    });

    testWidgets('GPS désactivé : message clair et repli manuel', (tester) async {
      await _useTallView(tester);
      GeolocatorPlatform.instance = _FakeGeolocator(
        position: null,
        serviceEnabled: false,
      );
      final marketplace = _api();

      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
                includeGps: true,
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Utiliser ma position actuelle'));
      await tester.pumpAndSettle();

      expect(
        find.text('Localisation indisponible : activez le GPS de votre appareil.'),
        findsOneWidget,
      );
      expect(find.text('Choisir manuellement'), findsOneWidget);
      await tester.tap(find.text('Choisir manuellement'));
      await tester.pumpAndSettle();
      expect(find.text('Littoral'), findsWidgets);
    });

    testWidgets('permission refusée définitivement : message dédié', (
      tester,
    ) async {
      await _useTallView(tester);
      GeolocatorPlatform.instance = _FakeGeolocator(
        position: null,
        permission: LocationPermission.deniedForever,
      );
      final marketplace = _api();

      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
                includeGps: true,
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Utiliser ma position actuelle'));
      await tester.pumpAndSettle();

      expect(find.textContaining('refusée définitivement'), findsOneWidget);
    });

    testWidgets('position simulée : confirmation manuelle avant validation', (
      tester,
    ) async {
      await _useTallView(tester);
      GeolocatorPlatform.instance = _FakeGeolocator(
        position: _position(isMocked: true),
      );
      final marketplace = _apiWithReverse(
        <Map<String, dynamic>>[],
        latitude: 6.361,
        longitude: 2.401,
      );
      CityAreaSelection? selection;

      await tester.pumpWidget(
        AppLocalizations(
          languageCode: 'fr',
          child: MaterialApp(
            home: Scaffold(
              body: CityAreaPickerField(
                marketplace: marketplace,
                cityController: TextEditingController(),
                areaController: TextEditingController(),
                includeGps: true,
                onChanged: (value) => selection = value,
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.byType(InputDecorator));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Utiliser ma position actuelle'));
      await tester.pumpAndSettle();

      expect(
        find.text('Position simulée détectée : confirmez manuellement le lieu.'),
        findsOneWidget,
      );
      expect(selection, isNull);

      await tester.tap(find.text('Valider ce lieu'));
      await tester.pumpAndSettle();
      expect(find.text('Position simulée détectée'), findsOneWidget);
      expect(selection, isNull);

      await tester.tap(find.text('Confirmer manuellement'));
      await tester.pumpAndSettle();
      expect(selection, isNotNull);
      final result = selection!;
      expect(result.coordinateSource, 'mock');
      expect(result.isMock, isTrue);
      expect(result.precisionM, 25);
    });
  });

  test('reverse : locality_id dans components remplit le quartier', () {
    final place = GeoPlace.fromJson({
      'kind': 'division',
      'id': 10,
      'name': 'Cotonou',
      'components': {
        'commune': 'Cotonou',
        'commune_id': 10,
        'locality': 'Cadjèhoun',
        'locality_id': 2000,
        'location_source': 'map',
        'accuracy_m': 12.5,
        'is_mocked': true,
      },
    });
    final selection = PlaceSelection.fromPlace(place, paysCode: 'BJ');

    expect(selection.communeId, '10');
    expect(selection.quartierId, '2000');
    expect(selection.quartierNom, 'Cadjèhoun');
    expect(place.locationSource, 'map');
    expect(place.accuracyM, 12.5);
    expect(place.isMocked, isTrue);
  });

  test('CityAreaSelection expose coordinate_source / precision_m sans '
      'toucher à geo / place', () {
    final place = PlaceSelection(
      pays: 'BJ',
      communeId: '10',
      communeNom: 'Cotonou',
    );
    final selection = CityAreaSelection(
      city: 'Cotonou',
      latitude: 6.36,
      longitude: 2.4,
      geo: const GeoReferenceSelection(countryCode: 'BJ'),
      place: place,
      coordinateSource: 'mock',
      precisionM: 42,
    );

    expect(selection.geo?.countryCode, 'BJ');
    expect(selection.place, same(place));
    expect(selection.coordinateSource, 'mock');
    expect(selection.precisionM, 42);
    expect(place.toJson().containsKey('coordinate_source'), isFalse);
  });
}
