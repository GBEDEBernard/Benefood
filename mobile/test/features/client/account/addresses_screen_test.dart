import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:geolocator/geolocator.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:latlong2/latlong.dart';

import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/features/client/account/addresses_screen.dart';
import 'package:beninfood/shared/models/address.dart';
import 'package:beninfood/shared/widgets/app_text_field.dart';
import 'package:beninfood/shared/widgets/map_picker.dart';

const _headers = {'content-type': 'application/json'};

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

class _FakeGeolocator extends GeolocatorPlatform {
  @override
  Future<bool> isLocationServiceEnabled() async => true;

  @override
  Future<LocationPermission> checkPermission() async => LocationPermission.always;

  @override
  Future<LocationPermission> requestPermission() async => LocationPermission.always;

  @override
  Future<Position> getCurrentPosition({LocationSettings? locationSettings}) async =>
      Position(
        latitude: 6.361,
        longitude: 2.401,
        timestamp: DateTime(2026, 11, 29),
        accuracy: 25,
        altitude: 0,
        altitudeAccuracy: 0,
        heading: 0,
        headingAccuracy: 0,
        speed: 0,
        speedAccuracy: 0,
      );
}

class _Backend {
  final List<Map<String, dynamic>> created = [];
  final List<Map<String, dynamic>> updated = [];
  final List<String> reversedPoints = [];

  int createStatus = 201;
  List<Map<String, dynamic>>? createErrors;
  Completer<http.Response>? pendingCreate;

  Map<String, dynamic> get _country => {
        'id': 1,
        'code': 'BJ',
        'name': 'Bénin',
        'hierarchy': [
          {'slug': 'department', 'label': 'Département'},
          {'slug': 'commune', 'label': 'Commune'},
          {'slug': 'arrondissement', 'label': 'Arrondissement'},
        ],
        'locality_label': 'Village / quartier',
      };

  Map<String, dynamic> _division(int id, int parentId, String level, String name) => {
        'id': id,
        'country_id': 1,
        'parent_id': parentId,
        'level': level,
        'name': name,
        'path': ['Bénin', 'Littoral', name],
      };

  Map<String, dynamic> get _reversePlace => {
        'kind': 'locality',
        'id': '2002',
        'name': 'Sèdomey',
        'label': 'Sèdomey, Cotonou',
        'path': ['Bénin', 'Littoral', 'Cotonou', 'Sèdomey'],
        'latitude': 6.361,
        'longitude': 2.401,
        'components': {
          'country': 'Bénin',
          'country_code': 'BJ',
          'country_id': 1,
          'department': 'Littoral',
          'department_id': 1,
          'commune': 'Cotonou',
          'commune_id': 20,
          'quartier': 'Sèdomey',
          'quartier_id': '2002',
        },
      };

  http.Response _addressResponse(String id) => http.Response(
        jsonEncode({
          'data': {
            'id': id,
            'label': 'Domicile',
            'full_address': 'Rue 12, Sèdomey',
            'city': 'Cotonou',
            'latitude': 6.361,
            'longitude': 2.401,
          },
        }),
        201,
        headers: _headers,
      );

