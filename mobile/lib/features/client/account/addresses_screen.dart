import 'package:flutter/material.dart';
import 'package:latlong2/latlong.dart';

import '../../../core/data/location_repository.dart';
import '../../../core/data/marketplace_api.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/services/location_service.dart';
import '../../../core/theme/app_colors.dart';
import '../../../shared/models/address.dart';
import '../../../shared/models/geo_reference.dart';
import '../../../shared/widgets/app_button.dart';
import '../../../shared/widgets/app_text_field.dart';
import '../../../shared/widgets/beninfood_header.dart';
import '../../../shared/widgets/city_area_picker.dart';
import '../../../shared/widgets/feedback_widgets.dart';
import '../../../shared/widgets/map_picker.dart';
import '../../../shared/widgets/state_widgets.dart';
import '../../../core/i18n/app_localizations.dart';

/// Ouvre le formulaire de création d'adresse (ville, quartier et point exact).
///
/// Renvoie l'adresse créée, ou `null` si l'utilisateur ferme le formulaire.
Future<Address?> showAddAddressSheet(
  BuildContext context,
  MarketplaceApi marketplace,
) {
  return showModalBottomSheet<Address>(
    context: context,
    isScrollControlled: true,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
    ),
    builder: (context) => _AddAddressSheet(marketplace: marketplace),
  );
}

/// Complète la position GPS d'une adresse existante (checkout, adresse sans
/// repère). Renvoie l'adresse mise à jour, ou `null` si l'utilisateur ferme.
Future<Address?> showAddressLocationSheet(
  BuildContext context,
  MarketplaceApi marketplace,
  Address address,
) {
  return showModalBottomSheet<Address>(
    context: context,
    isScrollControlled: true,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
    ),
    builder: (context) =>
        _AddressLocationSheet(marketplace: marketplace, address: address),
  );
}

/// Mes adresses (J153) : liste, ajout et sélection au checkout.
class AddressesScreen extends StatefulWidget {
  const AddressesScreen({super.key, required this.marketplace});

  final MarketplaceApi marketplace;

  @override
  State<AddressesScreen> createState() => _AddressesScreenState();
}

