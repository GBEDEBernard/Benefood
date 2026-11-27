import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/features/vendor/onboarding/steps/legal_info_step.dart';
import 'package:beninfood/features/vendor/onboarding/steps/shop_config_step.dart';
import 'package:beninfood/features/vendor/onboarding/vendor_onboarding_screen.dart';
import 'package:beninfood/features/vendor/onboarding/widgets/step_dots.dart';
import 'package:beninfood/features/vendor/restaurant/screens/shop_address_edit_screen.dart';
import 'package:beninfood/shared/models/vendor.dart';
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

/// Petit PNG 1×1 : octets renvoyés par le sélecteur d'images de test.
final Uint8List _pngBytes = base64Decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
);

/// Backend de test : aucun dossier existant (404), catégories réelles,
/// enregistrement des documents et PATCH de configuration acceptés.
MockClient _mockBackend(
  List<String> log, {
  List<Map<String, dynamic>>? onboardingBodies,
  List<Map<String, dynamic>>? patchBodies,
  bool started = false,
}) {
  // `cat-snacks` sans `is_active` : c'est la forme réelle de GET /categories,
  // la catégorie doit malgré tout rester sélectionnable (régression du
  // dropdown vide en étape 3).
  const categories = [
    {
      'id': 'cat-snacks',
      'name': 'Snacks et restauration',
      'slug': 'snacks-et-restauration',
    },
    {
      'id': 'cat-epicerie',
      'name': 'Épicerie',
      'slug': 'epicerie',
      'is_active': true,
    },
  ];

  return MockClient((request) async {
    final headers = {'content-type': 'application/json'};
    final path = request.url.path;
    log.add('${request.method} $path');

    if (path.endsWith('/vendors/me/status') && started) {
      return http.Response(
        jsonEncode({
          'data': {
            'vendor': {
              'business_name': 'Le Délice',
              'legal_name': 'Le Délice Fast-Food',
              'ifu': '4202012345678',
              'phone': '+229 97 12 34 56',
              'email': 'contact@ledelice.com',
              'city': 'Cotonou',
              'area': 'Cadjèhoun',
              'address': 'Vieille adresse',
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
                'adresse_complement': 'Rue 12, Cadjèhoun',
              },
            },
            'documents': const [],
          },
        }),
        200,
        headers: headers,
      );
    }
    if (path.endsWith('/vendors/me/status')) {
      return http.Response(
        jsonEncode({
          'message': 'Aucun profil vendeur associé à ce compte.',
          'errors': [
            {'code': 'vendor.not_onboarded', 'message': 'Pas encore inscrit.'},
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
    if (path.endsWith('/categories')) {
      return http.Response(
        jsonEncode({'data': categories}),
        200,
        headers: headers,
      );
    }
    if (path.endsWith('/vendors/me/onboarding')) {
      onboardingBodies?.add(jsonDecode(request.body) as Map<String, dynamic>);
      return http.Response(
        jsonEncode({
          'data': {'status': 'registered'},
        }),
        201,
        headers: headers,
      );
    }
    if (path.endsWith('/vendors/me/documents')) {
      return http.Response(
        jsonEncode({
          'data': {'status': 'submitted'},
        }),
        201,
        headers: headers,
      );
    }
    if (request.method == 'PATCH' && path.endsWith('/vendors/me')) {
      // Le second PATCH est multipart (logo/couverture) : seul le JSON est
      // décodé pour les assertions sur `place`.
      final isJson = request.headers.entries.any(
        (entry) =>
            entry.key.toLowerCase() == 'content-type' &&
            entry.value.contains('application/json'),
      );
      if (patchBodies != null && isJson) {
        patchBodies.add(jsonDecode(request.body) as Map<String, dynamic>);
      }
      return http.Response(
        jsonEncode({
          'data': {'status': 'pending_verification'},
        }),
        200,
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

Future<void> _pumpFlow(
  WidgetTester tester,
  List<String> log, {
  List<Map<String, dynamic>>? onboardingBodies,
  List<Map<String, dynamic>>? patchBodies,
  bool started = false,
}) async {
  final api = ApiClient(
    tokenStore: _NoopTokenStore(),
    httpClient: _mockBackend(
      log,
      onboardingBodies: onboardingBodies,
      patchBodies: patchBodies,
      started: started,
    ),
    baseUrl: 'http://api.test',
  );
  await tester.pumpWidget(
    MaterialApp(
      home: VendorOnboardingScreen(
        marketplace: MarketplaceApi(api),
        imagePicker: (_) async => _pngBytes,
      ),
    ),
  );
  await tester.pump();
  await tester.pump(const Duration(milliseconds: 350));
}

/// Envoie un document depuis l'étape 2 (feuille source → caméra).
/// Le toast de confirmation est laissé s'écouler : il recouvrirait
/// sinon le bouton « Suivant » du test suivant.
Future<void> _uploadDocument(WidgetTester tester, String title) async {
  await tester.tap(find.text(title));
  await tester.pumpAndSettle();
  await tester.tap(find.text('Prendre une photo'));
  await tester.pumpAndSettle();
  await tester.pump(const Duration(seconds: 5));
  await tester.pumpAndSettle();
}

/// Sélectionne un quartier via la cascade officielle `/geo/*` dans l'étape 1.
Future<void> _selectOfficialPlace(WidgetTester tester, {Finder? field}) async {
  final picker = field ?? find.text('Choisir un quartier…');
  await tester.ensureVisible(picker);
  await tester.tap(picker);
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
  testWidgets('accueil : titre, avantages, points d’étape et actions', (
    tester,
  ) async {
    final log = <String>[];
    await _pumpFlow(tester, log);
    expect(tester.takeException(), isNull);

    expect(
      find.text('Bienvenue chez BÉNINFOOD', findRichText: true),
      findsOneWidget,
    );
    expect(find.text('Développez votre activité'), findsOneWidget);
    expect(find.text('Suivez vos ventes en temps réel'), findsOneWidget);
    expect(find.text('Augmentez vos revenus'), findsOneWidget);
    expect(find.text('Commencer'), findsOneWidget);
    expect(find.text('Passer'), findsOneWidget);
    expect(find.byType(StepDots), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('étape 1 : les champs obligatoires bloquent l’envoi', (
    tester,
  ) async {
    final log = <String>[];
    await _pumpFlow(tester, log);

    await tester.tap(find.text('Commencer'));
    await tester.pumpAndSettle();
    expect(find.text('Informations légales'), findsOneWidget);
    expect(find.text('1/4'), findsOneWidget);

    await tester.tap(find.text('Suivant'));
    await tester.pumpAndSettle();

    expect(find.text('Indiquez la raison sociale'), findsOneWidget);
    expect(find.text('Indiquez le numéro IFU'), findsOneWidget);
    expect(find.text('Indiquez le numéro de téléphone'), findsOneWidget);
    expect(find.text('Indiquez l\u2019adresse email'), findsOneWidget);
    expect(find.text('Indiquez l\u2019adresse de la boutique'), findsOneWidget);
    expect(log.where((entry) => entry.endsWith('/onboarding')), isEmpty);
    expect(tester.takeException(), isNull);
  });

  testWidgets('parcours complet : 5 écrans jusqu’à la confirmation', (
    tester,
  ) async {
    final log = <String>[];
    final onboardingBodies = <Map<String, dynamic>>[];
    final patchBodies = <Map<String, dynamic>>[];
    await _pumpFlow(
      tester,
      log,
      onboardingBodies: onboardingBodies,
      patchBodies: patchBodies,
    );

    // --- Étape 1 : informations légales ---
    await tester.tap(find.text('Commencer'));
    await tester.pumpAndSettle();

    final legalFields = find.descendant(
      of: find.byType(LegalInfoStep),
      matching: find.byType(TextFormField),
    );
    expect(legalFields, findsNWidgets(5));
    await tester.enterText(legalFields.at(0), 'Le Délice Fast-Food');
    await tester.enterText(legalFields.at(1), '4202012345678');
    await tester.enterText(legalFields.at(2), '+229 97 12 34 56');
    await tester.enterText(legalFields.at(3), 'contact@ledelice.com');
    await tester.enterText(legalFields.at(4), 'Cadjèhoun, Cotonou, Bénin');
    await _selectOfficialPlace(tester);
    expect(log, contains('GET /geo/countries'));
    expect(log, contains('GET /geo/divisions'));
    expect(log, contains('GET /geo/localities'));

    await tester.tap(find.text('Suivant'));
    await tester.pumpAndSettle();
    expect(find.text('Documents requis'), findsOneWidget);
    expect(find.text('2/4'), findsOneWidget);
    expect(
      log.where((entry) => entry.endsWith('/vendors/me/onboarding')),
      hasLength(1),
    );
    expect(log.where((entry) => entry.contains('/locations')), isEmpty);

    final onboarding = onboardingBodies.single;
    expect(onboarding['place'], isA<Map<String, dynamic>>());
    final place = onboarding['place'] as Map<String, dynamic>;
    expect(place['pays'], 'BJ');
    expect(place['departement_id'], '1');
    expect(place['departement_nom'], 'Littoral');
    expect(place['commune_id'], '2');
    expect(place['commune_nom'], 'Cotonou');
    expect(place['arrondissement_id'], '3');
    expect(place['arrondissement_nom'], 'Fidjrossè');
    expect(place['quartier_id'], '4');
    expect(place['quartier_nom'], 'Cadjèhoun-Gare');
    expect(place['adresse_complement'], 'Cadjèhoun, Cotonou, Bénin');

    // --- Étape 2 : trois documents envoyés ---
    await _uploadDocument(tester, 'Pièce d\u2019identité');
    await _uploadDocument(tester, 'Registre de commerce');
    await _uploadDocument(tester, 'Photo de la boutique');
    expect(find.text('Document transmis'), findsNWidgets(3));
    expect(
      log.where((entry) => entry.endsWith('/vendors/me/documents')),
      hasLength(3),
    );

    await tester.tap(find.text('Suivant'));
    await tester.pumpAndSettle();
    expect(find.text('Configuration de la boutique'), findsOneWidget);
    expect(find.text('3/4'), findsOneWidget);

    // --- Étape 3 : configuration boutique ---
    final shopFields = find.descendant(
      of: find.byType(ShopConfigStep),
      matching: find.byType(TextFormField),
    );
    expect(shopFields, findsNWidgets(2));
    await tester.enterText(shopFields.at(0), 'Le Délice');
    await tester.enterText(shopFields.at(1), 'Cuisine béninoise à Cotonou.');

    await tester.tap(find.widgetWithText(ChoiceChip, 'Restaurant'));
    await tester.pumpAndSettle();

    await tester.ensureVisible(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Snacks et restauration'));
    await tester.pumpAndSettle();

    await tester.ensureVisible(find.byTooltip('Ajouter le logo'));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('Ajouter le logo'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Choisir dans la galerie'));
    await tester.pumpAndSettle();

    await tester.ensureVisible(find.byTooltip('Ajouter la couverture'));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('Ajouter la couverture'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Choisir dans la galerie'));
    await tester.pumpAndSettle();

    await tester.tap(find.text('Suivant'));
    await tester.pumpAndSettle();
    expect(log.where((entry) => entry == 'PATCH /vendors/me').length, 2);

    // --- Étape finale : confirmation ---
    expect(find.text('D\u2019demande soumise !'), findsOneWidget);
    expect(
      find.text('Votre compte est en attente de vérification.'),
      findsOneWidget,
    );
    expect(find.text('En attente de vérification'), findsOneWidget);
    expect(find.text('Informations soumises'), findsOneWidget);
    expect(find.text('Documents reçus'), findsOneWidget);
    expect(find.text('En cours de vérification'), findsOneWidget);
    expect(find.text('Compte à activer'), findsOneWidget);

    await tester.ensureVisible(find.text('Aller au tableau de bord'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Aller au tableau de bord'));
    await tester.pumpAndSettle();
    expect(find.byType(VendorOnboardingScreen), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('dossier vendeur avec place : reprise et PATCH structuré', (
    tester,
  ) async {
    final log = <String>[];
    final patchBodies = <Map<String, dynamic>>[];
    await _pumpFlow(tester, log, patchBodies: patchBodies, started: true);

    await tester.tap(find.text('Commencer'));
    await tester.pumpAndSettle();
    expect(find.text('Cadjèhoun-Gare, Fidjrossè, Cotonou'), findsOneWidget);

    await tester.ensureVisible(find.text('Suivant'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Suivant'));
    await tester.pumpAndSettle();

    expect(patchBodies, hasLength(1));
    final patch = patchBodies.single;
    expect(patch['place'], isA<Map<String, dynamic>>());
    final place = patch['place'] as Map<String, dynamic>;
    expect(place['quartier_id'], '4');
    expect(place['quartier_nom'], 'Cadjèhoun-Gare');
    expect(place['adresse_complement'], 'Rue 12, Cadjèhoun');
    expect(log.where((entry) => entry.contains('/locations')), isEmpty);
    expect(tester.takeException(), isNull);
  });

  testWidgets('adresses boutique : lieu /geo/* et place dans le PATCH', (
    tester,
  ) async {
    final log = <String>[];
    final patchBodies = <Map<String, dynamic>>[];
    final api = ApiClient(
      tokenStore: _NoopTokenStore(),
      httpClient: _mockBackend(log, patchBodies: patchBodies),
      baseUrl: 'http://api.test',
    );
    const vendor = Vendor(
      id: 'v-1',
      businessName: 'Le Délice',
      city: 'Cotonou',
      area: 'Cadjèhoun',
      address: 'Rue 12',
      latitude: 6.3,
      longitude: 2.4,
    );
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: ShopAddressEditScreen(
            vendor: vendor,
            marketplace: MarketplaceApi(api),
          ),
        ),
      ),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));

    await _selectOfficialPlace(tester, field: find.byType(CityAreaPickerField));
    expect(log, contains('GET /geo/countries'));
    expect(log, contains('GET /geo/divisions'));
    expect(log, contains('GET /geo/localities'));

    await tester.ensureVisible(
      find.widgetWithText(FilledButton, 'Enregistrer'),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Enregistrer'));
    await tester.pumpAndSettle();

    expect(log.where((entry) => entry.contains('/locations')), isEmpty);
    expect(patchBodies, hasLength(1));
    final body = patchBodies.single;
    expect(body['place'], isA<Map<String, dynamic>>());
    final place = body['place'] as Map<String, dynamic>;
    expect(place['quartier_id'], '4');
    expect(place['quartier_nom'], 'Cadjèhoun-Gare');
    expect(place['adresse_complement'], 'Rue 12');
    expect(tester.takeException(), isNull);
  });
}
