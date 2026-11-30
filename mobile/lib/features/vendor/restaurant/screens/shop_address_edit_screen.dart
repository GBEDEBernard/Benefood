import 'package:flutter/material.dart';
import 'package:latlong2/latlong.dart';

import '../../../../core/data/location_repository.dart';
import '../../../../core/data/marketplace_api.dart';
import '../../../../core/errors/api_exception.dart';
import '../../../../core/services/location_service.dart';
import '../../../../core/theme/app_colors.dart';
import '../../../../shared/models/geo_reference.dart';
import '../../../../shared/models/place_selection.dart';
import '../../../../shared/models/vendor.dart';
import '../../../../shared/widgets/city_area_picker.dart';
import '../../../../shared/widgets/feedback_widgets.dart';
import '../../../../shared/widgets/map_picker.dart';
import '../../onboarding/widgets/custom_text_field.dart';
import '../restaurant_palette.dart';
import 'shop_edit_shell.dart';
import '../../../../core/i18n/app_localizations.dart';

/// Métadonnées du sélecteur, avec repli sur la référence `geo` déjà exposée.
Map<String, dynamic> _selectionMetadata(CityAreaSelection selection) {
  final rawSource = selection.coordinateSource?.trim();
  final source = (rawSource != null && rawSource.isNotEmpty)
      ? rawSource
      : selection.geo?.source?.trim();
  final precision = selection.precisionM ?? selection.geo?.accuracyM;

  return <String, dynamic>{
    if (source case final String value when value.isNotEmpty)
      'coordinate_source': value,
    'precision_m': ?precision,
  };
}

PlaceSelection _officialPlace(GeoPlace place, String complement) {
  return PlaceSelection.fromPlace(
    place,
    paysCode: place.components['country_code'],
    paysNom: place.components['country'],
    adresseComplement: complement,
  );
}

/// Gestion des adresses de la boutique : adresse publique, point de retrait
/// utilisé par les livreurs et informations complémentaires.
class ShopAddressEditScreen extends StatefulWidget {
  const ShopAddressEditScreen({
    super.key,
    required this.vendor,
    this.marketplace,
  });

  final Vendor vendor;
  final MarketplaceApi? marketplace;

  @override
  State<ShopAddressEditScreen> createState() => _ShopAddressEditScreenState();
}

class _ShopAddressEditScreenState extends State<ShopAddressEditScreen> {
  late final TextEditingController _city;
  late final TextEditingController _area;
  late final TextEditingController _address;
  late final TextEditingController _pickupLandmark;
  late final TextEditingController _pickupAddress;
  late final TextEditingController _deliveryInstructions;
  bool _saving = false;
  bool _locatingShop = false;
  bool _locatingPickup = false;
  double? _latitude;
  double? _longitude;
  double? _pickupLatitude;
  double? _pickupLongitude;
  GeoReferenceSelection? _geo;
  GeoReferenceSelection? _pickupGeo;
  PlaceSelection? _place;
  PlaceSelection? _pickupPlace;
  String? _coordinateSource;
  double? _precisionM;
  String? _pickupCoordinateSource;
  double? _pickupPrecisionM;

  /// Centres des cartes : fournis par le sélecteur `/geo/*` ou, à défaut,
  /// par les coordonnées déjà enregistrées.
  LatLng? _shopCenter;
  LatLng? _pickupCenter;

  /// Vrai quand le vendeur a lui-même touché la carte ou utilisé son GPS :
  /// on ne remplace alors jamais son repère par le centre du quartier.
  bool _shopPinPlaced = false;
  bool _pickupPinPlaced = false;

  /// Vrai quand le repère affiché est seulement le centre du quartier.
  bool _shopAutoPlaced = false;
  bool _pickupAutoPlaced = false;

  bool get _hasDeliveryReference =>
      (widget.vendor.pickupLatitude != null &&
          widget.vendor.pickupLongitude != null) ||
      _pickupPinPlaced ||
      (_place?.hasReference ?? false);