class _AddressesScreenState extends State<AddressesScreen> {
  List<Address> _addresses = [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final addresses = await widget.marketplace.addresses();
      if (mounted) {
        setState(() {
          _addresses = addresses;
          _loading = false;
        });
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(() {
          _error = e.message;
          _loading = false;
        });
      }
    }
  }

  Future<void> _openAdd() async {
    final created = await showAddAddressSheet(context, widget.marketplace);
    if (created != null && mounted) {
      setState(() => _addresses = [created, ..._addresses]);
      showToast(context, 'Adresse enregistrée');
    }
  }

  @override
  Widget build(BuildContext context) {
    return BeninfoodPageScaffold(
      title: context.tr('Mes adresses'),
      api: widget.marketplace,
      body: _buildBody(),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: _openAdd,
        icon: const Icon(Icons.add_location_alt_outlined),
        label: Text(context.tr('Ajouter')),
      ),
    );
  }

  Widget _buildBody() {
    if (_loading) {
      return const Center(child: CircularProgressIndicator());
    }
    if (_error != null) {
      return ErrorState(message: _error!, onRetry: _load);
    }
    if (_addresses.isEmpty) {
      return EmptyState(
        icon: Icons.location_on_outlined,
        title: context.tr('Aucune adresse'),
        subtitle: context.tr('Ajoutez une adresse pour vos livraisons.'),
        actionLabel: 'Ajouter une adresse',
        onAction: _openAdd,
      );
    }
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView.builder(
        padding: const EdgeInsets.all(16),
        itemCount: _addresses.length,
        itemBuilder: (context, index) {
          final address = _addresses[index];
          return Card(
            margin: const EdgeInsets.only(bottom: 10),
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(16),
              side: BorderSide(
                color: address.isDefault
                    ? AppColors.orange.withValues(alpha: 0.5)
                    : Colors.transparent,
                width: 1.2,
              ),
            ),
            child: InkWell(
              borderRadius: BorderRadius.circular(16),
              onTap: _openAdd,
              child: Padding(
                padding: const EdgeInsets.all(14),
                child: Row(
                  children: [
                    Container(
                      width: 42,
                      height: 42,
                      decoration: BoxDecoration(
                        color: address.isDefault
                            ? AppColors.orangeLight
                            : AppColors.surfaceVariant,
                        borderRadius: BorderRadius.circular(12),
                      ),
                      child: Icon(
                        Icons.location_on_outlined,
                        color: address.isDefault
                            ? AppColors.orange
                            : AppColors.textSecondary,
                        size: 21,
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            children: [
                              Flexible(
                                child: Text(
                                  address.label ?? 'Adresse',
                                  maxLines: 1,
                                  overflow: TextOverflow.ellipsis,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w700,
                                    fontSize: 14.5,
                                  ),
                                ),
                              ),
                              if (address.isDefault) ...[
                                const SizedBox(width: 8),
                                Container(
                                  padding: const EdgeInsets.symmetric(
                                    horizontal: 8,
                                    vertical: 2,
                                  ),
                                  decoration: BoxDecoration(
                                    color: AppColors.goldLight,
                                    borderRadius: BorderRadius.circular(6),
                                  ),
                                  child: const Text(
                                    'Par défaut',
                                    style: TextStyle(
                                      fontSize: 10.5,
                                      color: AppColors.gold,
                                      fontWeight: FontWeight.w700,
                                    ),
                                  ),
                                ),
                              ],
                            ],
                          ),
                          const SizedBox(height: 3),
                          Text(
                            _summary(address),
                            maxLines: 2,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              fontSize: 12.5,
                              color: AppColors.textSecondary,
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    const Icon(
                      Icons.chevron_right,
                      color: AppColors.textSecondary,
                    ),
                  ],
                ),
              ),
            ),
          );
        },
      ),
    );
  }

  String _summary(Address address) {
    final parts = [
      address.fullAddress,
      address.city,
      if (address.landmark != null) 'près de ${address.landmark}',
    ].whereType<String>().where((p) => p.isNotEmpty).toList();
    return parts.join(' · ');
  }
}

class _AddressLocationSheet extends StatefulWidget {
  const _AddressLocationSheet({
    required this.marketplace,
    required this.address,
  });

  final MarketplaceApi marketplace;
  final Address address;

  @override
  State<_AddressLocationSheet> createState() => _AddressLocationSheetState();
}

class _AddressLocationSheetState extends State<_AddressLocationSheet> {
  late final LocationRepository _locations;
  bool _saving = false;
  bool _locating = false;
  double? _latitude;
  double? _longitude;
  GeoReferenceSelection? _geo;

  @override
  void initState() {
    super.initState();
    _locations = LocationRepository(api: widget.marketplace);
    _latitude = widget.address.latitude;
    _longitude = widget.address.longitude;
    _geo = widget.address.geo;
  }

  Future<void> _locate() async {
    setState(() => _locating = true);
    final result = await LocationService.locate();
    if (!mounted) {
      return;
    }
    final geo = result.geo;
    setState(() => _locating = false);
    if (geo != null) {
      await _applyCoordinates(geo.latitude, geo.longitude);
    }
    if (geo == null) {
      showToast(
        context,
        'Position introuvable. Touchez la carte pour placer le repère.',
        isError: true,
      );
    }
  }

  Future<void> _applyCoordinates(double latitude, double longitude) async {
    setState(() {
      _latitude = latitude;
      _longitude = longitude;
    });
    try {
      final place = await _locations.reverse(latitude, longitude);
      if (!mounted || place == null) {
        return;
      }
      setState(() => _geo = place.toSelection(null, source: 'gps'));
    } catch (_) {
      // Sans rattachement officiel, on conserve la référence existante.
    }
  }

