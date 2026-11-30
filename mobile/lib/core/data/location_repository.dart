import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../shared/models/geo_reference.dart';
import 'marketplace_api.dart';

/// Annulation logique d'une requête de lieu devenue obsolète (saisie suivante).
class LocationRequestCancelled implements Exception {
  const LocationRequestCancelled();
}

/// Jeton remis à zéro à chaque nouvelle recherche.
class CancelToken {
  final Completer<void> _completer = Completer<void>();

  bool _cancelled = false;
  bool get isCancelled => _cancelled;

  void cancel() {
    if (_cancelled) {
      return;
    }
    _cancelled = true;
    if (!_completer.isCompleted) {
      _completer.complete();
    }
  }

  Future<void> get cancelledFuture => _completer.future;
}

/// Point d'accès unique au référentiel officiel des lieux (`/geo/*`).
/// Centralise le cache par parent, l'annulation des requêtes périmées et le
/// même timeout que le reste de l'API (15 s dans [ApiClient]).
///
/// Aucun repli sur l'ancien référentiel seedé `/locations` : en cas d'échec,
/// le sélecteur affiche une erreur avec « Réessayer ».
class LocationRepository {
  LocationRepository({
    required this._api,
    this.cacheTtl = const Duration(minutes: 10),
    bool? clearCacheOnStart,
  }) {
    // En debug, on ne réutilise jamais un état de lieu d'une session précédente.
    if (clearCacheOnStart ?? kDebugMode) {
      clearCache();
    }
  }

  final MarketplaceApi _api;
  final Duration cacheTtl;

  final Map<String, Future<dynamic>> _cache = <String, Future<dynamic>>{};
  final Map<String, DateTime> _cachedAt = <String, DateTime>{};

  Future<List<GeoCountry>> countries({CancelToken? token}) =>
      _cached('countries', () => _run(() => _api.geoCountries(), token: token));

  Future<GeoPage<GeoDivision>> divisions({
    String? country,
    String? level,
    String? parentId,
    String? q,
    int page = 1,
    int perPage = 100,
    CancelToken? token,
  }) {
    final key = 'divisions|$country|$level|$parentId|$q|$page|$perPage';
    return _cached(
      key,
      () => _run(
        () => _api.geoDivisions(
          country: country,
          level: level,
          parentId: parentId,
          q: q,
          page: page,
          perPage: perPage,
        ),
        token: token,
      ),
    );
  }

  Future<GeoPage<GeoLocality>> localities({
    String? country,
    String? divisionId,
    String? q,
    int page = 1,
    int perPage = 100,
    CancelToken? token,
  }) {
    final key = 'localities|$country|$divisionId|$q|$page|$perPage';
    return _cached(
      key,
      () => _run(
        () => _api.geoLocalities(
          country: country,
          divisionId: divisionId,
          q: q,
          page: page,
          perPage: perPage,
        ),
        token: token,
      ),
    );
  }

  /// La recherche n'est pas mise en cache : le terme change à chaque frappe.
  Future<List<GeoPlace>> search(
    String query, {
    String? country,
    String? level,
    String? parentId,
    String? divisionId,
    int limit = 20,
    CancelToken? token,
  }) => _run(
    () => _api.geoSearch(
      query,
      country: country,
      level: level,
      parentId: parentId,
      divisionId: divisionId,
      limit: limit,
    ),
    token: token,
  );

  /// Géocodage inversé : la clé de cache arrondit le point à 5 décimales
  /// (~1 m) et inclut le pays, afin qu'un déplacement minuscule du pin ne
  /// déclenche pas une requête réseau supplémentaire.
  Future<GeoPlace?> reverse(
    double latitude,
    double longitude, {
    String? country,
    CancelToken? token,
  }) {
    // Un reverse annulé ne doit jamais ressortir du cache : le pin a déjà
    // changé et un résultat périmé écraserait le lieu affiché.
    if (token?.isCancelled ?? false) {
      throw const LocationRequestCancelled();
    }

    final key = 'reverse|${latitude.toStringAsFixed(5)}|'
        '${longitude.toStringAsFixed(5)}|${country ?? ''}';

    return _cached(
      key,
      () => _run(
        () => _api.geoReverse(latitude, longitude, country: country),
        token: token,
      ),
    );
  }

  void clearCache() {
    _cache.clear();
    _cachedAt.clear();
  }

  Future<T> _cached<T>(String key, Future<T> Function() loader) {
    final cachedAt = _cachedAt[key];
    if (cachedAt != null && DateTime.now().difference(cachedAt) > cacheTtl) {
      _cache.remove(key);
      _cachedAt.remove(key);
    }

    final existing = _cache[key];
    if (existing is Future<T>) {
      return existing;
    }

    final future = loader();
    _cache[key] = future;
    _cachedAt[key] = DateTime.now();
    future.then(
      (_) {},
      onError: (Object _) {
        _cache.remove(key);
        _cachedAt.remove(key);
      },
    );
    return future;
  }

  Future<T> _run<T>(Future<T> Function() call, {CancelToken? token}) {
    if (token == null) {
      return call();
    }
    // Un jeton déjà annulé ne doit surtout pas déclencher d'appel réseau.
    if (token.isCancelled) {
      throw const LocationRequestCancelled();
    }
    return Future.any([
      call(),
      token.cancelledFuture.then((_) => throw const LocationRequestCancelled()),
    ]);
  }
}

/// Normalise une recherche (minuscules, sans accents) côté client également :
/// « calavi » doit trouver « Abomey-Calavi » même sur une liste déjà chargée.
String normalizeGeoText(String value) {
  const replacements = <String, String>{
    'à': 'a',
    'â': 'a',
    'ä': 'a',
    'ã': 'a',
    'á': 'a',
    'è': 'e',
    'ê': 'e',
    'ë': 'e',
    'é': 'e',
    'ì': 'i',
    'î': 'i',
    'ï': 'i',
    'í': 'i',
    'ò': 'o',
    'ô': 'o',
    'ö': 'o',
    'õ': 'o',
    'ó': 'o',
    'ù': 'u',
    'û': 'u',
    'ü': 'u',
    'ú': 'u',
    'ç': 'c',
    'ñ': 'n',
    'ý': 'y',
    'ÿ': 'y',
  };
  var result = value.toLowerCase();
  replacements.forEach((from, to) {
    result = result.replaceAll(from, to);
  });
  return result;
}