  @override
  void initState() {
    super.initState();
    _city = TextEditingController(text: widget.vendor.city ?? '');
    _area = TextEditingController(text: widget.vendor.area ?? '');
    _address = TextEditingController(text: widget.vendor.address ?? '');
    _pickupLandmark = TextEditingController(
      text: widget.vendor.pickupLandmark ?? '',
    );
    _pickupAddress = TextEditingController(
      text: widget.vendor.pickupAddress ?? '',
    );
    _deliveryInstructions = TextEditingController(
      text: widget.vendor.deliveryInstructions ?? '',
    );
    _latitude = widget.vendor.latitude;
    _longitude = widget.vendor.longitude;
    _pickupLatitude = widget.vendor.pickupLatitude;
    _pickupLongitude = widget.vendor.pickupLongitude;
    _geo = widget.vendor.geo;
    _pickupGeo = widget.vendor.pickupGeo;
    _place = widget.vendor.place;
    if (_pickupLatitude == null || _pickupLongitude == null) {
      _pickupPlace = widget.vendor.place;
    }
    _coordinateSource = _geo?.source;
    _precisionM = _geo?.accuracyM;
    _pickupCoordinateSource = _pickupGeo?.source;
    _pickupPrecisionM = _pickupGeo?.accuracyM;
    // Les coordonnées existantes servent de centre initial mais ne figent
    // pas le repère : un choix `/geo/*` peut encore les remplacer.
    if (_latitude != null && _longitude != null) {
      _shopCenter = LatLng(_latitude!, _longitude!);
    }
    if (_pickupLatitude != null && _pickupLongitude != null) {
      _pickupCenter = LatLng(_pickupLatitude!, _pickupLongitude!);
    }
  }

  /// Recadre les deux cartes et pré-pose un repère au centre fourni par le
  /// sélecteur quand le vendeur n'a pas lui-même posé son point.
  void _applyCenter(LatLng center) {
    _shopCenter = center;
    _pickupCenter = center;
    if (!_shopPinPlaced) {
      _latitude = center.latitude;
      _longitude = center.longitude;
      _shopAutoPlaced = true;
    }
    if (!_pickupPinPlaced) {
      _pickupLatitude = center.latitude;
      _pickupLongitude = center.longitude;
      _pickupAutoPlaced = true;
    }
  }

  void _onAreaSelected(CityAreaSelection selection) {
    final metadata = _selectionMetadata(selection);
    final source = metadata['coordinate_source'] as String?;
    final precision = metadata['precision_m'] as double?;
    setState(() {
      _geo = selection.geo;
      if (source != null) {
        _coordinateSource = source;
      }
      if (precision != null) {
        _precisionM = precision;
      }
      // Le point de retrait reste indépendant dès que le vendeur l'a déplacé.
      if (!_pickupPinPlaced) {
        _pickupGeo ??= selection.geo;
        if (source != null) {
          _pickupCoordinateSource ??= source;
        }
        if (precision != null) {
          _pickupPrecisionM ??= precision;
        }
      }
    });
    // Sans centre fourni par le sélecteur, on conserve les coordonnées
    // déjà enregistrées : aucun repli sur un référentiel seedé.
    if (!selection.hasCoordinates) {
      return;
    }
    setState(
      () => _applyCenter(LatLng(selection.latitude!, selection.longitude!)),
    );
  }

  /// Met à jour le repère et tente de le rattacher au référentiel officiel.
  Future<void> _applyPoint(
    double latitude,
    double longitude, {
    required bool pickup,
    String source = 'map',
    double? precisionM,
  }) async {
    setState(() {
      if (pickup) {
        _pickupLatitude = latitude;
        _pickupLongitude = longitude;
        _pickupPinPlaced = true;
        _pickupAutoPlaced = false;
        _pickupGeo = null;
        _pickupPlace = null;
        _pickupCoordinateSource = source;
        _pickupPrecisionM = precisionM;
      } else {
        _latitude = latitude;
        _longitude = longitude;
        _shopPinPlaced = true;
        _shopAutoPlaced = false;
        _geo = null;
        _place = null;
        _coordinateSource = source;
        _precisionM = precisionM;
      }
    });
    final api = widget.marketplace;
    if (api == null) {
      return;
    }
    try {
      final place = await LocationRepository(
        api: api,
      ).reverse(latitude, longitude);
      if (!mounted) {
        return;
      }
      if (place == null) {
        showToast(
          context,
          'Position modifiée : lieu officiel non confirmé. Seules les coordonnées seront enregistrées.',
          isError: true,
        );
        return;
      }
      final reference = place.toSelection(null, source: source);
      final structured = _officialPlace(
        place,
        pickup ? _pickupAddress.text.trim() : _address.text.trim(),
      );
      setState(() {
        if (pickup) {
          _pickupGeo = reference;
          _pickupPlace = structured;
        } else {
          _geo = reference;
          _place = structured;
        }
      });
    } catch (_) {
      if (mounted) {
        showToast(
          context,
          'Position modifiée : lieu officiel indisponible. Seules les coordonnées seront enregistrées.',
          isError: true,
        );
      }
    }
  }

  @override
  void dispose() {
    _city.dispose();
    _area.dispose();
    _address.dispose();
    _pickupLandmark.dispose();
    _pickupAddress.dispose();
    _deliveryInstructions.dispose();
    super.dispose();
  }

