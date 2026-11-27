import 'dart:typed_data';

import '../../core/http/api_client.dart';
import '../errors/api_exception.dart';
import '../../shared/models/address.dart';
import '../../shared/models/category.dart';
import '../../shared/models/cart.dart';
import '../../shared/models/checkout.dart';
import '../../shared/models/complaint.dart';
import '../../shared/models/delivery.dart';
import '../../shared/models/driver_mission.dart';
import '../../shared/models/driver_selection.dart';
import '../../shared/models/favorite_driver.dart';
import '../../shared/models/order.dart';
import '../../shared/models/geo_point.dart';
import '../../shared/models/geo_reference.dart';
import '../../shared/models/neighborhood.dart';
import '../../shared/models/parcel.dart';
import '../../shared/models/place_selection.dart';
import '../../shared/models/product.dart';
import '../../shared/models/product_promotion.dart';
import '../../shared/models/product_promotion_batch.dart';
import '../../shared/models/route_plan.dart';
import '../../shared/models/user.dart';
import '../../shared/models/vendor.dart';
import '../i18n/app_language.dart';

/// Extraction de la valeur `data` d'une enveloppe API.
Map<String, dynamic>? _dataObject(Map<String, dynamic> response) {
  final data = response['data'];
  return data is Map<String, dynamic> ? data : null;
}

List<Map<String, dynamic>> _dataList(Map<String, dynamic> response) {
  final data = response['data'];
  if (data is List) {
    return data.whereType<Map<String, dynamic>>().toList();
  }
  return [];
}

List<NearbyDriver> _driversFromPayload(Map<String, dynamic> response) {
  final raw = _dataObject(response)?['drivers'];
  if (raw is! List) {
    return const [];
  }
  return raw
      .whereType<Map<String, dynamic>>()
      .map(NearbyDriver.fromJson)
      .toList();
}

/// Repository partagé (catalogue public + client).
class MarketplaceApi {
  MarketplaceApi(this._api);

  final ApiClient _api;

  Future<HomeData> home() async {
    final response = await _api.get('/home');
    return HomeData.fromJson(response);
  }

  Future<List<Category>> categories() async {
    final response = await _api.get('/categories');
    return _dataList(response).map(Category.fromJson).toList();
  }

  Future<List<Product>> products({
    String? categoryId,
    String? q,
    String? vendorId,
    String? city,
    String? area,
    String? communeId,
    String? arrondissementId,
    String? quartierId,
    bool? inStock,
    bool onPromo = false,
    double? latitude,
    double? longitude,
    double? radiusKm,
    String? sort,
    int perPage = 25,
  }) async {
    final response = await _api.get(
      '/products',
      query: {
        if (categoryId != null) 'category_id': categoryId,
        if (q != null && q.isNotEmpty) 'q': q,
        if (vendorId != null) 'vendor_id': vendorId,
        if (city != null && city.isNotEmpty) 'city': city,
        if (area != null && area.isNotEmpty) 'area': area,
        if (communeId != null && communeId.isNotEmpty)
          'commune_id': communeId,
        if (arrondissementId != null && arrondissementId.isNotEmpty)
          'arrondissement_id': arrondissementId,
        if (quartierId != null && quartierId.isNotEmpty)
          'quartier_id': quartierId,
        if (inStock != null) 'in_stock': inStock.toString(),
        if (onPromo) 'on_promo': '1',
        if (latitude != null) 'latitude': latitude.toString(),
        if (longitude != null) 'longitude': longitude.toString(),
        if (radiusKm != null) 'radius_km': radiusKm.toString(),
        if (sort != null && sort.isNotEmpty) 'sort': sort,
        'per_page': perPage.toString(),
      },
    );
    return _dataList(response).map(Product.fromJson).toList();
  }

  Future<Product> product(String id) async {
    final response = await _api.get('/products/$id');
    return Product.fromJson(_dataObject(response) ?? {});
  }

  Future<List<Vendor>> vendors({
    String? q,
    String? city,
    String? area,
    String? communeId,
    String? arrondissementId,
    String? quartierId,
    VendorType? type,
    bool onlyOpen = false,
    double? latitude,
    double? longitude,
    double? radiusKm,
    String? sort,
    int perPage = 25,
  }) async {
    final response = await _api.get(
      '/vendors',
      query: {
        if (q != null && q.isNotEmpty) 'q': q,
        if (city != null && city.isNotEmpty) 'city': city,
        if (area != null && area.isNotEmpty) 'area': area,
        if (communeId != null && communeId.isNotEmpty)
          'commune_id': communeId,
        if (arrondissementId != null && arrondissementId.isNotEmpty)
          'arrondissement_id': arrondissementId,
        if (quartierId != null && quartierId.isNotEmpty)
          'quartier_id': quartierId,
        if (type != null) 'type': type.apiValue,
        if (onlyOpen) 'open': '1',
        if (latitude != null) 'latitude': latitude.toString(),
        if (longitude != null) 'longitude': longitude.toString(),
        if (radiusKm != null) 'radius_km': radiusKm.toString(),
        if (sort != null && sort.isNotEmpty) 'sort': sort,
        'per_page': perPage.toString(),
      },
    );
    return _dataList(response).map(Vendor.fromJson).toList();
  }

  /// Boutiques en ligne géolocalisées, triées par distance croissante.
  ///
  /// `GET /shops/nearby` : sans coordonnées, renvoie toutes les boutiques
  /// disposant d'une position GPS (distances nulles).
  Future<List<Vendor>> nearbyShops({
    double? latitude,
    double? longitude,
    double? radiusKm,
  }) async {
    final response = await _api.get(
      '/shops/nearby',
      query: {
        if (latitude != null) 'latitude': latitude.toString(),
        if (longitude != null) 'longitude': longitude.toString(),
        if (radiusKm != null) 'radius': radiusKm.toString(),
      },
    );
    return _dataList(response).map(Vendor.fromJson).toList();
  }

  /// Frais de livraison calculés sur la distance réelle boutique → client.
  ///
  /// `POST /checkout/calculate-delivery` — formule 200 + distance_km * 150.
  Future<DeliveryQuote> calculateDelivery(
    String vendorId, {
    required double latitude,
    required double longitude,
  }) async {
    final response = await _api.post(
      '/checkout/calculate-delivery',
      body: {
        'vendor_id': vendorId,
        'latitude': latitude,
        'longitude': longitude,
      },
    );
    return DeliveryQuote.fromJson(_dataObject(response) ?? {});
  }

  /// Référentiel des villes et de leurs quartiers (GET /locations).
  ///
  /// Conservé pour compatibilité avec les anciens écrans ; le sélecteur
  /// hiérarchique utilise désormais les endpoints `/geo/*`.
  Future<List<LocationCity>> locations() async {
    final response = await _api.get('/locations');
    return _dataList(response).map(LocationCity.fromJson).toList();
  }

  /// Pays disponibles et hiérarchie administrative configurable.
  Future<List<GeoCountry>> geoCountries() async {
    final response = await _api.get('/geo/countries');
    return _dataList(response).map(GeoCountry.fromJson).toList();
  }

  /// Subdivisions d'un pays, avec recherche et pagination serveur.
  Future<GeoPage<GeoDivision>> geoDivisions({
    String? country,
    String? level,
    String? parentId,
    String? q,
    int perPage = 100,
    int page = 1,
  }) async {
    final response = await _api.get(
      '/geo/divisions',
      query: {
        if (country != null && country.isNotEmpty) 'country': country,
        if (level != null && level.isNotEmpty) 'level': level,
        if (parentId != null && parentId.isNotEmpty) 'parent_id': parentId,
        if (q != null && q.isNotEmpty) 'q': q,
        'per_page': '$perPage',
        'page': '$page',
      },
    );
    return GeoPage(
      items: _dataList(response).map(GeoDivision.fromJson).toList(),
      meta: GeoPageMeta.fromJson(
        response['meta'] is Map
            ? Map<String, dynamic>.from(response['meta'] as Map)
            : null,
      ),
    );
  }

  /// Localités officielles d'une subdivision (villages, quartiers, hameaux…).
  Future<GeoPage<GeoLocality>> geoLocalities({
    String? country,
    String? divisionId,
    String? kind,
    String? q,
    int perPage = 100,
    int page = 1,
  }) async {
    final response = await _api.get(
      '/geo/localities',
      query: {
        if (country != null && country.isNotEmpty) 'country': country,
        if (divisionId != null && divisionId.isNotEmpty)
          'division_id': divisionId,
        if (kind != null && kind.isNotEmpty) 'kind': kind,
        if (q != null && q.isNotEmpty) 'q': q,
        'per_page': '$perPage',
        'page': '$page',
      },
    );
    return GeoPage(
      items: _dataList(response).map(GeoLocality.fromJson).toList(),
      meta: GeoPageMeta.fromJson(
        response['meta'] is Map
            ? Map<String, dynamic>.from(response['meta'] as Map)
            : null,
      ),
    );
  }

  /// Recherche textuelle dans le référentiel officiel (autocomplétion).
  Future<List<GeoPlace>> geoSearch(
    String query, {
    String? country,
    String? level,
    String? parentId,
    String? divisionId,
    int limit = 20,
  }) async {
    final response = await _api.get(
      '/geo/search',
      query: {
        'q': query,
        if (country != null && country.isNotEmpty) 'country': country,
        if (level != null && level.isNotEmpty) 'level': level,
        if (parentId != null && parentId.isNotEmpty) 'parent_id': parentId,
        if (divisionId != null && divisionId.isNotEmpty)
          'division_id': divisionId,
        'limit': '$limit',
      },
    );
    return _dataList(response).map(GeoPlace.fromJson).toList();
  }

