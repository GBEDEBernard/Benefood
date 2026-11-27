import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/foundation.dart' show debugPrint;
import 'package:http/http.dart' as http;

import '../config/app_config.dart';
import '../errors/api_exception.dart';

/// Accès à l'API Béninfood `/api/v1`.
///
/// - Injecte le token Sanctum (`Authorization: Bearer`)
/// - Décode la réponse JSON et lève une [ApiException] normalisée (J24)
/// - Gère le refresh du token sur 401 (une seule tentative)
class ApiClient {
  ApiClient({
    http.Client? httpClient,
    required TokenStore tokenStore,
    String? baseUrl,
    this.timeout = const Duration(seconds: 15),
  }) : _http = httpClient ?? http.Client(),
       _baseUrlOverride = baseUrl,
       _tokenStore = tokenStore;

  final http.Client _http;
  final String? _baseUrlOverride;
  final TokenStore _tokenStore;

  /// Délai maximal d'une requête réseau avant de lever [ApiException.timeout].
  /// Sans cela, une IP injoignable (ex. `10.0.2.2` sur appareil physique)
  /// laisse les écrans en chargement indéfini.
  final Duration timeout;

  bool _refreshing = false;
  final List<Completer<void>> _refreshQueue = [];

  String get _baseUrl => _baseUrlOverride ?? AppConfig.apiUrl;

