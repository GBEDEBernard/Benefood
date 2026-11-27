import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/data/location_repository.dart';
import '../../core/data/marketplace_api.dart';
import '../../core/errors/api_exception.dart';
import '../../core/i18n/app_localizations.dart';
import '../../core/services/location_service.dart';
import '../../core/theme/app_colors.dart';
import '../../core/theme/app_dimens.dart';
import '../models/geo_reference.dart';
import '../models/place_selection.dart';

/// Lieu choisi : ville + quartier, éventuellement accompagnés de coordonnées
/// (position GPS ou centre du quartier), de la référence officielle IGN et de
/// l'objet structuré à envoyer au backend.
class CityAreaSelection {
  const CityAreaSelection({
    this.city,
    this.area,
    this.displayLabel,
    this.latitude,
    this.longitude,
    this.geo,
    this.place,
  });

  final String? city;
  final String? area;

  /// Libellé complet « Quartier, Arrondissement, Commune » du champ formulaire.
  final String? displayLabel;
  final double? latitude;
  final double? longitude;

  /// Référentiel officiel (`/geo/*`) lorsque le choix vient de l'API geo.
  /// Reste `null` pour un choix GPS sans rattachement administratif.
  final GeoReferenceSelection? geo;

  /// Objet structuré (IDs + noms) réutilisable par le backend.
  final PlaceSelection? place;

  bool get hasCoordinates => latitude != null && longitude != null;

  bool get isGps => hasCoordinates && city == null;
}

/// Ouvre le sélecteur de lieu.
///
/// Le sélecteur utilise uniquement le référentiel hiérarchique `/geo/*`.
/// Si celui-ci échoue, une erreur avec « Réessayer » est affichée : jamais de
/// repli sur les villes/quartiers seedés de `GET /locations`.
/// [includeGps] ajoute l'action « Autour de moi ». Retourne `null` si l'utilisateur annule.
Future<CityAreaSelection?> showCityAreaPicker(
  BuildContext context, {
  required MarketplaceApi marketplace,
  LocationRepository? repository,
  String? initialCity,
  String? initialArea,
  String? initialAddress,
  bool includeGps = false,
}) {
  return showModalBottomSheet<CityAreaSelection>(
    context: context,
    isScrollControlled: true,
    backgroundColor: AppColors.surface,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(
        top: Radius.circular(AppDimens.radiusLg),
      ),
    ),
    builder: (_) => _CityAreaPickerSheet(
      marketplace: marketplace,
      repository: repository ?? LocationRepository(api: marketplace),
      initialCity: initialCity,
      initialArea: initialArea,
      initialAddress: initialAddress,
      includeGps: includeGps,
    ),
  );
}

class _CityAreaPickerSheet extends StatefulWidget {
  const _CityAreaPickerSheet({
    required this.marketplace,
    required this.repository,
    required this.initialCity,
    required this.initialArea,
    required this.initialAddress,
    required this.includeGps,
  });

  final MarketplaceApi marketplace;
  final LocationRepository repository;
  final String? initialCity;
  final String? initialArea;
  final String? initialAddress;
  final bool includeGps;

  @override
  State<_CityAreaPickerSheet> createState() => _CityAreaPickerSheetState();
}

class _CityAreaPickerSheetState extends State<_CityAreaPickerSheet> {
  late Future<_PickerSource> _source;
  bool _locating = false;

  @override
  void initState() {
    super.initState();
    _source = _loadSource();
  }

  Future<_PickerSource> _loadSource() async {
    try {
      final countries = await widget.repository.countries();
      if (countries.isEmpty) {
        return const _PickerSource(error: 'Aucun pays disponible.');
      }
      return _PickerSource(countries: countries);
    } catch (error) {
      return _PickerSource(error: error);
    }
  }

  Future<void> _retry() async {
    setState(() {
      _source = _loadSource();
    });
  }