  /// Géocodage d'une adresse libre. Aucune clé n'est exposée à l'application.
  Future<GeoGeocodeResult> geoGeocode(
    String query, {
    String? country,
    double? latitude,
    double? longitude,
  }) async {
    final response = await _api.post(
      '/geo/geocode',
      body: {
        'q': query,
        if (country != null && country.isNotEmpty) 'country': country,
        if (latitude != null) 'latitude': latitude,
        if (longitude != null) 'longitude': longitude,
      },
    );
    return GeoGeocodeResult.fromJson(_dataObject(response) ?? {});
  }

  /// Géocodage inversé : rattachement administratif officiel d'un point GPS.
  ///
  /// Renvoie `null` lorsque le point est hors référentiel (jamais de lieu
  /// inventé pour masquer un cas non résolu).
  Future<GeoPlace?> geoReverse(
    double latitude,
    double longitude, {
    String? country,
  }) async {
    try {
      final response = await _api.post(
        '/geo/reverse',
        body: {
          'latitude': latitude,
          'longitude': longitude,
          if (country != null && country.isNotEmpty) 'country': country,
        },
      );
      final data = _dataObject(response);
      return data == null ? null : GeoPlace.fromJson(data);
    } on ApiException catch (error) {
      if (error.status == 404) {
        return null;
      }
      rethrow;
    }
  }

  /// Suivi léger d'une commande (3 positions, distances et ETA).
  Future<Map<String, dynamic>> orderTracking(String orderId) async {
    final response = await _api.get('/orders/$orderId/tracking');
    return _dataObject(response) ?? {};
  }

  /// Suivi léger d'un colis.
  Future<Map<String, dynamic>> parcelTracking(String parcelId) async {
    final response = await _api.get('/parcels/$parcelId/tracking');
    return _dataObject(response) ?? {};
  }

  Future<ShopDetail> vendor(String id) async {
    final response = await _api.get('/vendors/$id');
    return ShopDetail.fromJson(_dataObject(response) ?? {});
  }

  Future<DeliveryQuote> deliveryQuote(
    String vendorId, {
    String? city,
    String? address,
    double? latitude,
    double? longitude,
  }) async {
    final response = await _api.post(
      '/delivery/quote',
      body: {
        'vendor_id': vendorId,
        'address': {
          if (city != null && city.isNotEmpty) 'city': city,
          if (address != null && address.isNotEmpty) 'address_text': address,
          if (latitude != null) 'latitude': latitude,
          if (longitude != null) 'longitude': longitude,
        },
      },
    );
    return DeliveryQuote.fromJson(_dataObject(response) ?? {});
  }

  Future<List<Address>> addresses() async {
    final response = await _api.get('/addresses');
    return _dataList(response).map(Address.fromJson).toList();
  }

  Future<Address> createAddress({
    String? label,
    String? fullAddress,
    String? city,
    String? area,
    String? landmark,
    String? contactPhone,
    double? latitude,
    double? longitude,
    bool? isDefault,
    GeoReferenceSelection? geo,
    PlaceSelection? place,
    String? coordinateSource,
    double? precisionM,
  }) async {
    final response = await _api.post(
      '/addresses',
      body: {
        if (label != null && label.isNotEmpty) 'label': label,
        'full_address': fullAddress ?? '',
        if (city != null && city.isNotEmpty) 'city': city,
        if (area != null && area.isNotEmpty) 'area': area,
        if (landmark != null && landmark.isNotEmpty) 'landmark': landmark,
        if (contactPhone != null && contactPhone.isNotEmpty)
          'contact_phone': contactPhone,
        'latitude': ?latitude,
        'longitude': ?longitude,
        if (isDefault ?? false) 'is_default': true,
        ...?geo?.toJson(),
        if (place != null) 'place': place.toJson(),
        if (coordinateSource != null && coordinateSource.isNotEmpty)
          'coordinate_source': coordinateSource,
        if (precisionM != null) 'precision_m': precisionM,
      },
    );
    return Address.fromJson(_dataObject(response) ?? {});
  }

  /// Met à jour une adresse existante, notamment sa position GPS précise.
  Future<Address> updateAddress(
    String id, {
    String? label,
    required String fullAddress,
    String? city,
    String? area,
    String? landmark,
    String? contactPhone,
    double? latitude,
    double? longitude,
    bool? isDefault,
    GeoReferenceSelection? geo,
    PlaceSelection? place,
    String? coordinateSource,
    double? precisionM,
  }) async {
    final response = await _api.patch(
      '/addresses/$id',
      body: {
        if (label != null && label.isNotEmpty) 'label': label,
        'full_address': fullAddress,
        if (city != null && city.isNotEmpty) 'city': city,
        if (area != null && area.isNotEmpty) 'area': area,
        if (landmark != null && landmark.isNotEmpty) 'landmark': landmark,
        if (contactPhone != null && contactPhone.isNotEmpty)
          'contact_phone': contactPhone,
        'latitude': ?latitude,
        'longitude': ?longitude,
        if (isDefault != null) 'is_default': isDefault,
        ...?geo?.toJson(),
        if (place != null) 'place': place.toJson(),
        if (coordinateSource != null && coordinateSource.isNotEmpty)
          'coordinate_source': coordinateSource,
        if (precisionM != null) 'precision_m': precisionM,
      },
    );
    return Address.fromJson(_dataObject(response) ?? {});
  }

  Future<Cart> cart() async {
    final response = await _api.get('/cart');
    final data = _dataObject(response);
    if (data == null) {
      return const Cart(id: '', items: [], subtotal: 0);
    }
    return Cart.fromJson(data);
  }

  Future<Cart> addToCart(String productId, {int quantity = 1}) async {
    final response = await _api.post(
      '/cart/items',
      body: {'product_id': productId, 'quantity': quantity},
    );
    return Cart.fromJson(_dataObject(response) ?? {});
  }

  Future<Cart> updateCartItem(String itemId, int quantity) async {
    final response = await _api.patch(
      '/cart/items/$itemId',
      body: {'quantity': quantity},
    );
    return Cart.fromJson(_dataObject(response) ?? {});
  }

  Future<Cart> removeCartItem(String itemId) async {
    final response = await _api.delete('/cart/items/$itemId');
    return Cart.fromJson(_dataObject(response) ?? {});
  }

  Future<void> clearCart() async {
    await _api.delete('/cart');
  }

  /// Récapitulatif serveur. [onResponseData] expose la charge brute sans
  /// modifier la valeur retournée : les champs récents (méthode de distance,
  /// précision, lieux) peuvent être lus par l'écran sans étendre le modèle.
  Future<OrderSummary> orderSummary(
    String? addressId, {
    String? driverProfileId,
    String fulfillmentMethod = 'delivery',
    void Function(Map<String, dynamic> data)? onResponseData,
  }) async {
    final response = await _api.post(
      '/orders/summary',
      body: {
        'fulfillment_method': fulfillmentMethod,
        if (addressId != null && addressId.isNotEmpty) 'address_id': addressId,
        if (fulfillmentMethod != 'pickup' &&
            driverProfileId != null &&
            driverProfileId.isNotEmpty)
          'driver_profile_id': driverProfileId,
      },
    );
    final data = _dataObject(response) ?? <String, dynamic>{};
    onResponseData?.call(Map<String, dynamic>.from(data));
    return OrderSummary.fromJson(data);
  }

  /// Livreurs proches du commerce, avant la création de la commande :
  /// trajet collecte → livraison, rayon de recherche et distances de chaque
  /// livreur (les frais d'approche sont visibles avant le paiement).
  Future<DriverSelectionPage> checkoutDriverSelection(
    String addressId, {
    double? radiusKm,
  }) async {
    final response = await _api.post(
      '/orders/checkout-drivers',
      body: {
        'address_id': addressId,
        if (radiusKm != null) 'radius_km': radiusKm,
      },
    );
    return DriverSelectionPage.fromJson(_dataObject(response) ?? {});
  }

  /// Livreurs disponibles autour du point de remise pour remplacer le livreur.
  Future<List<NearbyDriver>> replacementDrivers(
    String orderId, {
    required double latitude,
    required double longitude,
    double? radiusKm,
  }) async {
    final response = await _api.post(
      '/orders/$orderId/replacement-drivers',
      body: {
        'latitude': latitude,
        'longitude': longitude,
        if (radiusKm != null) 'radius_km': radiusKm,
      },
    );
    return _driversFromPayload(response);
  }

  /// Signale un incident client sur une commande en cours.
  Future<void> reportOrderIncident(
    String orderId, {
    required String reason,
    String type = 'client',
  }) async {
    await _api.post(
      '/orders/$orderId/incident',
      body: {'reason': reason, 'type': type},
    );
  }

  /// Remplace le livreur après un incident et renvoie le code de remise.
  Future<Map<String, dynamic>> reassignOrder(
    String orderId, {
    required String driverProfileId,
    required String reason,
    double? latitude,
    double? longitude,
  }) async {
    final response = await _api.post(
      '/orders/$orderId/reassign',
      body: {
        'driver_profile_id': driverProfileId,
        'reason': reason,
        if (latitude != null) 'latitude': latitude,
        if (longitude != null) 'longitude': longitude,
      },
    );
    return _dataObject(response) ?? {};
  }