  String? get baseUrl => _baseUrl;

  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, Object?> query = const {},
    bool auth = true,
  }) {
    return _request('GET', path, query: query, auth: auth);
  }

  /// Récupère les octets d'une URL (notamment une URL signée) sans la
  /// réécrire : la signature dépend de l'hôte, du chemin et de la query.
  /// Le token Sanctum est ajouté car les pièces privées exigent une session.
  Future<Uint8List> getBytes(String url, {bool auth = true}) async {
    final uri = url.startsWith('http://') || url.startsWith('https://')
        ? Uri.parse(url)
        : _uri(url);
    final request = http.Request('GET', uri);
    request.headers.addAll(AppConfig.tunnelHeaders);
    request.headers['Accept'] = '*/*';
    if (auth) {
      final token = await _tokenStore.readToken().timeout(
        const Duration(seconds: 5),
        onTimeout: () => null,
      );
      if (token != null) {
        request.headers['Authorization'] = 'Bearer $token';
      }
    }

    var response = await _send(request);
    if (response.statusCode == 401 && auth && await _refreshToken()) {
      final refreshed = await _tokenStore.readToken().timeout(
        const Duration(seconds: 5),
        onTimeout: () => null,
      );
      if (refreshed != null) {
        request.headers['Authorization'] = 'Bearer $refreshed';
      }
      response = await _send(request);
    }

    if (response.statusCode >= 200 && response.statusCode < 300) {
      return Uint8List.fromList(response.bodyBytes);
    }

    final exception = ApiException.fromResponse(response);
    debugPrint(
      'BENINFOOD_API ERROR GET ${response.request?.url} '
      '-> ${exception.status} ${exception.code ?? 'no-code'}: ${exception.message}',
    );
    throw exception;
  }

  Future<Map<String, dynamic>> post(
    String path, {
    Object? body,
    Map<String, Object?> query = const {},
    bool auth = true,
  }) {
    return _request('POST', path, body: body, query: query, auth: auth);
  }

  Future<Map<String, dynamic>> patch(
    String path, {
    Object? body,
    Map<String, Object?> query = const {},
    bool auth = true,
  }) {
    return _request('PATCH', path, body: body, query: query, auth: auth);
  }

  Future<Map<String, dynamic>> delete(
    String path, {
    Object? body,
    Map<String, Object?> query = const {},
    bool auth = true,
  }) {
    return _request('DELETE', path, body: body, query: query, auth: auth);
  }

  /// Envoie un upload multipart (fichier + champs).
  Future<Map<String, dynamic>> multipart(
    String path, {
    required Map<String, String> fields,
    Map<String, List<int>>? files,
    Map<String, String>? fileNames,
    bool auth = true,
    String method = 'POST',
    void Function(int sent, int total)? onProgress,
  }) async {
    final uri = _uri(path);

    try {
      Future<http.Response> sendRequest() async {
        final request = http.MultipartRequest(method, uri);
        request.headers.addAll(AppConfig.tunnelHeaders);
        request.headers['Accept'] = 'application/json';
        request.headers['Accept-Language'] = 'fr';
        if (auth) {
          final token = await _tokenStore.readToken();
          if (token != null) {
            request.headers['Authorization'] = 'Bearer $token';
          }
        }
        request.fields.addAll(fields);
        files?.forEach((name, bytes) {
          final fileName = fileNames?[name] ?? '$name.bin';
          request.files.add(
            http.MultipartFile.fromBytes(
              name,
              bytes,
              filename: fileName,
              contentType: _contentTypeFor(fileName),
            ),
          );
        });

        // Les uploads (surtout les vidéos et le cold start Render) peuvent
        // dépasser le timeout court des requêtes JSON.
        const uploadTimeout = Duration(seconds: 90);

        // Via `_http` (et non `request.send()`) : même client injecté,
        // mêmes timeouts et mêmes tests que le reste des requêtes.
        final streamed = await _http.send(request).timeout(uploadTimeout);
        return await http.Response.fromStream(streamed).timeout(uploadTimeout);
      }

      var response = await sendRequest();
      if (response.statusCode == 401 && auth && await _refreshToken()) {
        response = await sendRequest();
      }
      return await _decode(response, method: method, uri: uri);
    } on TimeoutException {
      throw ApiException.timeout();
    } on http.ClientException catch (e) {
      throw ApiException.network(e.message);
    }
  }

  Future<Map<String, dynamic>> _request(
    String method,
    String path, {
    Object? body,
    Map<String, Object?> query = const {},
    bool auth = true,
  }) async {
    _lastMethod = method;
    _lastPath = path;
    _lastBody = body;
    _lastQuery = query;
    _lastAuth = auth;

    final uri = _uri(path, query: query);

    final request = http.Request(method, uri);
    request.headers.addAll(AppConfig.tunnelHeaders);
    if (auth) {
      final token = await _tokenStore.readToken().timeout(
        const Duration(seconds: 5),
        onTimeout: () => null,
      );
      if (token != null) {
        request.headers['Authorization'] = 'Bearer $token';
      }
    }
    request.headers['Accept'] = 'application/json';
    request.headers['Accept-Language'] = 'fr';
    if (body != null) {
      request.headers['Content-Type'] = 'application/json';
      request.body = jsonEncode(body);
    }

    final response = await _send(request);
    return _decode(
      response,
      attemptsLeft: auth ? 1 : 0,
      method: method,
      uri: uri,
    );
  }

  Future<http.Response> _send(http.Request request) async {
    try {
      final streamed = await _http.send(request).timeout(timeout);
      return await http.Response.fromStream(streamed).timeout(timeout);
    } on TimeoutException {
      debugPrint('BENINFOOD_API TIMEOUT ${request.method} ${request.url}');
      throw ApiException.timeout();
    } on http.ClientException catch (e) {
      debugPrint(
        'BENINFOOD_API NETWORK ${request.method} ${request.url}: ${e.message}',
      );
      throw ApiException.network(e.message);
    } catch (e) {
      debugPrint('BENINFOOD_API NETWORK ${request.method} ${request.url}: $e');
      throw ApiException.network(e.toString());
    }
  }

  Future<Map<String, dynamic>> _decode(
    http.Response response, {
    int attemptsLeft = 0,
    String? method,
    Uri? uri,
  }) async {
    if (response.statusCode == 401 && attemptsLeft > 0) {
      final refreshed = await _refreshToken();
      if (refreshed) {
        return _retryLastRequest();
      }
    }

    if (response.statusCode >= 200 && response.statusCode < 300) {
      if (response.body.isEmpty) {
        return const {};
      }

      final decoded = jsonDecode(response.body);
      if (decoded is Map<String, dynamic>) {
        return decoded;
      }
      if (decoded is List) {
        return {'data': decoded};
      }
      return {'data': decoded};
    }

    final exception = ApiException.fromResponse(response);
    debugPrint(
      'BENINFOOD_API ERROR ${method ?? '?'} ${uri ?? response.request?.url} '
      '-> ${exception.status} ${exception.code ?? 'no-code'}: ${exception.message}',
    );
    throw exception;
  }

  Object? _lastBody;
  Map<String, Object?>? _lastQuery;
  String? _lastMethod;
  String? _lastPath;
  bool _lastAuth = true;

  Future<Map<String, dynamic>> _retryLastRequest() => _request(
    _lastMethod!,
    _lastPath!,
    body: _lastBody,
    query: _lastQuery ?? const {},
    auth: _lastAuth,
  );

  Future<bool> _refreshToken() async {
    if (_refreshing) {
      final completer = Completer<void>();
      _refreshQueue.add(completer);
      await completer.future;
      return true;
    }

    _refreshing = true;
    try {
      final token = await _tokenStore.readToken();
      if (token == null) {
        return false;
      }

      // Le backend Sanctu crée un nouveau token pour la session courante.
      final response = await http
          .post(
            _uri('/auth/refresh'),
            headers: {
              ...AppConfig.tunnelHeaders,
              'Accept': 'application/json',
              'Authorization': 'Bearer $token',
            },
          )
          .timeout(timeout);

      if (response.statusCode == 200) {
        final body = jsonDecode(response.body) as Map<String, dynamic>;
        final payload = _extractPayload(body);
        await _tokenStore.write(payload);
        return true;
      }

      await _tokenStore.clear();
      return false;
    } catch (_) {
      return false;
    } finally {
      _refreshing = false;
      for (final completer in _refreshQueue) {
        completer.complete();
      }
      _refreshQueue.clear();
    }
  }

  Map<String, dynamic> _extractPayload(Map<String, dynamic> body) {
    final data = body['data'];
    if (data is Map<String, dynamic> && data.containsKey('access_token')) {
      return data;
    }
    return body;
  }

  Uri _uri(String path, {Map<String, Object?> query = const {}}) {
    final normalized = path.startsWith('/') ? path : '/$path';
    final uri = Uri.parse('$_baseUrl$normalized');
    if (query.isEmpty) {
      return uri;
    }
    final map = <String, String>{};
    query.forEach((key, value) {
      if (value != null) {
        map[key] = value.toString();
      }
    });
    return uri.replace(queryParameters: map);
  }
}

