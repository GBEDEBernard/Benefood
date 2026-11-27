import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:image_picker/image_picker.dart';

import 'package:beninfood/core/auth/session_provider.dart';
import 'package:beninfood/core/data/marketplace_api.dart';
import 'package:beninfood/core/http/api_client.dart';
import 'package:beninfood/features/client/account/profile_edit_screen.dart';

class _TestTokenStore implements TokenStore {
  @override
  Future<String?> readToken() async => 'test-token';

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

Map<String, dynamic> _placePayload() => {
  'pays': 'BJ',
  'departement_id': '1',
  'departement_nom': 'Atlantique',
  'commune_id': '2',
  'commune_nom': 'Abomey-Calavi',
  'arrondissement_id': '3',
  'arrondissement_nom': 'Calavi',
  'quartier_id': '4',
  'quartier_nom': 'Agamandin',
  'adresse_complement': 'Rue des Écoles',
};

String _statusPath(String role) => switch (role) {
  'vendor' => '/vendors/me/status',
  'driver' => '/driver/me/status',
  _ => '/client/me/status',
};

String _documentPath(String role) => switch (role) {
  'vendor' => '/vendors/me/documents/doc-1/download',
  'driver' => '/driver/me/documents/doc-1/download',
  _ => '/client/me/documents/doc-1/download',
};

MockClient _backend(
  String role,
  List<String> log, {
  List<bool>? signedAuth,
  List<Map<String, dynamic>?>? patchBodies,
}) {
  const jsonHeaders = {'content-type': 'application/json'};
  final profile = {
    'id': 'profile-1',
    'status': 'pending',
    'full_name': 'Awa Sossou',
    'phone': '+22997000050',
    'address': 'Rue des Écoles',
    'city': 'Abomey-Calavi',
    'place': _placePayload(),
  };
  // Première pièce de chaque rôle : elle est visible sans scroll dans le test.
  const documentType = 'id_card';

  return MockClient((request) async {
    final path = request.url.path;
    log.add('${request.method} $path');

    if (request.method == 'PATCH' && path == '/me') {
      patchBodies?.add(jsonDecode(request.body) as Map<String, dynamic>);
      return http.Response(
        jsonEncode({'data': profile}),
        200,
        headers: jsonHeaders,
      );
    }

    if (path == _statusPath(role)) {
      final body = jsonEncode({
        'data': {
          role == 'vendor' ? 'vendor' : 'profile': profile,
          'documents': [
            {
              'id': 'doc-1',
              'type': documentType,
              'status': 'submitted',
              'file_name': 'holder.png',
              'url':
                  'http://api.test${_documentPath(role)}?expires=123&signature=abc',
            },
          ],
        },
      });
      return http.Response(body, 200, headers: jsonHeaders);
    }

    if (path == _documentPath(role)) {
      signedAuth?[0] = request.headers['Authorization'] == 'Bearer test-token';
      return http.Response.bytes(
        _pngBytes,
        200,
        headers: {'content-type': 'image/png'},
      );
    }

    if (path == '/me') {
      return http.Response(
        jsonEncode({
          'data': {
            'id': 'user-1',
            'name': 'Awa Sossou',
            'phone': '+22997000050',
            'email': 'awa@example.test',
            'avatar_url': null,
            'roles': [
              {'slug': role, 'name': role, 'is_active': true},
            ],
            'adresse_texte': 'Rue des Écoles',
          },
        }),
        200,
        headers: jsonHeaders,
      );
    }

    if (path == '/me/avatar') {
      return http.Response(
        jsonEncode({
          'data': {
            'id': 'user-1',
            'name': 'Awa Sossou',
            'phone': '+22997000050',
            'avatar_url': 'http://api.test/storage/avatars/avatar.png',
            'avatar_is_custom': true,
            'roles': const [],
          },
        }),
        200,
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

Future<void> _pumpProfile(
  WidgetTester tester, {
  required String role,
  required MockClient client,
  Future<XFile?> Function(ImageSource source)? imagePicker,
}) async {
  final api = ApiClient(
    tokenStore: _TestTokenStore(),
    httpClient: client,
    baseUrl: 'http://api.test',
  );
  final session = SessionProvider(api: api);
  final router = GoRouter(
    initialLocation: '/root',
    routes: [
      GoRoute(path: '/root', builder: (context, state) => const Scaffold()),
      GoRoute(
        path: '/',
        builder: (context, state) => ProfileEditScreen(
          marketplace: MarketplaceApi(api),
          session: session,
          roleContext: role,
          imagePicker: imagePicker,
          imageCropper: (bytes) async => bytes,
        ),
      ),
    ],
  );
  await tester.pumpWidget(MaterialApp.router(routerConfig: router));
  router.push('/');
  await tester.pumpAndSettle();
}

Finder get _profileScrollable => find
    .descendant(
      of: find.byKey(const Key('profile-scroll')),
      matching: find.byType(Scrollable),
    )
    .first;

Future<void> _tapSave(WidgetTester tester) async {
  final button = find.text('Enregistrer');
  await tester.scrollUntilVisible(button, 100, scrollable: _profileScrollable);
  await tester.pumpAndSettle();
  await tester.tap(button);
  await tester.pumpAndSettle();
}

void main() {
  for (final role in ['client', 'vendor', 'driver']) {
    testWidgets(
      'profil $role affiche le lieu structuré et les pièces signées',
      (tester) async {
        final log = <String>[];
        final signedAuth = [false];

        await _pumpProfile(
          tester,
          role: role,
          client: _backend(role, log, signedAuth: signedAuth),
        );

        expect(
          find.text('Lieu structuré', skipOffstage: false),
          findsOneWidget,
        );
        expect(
          find.text('Agamandin, Calavi, Abomey-Calavi', skipOffstage: false),
          findsOneWidget,
        );
        expect(
          find.byWidgetPredicate(
            (widget) =>
                widget is TextField &&
                widget.controller?.text == 'Rue des Écoles',
            skipOffstage: false,
          ),
          findsOneWidget,
        );
        await tester.scrollUntilVisible(
          find.text('En vérification'),
          100,
          scrollable: _profileScrollable,
        );
        expect(find.text('En vérification', skipOffstage: false), findsWidgets);
        expect(
          find.byIcon(Icons.edit_outlined, skipOffstage: false),
          findsWidgets,
        );
        expect(log, contains('GET ${_documentPath(role)}'));
        expect(
          signedAuth.first,
          isTrue,
          reason: 'la pièce doit être téléchargée avec le token Sanctum',
        );
        expect(log.where((entry) => entry.endsWith('/locations')), isEmpty);
      },
    );
  }

  testWidgets('la sauvegarde envoie role_context, téléphone et place', (
    tester,
  ) async {
    final log = <String>[];
    final patchBodies = <Map<String, dynamic>?>[];

    await _pumpProfile(
      tester,
      role: 'client',
      client: _backend('client', log, patchBodies: patchBodies),
    );
    await _tapSave(tester);

    expect(patchBodies, isNotEmpty);
    final body = patchBodies.first!;
    expect(body['role_context'], 'client');
    expect(body['phone'], '+22997000050');
    expect(body['adresse_texte'], 'Rue des Écoles');
    final place = body['place'] as Map<String, dynamic>;
    expect(place['commune_id'], '2');
    expect(place['quartier_nom'], 'Agamandin');
    expect(place['adresse_complement'], 'Rue des Écoles');
  });

  testWidgets('l’avatar est recadré, prévisualisé puis envoyé', (tester) async {
    final log = <String>[];
    ImageSource? requestedSource;
    Future<XFile?> picker(ImageSource source) async {
      requestedSource = source;
      return XFile.fromData(
        _pngBytes,
        name: 'holder.png',
        mimeType: 'image/png',
      );
    }

    await _pumpProfile(
      tester,
      role: 'client',
      client: _backend('client', log),
      imagePicker: picker,
    );

    await tester.tap(find.text('Changer la photo'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Choisir dans la galerie'));
    await tester.pumpAndSettle();
    expect(requestedSource, ImageSource.gallery);

    await tester.pumpAndSettle(const Duration(milliseconds: 100));
    await tester.tap(find.text('Utiliser'));
    await tester.pumpAndSettle();

    expect(log, contains('POST /me/avatar'));
  });
}
