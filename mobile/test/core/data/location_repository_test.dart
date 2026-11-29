import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:beninfood/core/data/location_repository.dart';
import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';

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

void main() {
  const headers = {'content-type': 'application/json'};

  testWidgets('LocationRepository : cache par parent et annulation', (
    tester,
  ) async {
    final calls = <String>[];
    final client = MockClient((request) async {
      final query = request.url.queryParameters;
      calls.add('${request.url.path}?${request.url.query}');

      if (request.url.path.endsWith('/geo/divisions')) {
        return http.Response(
          jsonEncode({
            'data': [
              {
                'id': 20,
                'country_id': 1,
                'parent_id': 8,
                'level': query['level'],
                'name': 'Abomey-Calavi',
                'code': null,
                'path': ['Bénin', 'Atlantique', 'Abomey-Calavi'],
                'label': 'Bénin / Atlantique / Abomey-Calavi',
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
          headers: headers,
        );
      }
      if (request.url.path.endsWith('/geo/search')) {
        return http.Response(jsonEncode({'data': []}), 200, headers: headers);
      }
      return http.Response(
        jsonEncode({'message': 'Not found'}),
        404,
        headers: headers,
      );
    });

    final repository = LocationRepository(
      api: MarketplaceApi(
        ApiClient(
          tokenStore: _NoopTokenStore(),
          httpClient: client,
          baseUrl: 'http://api.test',
        ),
      ),
    );

    final first = await repository.divisions(
      country: 'BJ',
      level: 'commune',
      parentId: '8',
    );
    final second = await repository.divisions(
      country: 'BJ',
      level: 'commune',
      parentId: '8',
    );

    expect(first.items, hasLength(1));
    expect(first.items.first.id, '20');
    expect(first.items.first.parentId, '8');
    expect(second.items.first.name, 'Abomey-Calavi');
    expect(
      calls,
      hasLength(1),
      reason: 'le même parent doit être servi depuis le cache',
    );

    final otherParent = await repository.divisions(
      country: 'BJ',
      level: 'commune',
      parentId: '9',
    );
    expect(otherParent.items, hasLength(1));
    expect(
      calls,
      hasLength(2),
      reason: 'un autre parent déclenche un nouvel appel',
    );

    final token = CancelToken();
    final pending = repository.search('calavi', token: token);
    token.cancel();
    await expectLater(pending, throwsA(isA<LocationRequestCancelled>()));
  });

  test('reverse : cache arrondi et annulation de la requête périmée', () async {
    var calls = 0;
    final client = MockClient((request) async {
      calls++;
      return http.Response(
        jsonEncode({
          'data': {
            'kind': 'division',
            'id': 148,
            'name': 'Godomey',
            'components': {
              'locality_id': 1293,
              'locality': 'Godomey-Togoudo',
              'precision_level': 'locality',
            },
          },
        }),
        200,
        headers: headers,
      );
    });
    final repository = LocationRepository(
      api: MarketplaceApi(
        ApiClient(
          tokenStore: _NoopTokenStore(),
          httpClient: client,
          baseUrl: 'http://api.test',
        ),
      ),
    );

    final first = await repository.reverse(6.4014291, 2.3413266, country: 'BJ');
    expect(first?.localityId, '1293');
    expect(calls, 1);

    // Un déplacement sub-métrique ne doit pas déclencher un nouvel appel.
    await repository.reverse(6.40142914, 2.34132659, country: 'BJ');
    expect(calls, 1);

    final token = CancelToken();
    final pending = repository.reverse(6.5, 2.5, token: token);
    token.cancel();
    await expectLater(pending, throwsA(isA<LocationRequestCancelled>()));
    expect(calls, 1, reason: 'un jeton annulé ne part jamais sur le réseau');
  });

  testWidgets('cache réinitialisé au démarrage en debug', (tester) async {
    var calls = 0;
    final client = MockClient((request) async {
      calls++;
      return http.Response(
        jsonEncode({
          'data': [
            {
              'id': 20,
              'country_id': 1,
              'parent_id': 8,
              'level': 'commune',
              'name': 'Abomey-Calavi',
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
        headers: const {'content-type': 'application/json'},
      );
    });
    final api = MarketplaceApi(
      ApiClient(
        tokenStore: _NoopTokenStore(),
        httpClient: client,
        baseUrl: 'http://api.test',
      ),
    );

    final first = LocationRepository(api: api, clearCacheOnStart: true);
    await first.divisions(country: 'BJ', level: 'commune', parentId: '8');
    expect(calls, 1);

    final second = LocationRepository(api: api, clearCacheOnStart: true);
    await second.divisions(country: 'BJ', level: 'commune', parentId: '8');
    expect(calls, 2, reason: 'aucun état de lieu de la session précédente');
  });

  test('normalizeGeoText : casse et accents ignorés', () {
    expect(normalizeGeoText('Cadjèhoun-Gare'), contains('cadjehoun'));
    expect(normalizeGeoText('Abomey-Calavi'), contains('calavi'));
    expect(normalizeGeoText('ÉTÉ'), 'ete');
  });

  test('jeton déjà annulé : aucun appel réseau déclenché', () async {
    var calls = 0;
    final client = MockClient((request) async {
      calls++;
      return http.Response(
        jsonEncode({'data': []}),
        200,
        headers: headers,
      );
    });
    final repository = LocationRepository(
      api: MarketplaceApi(
        ApiClient(
          tokenStore: _NoopTokenStore(),
          httpClient: client,
          baseUrl: 'http://api.test',
        ),
      ),
    );

    final token = CancelToken()..cancel();
    await expectLater(
      () => repository.reverse(6.36, 2.4, token: token),
      throwsA(isA<LocationRequestCancelled>()),
    );
    expect(calls, 0);
  });
}