  MarketplaceApi get api => MarketplaceApi(
        ApiClient(
          tokenStore: _NoopTokenStore(),
          httpClient: MockClient((request) async {
            final path = request.url.path;
            final query = request.url.queryParameters;

            if (path.endsWith('/geo/countries')) {
              return http.Response(
                jsonEncode({'data': [_country]}),
                200,
                headers: _headers,
              );
            }
            if (path.endsWith('/geo/divisions')) {
              final divisions = switch (query['level']) {
                'department' => [_division(1, 1, 'department', 'Littoral')],
                'commune' => [_division(20, 1, 'commune', 'Cotonou')],
                'arrondissement' => [_division(148, 20, 'arrondissement', 'Cotonou 9')],
                _ => const <Map<String, dynamic>>[],
              };
              return http.Response(
                jsonEncode({
                  'data': divisions,
                  'meta': {
                    'current_page': 1,
                    'last_page': 1,
                    'per_page': 100,
                    'total': divisions.length,
                  },
                }),
                200,
                headers: _headers,
              );
            }
            if (path.endsWith('/geo/localities')) {
              return http.Response(
                jsonEncode({
                  'data': [
                    {
                      'id': 2002,
                      'country_id': 1,
                      'division_id': 20,
                      'name': 'Sèdomey',
                      'kind': 'quartier',
                      'latitude': 6.361,
                      'longitude': 2.401,
                    },
                  ],
                  'meta': {
                    'current_page': 1,
                    'last_page': 1,
                    'per_page': 100,
                    'total': 1,
                  },
                }),
                200,
                headers: _headers,
              );
            }
            if (path.endsWith('/geo/reverse')) {
              final body = jsonDecode(request.body) as Map<String, dynamic>;
              reversedPoints.add('${body['latitude']},${body['longitude']}');
              return http.Response(
                jsonEncode({'data': _reversePlace}),
                200,
                headers: _headers,
              );
            }
            if (path.endsWith('/addresses') && request.method == 'POST') {
              created.add(jsonDecode(request.body) as Map<String, dynamic>);
              final pending = pendingCreate;
              if (pending != null) {
                pendingCreate = null;
                return pending.future;
              }
              if (createStatus != 201) {
                return http.Response(
                  jsonEncode({
                    'message': 'La validation a échoué.',
                    'errors': createErrors ?? [],
                  }),
                  createStatus,
                  headers: _headers,
                );
              }
              return _addressResponse('a1');
            }
            final patch = RegExp(r'/addresses/([^/]+)$').firstMatch(path);
            if (patch != null && request.method == 'PATCH') {
              updated.add(jsonDecode(request.body) as Map<String, dynamic>);
              return _addressResponse(patch.group(1)!);
            }

            return http.Response(
              jsonEncode({'message': 'Not found'}),
              404,
              headers: _headers,
            );
          }),
          baseUrl: 'http://api.test',
        ),
      );
}

Future<void> _pumpSheetLauncher(WidgetTester tester, _Backend backend) async {
  await tester.pumpWidget(
    MaterialApp(
      home: Scaffold(
        body: Builder(
          builder: (context) => ElevatedButton(
            onPressed: () => showAddAddressSheet(context, backend.api),
            child: const Text('Ouvrir'),
          ),
        ),
      ),
    ),
  );
  await tester.tap(find.text('Ouvrir'));
  await tester.pumpAndSettle();
}

Future<void> _fillField(
  WidgetTester tester,
  String label,
  String value,
) async {
  final field = find.byWidgetPredicate(
    (widget) =>
        widget is AppTextField && widget.label == label,
  );
  await tester.enterText(
    find.descendant(of: field, matching: find.byType(EditableText)),
    value,
  );
}

Future<void> _placeMapPin(WidgetTester tester) async {
  tester.widget<MapPicker>(find.byType(MapPicker)).onChanged(
        const LatLng(6.361, 2.401),
      );
  await tester.pumpAndSettle();
}

Future<void> _useTallView(WidgetTester tester) async {
  tester.view.physicalSize = const Size(800, 1000);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pump();
}

Future<void> _save(WidgetTester tester) async {
  await tester.ensureVisible(find.text('Enregistrer'));
  await tester.pumpAndSettle();
  await tester.tap(find.text('Enregistrer'));
  await tester.pumpAndSettle();
}

