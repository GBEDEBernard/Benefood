import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/features/driver/onboarding/driver_onboarding_screen.dart';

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

final Uint8List _pngBytes = base64Decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
);

MockClient _mockBackend(
  List<String> log, {
  List<Map<String, dynamic>>? onboardingBodies,
}) {
  return MockClient((request) async {
    final headers = {'content-type': 'application/json'};
    final path = request.url.path;
    log.add('${request.method} $path');

    if (path.endsWith('/geo/countries')) {
      return http.Response(
        jsonEncode({
          'data': [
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
          ],
        }),
        200,
        headers: headers,
      );
    }
    if (path.endsWith('/geo/divisions')) {
      final query = request.url.queryParameters;
      final divisions = switch (query['level']) {
        'department' => [
          {
            'id': 1,
            'country_id': 1,
            'level': 'department',
            'name': 'Littoral',
            'parent_id': null,
          },
        ],
        'commune' when query['parent_id'] == '1' => [
          {
            'id': 2,
            'country_id': 1,
            'parent_id': 1,
            'level': 'commune',
            'name': 'Cotonou',
          },
        ],
        'arrondissement' when query['parent_id'] == '2' => [
          {
            'id': 3,
            'country_id': 1,
            'parent_id': 2,
            'level': 'arrondissement',
            'name': 'Fidjrossè',
          },
        ],
        _ => const <Map<String, dynamic>>[],
      };
      return http.Response(
        jsonEncode({
          'data': divisions,
          'meta': const {
            'current_page': 1,
            'last_page': 1,
            'per_page': 100,
            'total': 1,
          },
        }),
        200,
        headers: headers,
      );
    }
    if (path.endsWith('/geo/localities')) {
      return http.Response(
        jsonEncode({
          'data': [
            {
              'id': 4,
              'country_id': 1,
              'division_id': 3,
              'name': 'Cadjèhoun-Gare',
              'kind': 'quartier',
            },
          ],
          'meta': const {
            'current_page': 1,
            'last_page': 1,
            'per_page': 100,
            'total': 1,
          },
        }),
        200,
        headers: headers,
      );
    }
    if (path.endsWith('/driver/me/onboarding')) {
      onboardingBodies?.add(jsonDecode(request.body) as Map<String, dynamic>);
      return http.Response(
        jsonEncode({
          'data': {'id': 'dp-1', 'status': 'candidate'},
        }),
        201,
        headers: headers,
      );
    }
    if (path.endsWith('/driver/me/documents')) {
      return http.Response(
        jsonEncode({
          'data': {'status': 'submitted'},
        }),
        201,
        headers: headers,
      );
    }
    return http.Response(
      jsonEncode({'message': 'Not found'}),
      404,
      headers: headers,
    );
  });
}

/// Harness : après la première actualisation, simule le profil créé côté BDD
/// pour activer l'envoi des documents (comme le ferait `DriverShell`).
class _Harness extends StatefulWidget {
  const _Harness({required this.api});

  final ApiClient api;

  @override
  State<_Harness> createState() => _HarnessState();
}

class _HarnessState extends State<_Harness> {
  Map<String, dynamic>? profile;
  int _refreshes = 0;