/// Type MIME déduit de l'extension du fichier envoyé en multipart.
/// Évite que Laravel reçoive un `application/octet-stream` générique.
http.MediaType? _contentTypeFor(String fileName) {
  final lower = fileName.toLowerCase();
  if (lower.endsWith('.png')) return http.MediaType('image', 'png');
  if (lower.endsWith('.webp')) return http.MediaType('image', 'webp');
  if (lower.endsWith('.gif')) return http.MediaType('image', 'gif');
  if (lower.endsWith('.heic') || lower.endsWith('.heif')) {
    return http.MediaType('image', 'heic');
  }
  if (lower.endsWith('.jpg') || lower.endsWith('.jpeg')) {
    return http.MediaType('image', 'jpeg');
  }
  if (lower.endsWith('.mp4')) return http.MediaType('video', 'mp4');
  if (lower.endsWith('.mov')) return http.MediaType('video', 'quicktime');
  if (lower.endsWith('.webm')) return http.MediaType('video', 'webm');
  if (lower.endsWith('.pdf')) return http.MediaType('application', 'pdf');
  return null;
}

/// Persistance du token (SecureStorage côté App).
abstract interface class TokenStore {
  Future<String?> readToken();

  Future<String?> readRefreshToken();

  Future<void> write(Map<String, dynamic> authPayload);

  Future<void> clear();
}