  /// Crée la commande du panier ouvert.
  ///
  /// [paymentMethod] : `online` (Mobile Money) ou `cash` (paiement à la
  /// livraison) — cahier de conception v1.0.
  Future<Order> createOrder(
    String? addressId, {
    String? notes,
    String paymentMethod = 'online',
    String? driverProfileId,
    String fulfillmentMethod = 'delivery',
  }) async {
    final response = await _api.post(
      '/orders',
      body: {
        'fulfillment_method': fulfillmentMethod,
        if (addressId != null && addressId.isNotEmpty) 'address_id': addressId,
        'payment_method': paymentMethod,
        if (notes != null && notes.isNotEmpty) 'notes': notes,
        if (fulfillmentMethod != 'pickup')
          'driver_profile_id': ?driverProfileId,
      },
    );
    return Order.fromJson(_dataObject(response) ?? {});
  }

  Future<Map<String, dynamic>> createPayment(String orderId) async {
    final response = await _api.post(
      '/payments/create',
      body: {'order_id': orderId},
    );
    return _dataObject(response) ?? {};
  }

  /// Prépare le paiement des frais d'approche d'un livreur choisi après
  /// paiement. `payment_method` vaut `online` (FedaPay) ou `cash`.
  Future<Map<String, dynamic>> createApproachPayment({
    String? orderId,
    String? parcelId,
    required String driverProfileId,
    required String paymentMethod,
  }) async {
    assert(orderId != null || parcelId != null);
    final response = await _api.post(
      '/payments/approach',
      body: {
        if (orderId != null) 'order_id': orderId,
        if (parcelId != null) 'parcel_id': parcelId,
        'driver_profile_id': driverProfileId,
        'payment_method': paymentMethod,
      },
    );
    return _dataObject(response) ?? {};
  }

  Future<Map<String, dynamic>> verifyPayment(String transactionId) async {
    final response = await _api.post(
      '/payments/verify',
      body: {'transaction_id': transactionId},
    );
    return _dataObject(response) ?? {};
  }

  Future<List<Order>> orders({int perPage = 25}) async {
    final response = await _api.get(
      '/orders',
      query: {'per_page': perPage.toString()},
    );
    return _dataList(response).map(Order.fromJson).toList();
  }

  Future<Order> order(String id) async {
    final response = await _api.get('/orders/$id');
    return Order.fromJson(_dataObject(response) ?? {});
  }

  Future<Order> cancelOrder(String orderId, String reason) async {
    final response = await _api.post(
      '/orders/$orderId/cancel',
      body: {'reason': reason},
    );
    return Order.fromJson(_dataObject(response) ?? {});
  }

  /// Retrait sur place : le client présente son code au vendeur.
  Future<Order> confirmOrderPickup(
    String orderId, {
    required String confirmationCode,
  }) async {
    final response = await _api.post(
      '/orders/$orderId/confirm-pickup',
      body: {'confirmation_code': confirmationCode},
    );
    return Order.fromJson(_dataObject(response) ?? {});
  }

  // --------------------------------------------------------- Choix du livreur

  /// Livreurs proches du point de collecte, avec distances et ETA routières.
  Future<DriverSelectionPage> orderNearbyDrivers(
    String orderId, {
    double? radiusKm,
  }) async {
    final response = await _api.get(
      '/orders/$orderId/nearby-drivers',
      query: {if (radiusKm != null) 'radius_km': radiusKm.toString()},
    );
    return DriverSelectionPage.fromJson(_dataObject(response) ?? {});
  }

  /// Demande explicitement un livreur proche pour une commande payée.
  Future<DriverRequestInfo> requestOrderDriver(
    String orderId,
    String driverProfileId,
  ) async {
    final response = await _api.post(
      '/orders/$orderId/driver-request',
      body: {'driver_profile_id': driverProfileId},
    );
    return DriverRequestInfo.fromJson(_dataObject(response) ?? {});
  }

  /// Laisse la plateforme solliciter le livreur disponible le plus proche.
  Future<DriverRequestInfo> autoAssignOrderDriver(String orderId) async {
    final response = await _api.post('/orders/$orderId/driver-request/auto');
    return DriverRequestInfo.fromJson(_dataObject(response) ?? {});
  }

  Future<void> cancelOrderDriverRequest(String orderId) async {
    await _api.delete('/orders/$orderId/driver-request');
  }

  Future<List<Complaint>> complaints({int perPage = 25}) async {
    final response = await _api.get(
      '/complaints',
      query: {'per_page': perPage.toString()},
    );
    return _dataList(response).map(Complaint.fromJson).toList();
  }

  Future<Complaint> complaint(String id) async {
    final response = await _api.get('/complaints/$id');
    return Complaint.fromJson(_dataObject(response) ?? {});
  }

  Future<Complaint> createComplaint({
    String? orderId,
    required String type,
    required String subject,
    required String description,
  }) async {
    final response = await _api.post(
      '/complaints',
      body: {
        if (orderId != null) 'order_id': orderId,
        'type': type,
        'subject': subject,
        'description': description,
      },
    );
    return Complaint.fromJson(_dataObject(response) ?? {});
  }

  Future<void> replyComplaint(String complaintId, String message) async {
    await _api.post(
      '/complaints/$complaintId/messages',
      body: {'message': message},
    );
  }

  Future<List<Delivery>> myDeliveries() async {
    final response = await _api.get('/driver/me/deliveries');
    return _dataList(response).map(Delivery.fromJson).toList();
  }

  /// Toutes les missions du livreur, commandes et colis confondus.
  Future<List<DriverMission>> driverMissions() async {
    final results = await Future.wait<dynamic>([
      myDeliveries(),
      myDriverParcels(),
    ]);
    final deliveries = results[0] as List<Delivery>;
    final parcels = results[1] as List<Parcel>;

    final missions = <DriverMission>[
      ...deliveries.map(DriverMission.fromDelivery),
      ...parcels.map(DriverMission.fromParcel),
    ];
    missions.sort((a, b) => (b.createdAt ?? '').compareTo(a.createdAt ?? ''));
    return missions;
  }

  Future<List<Delivery>> availableOffers() async {
    final response = await _api.get('/driver/me/deliveries/offers');
    return _dataList(response).map(Delivery.fromJson).toList();
  }

  Future<Delivery> acceptOffers(String id) async {
    final response = await _api.post('/driver/me/deliveries/$id/accept');
    return Delivery.fromJson(_dataObject(response) ?? {});
  }

  Future<Delivery> declineOffer(String id, {String? reason}) async {
    final response = await _api.post(
      '/driver/me/deliveries/$id/decline',
      body: {if (reason != null) 'reason': reason},
    );
    return Delivery.fromJson(_dataObject(response) ?? {});
  }

  // ------------------------------------------------------------- Livreurs favoris

  Future<List<FavoriteDriver>> favoriteDrivers() async {
    final response = await _api.get('/me/favorite-drivers');
    return _dataList(response).map(FavoriteDriver.fromJson).toList();
  }

  Future<List<DriverSummary>> favoriteDriverCandidates() async {
    final response = await _api.get('/me/favorite-drivers/candidates');
    return _dataList(response).map(DriverSummary.fromJson).toList();
  }

  Future<FavoriteDriver> addFavoriteDriver(String driverProfileId) async {
    final response = await _api.post(
      '/me/favorite-drivers',
      body: {'driver_profile_id': driverProfileId},
    );
    return FavoriteDriver.fromJson(_dataObject(response) ?? {});
  }

  Future<void> removeFavoriteDriver(String driverProfileId) async {
    await _api.delete('/me/favorite-drivers/$driverProfileId');
  }

  Future<List<FavoriteDriver>> favoriteClients() async {
    final response = await _api.get('/driver/me/favorite-clients');
    return _dataList(response).map(FavoriteDriver.fromJson).toList();
  }

  Future<FavoriteDriver> acceptFavoriteClient(String favoriteId) async {
    final response = await _api.post(
      '/driver/me/favorite-clients/$favoriteId/accept',
    );
    return FavoriteDriver.fromJson(_dataObject(response) ?? {});
  }

  Future<FavoriteDriver> declineFavoriteClient(String favoriteId) async {
    final response = await _api.post(
      '/driver/me/favorite-clients/$favoriteId/decline',
    );
    return FavoriteDriver.fromJson(_dataObject(response) ?? {});
  }

  Future<Delivery> startDeliveryPickup(String id) async {
    final response = await _api.post('/driver/me/deliveries/$id/start-pickup');
    return Delivery.fromJson(_dataObject(response) ?? {});
  }

  Future<Delivery> markPickedUp(String id, {String? vendorPickupCode}) async {
    final response = await _api.post(
      '/driver/me/deliveries/$id/pickup',
      body: {
        if (vendorPickupCode != null && vendorPickupCode.isNotEmpty)
          'pickup_code': vendorPickupCode,
      },
    );
    return Delivery.fromJson(_dataObject(response) ?? {});
  }

  Future<Delivery> markInDelivery(String id) async {
    final response = await _api.post('/driver/me/deliveries/$id/start');
    return Delivery.fromJson(_dataObject(response) ?? {});
  }

  Future<Delivery> markDelivered(String id, {String? proofCode}) async {
    final response = await _api.post(
      '/driver/me/deliveries/$id/deliver',
      body: {
        if (proofCode != null && proofCode.isNotEmpty) 'proof_code': proofCode,
      },
    );
    return Delivery.fromJson(_dataObject(response) ?? {});
  }