  Future<void> _useMyPosition() async {
    setState(() => _locating = true);
    final result = await LocationService.locate();
    if (!mounted) {
      return;
    }
    setState(() => _locating = false);

    final geo = result.geo;
    if (geo == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(_failureMessage(result.failure)),
          backgroundColor: AppColors.red,
        ),
      );
      return;
    }

    // Le géocodage inverse officiel est tenté côté serveur : jamais de
    // localité inventée si le point est hors référentiel.
    GeoPlace? place;
    try {
      place = await widget.repository.reverse(geo.latitude, geo.longitude);
    } catch (_) {
      // Les coordonnées brutes restent exploitables sans rattachement administratif.
    }
    if (!mounted) {
      return;
    }

    final path = place?.path ?? const [];
    final placeCountry = place?.components['country'];
    final countryCode = placeCountry == null
        ? null
        : (await _countryCode(placeCountry));
    if (!mounted) {
      return;
    }

    final isLocality = place?.isLocality == true;
    final structured = place == null
        ? null
        : PlaceSelection.fromPlace(
            place,
            paysCode: countryCode,
            paysNom: placeCountry,
            adresseComplement: widget.initialAddress ?? '',
          );
    final label = structured?.displayLabel;
    Navigator.of(context).pop(
      CityAreaSelection(
        city: label == null || label.isEmpty
            ? (isLocality && path.length > 1
                  ? path[path.length - 2]
                  : place?.name ?? geo.city)
            : label,
        area: label == null || label.isEmpty
            ? (isLocality ? place?.name : geo.area)
            : structured?.quartierNom,
        displayLabel: structured?.displayLabel,
        latitude: geo.latitude,
        longitude: geo.longitude,
        geo:
            place?.toSelection(countryCode, source: 'gps') ??
            GeoReferenceSelection(
              countryCode: countryCode,
              latitude: geo.latitude,
              longitude: geo.longitude,
              accuracyM: geo.accuracyM,
              source: 'gps',
              recordedAt: geo.recordedAt,
            ),
        place: structured,
      ),
    );
  }

  Future<String?> _countryCode(String name) async {
    try {
      final countries = await widget.repository.countries();
      for (final country in countries) {
        if (country.name.toLowerCase() == name.toLowerCase() ||
            (country.officialName ?? '').toLowerCase() == name.toLowerCase()) {
          return country.code;
        }
      }
    } catch (_) {
      // Code laissé vide : le serveur résout le pays depuis les coordonnées.
    }
    return null;
  }

  static String _failureMessage(LocationFailure? failure) => switch (failure) {
    LocationFailure.serviceDisabled =>
      'Localisation indisponible : activez le GPS de votre appareil.',
    LocationFailure.permissionDenied =>
      'Localisation refusée : autorisez l\'accès à votre position dans les réglages.',
    _ => 'Position introuvable pour le moment.',
  };

  @override
  Widget build(BuildContext context) {
    final height = MediaQuery.sizeOf(context).height * 0.75;

    return SizedBox(
      height: height,
      child: Padding(
        padding: EdgeInsets.only(
          bottom: MediaQuery.of(context).viewInsets.bottom,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const SizedBox(height: 8),
            Center(
              child: Container(
                width: 42,
                height: 4,
                decoration: BoxDecoration(
                  color: AppColors.border,
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 14, 20, 8),
              child: Row(
                children: [
                  const Icon(
                    Icons.location_on_outlined,
                    color: AppColors.orange,
                  ),
                  const SizedBox(width: 8),
                  Text(
                    'Choisir un lieu',
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ],
              ),
            ),
            if (widget.includeGps)
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 20),
                child: SizedBox(
                  width: double.infinity,
                  child: OutlinedButton.icon(
                    icon: _locating
                        ? const SizedBox(
                            width: 16,
                            height: 16,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : const Icon(Icons.my_location),
                    label: Text(context.tr('Autour de moi')),
                    onPressed: _locating ? null : _useMyPosition,
                  ),
                ),
              ),
            const SizedBox(height: 8),
            Expanded(
              child: FutureBuilder<_PickerSource>(
                future: _source,
                builder: (context, snapshot) {
                  if (snapshot.connectionState != ConnectionState.done) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  final source = snapshot.data;
                  if (source == null || source.error != null) {
                    return _EmptyPicker(
                      message: 'Impossible de charger les lieux.',
                      onRetry: _retry,
                    );
                  }
                  return _GeoHierarchyPicker(
                    countries: source.countries,
                    initialCity: widget.initialCity,
                    initialArea: widget.initialArea,
                    initialAddress: widget.initialAddress,
                    repository: widget.repository,
                    onSelected: (selection) =>
                        Navigator.of(context).pop(selection),
                  );
                },
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _PickerSource {
  const _PickerSource({this.countries = const [], this.error});

  final List<GeoCountry> countries;
  final Object? error;
}

class _EmptyPicker extends StatelessWidget {
  const _EmptyPicker({required this.message, this.onRetry});

  final String message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(context.tr(message), textAlign: TextAlign.center),
            if (onRetry != null) ...[
              const SizedBox(height: 12),
              OutlinedButton.icon(
                icon: const Icon(Icons.refresh, size: 18),
                label: Text(context.tr('Réessayer')),
                onPressed: onRetry,
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// Sélecteur hiérarchique pays → niveaux administratifs → localité.
///
/// Chaque niveau est recherchable et paginé côté serveur. Les résultats sont
/// mis en cache dans la session du sélecteur pour éviter les allers-retours
/// lorsqu'on remonte d'un niveau.
class _GeoHierarchyPicker extends StatefulWidget {
  const _GeoHierarchyPicker({
    required this.countries,
    required this.initialCity,
    required this.initialArea,
    required this.initialAddress,
    required this.repository,
    required this.onSelected,
  });

  final List<GeoCountry> countries;
  final String? initialCity;
  final String? initialArea;
  final String? initialAddress;
  final LocationRepository repository;
  final ValueChanged<CityAreaSelection> onSelected;

  @override
  State<_GeoHierarchyPicker> createState() => _GeoHierarchyPickerState();
}

enum _SectionStatus { idle, loading, ready, error }

class _GeoHierarchyPickerState extends State<_GeoHierarchyPicker> {
  late GeoCountry _country;
  late final List<TextEditingController> _levelSearchControllers;
  final _globalSearch = TextEditingController();
  final _localitySearch = TextEditingController();
  Timer? _globalDebounce;
  Timer? _localityDebounce;
  final List<Timer?> _levelDebounces = [];

  final List<GeoDivision?> _selectedDivisions = [];
  final List<List<GeoDivision>> _divisionItems = [];
  final List<GeoPageMeta> _divisionMeta = [];
  final List<int> _divisionPage = [];
  final List<String> _divisionQuery = [];
  final List<bool> _divisionSearchOpen = [];
  final List<Future<List<GeoDivision>>?> _divisionFutures = [];
  final List<_SectionStatus> _divisionStatus = [];
  final List<String?> _divisionErrors = [];
  final List<CancelToken?> _divisionTokens = [];

  GeoLocality? _locality;
  List<GeoLocality> _localityItems = [];
  GeoPageMeta _localityMeta = const GeoPageMeta();
  int _localityPage = 1;
  bool _localitySearchOpen = false;
  _SectionStatus _localityStatus = _SectionStatus.idle;
  String? _localityError;
  CancelToken? _localityToken;

  List<GeoPlace> _searchResults = const [];
  bool _searching = false;
  String? _searchError;
  CancelToken? _searchToken;

  /// Candidat choisi dans la recherche ou la hiérarchie, validé par le bouton.
  GeoPlace? _pendingPlace;

  int? get _deepestDivisionIndex {
    for (var index = _selectedDivisions.length - 1; index >= 0; index--) {
      if (_selectedDivisions[index] != null) {
        return index;
      }
    }
    return null;
  }

  String? get _nextLevelSlug {
    final index = _deepestDivisionIndex;
    if (index == null) {
      return _country.hierarchy.isEmpty ? null : _country.hierarchy.first.slug;
    }
    final next = index + 1;
    return next < _country.hierarchy.length
        ? _country.hierarchy[next].slug
        : 'locality';
  }

  void _safeSetState(VoidCallback callback) {
    if (mounted) {
      setState(callback);
    }
  }

  @override
  void initState() {
    super.initState();
    _country = _initialCountry();
    _levelSearchControllers = List.generate(
      _country.hierarchy.length,
      (_) => TextEditingController(),
    );
    _levelDebounces.addAll(
      List<Timer?>.filled(_country.hierarchy.length, null),
    );
    // La cascade démarre toujours vide : aucun libellé restauré (qui pourrait
    // venir d'un ancien seeder) ne pré-remplit la recherche.
    _globalSearch.clear();
    _resetHierarchy();
  }

  GeoCountry _initialCountry() {
    for (final country in widget.countries) {
      if (country.code == 'BJ') {
        return country;
      }
    }
    return widget.countries.first;
  }

  @override
  void dispose() {
    _globalDebounce?.cancel();
    _localityDebounce?.cancel();
    for (final timer in _levelDebounces) {
      timer?.cancel();
    }
    for (final token in _divisionTokens) {
      token?.cancel();
    }
    _localityToken?.cancel();
    _searchToken?.cancel();
    _globalSearch.dispose();
    _localitySearch.dispose();
    for (final controller in _levelSearchControllers) {
      controller.dispose();
    }
    super.dispose();
  }

  GeoDivision? get _deepestDivision {
    for (var index = _selectedDivisions.length - 1; index >= 0; index--) {
      final division = _selectedDivisions[index];
      if (division != null) {
        return division;
      }
    }
    return null;
  }

  bool get _localitiesReady =>
      _country.hierarchy.isEmpty ||
      (_selectedDivisions.isNotEmpty && _selectedDivisions.last != null);

  String _errorMessage(Object error) => error is ApiException
      ? error.message
      : error is LocationRequestCancelled
      ? 'Recherche annulée.'
      : 'Chargement impossible.';

  void _resetHierarchy() {
    final levels = _country.hierarchy.length;
    for (final token in _divisionTokens) {
      token?.cancel();
    }
    _localityToken?.cancel();
    _searchToken?.cancel();
    _selectedDivisions
      ..clear()
      ..addAll(List<GeoDivision?>.filled(levels, null));
    _divisionItems
      ..clear()
      ..addAll(List.generate(levels, (_) => <GeoDivision>[]));
    _divisionMeta
      ..clear()
      ..addAll(List.generate(levels, (_) => const GeoPageMeta()));
    _divisionPage
      ..clear()
      ..addAll(List<int>.filled(levels, 1));
    _divisionQuery
      ..clear()
      ..addAll(List<String>.filled(levels, ''));
    _divisionSearchOpen
      ..clear()
      ..addAll(List<bool>.filled(levels, false));
    _divisionFutures
      ..clear()
      ..addAll(List<Future<List<GeoDivision>>?>.filled(levels, null));
    _divisionStatus
      ..clear()
      ..addAll(List<_SectionStatus>.filled(levels, _SectionStatus.idle));
    _divisionErrors
      ..clear()
      ..addAll(List<String?>.filled(levels, null));
    _divisionTokens
      ..clear()
      ..addAll(List<CancelToken?>.filled(levels, null));
    for (final controller in _levelSearchControllers) {
      controller.clear();
    }
    for (var index = 0; index < levels; index++) {
      _levelDebounces[index]?.cancel();
    }
    _locality = null;
    _localityItems = const [];
    _localityMeta = const GeoPageMeta();
    _localityPage = 1;
    _localityStatus = _SectionStatus.idle;
    _localityError = null;
    _localitySearch.clear();
    _localityDebounce?.cancel();
    _searchResults = const [];
    _searchError = null;
    _searching = false;
    _pendingPlace = null;

    // Cascade stricte : seul le premier niveau est chargeable d'emblée.
    // Les niveaux inférieurs attendent le choix de leur parent.
    if (levels > 0) {
      _startDivisionLoad(0);
    } else {
      _startLocalityLoad();
    }
  }

  /// Démarre (ou redémarre) le chargement d'un niveau en annulant le précédent.
  void _startDivisionLoad(int index) {
    if (index >= _divisionStatus.length) {
      return;
    }
    _divisionTokens[index]?.cancel();
    final token = CancelToken();
    _divisionTokens[index] = token;
    _divisionStatus[index] = _SectionStatus.loading;
    _divisionErrors[index] = null;
    _divisionFutures[index] = _loadDivisions(index, token);
  }

  void _startLocalityLoad() {
    _localityToken?.cancel();
    final token = CancelToken();
    _localityToken = token;
    _localityStatus = _SectionStatus.loading;
    _localityError = null;
    unawaited(_loadLocalities(token));
  }

  Future<List<GeoDivision>> _loadDivisions(int index, CancelToken token) async {
    final parentId = index == 0 ? null : _selectedDivisions[index - 1]?.id;
    if (index > 0 && (parentId == null || parentId.isEmpty)) {
      _safeSetState(() => _divisionStatus[index] = _SectionStatus.idle);
      return const [];
    }

    final level = _country.hierarchy[index];
    final query = _divisionQuery[index];
    final page = _divisionPage[index];

    try {
      final result = await widget.repository.divisions(
        country: _country.code,
        level: level.slug,
        parentId: parentId,
        q: query.isEmpty ? null : query,
        page: page,
        token: token,
      );
      if (!mounted || token.isCancelled || index >= _divisionItems.length) {
        return const [];
      }
      final items = page == 1
          ? result.items
          : [..._divisionItems[index], ...result.items];
      final visible = query.isEmpty
          ? items
          : items
                .where(
                  (division) =>
                      normalizeGeoText(
                        division.name,
                      ).contains(normalizeGeoText(query)) ||
                      normalizeGeoText(
                        division.code,
                      ).contains(normalizeGeoText(query)),
                )
                .toList(growable: false);
      _safeSetState(() {
        _divisionItems[index] = items;
        _divisionMeta[index] = result.meta;
        _divisionStatus[index] = _SectionStatus.ready;
      });
      return List.unmodifiable(visible);
    } on LocationRequestCancelled {
      rethrow;
    } catch (error) {
      if (mounted && !token.isCancelled) {
        _safeSetState(() {
          _divisionStatus[index] = _SectionStatus.error;
          _divisionErrors[index] = _errorMessage(error);
        });
      }
      rethrow;
    }
  }

  Future<List<GeoLocality>> _loadLocalities(CancelToken token) async {
    final divisionId = _deepestDivision?.id;
    if (divisionId == null || divisionId.isEmpty) {
      _safeSetState(() => _localityStatus = _SectionStatus.idle);
      return const [];
    }

    final query = _localitySearch.text.trim();
    final page = _localityPage;

    try {
      final result = await widget.repository.localities(
        country: _country.code,
        divisionId: divisionId,
        q: query.isEmpty ? null : query,
        page: page,
        token: token,
      );
      if (!mounted || token.isCancelled) {
        return const [];
      }
      final items = page == 1
          ? result.items
          : [..._localityItems, ...result.items];
      final visible = query.isEmpty
          ? items
          : items
                .where(
                  (locality) => normalizeGeoText(
                    locality.name,
                  ).contains(normalizeGeoText(query)),
                )
                .toList(growable: false);
      _safeSetState(() {
        _localityItems = items;
        _localityMeta = result.meta;
        _localityStatus = _SectionStatus.ready;
      });
      return List.unmodifiable(visible);
    } on LocationRequestCancelled {
      rethrow;
    } catch (error) {
      if (mounted && !token.isCancelled) {
        _safeSetState(() {
          _localityStatus = _SectionStatus.error;
          _localityError = _errorMessage(error);
        });
      }
      rethrow;
    }
  }

  void _changeCountry(GeoCountry? country) {
    if (country == null || country.code == _country.code) {
      return;
    }
    for (final controller in _levelSearchControllers) {
      controller.dispose();
    }
    _levelSearchControllers
      ..clear()
      ..addAll(
        List.generate(country.hierarchy.length, (_) => TextEditingController()),
      );
    for (final timer in _levelDebounces) {
      timer?.cancel();
    }
    _levelDebounces
      ..clear()
      ..addAll(List<Timer?>.filled(country.hierarchy.length, null));
    setState(() {
      _country = country;
      _globalSearch.clear();
      _searchResults = const [];
      _searchError = null;
      _pendingPlace = null;
      _resetHierarchy();
    });
  }

  /// Réinitialise tous les niveaux situés sous [index] et annule leurs appels.
  void _clearLowerLevels(int index) {
    for (var lower = index + 1; lower < _selectedDivisions.length; lower++) {
      _divisionTokens[lower]?.cancel();
      _divisionTokens[lower] = null;
      _levelDebounces[lower]?.cancel();
      _selectedDivisions[lower] = null;
      _divisionItems[lower] = const [];
      _divisionMeta[lower] = const GeoPageMeta();
      _divisionPage[lower] = 1;
      _divisionQuery[lower] = '';
      _divisionSearchOpen[lower] = false;
      _divisionFutures[lower] = null;
      _divisionStatus[lower] = _SectionStatus.idle;
      _divisionErrors[lower] = null;
      _levelSearchControllers[lower].clear();
    }
    _localityToken?.cancel();
    _localityToken = null;
    _localityDebounce?.cancel();
    _locality = null;
    _localityItems = const [];
    _localityMeta = const GeoPageMeta();
    _localityPage = 1;
    _localityStatus = _SectionStatus.idle;
    _localityError = null;
    _localitySearch.clear();
  }

  void _selectDivision(int index, GeoDivision division) {
    setState(() {
      _selectedDivisions[index] = division;
      _pendingPlace = null;
      _clearLowerLevels(index);
      final next = index + 1;
      if (next < _selectedDivisions.length) {
        _startDivisionLoad(next);
      } else if (_localitiesReady) {
        _startLocalityLoad();
      }
    });
  }

  void _applyDivisionQuery(int index, String value) {
    _levelDebounces[index]?.cancel();
    final query = value.trim();
    if (query == _divisionQuery[index]) {
      return;
    }
    setState(() {
      _divisionQuery[index] = query;
      _divisionPage[index] = 1;
      _divisionItems[index] = const [];
      _pendingPlace = null;
      _clearLowerLevels(index);
      _startDivisionLoad(index);
    });
  }

  void _scheduleDivisionQuery(int index, String value) {
    _levelDebounces[index]?.cancel();
    _levelDebounces[index] = Timer(
      const Duration(milliseconds: 300),
      () => _applyDivisionQuery(index, value),
    );
  }

  void _applyLocalityQuery(String value) {
    _localityDebounce?.cancel();
    final query = value.trim();
    if (query == _localitySearch.text.trim()) {
      return;
    }
    setState(() {
      _localitySearch.text = query;
      _localityPage = 1;
      _localityItems = const [];
      _locality = null;
      _pendingPlace = null;
      _startLocalityLoad();
    });
  }

  void _scheduleLocalityQuery(String value) {
    _localityDebounce?.cancel();
    _localityDebounce = Timer(
      const Duration(milliseconds: 300),
      () => _applyLocalityQuery(value),
    );
  }

  void _nextDivisionPage(int index) {
    setState(() {
      _divisionPage[index]++;
      _startDivisionLoad(index);
    });
  }

  void _nextLocalityPage() {
    setState(() {
      _localityPage++;
      _startLocalityLoad();
    });
  }

  void _onGlobalSearchChanged(String value) {
    _globalDebounce?.cancel();
    final term = value.trim();
    if (term.length < 2) {
      setState(() {
        _searchResults = const [];
        _searchError = null;
        _searching = false;
      });
      return;
    }
    _globalDebounce = Timer(
      const Duration(milliseconds: 300),
      () => _runGlobalSearch(term),
    );
  }

  Future<void> _runGlobalSearch(String term) async {
    _searchToken?.cancel();
    final token = CancelToken();
    _searchToken = token;
    if (!mounted) {
      return;
    }
    setState(() {
      _searching = true;
      _searchError = null;
    });

    final division = _deepestDivision;
    final level = _nextLevelSlug;
    final isLocalityLevel = level == 'locality';
    try {
      final results = await widget.repository.search(
        term,
        country: _country.code,
        level: isLocalityLevel ? null : level,
        parentId: isLocalityLevel ? null : division?.id,
        divisionId: isLocalityLevel ? division?.id : null,
        limit: 20,
        token: token,
      );
      if (!mounted || token.isCancelled) {
        return;
      }
      final normalized = normalizeGeoText(term);
      final visible = results
          .where(
            (place) =>
                normalizeGeoText(place.name).contains(normalized) ||
                normalizeGeoText(place.display).contains(normalized),
          )
          .toList(growable: false);
      setState(() {
        _searchResults = visible;
        _searching = false;
      });
    } on LocationRequestCancelled {
      // Une frappe plus récente a remplacé cette recherche.
    } catch (error) {
      if (!mounted || token.isCancelled) {
        return;
      }
      setState(() {
        _searchResults = const [];
        _searching = false;
        _searchError = error is ApiException
            ? error.message
            : 'Recherche indisponible pour le moment.';
      });
    }
  }

  CityAreaSelection _hierarchySelection({GeoLocality? locality}) {
    final division = _deepestDivision;
    final place = PlaceSelection.fromHierarchy(
      pays: _country.code,
      paysNom: _country.name,
      levels: _country.hierarchy.map((level) => level.slug).toList(),
      divisions: _selectedDivisions,
      locality: locality ?? _locality,
      adresseComplement: widget.initialAddress ?? '',
    );
    final latitude = (locality ?? _locality)?.latitude ?? division?.latitude;
    final longitude = (locality ?? _locality)?.longitude ?? division?.longitude;
    final label = place.displayLabel.isEmpty
        ? _country.name
        : place.displayLabel;

    return CityAreaSelection(
      city: label,
      area: place.quartierNom,
      displayLabel: label,
      latitude: latitude,
      longitude: longitude,
      geo: GeoReferenceSelection(
        countryCode: _country.code,
        divisionId: (locality ?? _locality)?.divisionId ?? division?.id,
        localityId: (locality ?? _locality)?.id,
        latitude: latitude,
        longitude: longitude,
        source: 'manual',
      ),
      place: place,
    );
  }

  CityAreaSelection _placeSelection(GeoPlace place) {
    final structured = PlaceSelection.fromPlace(
      place,
      paysCode: _country.code,
      paysNom: _country.name,
      adresseComplement: widget.initialAddress ?? '',
    );
    final label = structured.displayLabel.isEmpty
        ? place.name
        : structured.displayLabel;
    return CityAreaSelection(
      city: label,
      area: structured.quartierNom,
      displayLabel: label,
      latitude: place.latitude,
      longitude: place.longitude,
      geo: place.toSelection(_country.code, source: 'geocoded'),
      place: structured,
    );
  }

  void _selectPlace(GeoPlace place) {
    setState(() => _pendingPlace = place);
  }

  bool get _canValidate =>
      _pendingPlace != null || _deepestDivisionIndex != null;

  void _validateSelection() {
    final pending = _pendingPlace;
    widget.onSelected(
      pending == null ? _hierarchySelection() : _placeSelection(pending),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 8),
          child: Row(
            children: [
              const Icon(Icons.public, size: 20, color: AppColors.orange),
              const SizedBox(width: 8),
              Expanded(
                child: DropdownButton<GeoCountry>(
                  value: _country,
                  isExpanded: true,
                  underline: const SizedBox(),
                  items: widget.countries
                      .map(
                        (country) => DropdownMenuItem<GeoCountry>(
                          value: country,
                          child: Text(
                            country.name,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                      )
                      .toList(),
                  onChanged: _changeCountry,
                ),
              ),
            ],
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 8),
          child: TextField(
            controller: _globalSearch,
            onChanged: _onGlobalSearchChanged,
            decoration: InputDecoration(
              isDense: true,
              prefixIcon: _searching
                  ? const Padding(
                      padding: EdgeInsets.all(12),
                      child: SizedBox(
                        width: 16,
                        height: 16,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      ),
                    )
                  : const Icon(Icons.search, size: 20),
              hintText: context.tr('Rechercher un lieu officiel…'),
              border: const OutlineInputBorder(),
            ),
          ),
        ),
        if (_searchError != null)
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 20),
            child: Text(
              _searchError!,
              style: const TextStyle(color: AppColors.red, fontSize: 12),
            ),
          ),
        if (_searchResults.isNotEmpty)
          SizedBox(
            height: 116,
            child: ListView.separated(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.symmetric(horizontal: 20),
              itemCount: _searchResults.length,
              separatorBuilder: (_, _) => const SizedBox(width: 8),
              itemBuilder: (context, index) {
                final place = _searchResults[index];
                return SizedBox(
                  width: 220,
                  child: Card(
                    child: ListTile(
                      selected: _pendingPlace?.id == place.id,
                      selectedTileColor: AppColors.orange.withValues(
                        alpha: 0.08,
                      ),
                      leading: _pendingPlace?.id == place.id
                          ? const Icon(
                              Icons.check_circle,
                              color: AppColors.orange,
                            )
                          : const Icon(Icons.place_outlined, size: 20),
                      title: Text(
                        place.name,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                      subtitle: Text(
                        place.display,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(fontSize: 11),
                      ),
                      onTap: () => _selectPlace(place),
                    ),
                  ),
                );
              },
            ),
          ),
        Expanded(
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 4, 20, 24),
            children: [
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.flag_outlined),
                title: Text('Tout ${_country.name}'),
                onTap: () => widget.onSelected(
                  CityAreaSelection(
                    city: _country.name,
                    geo: GeoReferenceSelection(countryCode: _country.code),
                  ),
                ),
              ),
              for (var index = 0; index < _country.hierarchy.length; index++)
                _divisionLevel(index, _country.hierarchy[index]),
              if (_localitiesReady) _localitySection(),
            ],
          ),
        ),
        SafeArea(
          top: false,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(20, 8, 20, 12),
            child: SizedBox(
              width: double.infinity,
              child: FilledButton.icon(
                icon: const Icon(Icons.check_circle_outline),
                label: Text(context.tr('Valider ce lieu')),
                onPressed: _canValidate ? _validateSelection : null,
                style: FilledButton.styleFrom(
                  backgroundColor: AppColors.orange,
                  foregroundColor: AppColors.surface,
                ),
              ),
            ),
          ),
        ),
      ],
    );
  }

  Widget _divisionLevel(int index, GeoLevel level) {
    final selected = _selectedDivisions[index];
    final title = level.plural ?? level.label;

    return Card(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(12, 8, 12, 12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    selected == null
                        ? title
                        : '${level.label} : ${selected.name}',
                    style: Theme.of(context).textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                IconButton(
                  icon: const Icon(Icons.search, size: 20),
                  tooltip: context.tr('Rechercher'),
                  onPressed: () => setState(() {
                    _divisionSearchOpen[index] = !_divisionSearchOpen[index];
                  }),
                ),
              ],
            ),
            if (_divisionSearchOpen[index] == true)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: TextField(
                  controller: _levelSearchControllers[index],
                  textInputAction: TextInputAction.search,
                  onChanged: (value) => _scheduleDivisionQuery(index, value),
                  onSubmitted: (value) => _applyDivisionQuery(index, value),
                  decoration: InputDecoration(
                    isDense: true,
                    hintText:
                        '${context.tr('Rechercher')} ${title.toLowerCase()}…',
                    border: const OutlineInputBorder(),
                  ),
                ),
              ),
            _divisionSectionContent(index, title),
          ],
        ),
      ),
    );
  }

  Widget _divisionSectionContent(int index, String title) {
    switch (_divisionStatus[index]) {
      case _SectionStatus.loading:
        return const Padding(
          padding: EdgeInsets.all(12),
          child: Center(child: CircularProgressIndicator()),
        );
      case _SectionStatus.error:
        return _InlineError(
          message: _divisionErrors[index] ?? 'Chargement impossible.',
          onRetry: () => setState(() => _startDivisionLoad(index)),
        );
      case _SectionStatus.idle:
        return Padding(
          padding: const EdgeInsets.all(8),
          child: Text(
            index == 0
                ? context.tr('Aucun résultat.')
                : 'Choisissez d\'abord le niveau supérieur.',
            style: const TextStyle(
              color: AppColors.textSecondary,
              fontSize: 12,
            ),
          ),
        );
      case _SectionStatus.ready:
        break;
    }

    final query = _divisionQuery[index];
    final items = _divisionItems[index]
        .where((division) {
          if (query.isEmpty) {
            return true;
          }
          final normalized = normalizeGeoText(query);
          return normalizeGeoText(division.name).contains(normalized) ||
              normalizeGeoText(division.code).contains(normalized);
        })
        .toList(growable: false);

    if (items.isEmpty) {
      return Padding(
        padding: const EdgeInsets.all(8),
        child: Text(context.tr('Aucun résultat.')),
      );
    }

    final selectedId = _selectedDivisions[index]?.id;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Wrap(
          spacing: 8,
          runSpacing: 4,
          children: [
            for (final division in items)
              ChoiceChip(
                label: Text(division.name),
                avatar:
                    selectedId != null &&
                        selectedId.isNotEmpty &&
                        selectedId == division.id
                    ? const Icon(
                        Icons.check_circle,
                        size: 16,
                        color: AppColors.orange,
                      )
                    : null,
                selected:
                    selectedId != null &&
                    selectedId.isNotEmpty &&
                    selectedId == division.id,
                showCheckmark: false,
                onSelected: (_) => _selectDivision(index, division),
              ),
          ],
        ),
        if (_divisionMeta[index].hasMore)
          TextButton.icon(
            icon: const Icon(Icons.expand_more, size: 18),
            label: Text(context.tr('Afficher plus')),
            onPressed: () => _nextDivisionPage(index),
          ),
      ],
    );
  }

  Widget _localitySection() {
    final division = _deepestDivision;
    final label = _country.localityLabel ?? 'Village / quartier';

    return Card(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(12, 8, 12, 12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    _locality == null ? label : '$label : ${_locality!.name}',
                    style: Theme.of(context).textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                IconButton(
                  icon: const Icon(Icons.search, size: 20),
                  tooltip: context.tr('Rechercher'),
                  onPressed: () => setState(() {
                    _localitySearchOpen = !_localitySearchOpen;
                  }),
                ),
              ],
            ),
            if (_localitySearchOpen)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: TextField(
                  controller: _localitySearch,
                  textInputAction: TextInputAction.search,
                  onChanged: _scheduleLocalityQuery,
                  onSubmitted: _applyLocalityQuery,
                  decoration: InputDecoration(
                    isDense: true,
                    hintText:
                        '${context.tr('Rechercher')} ${label.toLowerCase()}…',
                    border: const OutlineInputBorder(),
                  ),
                ),
              ),
            ListTile(
              contentPadding: EdgeInsets.zero,
              leading: _locality == null
                  ? const Icon(Icons.check_circle, color: AppColors.orange)
                  : const Icon(Icons.place_outlined),
              selected: _locality == null,
              title: Text(
                division == null
                    ? 'Sans localité précise'
                    : 'S\'arrêter à ${division.name}',
              ),
              onTap: () => setState(() {
                _locality = null;
                _pendingPlace = null;
              }),
            ),
            _localitySectionContent(),
          ],
        ),
      ),
    );
  }

  Widget _localitySectionContent() {
    switch (_localityStatus) {
      case _SectionStatus.loading:
        return const Padding(
          padding: EdgeInsets.all(12),
          child: Center(child: CircularProgressIndicator()),
        );
      case _SectionStatus.error:
        return _InlineError(
          message: _localityError ?? 'Chargement impossible.',
          onRetry: () => setState(() => _startLocalityLoad()),
        );
      case _SectionStatus.idle:
        return Padding(
          padding: const EdgeInsets.all(8),
          child: Text(
            context.tr('Aucun résultat.'),
            style: const TextStyle(
              color: AppColors.textSecondary,
              fontSize: 12,
            ),
          ),
        );
      case _SectionStatus.ready:
        break;
    }

    final query = _localitySearch.text.trim();
    final items = _localityItems
        .where((locality) {
          if (query.isEmpty) {
            return true;
          }
          return normalizeGeoText(
            locality.name,
          ).contains(normalizeGeoText(query));
        })
        .toList(growable: false);

    if (items.isEmpty) {
      return Padding(
        padding: const EdgeInsets.all(8),
        child: Text(context.tr('Aucune localité référencée.')),
      );
    }

    return Column(
      children: [
        for (final locality in items)
          ListTile(
            contentPadding: EdgeInsets.zero,
            leading: locality.id == _locality?.id
                ? const Icon(Icons.check_circle, color: AppColors.orange)
                : const Icon(Icons.place_outlined, size: 20),
            title: Text(locality.display),
            subtitle: locality.kind == null
                ? null
                : Text(locality.kind!, style: const TextStyle(fontSize: 11)),
            selected: locality.id == _locality?.id && locality.id.isNotEmpty,
            onTap: () => setState(() {
              _locality = locality;
              _pendingPlace = null;
            }),
          ),
        if (_localityMeta.hasMore)
          TextButton.icon(
            icon: const Icon(Icons.expand_more, size: 18),
            label: Text(context.tr('Afficher plus')),
            onPressed: _nextLocalityPage,
          ),
      ],
    );
  }
}

