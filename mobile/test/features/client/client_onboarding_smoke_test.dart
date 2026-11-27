import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/features/client/onboarding/client_onboarding_screen.dart';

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

/// Backend de test : aucun dossier existant (404), onboarding et documents
/// acceptés.
MockClient _mockBackend(List<String> log, {bool started = false}) {
  return MockClient((request) async {
    final headers = {'content-type': 'application/json'};
    final path = request.url.path;
    log.add('${request.method} $path');

    if (path.endsWith('/client/me/status')) {
      if (started) {
        return http.Response(
          jsonEncode({
            'data': {
              'profile': {
                'id': 'cp-1',
                'status': 'pending',
                'full_name': 'Awa Sossou',
                'phone': '+229 97 00 00 50',
                'city': 'Cotonou',
                'address': 'Rue 12, Cadjèhoun',
              },
              'documents': [
                {'id': 'doc-1', 'type': 'id_card', 'status': 'submitted'},
              ],
              'required_documents': ['id_card', 'proof_of_address'],
              'completed_documents': ['id_card'],
              'completed': false,
            },
          }),
          200,
          headers: headers,
        );
      }
      return http.Response(
        jsonEncode({
          'message': 'Aucun profil client associé à ce compte.',
          'errors': [
            {'code': 'client.not_onboarded', 'message': 'Pas encore inscrit.'},
          ],
        }),
        404,
        headers: headers,
      );
    }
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
    if (path.endsWith('/locations')) {
      return http.Response(
        jsonEncode({
          'data': [
            {
              'city': 'Cotonou',
              'neighborhoods': [
                {
                  'id': 'n-1',
                  'name': 'Fidjrossè',
                  'latitude': 6.35,
                  'longitude': 2.35,
                },
              ],
            },
          ],
        }),
        200,
        headers: headers,
      );
    }
    if (path.endsWith('/client/me/onboarding')) {
      return http.Response(
        jsonEncode({
          'data': {'id': 'cp-1', 'status': 'pending'},
        }),
        201,
        headers: headers,
      );
    }
    if (path.endsWith('/client/me/documents')) {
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

Future<void> _pumpFlow(WidgetTester tester, List<String> log) async {
  final api = ApiClient(
    tokenStore: _NoopTokenStore(),
    httpClient: _mockBackend(log),
    baseUrl: 'http://api.test',
  );
  await tester.pumpWidget(
    MaterialApp(
      home: ClientOnboardingScreen(
        marketplace: MarketplaceApi(api),
        user: null,
        imagePicker: (_) async => _pngBytes,
        onCompleted: () {},
      ),
    ),
  );
  await tester.pump();
  await tester.pump(const Duration(milliseconds: 350));
}

Future<void> _uploadDocument(WidgetTester tester, String title) async {
  // La page des documents est longue et l'en-tête BÉN INFOOD occupe le haut :
  // on défile jusqu'à la carte avant de la manipuler.
  final verticalScrollable = find
      .byWidgetPredicate(
        (widget) => widget is Scrollable && widget.axis == Axis.vertical,
        skipOffstage: false,
      )
      .first;
  await tester.scrollUntilVisible(
    find.text(title),
    300,
    scrollable: verticalScrollable,
  );
  await tester.pumpAndSettle();

  final tile = find.ancestor(of: find.text(title), matching: find.byType(Card));
  final addButton = find.descendant(of: tile, matching: find.text('Ajouter'));
  await tester.ensureVisible(addButton);
  await tester.pumpAndSettle();
  await tester.tap(addButton);
  await tester.pumpAndSettle();
  await tester.ensureVisible(find.text('Prendre une photo'));
  await tester.pumpAndSettle();
  await tester.tap(find.text('Prendre une photo'));
  await tester.pumpAndSettle();
  await tester.pump(const Duration(seconds: 5));
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('accueil client : logo, promesses et bouton Commencer', (
    tester,
  ) async {
    final log = <String>[];
    await _pumpFlow(tester, log);
    expect(tester.takeException(), isNull);

    expect(
      find.text('Bienvenue chez Béninfood', findRichText: true),
      findsOneWidget,
    );
    expect(
      find.text('Commandez auprès des meilleurs vendeurs'),
      findsOneWidget,
    );
    expect(find.text('Faites-vous livrer à domicile'), findsOneWidget);
    expect(find.text('Commencer'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('les informations puis les documents activent le compte', (
    tester,
  ) async {
    final log = <String>[];
    await _pumpFlow(tester, log);

    await tester.tap(find.text('Commencer'));
    await tester.pumpAndSettle();
    expect(find.text('Vos informations'), findsOneWidget);

    // Sans informations, l'enregistrement n'appelle pas l'API.
    await tester.tap(find.text('Enregistrer mes informations'));
    await tester.pumpAndSettle();
    expect(log.where((e) => e.endsWith('/client/me/onboarding')), isEmpty);

    final fields = find.byType(TextFormField);
    await tester.enterText(fields.at(0), 'Awa Sossou');
    await tester.enterText(fields.at(1), '+229 97 00 00 50');

    // Ville + quartier choisis via le sélecteur de lieu.
    await tester.ensureVisible(find.text('Choisir un quartier…'));
    await tester.tap(find.text('Choisir un quartier…'));
    await tester.pumpAndSettle();
    expect(find.text('Choisir un lieu'), findsOneWidget);
    expect(find.text('Fidjrossè'), findsNothing);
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

    final addressField = find.byType(TextFormField, skipOffstage: false).last;
    await tester.ensureVisible(addressField);
    await tester.enterText(addressField, 'Rue 12, Cadjèhoun');

    await tester.tap(find.text('Enregistrer mes informations'));
    await tester.pumpAndSettle();
    expect(log.where((e) => e.endsWith('/client/me/onboarding')), hasLength(1));
    expect(find.text('Informations enregistrées.'), findsOneWidget);

    await _uploadDocument(tester, 'Carte CIP ou biométrique');
    await _uploadDocument(tester, 'Justificatif de domicile');
    expect(log.where((e) => e.endsWith('/client/me/documents')), hasLength(2));

    expect(find.text('Activer mon compte'), findsOneWidget);
    await tester.tap(find.text('Activer mon compte'));
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
  });

  testWidgets('dossier déjà commencé : reprise directe sur les documents', (
    tester,
  ) async {
    final log = <String>[];
    final api = ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: _mockBackend(log, started: true),
      baseUrl: 'http://api.test',
    );
    await tester.pumpWidget(
      MaterialApp(
        home: ClientOnboardingScreen(
          marketplace: MarketplaceApi(api),
          user: null,
          imagePicker: (_) async => _pngBytes,
          onCompleted: () {},
        ),
      ),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));
    expect(
      find.text('Bienvenue chez Béninfood', findRichText: true),
      findsNothing,
    );
    expect(find.text('Activation du compte'), findsOneWidget);
    expect(find.text('Informations enregistrées.'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