  Future<Delivery> reportIncident(
    String id,
    String message, {
    String type = 'other',
  }) async {
    final response = await _api.post(
      '/driver/me/deliveries/$id/incident',
      body: {'message': message, 'type': type},
    );
    return Delivery.fromJson(_dataObject(response) ?? {});
  }

  /// Confirme la remise du colis au livreur remplaçant avec le code client.
  Future<Map<String, dynamic>> confirmHandover(
    String deliveryId,
    String code,
  ) async {
    final response = await _api.post(
      '/driver/me/deliveries/$deliveryId/handover',
      body: {'code': code},
    );
    return _dataObject(response) ?? {};
  }

  Future<Map<String, dynamic>> setAvailability(
    bool available, {
    double? latitude,
    double? longitude,
  }) async {
    final response = await _api.post(
      '/driver/me/availability',
      body: {
        'available': available,
        if (latitude != null) 'latitude': latitude,
        if (longitude != null) 'longitude': longitude,
      },
    );
    return _dataObject(response) ?? {};
  }

  /// Itinéraire routier passant par [points] (2 à 10) ; `moto` par défaut.
  Future<RoutePlan> routePlan(
    List<GeoPoint> points, {
    String profile = 'moto',
  }) async {
    final response = await _api.post(
      '/routes',
      body: {
        'profile': profile,
        'points': [
          for (final point in points)
            {'latitude': point.latitude, 'longitude': point.longitude},
        ],
      },
    );
    return RoutePlan.fromJson(_dataObject(response) ?? {});
  }

  /// Dépose une position livreur avec ses métadonnées GPS.
  ///
  /// La fréquence et la précision sont validées côté serveur ; en mission,
  /// [deliveryId] ou [parcelId] rattache le relevé à la mission active.
  Future<Map<String, dynamic>> updateDriverLocation(
    double latitude,
    double longitude, {
    double? accuracyM,
    double? speedMps,
    double? heading,
    String? source,
    DateTime? recordedAt,
    String? deliveryId,
    String? parcelId,
  }) async {
    final response = await _api.patch(
      '/driver/me/availability/location',
      body: {
        'latitude': latitude,
        'longitude': longitude,
        // Au-delà de 100 m le serveur refuse le relevé : on omet la précision
        // plutôt que d'envoyer une position qui serait rejetée.
        if (accuracyM != null && accuracyM <= 100) 'accuracy_m': accuracyM,
        if (speedMps != null) 'speed_mps': speedMps,
        if (heading != null) 'heading': heading,
        if (source != null && source.isNotEmpty) 'location_source': source,
        if (recordedAt != null)
          'location_recorded_at': recordedAt.toIso8601String(),
        if (deliveryId != null && deliveryId.isNotEmpty)
          'delivery_id': deliveryId,
        if (parcelId != null && parcelId.isNotEmpty) 'parcel_id': parcelId,
      },
    );
    return _dataObject(response) ?? {};
  }

  Future<Map<String, dynamic>> driverStatus() async {
    final response = await _api.get('/driver/me/status');
    return _dataObject(response) ?? {};
  }

  Future<Map<String, dynamic>> vendorStatus() async {
    final response = await _api.get('/vendors/me/status');
    return _dataObject(response) ?? {};
  }

  Future<Map<String, dynamic>> clientStatus() async {
    final response = await _api.get('/client/me/status');
    return _dataObject(response) ?? {};
  }

  /// Pièces actives du client, avec URL signée de consultation.
  Future<List<Map<String, dynamic>>> clientDocuments() async {
    final response = await _api.get('/client/me/documents');
    return _dataList(response);
  }

  /// Télécharge une pièce via son URL signée en conservant l'authentification
  /// Sanctum : les fichiers ne sont jamais exposés publiquement.
  Future<Uint8List> documentBytes(String signedUrl) => _api.getBytes(signedUrl);

  Future<void> vendorOnboarding({
    required String businessName,
    String? legalName,
    String? ifu,
    String? description,
    required String phone,
    String? email,
    String? city,
    String? area,
    String? address,
    String? categoryId,
    VendorType? type,
    GeoReferenceSelection? geo,
    PlaceSelection? place,
  }) async {
    await _api.post(
      '/vendors/me/onboarding',
      body: {
        'business_name': businessName,
        if (legalName != null && legalName.isNotEmpty) 'legal_name': legalName,
        if (ifu != null && ifu.isNotEmpty) 'ifu': ifu,
        if (description != null && description.isNotEmpty)
          'description': description,
        'phone': phone,
        if (email != null && email.isNotEmpty) 'email': email,
        if (city != null && city.isNotEmpty) 'city': city,
        if (area != null && area.isNotEmpty) 'area': area,
        if (address != null && address.isNotEmpty) 'address': address,
        if (categoryId != null && categoryId.isNotEmpty)
          'category_id': categoryId,
        if (type != null) 'type': type.apiValue,
        ...?geo?.toJson(),
        if (place != null) 'place': place.toJson(),
      },
    );
  }

  /// Met à jour les informations de la boutique (`PATCH /vendors/me`) :
  /// utilisé par le parcours d'inscription pour la configuration (étape 3)
  /// et pour les retours en arrière du formulaire légal.
  Future<void> updateVendorProfile({
    String? businessName,
    String? legalName,
    String? ifu,
    String? description,
    String? phone,
    String? email,
    String? city,
    String? area,
    String? address,
    String? categoryId,
    VendorType? type,
    GeoReferenceSelection? geo,
    PlaceSelection? place,
  }) async {
    await _api.patch(
      '/vendors/me',
      body: {
        if (businessName != null && businessName.isNotEmpty)
          'business_name': businessName,
        'legal_name': ?legalName,
        'ifu': ?ifu,
        'description': ?description,
        if (phone != null && phone.isNotEmpty) 'phone': phone,
        'email': ?email,
        'city': ?city,
        'area': ?area,
        'address': ?address,
        if (categoryId != null && categoryId.isNotEmpty)
          'category_id': categoryId,
        if (type != null) 'type': type.apiValue,
        ...?geo?.toJson(),
        if (place != null) 'place': place.toJson(),
      },
    );
  }

  /// Met à jour la boutique du vendeur connecté (`PATCH /vendors/me`) :
  /// informations, description, coordonnées, adresse et/ou horaires.
  ///
  /// Les heures remplacent intégralement la planification existante.
  Future<void> updateVendorShop({
    String? businessName,
    String? description,
    String? phone,
    String? email,
    String? city,
    String? area,
    String? address,
    double? latitude,
    double? longitude,
    String? pickupAddress,
    String? pickupLandmark,
    double? pickupLatitude,
    double? pickupLongitude,
    String? deliveryInstructions,
    List<OpeningHour>? hours,
    GeoReferenceSelection? geo,
    GeoReferenceSelection? pickupGeo,
    PlaceSelection? place,
    PlaceSelection? pickupPlace,
    String? coordinateSource,
    double? precisionM,
    String? pickupCoordinateSource,
    double? pickupPrecisionM,
  }) async {
    await _api.patch(
      '/vendors/me',
      body: {
        if (businessName != null && businessName.trim().isNotEmpty)
          'business_name': businessName.trim(),
        if (description != null)
          'description': description.trim().isEmpty ? null : description.trim(),
        if (phone != null && phone.trim().isNotEmpty) 'phone': phone.trim(),
        if (email != null) 'email': email.trim().isEmpty ? null : email.trim(),
        if (city != null) 'city': city.trim().isEmpty ? null : city.trim(),
        if (area != null) 'area': area.trim().isEmpty ? null : area.trim(),
        if (address != null)
          'address': address.trim().isEmpty ? null : address.trim(),
        'latitude': ?latitude,
        'longitude': ?longitude,
        if (pickupAddress != null) 'pickup_address': pickupAddress.trim(),
        if (pickupLandmark != null)
          'pickup_landmark': pickupLandmark.trim().isEmpty
              ? null
              : pickupLandmark.trim(),
        'pickup_latitude': ?pickupLatitude,
        'pickup_longitude': ?pickupLongitude,
        if (deliveryInstructions != null)
          'delivery_instructions': deliveryInstructions.trim().isEmpty
              ? null
              : deliveryInstructions.trim(),
        if (hours != null) 'hours': hours.map((h) => h.toJson()).toList(),
        ...?geo?.toJson(),
        ...?pickupGeo?.toPickupJson(),
        if (place != null) 'place': place.toJson(),
        if (pickupPlace != null) 'pickup_place': pickupPlace.toJson(),
        if (coordinateSource != null && coordinateSource.isNotEmpty)
          'coordinate_source': coordinateSource,
        if (precisionM != null) 'precision_m': precisionM,
        if (pickupCoordinateSource != null && pickupCoordinateSource.isNotEmpty)
          'pickup_coordinate_source': pickupCoordinateSource,
        if (pickupPrecisionM != null) 'pickup_precision_m': pickupPrecisionM,
      },
    );
  }

  /// Ouvre ou ferme la boutique (interrupteur « Statut de la boutique ») :
  /// `closed_at` horodaté pour fermer, null pour rouvrir. Un motif de fermeture
  /// est requis pour fermer temporairement (J21 §3.2).
  Future<void> setVendorOpen({required bool open, String? reason}) async {
    await _api.patch(
      '/vendors/me',
      body: {
        'closed_at': open ? null : DateTime.now().toUtc().toIso8601String(),
        if (!open && reason != null && reason.trim().isNotEmpty)
          'closed_reason': reason.trim(),
      },
    );
  }

