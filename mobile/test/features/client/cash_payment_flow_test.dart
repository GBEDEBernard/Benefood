import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:latlong2/latlong.dart';

import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/features/client/checkout/checkout_screen.dart';
import 'package:beninfood/features/client/orders/orders_screen.dart';
import 'package:beninfood/shared/widgets/map_picker.dart';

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

Map<String, dynamic> _orderPayload({required String paymentMethod}) => {
  'id': 'o1',
  'reference': 'BEN-261013-CASH01',
  'status': 'awaiting_payment',
  'payment_status': 'initiated',
  'payment_method': paymentMethod,
  'subtotal': 5000,
  'delivery_fee': 1000,
  'total': 6300,
  'created_at': '2026-10-13T10:00:00Z',
  'vendor': {'id': 'v1', 'business_name': 'Chez Awalou'},
  'items': [
    {
      'id': 'i1',
      'name': 'Poulet DG',
      'quantity': 1,
      'unit_price': 5000,
      'subtotal': 5000,
    },
  ],
};

/// Backend simulé du checkout : adresses, récapitulatif, commande et paiement.
class _CheckoutBackend {
  final List<Map<String, dynamic>> orderBodies = [];
  final List<Map<String, dynamic>> addressBodies = [];
  final List<Map<String, dynamic>> summaryBodies = [];
  int paymentCreateCalls = 0;

  /// Permet de simuler un refus serveur du devis (codes métier Béninfood).
  String? summaryErrorCode;
  String? summaryErrorMessage;

  MockClient client() => MockClient((request) async {
    final jsonHeaders = {'content-type': 'application/json'};
    final path = request.url.path;

    if (path.endsWith('/geo/reverse')) {
      return http.Response(
        jsonEncode({
          'data': {
            'kind': 'locality',
            'id': '7',
            'name': 'Fidjrossè',
            'label': 'Fidjrossè, Cotonou',
            'latitude': 6.37,
            'longitude': 2.42,
            'components': {
              'country_id': 'BJ',
              'country': 'Bénin',
              'commune_id': '2',
              'commune': 'Cotonou',
              'quartier_id': '7',
              'quartier': 'Fidjrossè',
            },
          },
        }),
        200,
        headers: jsonHeaders,
      );
    }

    if (path.endsWith('/addresses')) {
      if (request.method == 'POST') {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        addressBodies.add(body);
        return http.Response(
          jsonEncode({
            'data': {
              'id': 'a2',
              'label': body['label'],
              'full_address': body['full_address'],
              'city': body['city'],
              'area': body['area'],
              'latitude': body['latitude'],
              'longitude': body['longitude'],
            },
          }),
          201,
          headers: jsonHeaders,
        );
      }
      return http.Response(
        jsonEncode({
          'data': [
            {
              'id': 'a1',
              'full_address': 'Akpakpa, Cotonou',
              'city': 'Cotonou',
              'latitude': 6.37,
              'longitude': 2.42,
            },
            {
              'id': 'a2',
              'label': 'Bureau',
              'full_address': 'Fidjrossè, Cotonou',
              'city': 'Cotonou',
              'latitude': 6.38,
              'longitude': 2.43,
            },
          ],
        }),
        200,
        headers: jsonHeaders,
      );
    }

    if (path.endsWith('/orders/checkout-drivers')) {
      return http.Response(
        jsonEncode({
          'data': {
            'pickup': {'name': 'Chez Awalou'},
            'dropoff': {'name': 'Akpakpa'},
            'radius_km': 5,
            'drivers': [
              {
                'id': 'd1',
                'name': 'Awa Diallo',
                'rating': 4.8,
                'vehicle': 'Moto',
                'distance_to_pickup_km': 2.4,
                'eta_to_pickup_s': 420,
                'approach_fee': 0,
              },
            ],
          },
        }),
        200,
        headers: jsonHeaders,
      );
    }

    if (path.endsWith('/orders/summary')) {
      summaryBodies.add(jsonDecode(request.body) as Map<String, dynamic>);
      if (summaryErrorCode != null) {
        return http.Response(
          jsonEncode({
            'errors': [
              {
                'code': summaryErrorCode,
                'message':
                    summaryErrorMessage ?? 'Erreur de calcul du tarif.',
                'field': null,
              },
            ],
          }),
          422,
          headers: jsonHeaders,
        );
      }
      return http.Response(
        jsonEncode({
          'data': {
            'subtotal': 5000,
            'delivery_fee': 1000,
            'approach_fee': 200,
            'service_fee': 300,
            'total': 6300,
            'items': const [],
            'delivery_distance_km': 4.2,
            'delivery_distance_method': 'estimated',
            'precision_low': true,
            'pickup_place': {
              'quartier_nom': 'Fidjrossè',
              'commune_nom': 'Cotonou',
            },
            'delivery_place': {
              'quartier_nom': 'Akpakpa',
              'commune_nom': 'Cotonou',
            },
          },
        }),
        200,
        headers: jsonHeaders,
      );
    }

    if (path.endsWith('/payments/create')) {
      paymentCreateCalls++;
      return http.Response(
        jsonEncode({
          'data': {
            'provider': 'fedapay',
            'status': 'pending',
            'amount': 6300,
            'checkout_url': null,
            'transaction_id': null,
          },
        }),
        200,
        headers: jsonHeaders,
      );
    }

    if (path.endsWith('/orders')) {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      orderBodies.add(body);
      return http.Response(
        jsonEncode({
          'data': _orderPayload(
            paymentMethod: body['payment_method'] as String? ?? 'online',
          ),
        }),
        201,
        headers: jsonHeaders,
      );
    }

    return http.Response(
      jsonEncode({'message': 'Not found'}),
      404,
      headers: jsonHeaders,
    );
  });
}

