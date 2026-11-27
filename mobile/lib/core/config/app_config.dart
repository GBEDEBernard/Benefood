import 'package:flutter/foundation.dart'
    show TargetPlatform, defaultTargetPlatform, kIsWeb, kReleaseMode;

class AppConfig {
  const AppConfig._();

  static const String appName = 'Béninfood';

  /// Domaine public fixe de l'API Laravel déployée sur Render.
  ///
  /// À renseigner sans `/api` ni slash final : [apiUrl] ajoute `/api/v1`.
  static const String productionApiBaseUrl = 'https://benefood.onrender.com';

  /// En-tête exigé par les anciens tunnels ngrok gratuits (surcharges
  /// persistantes) pour éviter la page d'avertissement HTML. Inutile sur Render,
  /// mais conservé pour ne pas casser les installs encore configurées ainsi.
  static const Map<String, String> tunnelHeaders = {
    'ngrok-skip-browser-warning': 'true',
  };

  /// URL de base de l'API Laravel.
  ///
  /// Priorité : 1) surcharge persistée dans l'app (écran « Serveur »),
  /// 2) `--dart-define=API_BASE_URL=...` au build,
  /// 3) défaut selon la plateforme :
  /// - Build release (APK des testeurs) : [productionApiBaseUrl].
  /// - Appareil physique en debug : régler via l'écran « Serveur ».
  /// - Émulateur Android : `10.0.2.2` (= loopback de la machine hôte).
  /// - Desktop & iOS Simulator : `127.0.0.1`.
  static String? apiBaseUrlOverride;

  static String get apiBaseUrl => resolveBaseUrl(apiBaseUrlOverride);

  /// Nettoie une URL de base saisie au build (`--dart-define`) ou dans
  /// l'écran « Serveur ».
  ///
  /// Sans ce nettoyage, `https://host/` donne `https://host//api/v1` et
  /// Laravel répond 404 « Ressource introuvable. » à toutes les requêtes.
  static String normalizeBaseUrl(String raw) {
    var value = raw.trim().replaceFirst(RegExp(r'/+$'), '');
    value = value.replaceFirst(RegExp(r'/api(?:/v\d+)?$'), '');
    return value.replaceFirst(RegExp(r'/+$'), '');
  }

  /// Résout l'URL de base à partir d'une surcharge éventuelle.
  ///
  /// Les adresses de tunnels temporaires (Cloudflare `trycloudflare.com`,
  /// anciens sous-domaines ngrok) sont ignorées : une mise à jour de l'app ne
  /// doit pas rester bloquée sur une URL enregistrée par une version
  /// précédente.
  static String resolveBaseUrl(String? override) {
    final value = override?.trim();
    if (value != null && value.isNotEmpty && !_isStaleTunnelUrl(value)) {
      return normalizeBaseUrl(value);
    }
    return normalizeBaseUrl(defaultApiBaseUrl);
  }

  static bool _isStaleTunnelUrl(String url) {
    if (url.contains('trycloudflare.com')) {
      return true;
    }
    final host = Uri.tryParse(url)?.host ?? '';
    if (host.endsWith('.ngrok-free.app') || host.endsWith('.ngrok-free.dev')) {
      return host != Uri.parse(productionApiBaseUrl).host;
    }
    return false;
  }

  static String get defaultApiBaseUrl {
    const fromEnv = String.fromEnvironment('API_BASE_URL');
    if (fromEnv.isNotEmpty) return fromEnv;

    // APK release : toujours le domaine fixe, quel que soit l'appareil.
    if (kReleaseMode) return productionApiBaseUrl;

    // Émulateur Android : 10.0.2.2 pointe vers la machine hôte.
    if (!kIsWeb && defaultTargetPlatform == TargetPlatform.android) {
      return 'http://10.0.2.2:8000';
    }
    return 'http://127.0.0.1:8000';
  }

  static const String apiVersion = 'v1';

  /// Fond de carte configurable au build :
  /// `--dart-define=MAP_TILE_URL=https://…/{z}/{x}/{y}.png`.
  ///
  /// Le serveur public OpenStreetMap reste le repli de développement ; il ne
  /// doit pas être utilisé pour un déploiement à fort trafic.
  static const String mapTileUrl = String.fromEnvironment(
    'MAP_TILE_URL',
    defaultValue: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
  );