  /// Préférences de la boutique : reversement, notifications, langue (J21 §3.6).
  Future<Map<String, dynamic>> vendorSettings() async {
    final response = await _api.get('/vendors/me/settings');
    return _dataObject(response) ?? {};
  }

  /// Met à jour les préférences de la boutique.
  Future<Map<String, dynamic>> updateVendorSettings({
    bool? autoAccept,
    String? payoutMethod,
    String? payoutDetails,
    bool? notifyNewOrders,
    bool? notifyCancellations,
    bool? notifyPayments,
    String? locale,
  }) async {
    final response = await _api.patch(
      '/vendors/me/settings',
      body: {
        'auto_accept': ?autoAccept,
        'payout_method': ?payoutMethod,
        'payout_details': ?payoutDetails,
        'notify_new_orders': ?notifyNewOrders,
        'notify_cancellations': ?notifyCancellations,
        'notify_payments': ?notifyPayments,
        'locale': ?locale,
      },
    );
    return _dataObject(response) ?? {};
  }

  /// Zones de livraison sélectionnables (référentiel).
  Future<List<Map<String, dynamic>>> deliveryZones() async {
    final response = await _api.get('/delivery/zones');
    return _dataList(response);
  }

  /// Zones desservies par le vendeur connecté.
  Future<List<Map<String, dynamic>>> vendorZones() async {
    final response = await _api.get('/vendors/me/zones');
    return _dataList(response);
  }

  /// Remplace les zones desservies par le vendeur.
  Future<List<Map<String, dynamic>>> syncVendorZones(
    List<String> zoneIds,
  ) async {
    final response = await _api.post(
      '/vendors/me/zones',
      body: {'zone_ids': zoneIds},
    );
    return _dataList(response);
  }

  /// Signale un problème sur une commande (J21 §3.4).
  Future<Map<String, dynamic>> vendorReportIncident(
    String orderId, {
    required String subject,
    required String description,
    String type = 'other',
  }) async {
    final response = await _api.post(
      '/vendors/me/orders/$orderId/incident',
      body: {'subject': subject, 'description': description, 'type': type},
    );
    return _dataObject(response) ?? {};
  }

  Future<void> driverOnboarding({
    required String vehicle,
    String? city,
    String? area,
    GeoReferenceSelection? geo,
    PlaceSelection? place,
  }) async {
    await _api.post(
      '/driver/me/onboarding',
      body: {
        'vehicle': vehicle,
        if (city != null && city.isNotEmpty) 'city': city,
        if (area != null && area.isNotEmpty) 'area': area,
        ...?geo?.toJson(),
        if (place != null) 'place': place.toJson(),
      },
    );
  }

  Future<void> clientOnboarding({
    String? fullName,
    String? phone,
    String? address,
    String? city,
    String? area,
    GeoReferenceSelection? geo,
    PlaceSelection? place,
  }) async {
    await _api.post(
      '/client/me/onboarding',
      body: {
        if (fullName != null && fullName.isNotEmpty) 'full_name': fullName,
        if (phone != null && phone.isNotEmpty) 'phone': phone,
        if (address != null && address.isNotEmpty) 'address': address,
        if (city != null && city.isNotEmpty) 'city': city,
        if (area != null && area.isNotEmpty) 'area': area,
        ...?geo?.toJson(),
        if (place != null) 'place': place.toJson(),
      },
    );
  }

  Future<void> registerDevice({
    required String fcmToken,
    required String platform,
  }) async {
    await _api.post(
      '/me/devices',
      body: {'fcm_token': fcmToken, 'platform': platform},
    );
  }

  Future<void> unregisterDevice({required String fcmToken}) async {
    await _api.delete('/me/devices', body: {'fcm_token': fcmToken});
  }

  /// Référentiel public des langues (`GET /languages`).
  Future<List<AppLanguage>> supportedLanguages() async {
    final response = await _api.get('/languages');
    return _dataList(response).map(AppLanguage.fromJson).toList();
  }

  Future<User> me() async {
    final response = await _api.get('/me');
    return User.fromJson(_dataObject(response) ?? {});
  }

  /// Met à jour le compte et, via `role_context`, le profil du rôle actif.
  /// Le lieu structuré est normalisé côté backend avant persistance.
  Future<void> updateMe({
    String? name,
    String? phone,
    String? email,
    String? locale,
    String? roleContext,
    String? adresseTexte,
    PlaceSelection? place,
  }) async {
    await _api.patch(
      '/me',
      body: {
        if (name != null && name.isNotEmpty) 'name': name,
        if (phone != null && phone.isNotEmpty) 'phone': phone.trim(),
        if (email != null) 'email': email,
        'locale': ?locale,
        if (roleContext != null && roleContext.isNotEmpty)
          'role_context': roleContext,
        if (adresseTexte != null) 'adresse_texte': adresseTexte,
        if (place != null) 'place': place.toJson(),
      },
    );
  }

  Future<Map<String, dynamic>> meStats() async {
    final response = await _api.get('/me/stats');
    return _dataObject(response) ?? {};
  }

  Future<User> uploadAvatar(List<int> bytes, {String? fileName}) async {
    final response = await _api.multipart(
      '/me/avatar',
      fields: const {},
      files: {'avatar': bytes},
      fileNames: {'avatar': fileName ?? 'avatar.jpg'},
    );
    return User.fromJson(_dataObject(response) ?? {});
  }

  Future<void> changePassword({
    required String currentPassword,
    required String newPassword,
  }) async {
    await _api.post(
      '/me/password',
      body: {
        'current_password': currentPassword,
        'password': newPassword,
        'password_confirmation': newPassword,
      },
    );
  }

  Future<List<Map<String, dynamic>>> myNotifications() async {
    final response = await _api.get('/me/notifications');
    return _dataList(response);
  }

  Future<void> markNotificationRead(String id) async {
    await _api.post('/me/notifications/$id/read');
  }

  Future<void> markAllNotificationsRead() async {
    await _api.post('/me/notifications/read-all');
  }

  Future<List<Map<String, dynamic>>> myFavorites() async {
    final response = await _api.get('/me/favorites');
    return _dataList(response);
  }

  Future<void> addFavorite(String productId) async {
    await _api.post('/me/favorites', body: {'product_id': productId});
  }

  Future<void> removeFavorite(String productId) async {
    await _api.delete('/me/favorites/$productId');
  }

  /// Dépose (ou met à jour) l'avis direct du client sur un produit et renvoie
  /// la note moyenne et le nombre d'avis recalculés.
  Future<ProductReviewResult> submitProductReview(
    String productId, {
    required int rating,
    String? comment,
  }) async {
    final response = await _api.post(
      '/products/$productId/review',
      body: {
        'rating': rating,
        if (comment != null && comment.isNotEmpty) 'comment': comment,
      },
    );
    final data = _dataObject(response) ?? const <String, dynamic>{};
    return ProductReviewResult(
      rating: (data['product_rating'] as num?)?.toDouble(),
      reviewsCount: (data['product_reviews_count'] as num?)?.toInt() ?? 0,
    );
  }

  Future<List<Map<String, dynamic>>> myPaymentMethods() async {
    final response = await _api.get('/me/payment-methods');
    return _dataList(response);
  }

  Future<Map<String, dynamic>> addPaymentMethod({
    required String type,
    required String provider,
    required String label,
    String? last4,
    bool isDefault = false,
  }) async {
    final response = await _api.post(
      '/me/payment-methods',
      body: {
        'type': type,
        'provider': provider,
        'label': label,
        if (last4 != null && last4.isNotEmpty) 'last4': last4,
        if (isDefault) 'is_default': true,
      },
    );
    return _dataObject(response) ?? {};
  }

  Future<Map<String, dynamic>> setDefaultPaymentMethod(String id) async {
    final response = await _api.patch(
      '/me/payment-methods/$id',
      body: {'is_default': true},
    );
    return _dataObject(response) ?? {};
  }

  Future<void> deletePaymentMethod(String id) async {
    await _api.delete('/me/payment-methods/$id');
  }

  Future<List<Map<String, dynamic>>> myCoupons() async {
    final response = await _api.get('/me/coupons');
    return _dataList(response);
  }

  Future<List<Map<String, dynamic>>> myDevices() async {
    final response = await _api.get('/me/devices');
    return _dataList(response);
  }

  // ------------------------------------------------------------------
  // Vendeur : produits
  // ------------------------------------------------------------------

  Future<List<Product>> vendorProducts() async {
    final response = await _api.get('/vendors/me/products');
    return _dataList(response).map(Product.fromJson).toList();
  }

  Future<Product> createProduct({
    required String name,
    required int price,
    required String categoryId,
    String? description,
    String? unit,
    int? stockQty,
    bool isAvailable = true,
  }) async {
    final response = await _api.post(
      '/vendors/me/products',
      body: {
        'name': name,
        'price': price,
        'category_id': categoryId,
        if (description != null && description.isNotEmpty)
          'description': description,
        if (unit != null && unit.isNotEmpty) 'unit': unit,
        if (stockQty != null) 'stock_qty': stockQty,
        'is_available': isAvailable,
      },
    );
    return Product.fromJson(_dataObject(response) ?? {});
  }