  Future<void> _save() async {
    if (_latitude == null || _longitude == null) {
      showToast(
        context,
        'Touchez la carte pour placer le repère.',
        isError: true,
      );
      return;
    }
    setState(() => _saving = true);
    try {
      final updated = await widget.marketplace.updateAddress(
        widget.address.id,
        label: widget.address.label,
        fullAddress: widget.address.fullAddress ?? '',
        city: widget.address.city,
        area: widget.address.area,
        landmark: widget.address.landmark,
        contactPhone: widget.address.contactPhone,
        latitude: _latitude,
        longitude: _longitude,
        geo: _geo,
      );
      if (mounted) {
        Navigator.of(context).pop(updated);
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _saving = false);
        showToast(context, e.message, isError: true);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.only(
        bottom: MediaQuery.of(context).viewInsets.bottom,
      ),
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                'Préciser la position',
                style: Theme.of(context).textTheme.titleLarge,
              ),
              const SizedBox(height: 4),
              Text(
                widget.address.label ?? widget.address.fullAddress ?? 'Adresse',
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(
                  fontSize: 13,
                  color: AppColors.textSecondary,
                ),
              ),
              const SizedBox(height: 14),
              MapPicker(
                point: _latitude != null && _longitude != null
                    ? LatLng(_latitude!, _longitude!)
                    : null,
                onLocate: _locate,
                locating: _locating,
                onChanged: (point) =>
                    _applyCoordinates(point.latitude, point.longitude),
              ),
              const SizedBox(height: 16),
              AppButton(
                label: context.tr('Enregistrer la position'),
                onPressed: _saving ? null : _save,
                loading: _saving,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _AddAddressSheet extends StatefulWidget {
  const _AddAddressSheet({required this.marketplace});

  final MarketplaceApi marketplace;

  @override
  State<_AddAddressSheet> createState() => _AddAddressSheetState();
}

class _AddAddressSheetState extends State<_AddAddressSheet> {
  late final LocationRepository _locations;
  final _formKey = GlobalKey<FormState>();
  final _label = TextEditingController();
  final _city = TextEditingController();
  final _area = TextEditingController();
  final _address = TextEditingController();
  final _landmark = TextEditingController();
  final _contactPhone = TextEditingController();
  bool _saving = false;
  bool _locating = false;
  double? _latitude;
  double? _longitude;
  GeoReferenceSelection? _geo;

  @override
  void initState() {
    super.initState();
    _locations = LocationRepository(api: widget.marketplace);
  }

  @override
  void dispose() {
    _label.dispose();
    _city.dispose();
    _area.dispose();
    _address.dispose();
    _landmark.dispose();
    _contactPhone.dispose();
    super.dispose();
  }

  Future<void> _useMyPosition() async {
    setState(() => _locating = true);
    final result = await LocationService.locate();
    if (!mounted) {
      return;
    }
    final geo = result.geo;
    setState(() {
      _locating = false;
      if (geo != null) {
        _latitude = geo.latitude;
        _longitude = geo.longitude;
        if (geo.city != null && _city.text.trim().isEmpty) {
          _city.text = geo.city!;
        }
        if (geo.area != null) {
          if (_address.text.trim().isEmpty) {
            _address.text = geo.area!;
          } else if (_area.text.trim().isEmpty) {
            _area.text = geo.area!;
          }
        }
      }
    });
    if (geo == null) {
      showToast(
        context,
        _locationFailureMessage(result.failure),
        isError: true,
      );
      return;
    }

    try {
      final place = await _locations.reverse(geo.latitude, geo.longitude);
      if (!mounted || place == null) {
        return;
      }
      setState(() => _geo = place.toSelection(null, source: 'gps'));
      final path = place.path;
      if (place.isLocality && path.length > 1) {
        setState(() {
          if (_city.text.trim().isEmpty) {
            _city.text = path[path.length - 2];
          }
          if (_area.text.trim().isEmpty) {
            _area.text = place.name;
          }
        });
      }
    } catch (_) {
      // Les coordonnées brutes restent valides sans référentiel officiel.
    }
  }

  static String _locationFailureMessage(
    LocationFailure? failure,
  ) => switch (failure) {
    LocationFailure.serviceDisabled =>
      'Localisation indisponible : activez le GPS de votre appareil.',
    LocationFailure.permissionDenied =>
      'Localisation refusée : autorisez l\'accès à votre position dans les réglages.',
    _ => 'Position introuvable pour le moment. Vérifiez le GPS puis réessayez.',
  };

  Future<void> _save() async {
    if (!_formKey.currentState!.validate()) {
      return;
    }
    if (_latitude == null || _longitude == null) {
      showToast(
        context,
        'Placez le repère sur la carte pour préciser votre adresse.',
        isError: true,
      );
      return;
    }
    setState(() => _saving = true);
    try {
      final address = await widget.marketplace.createAddress(
        label: _label.text.trim(),
        fullAddress: _address.text.trim(),
        city: _city.text.trim(),
        area: _area.text.trim(),
        landmark: _landmark.text.trim(),
        contactPhone: _contactPhone.text.trim(),
        latitude: _latitude,
        longitude: _longitude,
        geo: _geo,
      );
      if (mounted) {
        Navigator.of(context).pop(address);
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _saving = false);
        showToast(context, e.message, isError: true);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.only(
        bottom: MediaQuery.of(context).viewInsets.bottom,
      ),
      child: ConstrainedBox(
        constraints: BoxConstraints(
          maxHeight: MediaQuery.sizeOf(context).height * 0.85,
        ),
        child: SingleChildScrollView(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Form(
              key: _formKey,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'Nouvelle adresse',
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                  const SizedBox(height: 12),
                  Text(
                    'Positionnez le repère exact pour permettre au livreur de vous trouver.',
                    style: Theme.of(context).textTheme.bodySmall?.copyWith(
                      color: Theme.of(context).colorScheme.onSurfaceVariant,
                    ),
                  ),
                  const SizedBox(height: 10),
                  MapPicker(
                    point: _latitude != null && _longitude != null
                        ? LatLng(_latitude!, _longitude!)
                        : null,
                    onLocate: _useMyPosition,
                    locating: _locating,
                    onChanged: (point) {
                      setState(() {
                        _latitude = point.latitude;
                        _longitude = point.longitude;
                      });
                    },
                  ),
                  if (_latitude != null) ...[
                    const SizedBox(height: 8),
                    Row(
                      children: [
                        const Icon(
                          Icons.location_on,
                          size: 16,
                          color: AppColors.orange,
                        ),
                        const SizedBox(width: 6),
                        Expanded(
                          child: Text(
                            'Repère : ${_latitude!.toStringAsFixed(5)}, ${_longitude!.toStringAsFixed(5)}',
                            style: Theme.of(context).textTheme.bodySmall,
                          ),
                        ),
                      ],
                    ),
                  ],
                  const SizedBox(height: 16),
                  AppTextField(
                    controller: _label,
                    label: context.tr('Libellé'),
                    required: true,
                    validator: (v) =>
                        (v == null || v.trim().isEmpty) ? 'Requis' : null,
                  ),
                  const SizedBox(height: 12),
                  AppTextField(
                    controller: _address,
                    label: context.tr('Adresse complète'),
                    hint: 'Rue, quartier, repères…',
                    required: true,
                    validator: (v) =>
                        (v == null || v.trim().isEmpty) ? 'Requis' : null,
                  ),
                  const SizedBox(height: 12),
                  CityAreaPickerField(
                    marketplace: widget.marketplace,
                    cityController: _city,
                    areaController: _area,
                    includeGps: true,
                    onChanged: (selection) => setState(() {
                      _geo = selection.geo;
                      if (selection.hasCoordinates) {
                        _latitude = selection.latitude;
                        _longitude = selection.longitude;
                      }
                    }),
                  ),
                  const SizedBox(height: 12),
                  AppTextField(
                    controller: _landmark,
                    label: context.tr('Point de repère'),
                    hint: 'Près de…',
                  ),
                  const SizedBox(height: 12),
                  AppTextField(
                    controller: _contactPhone,
                    label: context.tr('Téléphone du destinataire (optionnel)'),
                    hint: '+229…',
                    keyboardType: TextInputType.phone,
                  ),
                  const SizedBox(height: 20),
                  AppButton(
                    label: context.tr('Enregistrer'),
                    onPressed: _saving ? null : _save,
                    loading: _saving,
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