class _InlineError extends StatelessWidget {
  const _InlineError({required this.onRetry, this.message});

  final VoidCallback onRetry;
  final String? message;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.all(8),
      child: Row(
        children: [
          Expanded(
            child: Text(
              context.tr(message ?? 'Chargement impossible.'),
              style: const TextStyle(color: AppColors.red, fontSize: 12),
            ),
          ),
          TextButton(onPressed: onRetry, child: Text(context.tr('Réessayer'))),
        ],
      ),
    );
  }
}

/// Champ de formulaire (tap) affichant la ville et le quartier sélectionnés.
///
/// Écrit la sélection dans [cityController] et [areaController] afin de
/// s'intégrer aux formulaires existants. Lorsque le référentiel officiel est
/// utilisé, [onPlaceChanged] reçoit l'objet structuré complet et
/// [addressController] est pré-rempli avec l'adresse administrative.
class CityAreaPickerField extends StatefulWidget {
  const CityAreaPickerField({
    super.key,
    required this.marketplace,
    required this.cityController,
    required this.areaController,
    this.addressController,
    this.initialPlace,
    this.label = 'Ville et quartier',
    this.icon = Icons.location_city_outlined,
    this.enabled = true,
    this.includeGps = false,
    this.onChanged,
    this.onPlaceChanged,
  });