  Future<void> _locate({required bool pickup}) async {
    setState(() {
      if (pickup) {
        _locatingPickup = true;
      } else {
        _locatingShop = true;
      }
    });
    final result = await LocationService.locate();
    if (!mounted) {
      return;
    }
    final geo = result.geo;
    setState(() {
      if (pickup) {
        _locatingPickup = false;
      } else {
        _locatingShop = false;
      }
    });
    if (geo != null) {
      await _applyPoint(
        geo.latitude,
        geo.longitude,
        pickup: pickup,
        source: geo.source,
        precisionM: geo.accuracyM,
      );
      if (!pickup && (_pickupLatitude == null || _pickupLongitude == null)) {
        await _applyPoint(
          geo.latitude,
          geo.longitude,
          pickup: true,
          source: geo.source,
          precisionM: geo.accuracyM,
        );
      }
    }
    if (!mounted) {
      return;
    }
    if (geo == null) {
      showToast(
        context,
        'Position introuvable. Touchez la carte pour placer le repère.',
        isError: true,
      );
    }
  }

  Future<void> _save() async {
    if (_latitude == null || _longitude == null) {
      showToast(
        context,
        'Placez le repère de la boutique sur la carte.',
        isError: true,
      );
      return;
    }
    setState(() => _saving = true);
    try {
      final api = widget.marketplace;
      if (api != null) {
        await api.updateVendorShop(
          city: _city.text,
          area: _area.text,
          address: _address.text,
          latitude: _latitude,
          longitude: _longitude,
          pickupAddress: _pickupAddress.text,
          pickupLandmark: _pickupLandmark.text,
          pickupLatitude: _pickupLatitude,
          pickupLongitude: _pickupLongitude,
          deliveryInstructions: _deliveryInstructions.text,
          geo: _geo,
          pickupGeo: _pickupGeo,
          place: _place?.copyWith(adresseComplement: _address.text.trim()),
          pickupPlace:
              _pickupPlace?.copyWith(adresseComplement: _pickupAddress.text.trim()),
          coordinateSource: _coordinateSource,
          precisionM: _precisionM,
          pickupCoordinateSource: _pickupCoordinateSource,
          pickupPrecisionM: _pickupPrecisionM,
        );
      } else {
        showToast(context, 'Aperçu démo — lancez le serveur pour enregistrer.');
      }
      if (mounted) {
        showToast(context, 'Adresses mises à jour.');
        Navigator.of(context).pop(true);
      }
    } on ApiException catch (e) {
      if (mounted) {
        if (e.fieldErrors.isNotEmpty) {
          showToast(context, e.fieldErrors.values.first.first, isError: true);
        } else {
          showToast(context, e.message, isError: true);
        }
      }
    } finally {
      if (mounted) {
        setState(() => _saving = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: RestaurantPalette.background,
      body: SafeArea(
        bottom: false,
        child: Column(
          children: [
            ShopEditorAppBar(
              title: context.tr('Mes adresses'),
              onSave: _save,
              saving: _saving,
              api: widget.marketplace,
            ),
            Expanded(
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  const _SectionTitle(
                    icon: Icons.storefront_outlined,
                    title: 'Adresse de la boutique',
                    color: AppColors.orange,
                  ),
                  const SizedBox(height: 12),
                  if (widget.marketplace != null)
                    CityAreaPickerField(
                      marketplace: widget.marketplace!,
                      cityController: _city,
                      areaController: _area,
                      addressController: _address,
                      initialPlace: _place,
                      onChanged: _onAreaSelected,
                      onPlaceChanged: (place) => setState(() {
                        _place = place;
                        if (!_pickupPinPlaced) {
                          _pickupPlace = place?.copyWith(
                            adresseComplement: _pickupAddress.text.trim(),
                          );
                        }
                      }),
                    )
                  else
                    CustomTextField(
                      label: context.tr('Ville'),
                      controller: _city,
                      hint: 'Cotonou',
                      textInputAction: TextInputAction.next,
                    ),
                  const SizedBox(height: 14),
                  CustomTextField(
                    label: context.tr('Adresse exacte'),
                    required: true,
                    controller: _address,
                    hint: 'Numéro, rue, repère connu',
                    maxLines: 3,
                    textInputAction: TextInputAction.next,
                  ),
                  const SizedBox(height: 14),
                  const Text(
                    'Repère de la boutique',
                    style: TextStyle(
                      fontSize: 12.5,
                      fontWeight: FontWeight.w700,
                      color: RestaurantPalette.darkText,
                    ),
                  ),
                  const SizedBox(height: 8),
                  MapPicker(
                    point: _latitude != null && _longitude != null
                        ? LatLng(_latitude!, _longitude!)
                        : null,
                    initialCenter: _shopCenter,
                    instruction: 'Touchez la carte pour placer la boutique',
                    onLocate: () => _locate(pickup: false),
                    locating: _locatingShop,
                    onChanged: (point) async {
                      await _applyPoint(
                        point.latitude,
                        point.longitude,
                        pickup: false,
                      );
                      if (_pickupLatitude == null || _pickupLongitude == null) {
                        await _applyPoint(
                          point.latitude,
                          point.longitude,
                          pickup: true,
                        );
                      }
                    },
                  ),
                  if (_shopAutoPlaced)
                    const _AutoPinHint(
                      'Position approximative : centre du quartier. Touchez la carte pour la préciser.',
                    ),
                  const SizedBox(height: 26),
                  if (!_hasDeliveryReference)
                    Card(
                      color: AppColors.orangeLight,
                      margin: const EdgeInsets.only(bottom: 12),
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const Icon(
                              Icons.storefront_outlined,
                              size: 18,
                              color: AppColors.orangeDark,
                            ),
                            const SizedBox(width: 8),
                            const Expanded(
                              child: Text(
                                'Placez le pin de votre boutique pour activer la livraison',
                                style: TextStyle(
                                  fontSize: 12.5,
                                  fontWeight: FontWeight.w600,
                                  color: AppColors.orangeDark,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  const _SectionTitle(
                    icon: Icons.local_shipping_outlined,
                    title: 'Adresse de retrait (livreurs)',
                    color: AppColors.orange,
                  ),
                  const SizedBox(height: 12),
                  CustomTextField(
                    label: context.tr('Point de repère'),
                    controller: _pickupLandmark,
                    hint: 'Ex : face au marché de nuit',
                    textInputAction: TextInputAction.next,
                  ),
                  const SizedBox(height: 14),
                  CustomTextField(
                    label: context.tr('Adresse de retrait'),
                    required: true,
                    controller: _pickupAddress,
                    hint: 'Entrepôt, porte bleue…',
                    maxLines: 3,
                    textInputAction: TextInputAction.next,
                  ),
                  const SizedBox(height: 14),
                  const Text(
                    'Repère du point de retrait',
                    style: TextStyle(
                      fontSize: 12.5,
                      fontWeight: FontWeight.w700,
                      color: RestaurantPalette.darkText,
                    ),
                  ),
                  const SizedBox(height: 8),
                  MapPicker(
                    point: _pickupLatitude != null && _pickupLongitude != null
                        ? LatLng(_pickupLatitude!, _pickupLongitude!)
                        : null,
                    initialCenter: _pickupCenter,
                    instruction:
                        'Touchez la carte pour placer le point de retrait',
                    onLocate: () => _locate(pickup: true),
                    locating: _locatingPickup,
                    onChanged: (point) => _applyPoint(
                      point.latitude,
                      point.longitude,
                      pickup: true,
                    ),
                  ),
                  if (_pickupAutoPlaced)
                    const _AutoPinHint(
                      'Position approximative : centre du quartier. Touchez la carte pour la préciser.',
                    ),
                  const SizedBox(height: 26),
                  const _SectionTitle(
                    icon: Icons.notes_outlined,
                    title: 'Informations supplémentaires',
                    color: AppColors.orange,
                  ),
                  const SizedBox(height: 12),
                  CustomTextField(
                    label: context.tr('Instructions pour le livreur'),
                    controller: _deliveryInstructions,
                    hint: 'Ex : sonner à l’entrée, appeler en arrivant…',
                    maxLines: 3,
                  ),
                  const SizedBox(height: 24),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle({
    required this.icon,
    required this.title,
    required this.color,
  });

  final IconData icon;
  final String title;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        Container(
          width: 32,
          height: 32,
          decoration: BoxDecoration(
            color: color.withValues(alpha: 0.12),
            borderRadius: BorderRadius.circular(9),
          ),
          child: Icon(icon, size: 18, color: color),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: Text(
            title,
            style: const TextStyle(
              color: RestaurantPalette.darkText,
              fontSize: 16,
              fontWeight: FontWeight.w800,
            ),
          ),
        ),
      ],
    );
  }
}

/// Rappelle que le repère affiché n'est que le centre du quartier choisi.
class _AutoPinHint extends StatelessWidget {
  const _AutoPinHint(this.message);

  final String message;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(top: 6),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.info_outline, size: 14, color: AppColors.orange),
          const SizedBox(width: 6),
          Expanded(
            child: Text(
              message,
              style: const TextStyle(
                fontSize: 11.5,
                fontWeight: FontWeight.w600,
                color: RestaurantPalette.grayText,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
