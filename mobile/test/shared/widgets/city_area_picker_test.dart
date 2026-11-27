import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/core/i18n/app_localizations.dart';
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

Future<void> _selectChip(WidgetTester tester, String label) async {
  final finder = find.widgetWithText(ChoiceChip, label);
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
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
}