  final MarketplaceApi marketplace;
  final TextEditingController cityController;
  final TextEditingController areaController;

  /// Adresse (domicile) pré-remplie lors de la validation d'un lieu structuré.
  final TextEditingController? addressController;

  /// Lieu déjà enregistré, utilisé pour reconnaître une adresse générée.
  final PlaceSelection? initialPlace;
  final String label;
  final IconData icon;
  final bool enabled;
  final bool includeGps;

  final ValueChanged<CityAreaSelection>? onChanged;
  final ValueChanged<PlaceSelection?>? onPlaceChanged;

  @override
  State<CityAreaPickerField> createState() => _CityAreaPickerFieldState();
}

class _CityAreaPickerFieldState extends State<CityAreaPickerField> {
  late final LocationRepository _repository;
  final Set<String> _generatedAddresses = <String>{};

  @override
  void initState() {
    super.initState();
    _repository = LocationRepository(api: widget.marketplace);
    if (widget.initialPlace != null) {
      _generatedAddresses.add(widget.initialPlace!.fullAddress);
    }
  }

  @override
  void didUpdateWidget(covariant CityAreaPickerField oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.initialPlace != null) {
      _generatedAddresses.add(widget.initialPlace!.fullAddress);
    }
  }

  Future<void> _openPicker() async {
    final city = widget.cityController.text.trim();
    final area = widget.areaController.text.trim();
    final selection = await showCityAreaPicker(
      context,
      marketplace: widget.marketplace,
      repository: _repository,
      initialCity: city.isEmpty ? null : city,
      initialArea: area.isEmpty ? null : area,
      initialAddress: widget.addressController?.text.trim(),
      includeGps: widget.includeGps,
    );
    if (selection == null || !mounted) {
      return;
    }

    final place = selection.place;
    if (place == null) {
      widget.cityController.text = selection.city ?? '';
      widget.areaController.text = selection.area ?? '';
      widget.onPlaceChanged?.call(null);
    } else {
      final address = widget.addressController;
      var complement = address?.text.trim() ?? '';
      if (address != null &&
          (complement.isEmpty || _generatedAddresses.contains(complement))) {
        complement = place.fullAddress;
        address.text = complement;
        _generatedAddresses.add(complement);
      }
      final updated = place.copyWith(adresseComplement: complement);
      widget.cityController.text = updated.displayLabel.isEmpty
          ? (selection.city ?? '')
          : updated.displayLabel;
      widget.areaController.text = '';
      widget.onPlaceChanged?.call(updated);
    }
    widget.onChanged?.call(selection);
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: Listenable.merge([
        widget.cityController,
        widget.areaController,
      ]),
      builder: (context, _) {
        final city = widget.cityController.text.trim();
        final area = widget.areaController.text.trim();
        final normalizedCity = normalizeGeoText(city);
        final normalizedArea = normalizeGeoText(area);
        final value = city.isEmpty
            ? area
            : area.isEmpty || normalizedCity.contains(normalizedArea)
            ? city
            : '$area · $city';
        final hasValue = value.isNotEmpty;

        return InkWell(
          borderRadius: BorderRadius.circular(AppDimens.radiusMd),
          onTap: widget.enabled ? _openPicker : null,
          child: InputDecorator(
            decoration: InputDecoration(
              labelText: widget.label,
              prefixIcon: Icon(widget.icon, size: 20),
              suffixIcon: const Icon(Icons.expand_more, size: 20),
              border: const OutlineInputBorder(),
            ),
            child: Text(
              hasValue ? value : context.tr('Choisir un quartier…'),
              style: TextStyle(
                color: hasValue ? AppColors.text : AppColors.textFaint,
              ),
            ),
          ),
        );
      },
    );
  }
}