  Future<Product> updateProduct(
    String productId, {
    String? name,
    int? price,
    String? categoryId,
    String? description,
    String? unit,
    int? stockQty,
    bool? isAvailable,
    bool? isActive,
  }) async {
    final response = await _api.patch(
      '/vendors/me/products/$productId',
      body: {
        if (name != null) 'name': name,
        if (price != null) 'price': price,
        if (categoryId != null) 'category_id': categoryId,
        if (description != null) 'description': description,
        if (unit != null) 'unit': unit,
        if (stockQty != null) 'stock_qty': stockQty,
        if (isAvailable != null) 'is_available': isAvailable,
        if (isActive != null) 'is_active': isActive,
      },
    );
    return Product.fromJson(_dataObject(response) ?? {});
  }

  Future<void> deleteProduct(String productId) async {
    await _api.delete('/vendors/me/products/$productId');
  }

  // ------------------------------------------------------------------
  // Vendeur : promotions
  // ------------------------------------------------------------------

  Future<List<ProductPromotion>> vendorPromotions() async {
    final response = await _api.get('/vendors/me/promotions');
    return _dataList(response).map(ProductPromotion.fromJson).toList();
  }

  Future<ProductPromotion> createPromotion({
    required String productId,
    required int promoPrice,
    required DateTime startsAt,
    required DateTime endsAt,
    String? title,
    bool isActive = true,
  }) async {
    final response = await _api.post(
      '/vendors/me/promotions/products/$productId',
      body: {
        'promo_price': promoPrice,
        'starts_at': startsAt.toIso8601String(),
        'ends_at': endsAt.toIso8601String(),
        if (title != null && title.trim().isNotEmpty) 'title': title.trim(),
        'is_active': isActive,
      },
    );
    return ProductPromotion.fromJson(_dataObject(response) ?? {});
  }

  Future<ProductPromotionBatch> createPromotionsFromPercent({
    required int discountPercent,
    List<String>? productIds,
    bool allProducts = false,
    required DateTime startsAt,
    required DateTime endsAt,
    String? title,
    bool isActive = true,
  }) async {
    final response = await _api.post(
      '/vendors/me/promotions/bulk',
      body: {
        'discount_percent': discountPercent,
        if (allProducts) 'all_products': true,
        if (!allProducts && productIds != null && productIds.isNotEmpty)
          'product_ids': productIds,
        'starts_at': startsAt.toIso8601String(),
        'ends_at': endsAt.toIso8601String(),
        if (title != null && title.trim().isNotEmpty) 'title': title.trim(),
        'is_active': isActive,
      },
    );
    return ProductPromotionBatch.fromJson(_dataObject(response) ?? {});
  }

  Future<ProductPromotion> updatePromotion(
    String promotionId, {
    int? promoPrice,
    int? discountPercent,
    DateTime? startsAt,
    DateTime? endsAt,
    String? title,
    bool? isActive,
  }) async {
    final response = await _api.patch(
      '/vendors/me/promotions/$promotionId',
      body: {
        if (discountPercent != null) 'discount_percent': discountPercent,
        if (promoPrice != null && discountPercent == null)
          'promo_price': promoPrice,
        if (startsAt != null) 'starts_at': startsAt.toIso8601String(),
        if (endsAt != null) 'ends_at': endsAt.toIso8601String(),
        if (title != null) 'title': title.trim().isEmpty ? null : title.trim(),
        if (isActive != null) 'is_active': isActive,
      },
    );
    return ProductPromotion.fromJson(_dataObject(response) ?? {});
  }

  Future<ProductPromotion> togglePromotion(String promotionId) async {
    final response = await _api.post(
      '/vendors/me/promotions/$promotionId/toggle',
    );
    return ProductPromotion.fromJson(_dataObject(response) ?? {});
  }

  Future<void> deletePromotion(String promotionId) async {
    await _api.delete('/vendors/me/promotions/$promotionId');
  }

  // ------------------------------------------------------------------
  // Vendeur : commandes
  // ------------------------------------------------------------------

  Future<List<Order>> vendorOrders({int perPage = 25}) async {
    final response = await _api.get(
      '/vendors/me/orders',
      query: {'per_page': perPage.toString()},
    );
    return _dataList(response).map(Order.fromJson).toList();
  }

  /// Détail d'une commande du vendeur connecté
  /// (`GET /vendors/me/orders/{order}`). À utiliser à la place de [order] :
  /// la route client `/orders/{order}` est réservée à la permission
  /// `client.orders.manage`, absente du rôle vendeur (403).
  Future<Order> vendorOrder(String orderId) async {
    final response = await _api.get('/vendors/me/orders/$orderId');
    return Order.fromJson(_dataObject(response) ?? {});
  }

  Future<Order> vendorAccept(String orderId) async {
    final response = await _api.post('/vendors/me/orders/$orderId/accept');
    return Order.fromJson(_dataObject(response) ?? {});
  }

  Future<Order> vendorRefuse(String orderId, {required String reason}) async {
    final response = await _api.post(
      '/vendors/me/orders/$orderId/refuse',
      body: {'reason': reason},
    );
    return Order.fromJson(_dataObject(response) ?? {});
  }

  Future<Order> vendorPreparing(String orderId) async {
    final response = await _api.post('/vendors/me/orders/$orderId/preparing');
    return Order.fromJson(_dataObject(response) ?? {});
  }

  Future<Order> vendorReady(String orderId, {String? favoriteDriverId}) async {
    final response = await _api.post(
      '/vendors/me/orders/$orderId/ready',
      body: {'favorite_driver_id': ?favoriteDriverId},
    );
    return Order.fromJson(_dataObject(response) ?? {});
  }

  Future<Order> vendorCancel(String orderId, {required String reason}) async {
    final response = await _api.post(
      '/vendors/me/orders/$orderId/cancel',
      body: {'reason': reason},
    );
    return Order.fromJson(_dataObject(response) ?? {});
  }

  // ------------------------------------------------------------------
  // Vendeur : dossier, avis, historique & revenus (J21)
  // ------------------------------------------------------------------

  /// Dossier du vendeur (J21 §4) : métadonnées des documents soumis.
  Future<List<Map<String, dynamic>>> vendorDocuments() async {
    final response = await _api.get('/vendors/me/documents');
    return _dataList(response);
  }

  /// Historique des activités du vendeur (J21 §10).
  Future<List<Map<String, dynamic>>> vendorActivity({int limit = 100}) async {
    final response = await _api.get(
      '/vendors/me/activity',
      query: {'limit': '$limit'},
    );
    return _dataList(response);
  }

  /// Avis clients du vendeur (J21 §9) : `{summary, reviews}`.
  Future<Map<String, dynamic>> vendorReviews({int perPage = 15}) async {
    final response = await _api.get(
      '/vendors/me/reviews',
      query: {'per_page': '$perPage'},
    );
    return _dataObject(response) ?? {};
  }

  /// Réponse du vendeur à un avis client (J21 §9).
  Future<Map<String, dynamic>> replyToReview(
    String reviewId,
    String reply,
  ) async {
    final response = await _api.post(
      '/vendors/me/reviews/$reviewId/reply',
      body: {'reply': reply},
    );
    return _dataObject(response) ?? {};
  }

  /// Tableau de bord statistique du vendeur (`7d`, `30d`, `90d`, `12m`).
  Future<Map<String, dynamic>> vendorStats({String period = '30d'}) async {
    final response = await _api.get(
      '/vendors/me/stats',
      query: {'period': period},
    );
    return _dataObject(response) ?? {};
  }

  /// Tableau de bord statistique du livreur (`7d`, `30d`, `90d`, `12m`).
  Future<Map<String, dynamic>> driverStats({String period = '30d'}) async {
    final response = await _api.get(
      '/driver/me/stats',
      query: {'period': period},
    );
    return _dataObject(response) ?? {};
  }

  /// Gains du livreur : aujourd'hui, cette semaine, ce mois + séries.
  Future<Map<String, dynamic>> driverEarnings() async {
    final response = await _api.get('/driver/me/earnings');
    return _dataObject(response) ?? {};
  }

  /// Revenus, commissions et reversements du vendeur (J21 §8).
  Future<Map<String, dynamic>> vendorRevenues({
    String? from,
    String? to,
  }) async {
    final response = await _api.get(
      '/vendors/me/revenues',
      query: {if (from != null) 'from': from, if (to != null) 'to': to},
    );
    return _dataObject(response) ?? {};
  }

  // ------------------------------------------------------------------
  // Wallets & retraits (cahier de conception v1.0)
  // ------------------------------------------------------------------

  /// Wallet du vendeur : solde en attente / disponible + dernières écritures.
  Future<Map<String, dynamic>> vendorWallet() async {
    final response = await _api.get('/vendors/me/wallet');
    return _dataObject(response) ?? {};
  }

  /// Historique des retraits du vendeur.
  Future<List<Map<String, dynamic>>> vendorPayouts() async {
    final response = await _api.get('/vendors/me/wallet/payouts');
    return _dataList(response);
  }

  /// Demande un retrait vendeur vers son Mobile Money (réseau + numéro).
  Future<Map<String, dynamic>> requestVendorPayout(
    int amount, {
    String? method,
    String? destination,
  }) async {
    final response = await _api.post(
      '/vendors/me/wallet/payouts',
      body: {'amount': amount, 'method': ?method, 'destination': ?destination},
    );
    return _dataObject(response) ?? {};
  }