Future<void> _pumpCheckout(
  WidgetTester tester,
  _CheckoutBackend backend,
) async {
  final api = ApiClient(
    tokenStore: _NoopTokenStore(),
    httpClient: backend.client(),
    baseUrl: 'http://api.test',
  );
  await tester.pumpWidget(
    MaterialApp(home: CheckoutScreen(marketplace: MarketplaceApi(api))),
  );
  await tester.pumpAndSettle();
}

Future<void> _selectDriver(WidgetTester tester) async {
  final choose = find.text('Aucun livreur choisi');
  await tester.scrollUntilVisible(
    choose,
    200,
    scrollable: find.byType(Scrollable).first,
  );
  await tester.tap(choose);
  await tester.pumpAndSettle();

  // Le bouton du checkout ouvre la page « Choisir mon livreur » : carte,
  // distances au point de collecte, puis bouton de choix par livreur.
  expect(find.text('Choisir mon livreur'), findsOneWidget);
  expect(find.text('du point de collecte'), findsOneWidget);

  final pick = find.text('Choisir ce livreur');
  await tester.scrollUntilVisible(
    pick,
    150,
    scrollable: find.byType(Scrollable).last,
  );
  await tester.tap(pick);
  await tester.pumpAndSettle();
}

Future<void> _tapCommander(WidgetTester tester) async {
  await tester.scrollUntilVisible(
    find.byType(FilledButton),
    300,
    scrollable: find.byType(Scrollable).first,
  );
  await tester.tap(find.byType(FilledButton).last);
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
    'checkout : l\'option « paiement à la livraison » envoie payment_method=cash '
    'et n\'appelle pas la passerelle',
    (tester) async {
      final backend = _CheckoutBackend();
      await _pumpCheckout(tester, backend);
      await _selectDriver(tester);

      await tester.scrollUntilVisible(
        find.text('Mode de paiement'),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.text('Mode de paiement'), findsOneWidget);

      // L'en-tête BÉN INFOOD occupe le haut de l'écran : les options de
      // paiement se trouvent plus bas dans la liste, on défile jusqu'à elles.
      final onlineOption = find.text('Mobile Money (en ligne)');
      await tester.scrollUntilVisible(
        onlineOption,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(onlineOption, findsOneWidget);

      final cashOption = find.text('Paiement à la livraison');
      await tester.scrollUntilVisible(
        cashOption,
        300,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(cashOption);
      await tester.pumpAndSettle();
      await tester.tap(cashOption);
      await tester.pump();
      expect(
        find.textContaining('en espèces pour le livreur'),
        findsOneWidget,
        reason: 'montant à prévoir affiché au client',
      );

      await _tapCommander(tester);

      expect(backend.orderBodies, hasLength(1));
      expect(backend.orderBodies.single['payment_method'], 'cash');
      expect(
        backend.paymentCreateCalls,
        0,
        reason: 'commandes cash : aucun appel à la passerelle de paiement',
      );
      expect(find.text('Commande enregistrée !'), findsOneWidget);
      expect(find.textContaining('en espèces au livreur'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'checkout : Mobile Money reste le défaut et passe par la passerelle',
    (tester) async {
      final backend = _CheckoutBackend();
      await _pumpCheckout(tester, backend);
      await _selectDriver(tester);

      await _tapCommander(tester);

      expect(backend.orderBodies.single['payment_method'], 'online');
      expect(
        backend.orderBodies.single['driver_profile_id'],
        'd1',
        reason: 'le livreur choisi sur la carte est transmis à la commande',
      );
      expect(backend.paymentCreateCalls, 1);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets('checkout : la commande reste possible sans choisir de livreur', (
    tester,
  ) async {
    final backend = _CheckoutBackend();
    await _pumpCheckout(tester, backend);

    final noDriver = find.text('Aucun livreur choisi');
    await tester.scrollUntilVisible(
      noDriver,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    expect(noDriver, findsOneWidget);
    expect(
      find.text('La course sera proposée à tous les livreurs disponibles.'),
      findsOneWidget,
    );

    await _tapCommander(tester);

    expect(backend.orderBodies, hasLength(1));
    expect(
      backend.orderBodies.single.containsKey('driver_profile_id'),
      isFalse,
      reason: 'sans livreur, la commande ne cible personne',
    );
    expect(backend.paymentCreateCalls, 1);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
    'checkout : « Ajouter une nouvelle adresse » ouvre le formulaire et '
    'sélectionne l\'adresse créée',
    (tester) async {
      final backend = _CheckoutBackend();
      await _pumpCheckout(tester, backend);

      expect(find.text('Adresse de livraison'), findsOneWidget);

      final addButton = find.text('Ajouter une nouvelle adresse');
      await tester.scrollUntilVisible(
        addButton,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(addButton);
      await tester.pumpAndSettle();
      await tester.tap(addButton);
      await tester.pumpAndSettle();

      expect(find.text('Nouvelle adresse'), findsOneWidget);

      tester
          .widget<MapPicker>(find.byType(MapPicker))
          .onChanged(const LatLng(6.37, 2.42));
      await tester.pumpAndSettle();

      await tester.enterText(find.byType(TextFormField).at(0), 'Maison');
      await tester.enterText(
        find.byType(TextFormField).at(1),
        'Rue 12, Fidjrossè',
      );
      await tester.ensureVisible(find.text('Enregistrer'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Enregistrer'));
      await tester.pumpAndSettle();

      expect(backend.addressBodies, hasLength(1));
      expect(backend.addressBodies.single['full_address'], 'Rue 12, Fidjrossè');
      expect(
        backend.addressBodies.single['coordinate_source'],
        'map',
        reason: 'la source du repère posé sur la carte est transmise',
      );
      expect(
        backend.addressBodies.single['place'],
        isA<Map<String, dynamic>>()
            .having((p) => p['pays'], 'pays', 'BJ')
            .having((p) => p['quartier_id'], 'quartier_id', '7')
            .having((p) => p['commune_id'], 'commune_id', '2'),
        reason: 'le lieu officiel du reverse accompagne la coordonnée',
      );
      expect(find.text('Nouvelle adresse'), findsNothing);
      await tester.scrollUntilVisible(
        find.text('Maison'),
        -300,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.text('Maison'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets('checkout : le récapitulatif affiche le trajet serveur et le tarif estimé', (
    tester,
  ) async {
    final backend = _CheckoutBackend();
    await _pumpCheckout(tester, backend);

    expect(backend.summaryBodies, isNotEmpty);

    // La page utilise une ListView : les widgets hors écran ne sont pas
    // construits, on défile jusqu'à chaque bloc avant de le vérifier.
    final recap = find.text('Récapitulatif');
    await tester.scrollUntilVisible(
      recap,
      300,
      scrollable: find.byType(Scrollable).first,
    );
    expect(recap, findsOneWidget);

    final route = find.textContaining(
      'Boutique : Fidjrossè, Cotonou → Livraison : Akpakpa, Cotonou',
    );
    await tester.scrollUntilVisible(
      route,
      300,
      scrollable: find.byType(Scrollable).first,
    );
    expect(
      route,
      findsOneWidget,
      reason: 'les lieux viennent de /orders/summary',
    );

    final distance = find.textContaining(
      'Distance : 4.20 km · Méthode : estimée',
    );
    await tester.scrollUntilVisible(
      distance,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    expect(distance, findsOneWidget);

    final estimated = find.textContaining('tarif estimé');
    await tester.scrollUntilVisible(
      estimated,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    expect(estimated, findsOneWidget);

    final positionner = find.text('Positionner');
    await tester.scrollUntilVisible(
      positionner,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    expect(positionner, findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('checkout : changer d\'adresse relance /orders/summary', (
    tester,
  ) async {
    final backend = _CheckoutBackend();
    await _pumpCheckout(tester, backend);

    final before = backend.summaryBodies.length;
    final bureau = find.text('Bureau');
    await tester.scrollUntilVisible(
      bureau,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.tap(bureau);
    await tester.pumpAndSettle();

    expect(backend.summaryBodies.length, greaterThan(before));
    expect(backend.summaryBodies.last['address_id'], 'a2');
    expect(tester.takeException(), isNull);
  });

  testWidgets(
    'checkout : order.delivery.position_required affiche le message exact '
    'et ouvre la carte pour positionner le destinataire',
    (tester) async {
      const message =
          'Position manquante : placez un repère sur la carte avant de commander.';
      final backend = _CheckoutBackend()
        ..summaryErrorCode = 'order.delivery.position_required'
        ..summaryErrorMessage = message;
      await _pumpCheckout(tester, backend);

      final errorText = find.text(message);
      await tester.scrollUntilVisible(
        errorText,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(errorText, findsOneWidget);

      final pin = find.text('Positionner');
      await tester.scrollUntilVisible(
        pin,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(pin, findsOneWidget);
      await tester.tap(pin);
      await tester.pumpAndSettle();
      expect(find.text('Préciser la position'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'checkout : delivery.position_required est reconnu sans le préfixe '
    'order et propose aussi le repère',
    (tester) async {
      const message =
          'Position manquante : placez un repère sur la carte pour obtenir un tarif.';
      final backend = _CheckoutBackend()
        ..summaryErrorCode = 'delivery.position_required'
        ..summaryErrorMessage = message;
      await _pumpCheckout(tester, backend);

      final display = find.text(
        'Position manquante : placez un repère sur la carte avant de commander.',
      );
      await tester.scrollUntilVisible(
        display,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(display, findsOneWidget);
      expect(find.text('Positionner'), findsWidgets);
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'checkout : delivery.distance_too_far ne double pas le préfixe serveur',
    (tester) async {
      final backend = _CheckoutBackend()
        ..summaryErrorCode = 'delivery.distance_too_far'
        ..summaryErrorMessage = 'Livraison impossible : la distance dépasse 60 km.';
      await _pumpCheckout(tester, backend);

      final errorText = find.text(
        'Livraison impossible : la distance dépasse 60 km.',
      );
      await tester.scrollUntilVisible(
        errorText,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(errorText, findsOneWidget);
      expect(
        find.textContaining('Livraison impossible : Livraison impossible'),
        findsNothing,
      );
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'commandes : une commande cash en attente s\'affiche « à la livraison »',
    (tester) async {
      final backend = _CheckoutBackend();
      final api = ApiClient(
        tokenStore: _NoopTokenStore(),
        httpClient: MockClient((request) async {
          return http.Response(
            jsonEncode({
              'data': [_orderPayload(paymentMethod: 'cash')],
            }),
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
        baseUrl: 'http://api.test',
      );

      await tester.pumpWidget(
        MaterialApp(home: OrdersScreen(marketplace: MarketplaceApi(api))),
      );
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));

      expect(find.text('À la livraison'), findsOneWidget);
      expect(find.text('Paiement en espèces à la livraison'), findsOneWidget);
      expect(find.text('À payer'), findsNothing);
      expect(tester.takeException(), isNull);
      expect(backend.orderBodies, isEmpty);
    },
  );
}