  static const String mapAttribution = String.fromEnvironment(
    'MAP_ATTRIBUTION',
    defaultValue: '© OpenStreetMap',
  );

  /// Fréquence d'envoi de la position livreur (secondes).
  static const int locationIntervalSeconds = int.fromEnvironment(
    'LOCATION_INTERVAL_S',
    defaultValue: 4,
  );

  /// Déplacement minimal avant un nouvel envoi GPS (mètres).
  static const int locationDistanceFilterMeters = int.fromEnvironment(
    'LOCATION_DISTANCE_FILTER_M',
    defaultValue: 10,
  );

  /// Fréquence d'envoi de la position d'un livreur en ligne mais sans mission
  /// (secondes). Doit rester inférieure à la fraîcheur GPS exigée côté serveur
  /// (300 s par défaut) pour que le livreur reste visible des clients.
  static const int idleLocationIntervalSeconds = int.fromEnvironment(
    'IDLE_LOCATION_INTERVAL_S',
    defaultValue: 60,
  );

  /// Âge à partir duquel la position est signalée comme ancienne.
  static const int staleWarnSeconds = int.fromEnvironment(
    'STALE_WARN_S',
    defaultValue: 30,
  );

  /// Âge à partir duquel l'ETA est masquée (position trop ancienne).
  static const int staleHideEtaSeconds = int.fromEnvironment(
    'STALE_HIDE_ETA_S',
    defaultValue: 120,
  );

  /// Seuil de recalcul d'itinéraire (écart en mètres).
  static const int rerouteDeviationMeters = int.fromEnvironment(
    'REROUTE_DEVIATION_M',
    defaultValue: 50,
  );

  /// Intervalle minimal entre deux recalculs automatiques (secondes).
  static const int rerouteMinIntervalSeconds = int.fromEnvironment(
    'REROUTE_MIN_INTERVAL_S',
    defaultValue: 45,
  );

  /// Rayon d'arrivée au point de livraison (mètres).
  static const int arrivalRadiusMeters = int.fromEnvironment(
    'ARRIVAL_RADIUS_M',
    defaultValue: 120,
  );

  /// Missions simultanées autorisées pour un livreur.
  static const int maxActiveMissions = int.fromEnvironment(
    'MAX_ACTIVE_MISSIONS',
    defaultValue: 2,
  );

  /// Code ISO du référentiel national utilisé pour valider un point sur la carte.
  static const String beninCountryCode = 'BJ';

  /// Précision GPS maximale acceptée sans avertissement (mètres).
  /// Au-delà, le sélecteur propose « Réessayer » ou « Ajuster le pin ».
  static const int gpsMaxAccuracyMeters = int.fromEnvironment(
    'GPS_MAX_ACCURACY_M',
    defaultValue: 100,
  );

  /// Bornes grossières du Bénin : un pin situé en dehors n'est pas rattaché
  /// automatiquement à une commune (repli manuel obligatoire).
  static double get beninMinLatitude =>
      double.parse(const String.fromEnvironment('BENIN_MIN_LAT', defaultValue: '6.2'));
  static double get beninMaxLatitude =>
      double.parse(const String.fromEnvironment('BENIN_MAX_LAT', defaultValue: '9.4'));
  static double get beninMinLongitude =>
      double.parse(const String.fromEnvironment('BENIN_MIN_LNG', defaultValue: '1.6'));
  static double get beninMaxLongitude =>
      double.parse(const String.fromEnvironment('BENIN_MAX_LNG', defaultValue: '3.8'));

  /// Écart maximal toléré entre le pin confirmé et le lieu choisi dans la liste.
  ///
  /// 2 km en zone urbaine (quartier), 5 km en zone rurale (village/hameau) :
  /// au-delà, le sélecteur demande « Garder le lieu choisi » ou
  /// « Utiliser le lieu détecté » avant toute validation.
  static const int pinPlaceMismatchUrbanMeters = int.fromEnvironment(
    'PIN_PLACE_MISMATCH_URBAN_M',
    defaultValue: 2000,
  );
  static const int pinPlaceMismatchRuralMeters = int.fromEnvironment(
    'PIN_PLACE_MISMATCH_RURAL_M',
    defaultValue: 5000,
  );

  static String get apiUrl => '$apiBaseUrl/api/$apiVersion';
}