void main() {
  setUp(() {
    GeolocatorPlatform.instance = _FakeGeolocator();
  });

  testWidgets('enregistrement : loading visible puis succès', (tester) async {
    final backend = _Backend();
    final pending = Completer<http.Response>();
    backend.pendingCreate = pending;
    await _useTallView(tester);
    await _pumpSheetLauncher(tester, backend);
    await _placeMapPin(tester);
    await _fillField(tester, 'Libellé', 'Domicile');

    await tester.ensureVisible(find.text('Enregistrer'));
    await tester.tap(find.text('Enregistrer'));
    await tester.pump();

    expect(find.text('Enregistrement...'), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsWidgets);

    pending.complete(backend._addressResponse('a1'));
    await tester.pumpAndSettle();

    expect(find.text('Nouvelle adresse'), findsNothing);
    expect(backend.created, hasLength(1));
  });

  testWidgets('enregistrement : erreur 422 affichée en français dans le sheet', (
    tester,
  ) async {
    final backend = _Backend()
      ..createStatus = 422
      ..createErrors = [
        {
          'code': 'validation_error.place.pays',
          'message': 'The place.pays field must be 2 characters.',
          'field': 'place.pays',
        },
      ];
    await _pumpSheetLauncher(tester, backend);
    await _placeMapPin(tester);
    await _fillField(tester, 'Libellé', 'Domicile');
    await _save(tester);

    expect(
      find.text('Pays : utilisez un code pays ISO à deux lettres (BJ).'),
      findsOneWidget,
    );
    expect(find.text('The place.pays field must be 2 characters.'), findsNothing);
    expect(find.text('Nouvelle adresse'), findsOneWidget);
  });

  testWidgets('mode 1 — repère carte : reverse officiel et pays ISO', (
    tester,
  ) async {
    final backend = _Backend();
    await _pumpSheetLauncher(tester, backend);
    await _placeMapPin(tester);
    await _fillField(tester, 'Libellé', 'Domicile');
    await _save(tester);

    expect(backend.reversedPoints, ['6.361,2.401']);
    expect(backend.created, hasLength(1));
    final payload = backend.created.single;
    expect(payload['latitude'], 6.361);
    expect(payload['longitude'], 2.401);
    expect(payload['coordinate_source'], 'map');
    expect(payload['place']['pays'], 'BJ');
    expect(payload['place']['quartier_id'], '2002');
  });

  testWidgets('mode 2 — GPS : la position relevée alimente le reverse', (
    tester,
  ) async {
    final backend = _Backend();
    await _pumpSheetLauncher(tester, backend);
    await tester.tap(find.byIcon(Icons.my_location));
    await tester.pumpAndSettle();
    await _fillField(tester, 'Libellé', 'Domicile');
    await _save(tester);

    expect(backend.reversedPoints, ['6.361,2.401']);
    final payload = backend.created.single;
    expect(payload['coordinate_source'], 'gps');
    expect(payload['precision_m'], 25);
    expect(payload['place']['pays'], 'BJ');
  });

  testWidgets('mode 3 — quartier officiel confirmé depuis le reverse', (
    tester,
  ) async {
    await _useTallView(tester);
    final backend = _Backend();
    await _pumpSheetLauncher(tester, backend);
    await tester.tap(find.text('Choisir un quartier…'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Utiliser ma position actuelle'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Confirmer'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Confirmer'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Valider ce lieu'));
    await tester.tap(find.text('Valider ce lieu'));
    await tester.pumpAndSettle();

    await _fillField(tester, 'Libellé', 'Domicile');
    await _save(tester);

    final payload = backend.created.single;
    expect(payload['place']['pays'], 'BJ');
    expect(payload['place']['quartier_id'], '2002');
    expect(payload['latitude'], 6.361);
    expect(payload['longitude'], 2.401);
  });

  testWidgets('mode 4 — adresse sans coordonnées : repère ajouté en PATCH', (
    tester,
  ) async {
    final backend = _Backend();
    final address = Address(
      id: 'old-1',
      label: 'Ancienne adresse',
      fullAddress: 'Rue 12, Sèdomey',
      city: 'Cotonou',
      latitude: null,
      longitude: null,
    );
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: Builder(
            builder: (context) => ElevatedButton(
              onPressed: () =>
                  showAddressLocationSheet(context, backend.api, address),
              child: const Text('Ouvrir'),
            ),
          ),
        ),
      ),
    );
    await tester.tap(find.text('Ouvrir'));
    await tester.pumpAndSettle();

    await _placeMapPin(tester);
    await tester.ensureVisible(find.text('Enregistrer la position'));
    await tester.tap(find.text('Enregistrer la position'));
    await tester.pumpAndSettle();

    expect(backend.updated, hasLength(1));
    final payload = backend.updated.single;
    expect(payload['latitude'], 6.361);
    expect(payload['longitude'], 2.401);
    expect(payload['coordinate_source'], 'map');
    expect(payload['place']['pays'], 'BJ');
    expect(payload['place']['quartier_id'], '2002');
  });
}