  Future<void> _refresh() async {
    _refreshes++;
    if (_refreshes == 1) {
      setState(() {
        profile = {'status': 'pending_validation', 'vehicle': 'Moto'};
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      home: Scaffold(
        body: DriverOnboardingScreen(
          marketplace: MarketplaceApi(widget.api),
          profile: profile,
          documents: const [],
          onRefresh: _refresh,
          imagePicker: (_) async => _pngBytes,
        ),
      ),
    );
  }
}

Future<void> _uploadDocument(WidgetTester tester, String title) async {
  final tile = find.ancestor(of: find.text(title), matching: find.byType(Card));
  final addButton = find.descendant(of: tile, matching: find.text('Ajouter'));
  await tester.ensureVisible(addButton);
  await tester.pumpAndSettle();
  await tester.tap(addButton);
  await tester.pumpAndSettle();
  await tester.tap(find.text('Prendre une photo'));
  await tester.pumpAndSettle();
  await tester.pump(const Duration(seconds: 5));
  await tester.pumpAndSettle();
}

/// Sélectionne un quartier via la cascade officielle `/geo/*`.
Future<void> _selectOfficialPlace(WidgetTester tester) async {
  await tester.ensureVisible(find.text('Choisir un quartier…'));
  await tester.tap(find.text('Choisir un quartier…'));
  await tester.pumpAndSettle();
  for (final label in ['Littoral', 'Cotonou', 'Fidjrossè']) {
    final chip = find.widgetWithText(ChoiceChip, label);
    await tester.ensureVisible(chip);
    await tester.pumpAndSettle();
    await tester.tap(chip);
    await tester.pumpAndSettle();
  }
  final locality = find.text('Cadjèhoun-Gare');
  await tester.ensureVisible(locality);
  await tester.pumpAndSettle();
  await tester.tap(locality);
  await tester.pumpAndSettle();
  final validate = find.text('Valider ce lieu');
  await tester.ensureVisible(validate);
  await tester.pumpAndSettle();
  await tester.tap(validate);
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('bienvenue livreur : logo, promesses et bouton Commencer', (
    tester,
  ) async {
    final log = <String>[];
    final api = ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: _mockBackend(log),
      baseUrl: 'http://api.test',
    );
    await tester.pumpWidget(_Harness(api: api));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));
    expect(tester.takeException(), isNull);

    expect(
      find.text('Bienvenue chez Béninfood', findRichText: true),
      findsOneWidget,
    );
    expect(find.text('Recevez des missions près de chez vous'), findsOneWidget);
    expect(find.text('Gagnez selon vos disponibilités'), findsOneWidget);
    expect(find.text('Commencer'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('véhicule puis documents complètent la candidature', (
    tester,
  ) async {
    final log = <String>[];
    final onboardingBodies = <Map<String, dynamic>>[];
    final api = ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: _mockBackend(log, onboardingBodies: onboardingBodies),
      baseUrl: 'http://api.test',
    );
    await tester.pumpWidget(_Harness(api: api));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));

    await tester.tap(find.text('Commencer'));
    await tester.pumpAndSettle();
    expect(find.text('Inscription livreur'), findsOneWidget);

    // Sans véhicule, aucune requête n'est envoyée.
    await tester.tap(find.text('Enregistrer mon inscription'));
    await tester.pumpAndSettle();
    expect(log.where((e) => e.endsWith('/driver/me/onboarding')), isEmpty);

    final field = find.widgetWithText(
      TextFormField,
      'Véhicule et immatriculation',
    );
    await tester.enterText(field, 'Moto Bajaj Boxer');

    // Zone d'activité du livreur (ville + quartier via le sélecteur).
    await _selectOfficialPlace(tester);
    expect(log, contains('GET /geo/countries'));
    expect(log, contains('GET /geo/divisions'));
    expect(log, contains('GET /geo/localities'));

    await tester.tap(find.text('Enregistrer mon inscription'));
    await tester.pumpAndSettle();
    expect(log.where((e) => e.endsWith('/driver/me/onboarding')), hasLength(1));
    expect(log.where((e) => e.contains('/locations')), isEmpty);

    final body = onboardingBodies.single;
    expect(body['vehicle'], 'Moto Bajaj Boxer');
    expect(body['place'], isA<Map<String, dynamic>>());
    final place = body['place'] as Map<String, dynamic>;
    expect(place['pays'], 'BJ');
    expect(place['departement_id'], '1');
    expect(place['departement_nom'], 'Littoral');
    expect(place['commune_id'], '2');
    expect(place['commune_nom'], 'Cotonou');
    expect(place['arrondissement_id'], '3');
    expect(place['arrondissement_nom'], 'Fidjrossè');
    expect(place['quartier_id'], '4');
    expect(place['quartier_nom'], 'Cadjèhoun-Gare');
    expect(place['adresse_complement'], '');
    // On reste sur la page des documents (jamais de retour à la bienvenue).
    expect(
      find.text('Bienvenue chez Béninfood', findRichText: true),
      findsNothing,
    );

    await _uploadDocument(tester, 'Pièce d\'identité');
    await _uploadDocument(tester, 'Permis de conduire');
    expect(log.where((e) => e.endsWith('/driver/me/documents')), hasLength(2));
    expect(find.text('Document transmis'), findsNWidgets(2));
    expect(
      find.text('Bienvenue chez Béninfood', findRichText: true),
      findsNothing,
    );
    expect(tester.takeException(), isNull);
  });

  testWidgets('dossier déjà commencé : reprise directe sur les documents', (
    tester,
  ) async {
    final api = ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: _mockBackend(<String>[]),
      baseUrl: 'http://api.test',
    );
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: DriverOnboardingScreen(
            marketplace: MarketplaceApi(api),
            profile: const {'status': 'pending_validation', 'vehicle': 'Moto'},
            documents: const [
              {'id': 'd1', 'type': 'id_card', 'status': 'submitted'},
            ],
            onRefresh: () async {},
            imagePicker: (_) async => _pngBytes,
          ),
        ),
      ),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));
    expect(
      find.text('Bienvenue chez Béninfood', findRichText: true),
      findsNothing,
    );
    expect(find.text('Inscription livreur'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('profil avec place : libellé du référentiel restauré', (
    tester,
  ) async {
    final log = <String>[];
    final api = ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: _mockBackend(log),
      baseUrl: 'http://api.test',
    );
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: DriverOnboardingScreen(
            marketplace: MarketplaceApi(api),
            profile: const {
              'status': 'pending_validation',
              'vehicle': 'Moto',
              'place': {
                'pays': 'BJ',
                'departement_id': '1',
                'departement_nom': 'Littoral',
                'commune_id': '2',
                'commune_nom': 'Cotonou',
                'arrondissement_id': '3',
                'arrondissement_nom': 'Fidjrossè',
                'quartier_id': '4',
                'quartier_nom': 'Cadjèhoun-Gare',
                'adresse_complement': '',
              },
            },
            documents: const [],
            onRefresh: () async {},
            imagePicker: (_) async => _pngBytes,
          ),
        ),
      ),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));
    expect(find.text('Cadjèhoun-Gare, Fidjrossè, Cotonou'), findsOneWidget);
    expect(log.where((e) => e.contains('/locations')), isEmpty);
    expect(tester.takeException(), isNull);
  });
}
