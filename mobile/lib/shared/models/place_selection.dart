import 'geo_reference.dart';

/// Lieu administratif complet renvoyé par le sélecteur réutilisable.
///
/// Les identifiants servent aux traitements système (livraison, profil,
/// adresses), les noms à l'affichage. Les clés de [toJson] sont celles
/// attendues par le backend Laravel.
class PlaceSelection {
  const PlaceSelection({
    required this.pays,
    this.paysNom,
    this.departementId,
    this.departementNom,
    this.communeId,
    this.communeNom,
    this.arrondissementId,
    this.arrondissementNom,
    this.quartierId,
    this.quartierNom,
    this.adresseComplement = '',
  });

  /// Code ISO 3166-1 alpha-2 du pays (`BJ`).
  final String pays;
  final String? paysNom;
  final String? departementId;
  final String? departementNom;
  final String? communeId;
  final String? communeNom;
  final String? arrondissementId;
  final String? arrondissementNom;
  final String? quartierId;
  final String? quartierNom;
  final String? adresseComplement;

  /// Libellé du champ « Ville et quartier » : quartier, arrondissement, commune.
  String get displayLabel => [
    quartierNom,
    arrondissementNom,
    communeNom,
  ].where((part) => part != null && part.trim().isNotEmpty).join(', ');

  /// Adresse complète pré-remplie, encore modifiable par l'utilisateur.
  String get fullAddress => [
    ...[
      quartierNom,
      arrondissementNom,
      communeNom,
      departementNom,
    ].where((part) => part != null && part.trim().isNotEmpty),
    paysNom ?? pays,
  ].join(', ');

  bool get hasReference =>
      departementId != null ||
      communeId != null ||
      arrondissementId != null ||
      quartierId != null;

  /// Construit la sélection depuis la hiérarchie affichée dans le sélecteur.
  factory PlaceSelection.fromHierarchy({
    required String pays,
    String? paysNom,
    required List<String> levels,
    required List<GeoDivision?> divisions,
    GeoLocality? locality,
    String adresseComplement = '',
  }) {
    String? idAt(String slug) {
      final index = levels.indexOf(slug);
      if (index < 0 || index >= divisions.length) {
        return null;
      }
      return divisions[index]?.id;
    }

    String? nameAt(String slug) {
      final index = levels.indexOf(slug);
      if (index < 0 || index >= divisions.length) {
        return null;
      }
      return divisions[index]?.name;
    }

    return PlaceSelection(
      pays: pays,
      paysNom: paysNom,
      departementId: idAt('department'),
      departementNom: nameAt('department'),
      communeId: idAt('commune'),
      communeNom: nameAt('commune'),
      arrondissementId: idAt('arrondissement'),
      arrondissementNom: nameAt('arrondissement'),
      quartierId: locality?.id,
      quartierNom: locality?.name,
      adresseComplement: adresseComplement,
    );
  }

  /// Construit la sélection depuis un résultat de recherche ou un GPS.
  factory PlaceSelection.fromPlace(
    GeoPlace place, {
    String? paysCode,
    String? paysNom,
    String adresseComplement = '',
  }) {
    final country = paysCode ?? place.components['country_id'];
    final isLocality = place.isLocality;

    // Un géocodage inversé peut renvoyer une subdivision (`kind != locality`)
    // tout en portant l'identifiant de la localité dans `components` : on le
    // récupère au lieu de perdre le quartier officiel.
    final localityId = isLocality
        ? place.id
        : (place.localityId ?? place.componentId('locality'));
    final localityName = isLocality
        ? place.name
        : _firstNonEmpty([
            place.components['locality'],
            place.components['locality_name'],
          ]);

    return PlaceSelection(
      pays: (country ?? 'BJ').toUpperCase(),
      paysNom: paysNom ?? place.components['country'],
      departementId: place.componentId('department'),
      departementNom: place.components['department'],
      communeId: place.componentId('commune'),
      communeNom: place.components['commune'],
      arrondissementId: place.componentId('arrondissement'),
      arrondissementNom: place.components['arrondissement'],
      quartierId: localityId,
      quartierNom: localityName,
      adresseComplement: adresseComplement,
    );
  }

  factory PlaceSelection.fromJson(Map<String, dynamic> json) => PlaceSelection(
    pays: (json['pays'] as String?) ?? (json['country_code'] as String?) ?? '',
    paysNom: json['pays_nom'] as String?,
    departementId: _id(json['departement_id']),
    departementNom: json['departement_nom'] as String?,
    communeId: _id(json['commune_id']),
    communeNom: json['commune_nom'] as String?,
    arrondissementId: _id(json['arrondissement_id']),
    arrondissementNom: json['arrondissement_nom'] as String?,
    quartierId: _id(json['quartier_id']),
    quartierNom: json['quartier_nom'] as String?,
    adresseComplement: json['adresse_complement'] as String? ?? '',
  );

  PlaceSelection copyWith({String? adresseComplement}) => PlaceSelection(
    pays: pays,
    paysNom: paysNom,
    departementId: departementId,
    departementNom: departementNom,
    communeId: communeId,
    communeNom: communeNom,
    arrondissementId: arrondissementId,
    arrondissementNom: arrondissementNom,
    quartierId: quartierId,
    quartierNom: quartierNom,
    adresseComplement: adresseComplement ?? this.adresseComplement,
  );

  Map<String, dynamic> toJson() => {
    'pays': pays,
    'departement_id': departementId,
    'departement_nom': departementNom,
    'commune_id': communeId,
    'commune_nom': communeNom,
    'arrondissement_id': arrondissementId,
    'arrondissement_nom': arrondissementNom,
    'quartier_id': quartierId,
    'quartier_nom': quartierNom,
    'adresse_complement': adresseComplement,
  };
}

String? _firstNonEmpty(List<String?> values) {
  for (final value in values) {
    final trimmed = value?.trim();
    if (trimmed != null && trimmed.isNotEmpty) {
      return trimmed;
    }
  }
  return null;
}

String? _id(dynamic value) {
  if (value is num) {
    return value.toInt().toString();
  }
  if (value is String && value.trim().isNotEmpty) {
    return value.trim();
  }
  return null;
}