  /// Wallet du livreur : solde en attente / disponible + dernières écritures.
  Future<Map<String, dynamic>> driverWallet() async {
    final response = await _api.get('/driver/me/wallet');
    return _dataObject(response) ?? {};
  }

  /// Historique des retraits du livreur.
  Future<List<Map<String, dynamic>>> driverPayouts() async {
    final response = await _api.get('/driver/me/wallet/payouts');
    return _dataList(response);
  }

  /// Demande un retrait livreur vers son Mobile Money (réseau + numéro).
  Future<Map<String, dynamic>> requestDriverPayout(
    int amount, {
    String? method,
    String? destination,
  }) async {
    final response = await _api.post(
      '/driver/me/wallet/payouts',
      body: {'amount': amount, 'method': ?method, 'destination': ?destination},
    );
    return _dataObject(response) ?? {};
  }

  Future<List<String>> categoriesForProductForm() async {
    final cats = await categories();
    return cats.map((c) => c.id).toList();
  }

  // ------------------------------------------------------------------
  // Service colis — client (cahier v1.0, phase 3)
  // ------------------------------------------------------------------

  /// Devis d'un colis A → B (distance + répartition de l'encours).
  Future<Map<String, dynamic>> parcelQuote({
    required Map<String, dynamic> pickup,
    required Map<String, dynamic> dropoff,
  }) async {
    final response = await _api.post(
      '/parcels/quote',
      body: {'pickup': pickup, 'dropoff': dropoff},
    );
    return _dataObject(response) ?? {};
  }

  Future<Map<String, dynamic>> parcelApproachQuote({
    required String driverProfileId,
    required double latitude,
    required double longitude,
  }) async {
    final response = await _api.post(
      '/parcels/approach-quote',
      body: {
        'driver_profile_id': driverProfileId,
        'latitude': latitude,
        'longitude': longitude,
      },
    );
    return _dataObject(response) ?? {};
  }

  /// Crée un colis (en attente de paiement en ligne, ou payable en espèces).
  Future<Parcel> createParcel({
    required Map<String, dynamic> pickup,
    required Map<String, dynamic> dropoff,
    String? description,
    String? favoriteDriverId,
    String paymentMethod = 'online',
  }) async {
    final response = await _api.post(
      '/parcels',
      body: {
        'pickup': pickup,
        'dropoff': dropoff,
        if (description != null && description.trim().isNotEmpty)
          'description': description.trim(),
        'favorite_driver_id': ?favoriteDriverId,
        'payment_method': paymentMethod,
      },
    );
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  /// Colis envoyés par le client connecté.
  Future<List<Parcel>> myParcels({int perPage = 25}) async {
    final response = await _api.get(
      '/parcels',
      query: {'per_page': perPage.toString()},
    );
    return _dataList(response).map(Parcel.fromJson).toList();
  }

  /// Détail d'un colis (client ou livreur assigné).
  Future<Parcel> parcel(String id) async {
    final response = await _api.get('/parcels/$id');
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  /// Annule un colis en attente de paiement (client).
  Future<Parcel> cancelParcel(String id, {required String reason}) async {
    final response = await _api.post(
      '/parcels/$id/cancel',
      body: {'reason': reason},
    );
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  /// Prépare le paiement FedaPay d'un colis et renvoie l'URL de checkout.
  Future<Map<String, dynamic>> createParcelPayment(String parcelId) async {
    final response = await _api.post(
      '/payments/create',
      body: {'parcel_id': parcelId},
    );
    return _dataObject(response) ?? {};
  }

  /// Livreurs proches du point de ramassage d'un colis.
  Future<DriverSelectionPage> parcelNearbyDrivers(
    String parcelId, {
    double? radiusKm,
  }) async {
    final response = await _api.get(
      '/parcels/$parcelId/nearby-drivers',
      query: {if (radiusKm != null) 'radius_km': radiusKm.toString()},
    );
    return DriverSelectionPage.fromJson(_dataObject(response) ?? {});
  }

  /// Demande explicitement un livreur proche pour un colis payé.
  Future<DriverRequestInfo> requestParcelDriver(
    String parcelId,
    String driverProfileId,
  ) async {
    final response = await _api.post(
      '/parcels/$parcelId/driver-request',
      body: {'driver_profile_id': driverProfileId},
    );
    return DriverRequestInfo.fromJson(_dataObject(response) ?? {});
  }

  /// Laisse la plateforme solliciter le livreur disponible le plus proche.
  Future<DriverRequestInfo> autoAssignParcelDriver(String parcelId) async {
    final response = await _api.post('/parcels/$parcelId/driver-request/auto');
    return DriverRequestInfo.fromJson(_dataObject(response) ?? {});
  }

  Future<void> cancelParcelDriverRequest(String parcelId) async {
    await _api.delete('/parcels/$parcelId/driver-request');
  }

  // ------------------------------------------------------------------
  // Service colis — livreur (cahier v1.0, phase 3)
  // ------------------------------------------------------------------

  /// Offres de colis disponibles sur la zone.
  Future<List<Parcel>> driverParcelOffers() async {
    final response = await _api.get('/driver/me/parcels/offers');
    return _dataList(response).map(Parcel.fromJson).toList();
  }

  /// Colis assignés au livreur connecté (en cours ou terminés).
  Future<List<Parcel>> myDriverParcels() async {
    final response = await _api.get('/driver/me/parcels');
    return _dataList(response).map(Parcel.fromJson).toList();
  }

  Future<Parcel> acceptParcelDelivery(String id) async {
    final response = await _api.post('/driver/me/parcels/$id/accept');
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  Future<Parcel> declineParcelOffer(String id, {String? reason}) async {
    final response = await _api.post(
      '/driver/me/parcels/$id/decline',
      body: {if (reason != null) 'reason': reason},
    );
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  Future<Parcel> startParcelPickup(String id) async {
    final response = await _api.post('/driver/me/parcels/$id/start-pickup');
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  Future<Parcel> pickupParcelDelivery(String id) async {
    final response = await _api.post('/driver/me/parcels/$id/pickup');
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  Future<Parcel> startParcelDelivery(String id) async {
    final response = await _api.post('/driver/me/parcels/$id/start');
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  Future<Parcel> deliverParcelDelivery(String id, {String? proofCode}) async {
    final response = await _api.post(
      '/driver/me/parcels/$id/deliver',
      body: {
        if (proofCode != null && proofCode.isNotEmpty) 'proof_code': proofCode,
      },
    );
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  Future<Parcel> reportParcelIncident(
    String id, {
    required String message,
    String type = 'other',
  }) async {
    final response = await _api.post(
      '/driver/me/parcels/$id/incident',
      body: {'message': message, 'type': type},
    );
    return Parcel.fromJson(_dataObject(response) ?? {});
  }

  Future<void> confirmParcelHandover(String id, String code) async {
    await _api.post('/driver/me/parcels/$id/handover', body: {'code': code});
  }

  Future<List<NearbyDriver>> parcelReplacementDrivers(
    String parcelId, {
    required double latitude,
    required double longitude,
    double? radiusKm,
  }) async {
    final response = await _api.post(
      '/parcels/$parcelId/replacement-drivers',
      body: {
        'latitude': latitude,
        'longitude': longitude,
        if (radiusKm != null) 'radius_km': radiusKm,
      },
    );
    return _driversFromPayload(response);
  }

  Future<Map<String, dynamic>> reassignParcel(
    String parcelId, {
    required String driverProfileId,
    required String reason,
    double? latitude,
    double? longitude,
  }) async {
    final response = await _api.post(
      '/parcels/$parcelId/reassign',
      body: {
        'driver_profile_id': driverProfileId,
        'reason': reason,
        if (latitude != null) 'latitude': latitude,
        if (longitude != null) 'longitude': longitude,
      },
    );
    return _dataObject(response) ?? {};
  }

  // ------------------------------------------------------------------
  // Flottant cash du livreur (cahier v1.0)
  // ------------------------------------------------------------------

  /// Solde du flottant prépayé + historique des opérations.
  Future<Map<String, dynamic>> driverFloat() async {
    final response = await _api.get('/driver/me/float');
    return _dataObject(response) ?? {};
  }

  /// Recharge le flottant. Renvoie la charge utile FedaPay (`checkout_url`)
  /// ou un crédit direct (`status: credited`) en développement.
  Future<Map<String, dynamic>> topUpFloat(int amount) async {
    final response = await _api.post(
      '/driver/me/float/topup',
      body: {'amount': amount},
    );
    return _dataObject(response) ?? {};
  }

  // ------------------------------------------------------------------
  // Avis client (cahier v1.0, J29 §9)
  // ------------------------------------------------------------------

  /// Note le vendeur et le livreur après livraison.
  Future<void> reviewOrder(
    String orderId, {
    required int rating,
    int? driverRating,
    String? comment,
  }) async {
    await _api.post(
      '/orders/$orderId/review',
      body: {
        'rating': rating,
        if (driverRating != null) 'driver_rating': driverRating,
        if (comment != null && comment.trim().isNotEmpty)
          'comment': comment.trim(),
      },
    );
  }

  // ------------------------------------------------------------------
  // Upload médias
  // ------------------------------------------------------------------

  Future<void> uploadVendorDocument(
    String type,
    List<int> bytes, {
    String? fileName,
  }) async {
    await _api.multipart(
      '/vendors/me/documents',
      fields: {'type': type},
      files: {'document': bytes},
      fileNames: {'document': fileName ?? 'document.${_imageExtension(bytes)}'},
    );
  }

  Future<void> uploadDriverDocument(
    String type,
    List<int> bytes, {
    String? fileName,
  }) async {
    await _api.multipart(
      '/driver/me/documents',
      fields: {'type': type},
      files: {'document': bytes},
      fileNames: {'document': fileName ?? 'document.${_imageExtension(bytes)}'},
    );
  }

  Future<void> uploadClientDocument(
    String type,
    List<int> bytes, {
    String? fileName,
  }) async {
    await _api.multipart(
      '/client/me/documents',
      fields: {'type': type},
      files: {'document': bytes},
      fileNames: {'document': fileName ?? 'document.${_imageExtension(bytes)}'},
    );
  }

  /// Ajoute une image à un produit (première image = image principale).
  Future<ProductImage> uploadProductImage(
    String productId,
    List<int> bytes, {
    String? fileName,
    bool isMain = false,
  }) async {
    final response = await _api.multipart(
      '/vendors/me/products/$productId/images',
      fields: {if (isMain) 'is_main': '1'},
      files: {'image': bytes},
      fileNames: {'image': fileName ?? 'image.jpg'},
    );
    return ProductImage.fromJson(_dataObject(response) ?? const {});
  }

  /// Supprime une image précise d'un produit.
  Future<void> removeProductImage(String productId, String imageId) async {
    await _api.delete('/vendors/me/products/$productId/images/$imageId');
  }

  /// Ajoute (ou remplace) la petite vidéo d'un produit.
  Future<String?> uploadProductVideo(
    String productId,
    List<int> bytes, {
    String? fileName,
  }) async {
    final response = await _api.multipart(
      '/vendors/me/products/$productId/video',
      fields: const {},
      files: {'video': bytes},
      fileNames: {'video': fileName ?? 'video.mp4'},
    );
    final data = _dataObject(response);
    return data?['video_url'] is String ? data!['video_url'] as String : null;
  }

  /// Supprime la vidéo d'un produit.
  Future<void> removeProductVideo(String productId) async {
    await _api.delete('/vendors/me/products/$productId/video');
  }

  /// Met à jour le logo / la couverture de la boutique du vendeur.
  Future<void> updateVendorMedia({List<int>? logo, List<int>? cover}) async {
    final files = <String, List<int>>{};
    final names = <String, String>{};
    if (logo != null) {
      files['logo'] = logo;
      names['logo'] = 'logo.${_imageExtension(logo)}';
    }
    if (cover != null) {
      files['cover'] = cover;
      names['cover'] = 'cover.${_imageExtension(cover)}';
    }
    if (files.isEmpty) {
      return;
    }
    await _api.multipart(
      '/vendors/me',
      fields: const {},
      files: files,
      fileNames: names,
      method: 'PATCH',
    );
  }
}

/// Détecte l'extension d'une image à partir de ses octets (magic bytes).
String _imageExtension(List<int> bytes) {
  if (bytes.length >= 8 &&
      bytes[0] == 0x89 &&
      bytes[1] == 0x50 &&
      bytes[2] == 0x4E &&
      bytes[3] == 0x47) {
    return 'png';
  }
  if (bytes.length >= 4 &&
      bytes[0] == 0x52 &&
      bytes[1] == 0x49 &&
      bytes[2] == 0x46 &&
      bytes[3] == 0x46) {
    return 'webp';
  }
  if (bytes.length >= 3 && bytes[0] == 0xFF && bytes[1] == 0xD8) {
    return 'jpg';
  }
  return 'jpg';
}

class HomeVendor {
  const HomeVendor({
    required this.id,
    required this.businessName,
    this.description,
    this.logoUrl,
    this.coverUrl,
    this.city,
    this.isOpen,
    this.category,
    this.rating,
    this.reviewsCount = 0,
    this.prepMinutes,
  });

  final String id;
  final String businessName;
  final String? description;
  final String? logoUrl;
  final String? coverUrl;
  final String? city;
  final bool? isOpen;

  /// Catégorie du dernier produit publié (sous-titre « Plats locaux • Cotonou »).
  final String? category;

  /// Note moyenne calculée depuis les avis des commandes (null si aucun avis).
  final double? rating;
  final int reviewsCount;

  /// Temps de préparation annoncé par la boutique (minutes).
  final int? prepMinutes;

  /// Fourchette d'estimation affichée, ex. « 30-45 min ».
  String? get etaLabel {
    if (prepMinutes == null) {
      return null;
    }
    return '$prepMinutes-${prepMinutes! + 15} min';
  }

  factory HomeVendor.fromJson(Map<String, dynamic> json) => HomeVendor(
    id: _s(json['id']),
    businessName: _s(json['business_name']),
    description: json['description'] is String
        ? json['description'] as String
        : null,
    logoUrl: json['logo_url'] is String ? json['logo_url'] as String : null,
    coverUrl: json['cover_url'] is String ? json['cover_url'] as String : null,
    city: json['city'] is String ? json['city'] as String : null,
    isOpen: json['is_open'] is bool ? json['is_open'] as bool : null,
    category: json['category'] is String ? json['category'] as String : null,
    rating: json['rating'] is num ? (json['rating'] as num).toDouble() : null,
    reviewsCount: json['reviews_count'] is int
        ? json['reviews_count'] as int
        : 0,
    prepMinutes: json['prep_minutes'] is int
        ? json['prep_minutes'] as int
        : null,
  );
}

class HomeData {
  const HomeData({
    this.categories = const [],
    this.featuredProducts = const [],
    this.promotions = const [],
    this.vendors = const [],
  });

  final List<Category> categories;
  final List<Product> featuredProducts;
  final List<ProductPromotion> promotions;
  final List<HomeVendor> vendors;

  factory HomeData.fromJson(Map<String, dynamic> json) {
    // L'API enveloppe le payload dans `{"data": {...}}` : on déballe si présent.
    final root = json['data'] is Map<String, dynamic>
        ? json['data'] as Map<String, dynamic>
        : json;
    final rawCategories = root['categories'];
    final rawProducts = root['featured_products'];
    final rawPromotions = root['promotions'];
    final rawVendors = root['vendors'];

    return HomeData(
      categories: rawCategories is List
          ? rawCategories
                .whereType<Map<String, dynamic>>()
                .map(Category.fromJson)
                .toList()
          : [],
      featuredProducts: rawProducts is List
          ? rawProducts
                .whereType<Map<String, dynamic>>()
                .map(Product.fromJson)
                .toList()
          : [],
      promotions: rawPromotions is List
          ? rawPromotions
                .whereType<Map<String, dynamic>>()
                .map(ProductPromotion.fromJson)
                .toList()
          : [],
      vendors: rawVendors is List
          ? rawVendors
                .whereType<Map<String, dynamic>>()
                .map(HomeVendor.fromJson)
                .toList()
          : [],
    );
  }
}

class ShopDetail {
  const ShopDetail({
    required this.vendor,
    this.products = const [],
    this.hours = const [],
  });

  final Vendor vendor;
  final List<Product> products;
  final List<OpeningHour> hours;

  factory ShopDetail.fromJson(Map<String, dynamic> json) {
    final rawProducts = json['products'];
    final rawHours = json['hours'];
    final rawVendor = Map<String, dynamic>.of(json)
      ..remove('products')
      ..remove('hours');

    return ShopDetail(
      vendor: Vendor.fromJson(rawVendor),
      products: rawProducts is List
          ? rawProducts
                .whereType<Map<String, dynamic>>()
                .map(Product.fromJson)
                .toList()
          : [],
      hours: rawHours is List
          ? rawHours
                .whereType<Map<String, dynamic>>()
                .map(OpeningHour.fromJson)
                .toList()
          : [],
    );
  }
}

class OpeningHour {
  const OpeningHour({
    required this.dayOfWeek,
    this.opensAt,
    this.closesAt,
    this.isClosed = false,
  });

  final int dayOfWeek;
  final String? opensAt;
  final String? closesAt;
  final bool isClosed;

  factory OpeningHour.fromJson(Map<String, dynamic> json) => OpeningHour(
    dayOfWeek: _i(json['day_of_week']),
    opensAt: json['opens_at'] is String ? json['opens_at'] as String : null,
    closesAt: json['closes_at'] is String ? json['closes_at'] as String : null,
    isClosed: json['is_closed'] == true,
  );

  Map<String, dynamic> toJson() => {
    'day_of_week': dayOfWeek,
    'opens_at': opensAt,
    'closes_at': closesAt,
    'is_closed': isClosed,
  };
}

int _i(dynamic value, [int fallback = 0]) {
  if (value is int) {
    return value;
  }
  if (value is num) {
    return value.toInt();
  }
  if (value is String) {
    return int.tryParse(value) ?? fallback;
  }
  return fallback;
}

String _s(dynamic value, [String fallback = '']) =>
    value is String ? value : fallback;

/// Résultat d'un avis produit : note moyenne et nombre d'avis recalculés.
class ProductReviewResult {
  const ProductReviewResult({
    this.rating,
    this.reviewsCount = 0,
    this.likesCount,
  });

  final double? rating;
  final int reviewsCount;
  final int? likesCount;

  ProductReviewResult copyWith({
    double? rating,
    int? reviewsCount,
    int? likesCount,
  }) {
    return ProductReviewResult(
      rating: rating ?? this.rating,
      reviewsCount: reviewsCount ?? this.reviewsCount,
      likesCount: likesCount ?? this.likesCount,
    );
  }
}
