import 'package:flutter/material.dart';

import '../../../core/data/marketplace_api.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_colors.dart';
import '../../../core/utils/formatters.dart';
import '../../../shared/models/address.dart';
import '../../../shared/models/checkout.dart';
import '../../../shared/models/driver_selection.dart';
import '../../../shared/models/order.dart';
import '../../../shared/widgets/app_button.dart';
import '../../../shared/widgets/amount_widgets.dart';
import '../../../shared/widgets/beninfood_header.dart';
import '../../../shared/widgets/fedapay_checkout_screen.dart';
import '../../../shared/widgets/feedback_widgets.dart';
import '../../../shared/widgets/state_widgets.dart';
import '../account/addresses_screen.dart';
import '../drivers/driver_selection_screen.dart';
import '../orders/order_tracking_screen.dart';
import '../../../core/i18n/app_localizations.dart';

/// Checkout client (J151) : adresse → récapitulatif serveur → commande → paiement.
class CheckoutScreen extends StatefulWidget {
  const CheckoutScreen({super.key, required this.marketplace});

  final MarketplaceApi marketplace;

  @override
  State<CheckoutScreen> createState() => _CheckoutScreenState();
}

class _CheckoutScreenState extends State<CheckoutScreen> {
  List<Address> _addresses = [];
  Address? _selectedAddress;
  bool _loadingAddresses = true;
  String? _addressesError;

  OrderSummary? _summary;

  /// Charge brute de `/orders/summary` : le modèle partagé n'expose pas encore
  /// les champs récents (méthode de distance, précision, lieux structurés).
  Map<String, dynamic>? _summaryPayload;

  /// Identifiant de l'adresse (ou `pickup`) ayant servi au dernier devis.
  String? _summaryAddressKey;

  /// Incrémenté à chaque demande : une réponse tardive ne doit jamais
  /// s'appliquer après un changement d'adresse.
  int _summaryGeneration = 0;

  bool _summaryLoading = false;
  String? _summaryError;

  /// Code serveur du dernier échec de devis, pour afficher l'action adaptée
  /// (repère client manquant, boutique sans point de retrait, distance, etc.).
  String? _summaryErrorCode;

  Order? _order;
  bool _creating = false;

  /// Mode de règlement choisi au checkout : `online` (Mobile Money) ou `cash`
  /// (espèces remises au livreur — cahier de conception v1.0).
  String _paymentMethod = 'online';

  /// Mode de remise : `delivery` (livraison à domicile) ou `pickup` (retrait
  /// sur place chez le vendeur, sans frais de livraison ni livreur).
  String _fulfillmentMethod = 'delivery';

  /// Livreur choisi au checkout : son approche est intégrée au total avant
  /// le paiement et il sera sollicité en priorité pour la course.
  NearbyDriver? _selectedDriver;

  @override
  void initState() {
    super.initState();
    _loadAddresses();
  }

  Future<void> _loadAddresses() async {
    setState(() {
      _loadingAddresses = true;
      _addressesError = null;
    });
    try {
      final addresses = await widget.marketplace.addresses();
      if (!mounted) {
        return;
      }
      setState(() {
        _addresses = addresses;
        _loadingAddresses = false;
        if (_selectedAddress == null && addresses.isNotEmpty) {
          _selectedAddress = addresses.first;
        }
      });
      if (_selectedAddress != null || _fulfillmentMethod == 'pickup') {
        await _loadSummary();
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(() {
          _addressesError = e.message;
          _loadingAddresses = false;
        });
      }
    }
  }

  Future<void> _loadSummary() async {
    final address = _selectedAddress;
    final isPickup = _fulfillmentMethod == 'pickup';
    final addressKey = isPickup ? 'pickup' : address?.id;
    final generation = ++_summaryGeneration;

    // Le devis est toujours invalidé avant d'être recalculé : toute réponse
    // d'une requête précédente devient immédiatement caduque.
    if (!isPickup) {
      if (address == null) {
        setState(() {
          _summary = null;
          _summaryPayload = null;
          _summaryAddressKey = null;
          _summaryLoading = false;
          _summaryError = null;
          _summaryErrorCode = null;
        });
        return;
      }
      if (!address.hasPosition) {
        setState(() {
          _summary = null;
          _summaryPayload = null;
          _summaryAddressKey = addressKey;
          _summaryLoading = false;
          _summaryErrorCode = 'delivery.position_required';
          _summaryError =
              'Position manquante : placez un repère sur la carte avant de commander.';
        });
        return;
      }
    }

    setState(() {
      _summaryLoading = true;
      _summary = null;
      _summaryPayload = null;
      _summaryAddressKey = addressKey;
      _summaryError = null;
      _summaryErrorCode = null;
    });
    try {
      final summary = await widget.marketplace.orderSummary(
        isPickup ? null : address?.id,
        driverProfileId: _selectedDriver?.id,
        fulfillmentMethod: _fulfillmentMethod,
        onResponseData: (data) {
          if (mounted && generation == _summaryGeneration) {
            setState(() => _summaryPayload = data);
          }
        },
      );
      if (mounted && generation == _summaryGeneration) {
        setState(() => _summary = summary);
      }
    } on ApiException catch (e) {
      if (mounted && generation == _summaryGeneration) {
        setState(() {
          _summaryLoading = false;
          _summary = null;
          _summaryPayload = null;
          _summaryErrorCode = e.code;
          _summaryError = _checkoutErrorMessage(e);
        });
      }
    } finally {
      if (mounted && generation == _summaryGeneration) {
        setState(() => _summaryLoading = false);
      }
    }
  }

  Future<void> _pinSelectedAddress() async {
    final address = _selectedAddress;
    if (address == null) {
      return;
    }
    final updated = await showAddressLocationSheet(
      context,
      widget.marketplace,
      address,
    );
    if (updated == null || !mounted) {
      return;
    }
    setState(() {
      _addresses = _addresses
          .map((item) => item.id == updated.id ? updated : item)
          .toList();
      _selectedAddress = updated;
    });
    await _loadSummary();
  }

  Future<void> _selectAddress(Address address) async {
    setState(() {
      _selectedAddress = address;
      _selectedDriver = null;
    });
    await _loadSummary();
  }

  Future<void> _changeFulfillment(String method) async {
    if (method == _fulfillmentMethod) {
      return;
    }
    setState(() {
      _fulfillmentMethod = method;
      _selectedDriver = null;
    });
    await _loadSummary();
  }

  Future<void> _createOrder() async {
    final address = _selectedAddress;
    final isPickup = _fulfillmentMethod == 'pickup';
    if (!isPickup && address == null) {
      return;
    }
    // Le montant et les frais affichés viennent du dernier devis serveur : on
    // ne commande jamais sur un récapitulatif périmé ou en cours de reload.
    final expectedKey = isPickup ? 'pickup' : address?.id;
    if (_summary == null ||
        _summaryLoading ||
        _summaryError != null ||
        _summaryAddressKey != expectedKey ||
        _summary!.fulfillmentMethod != _fulfillmentMethod) {
      return;
    }
    setState(() => _creating = true);
    try {
      final order = await widget.marketplace.createOrder(
        isPickup ? null : address?.id,
        paymentMethod: _paymentMethod,
        driverProfileId: _selectedDriver?.id,
        fulfillmentMethod: _fulfillmentMethod,
      );
      if (!mounted) {
        return;
      }
      setState(() {
        _order = order;
        _creating = false;
      });
      if (order.isCash) {
        // Aucun règlement en ligne : la commande part chez le vendeur et sera
        // encaissée par le livreur (livraison) ou par le vendeur (retrait).
        _goToTracking(order, success: true);
        return;
      }
      _startPayment(order);
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _creating = false);
        showToast(context, e.message, isError: true);
      }
    }
  }

  /// Ouvre la page « Choisir mon livreur » : carte du trajet, livreurs en ligne
  /// autour de la boutique et leur distance au point de collecte.
  Future<void> _pickDriver() async {
    final address = _selectedAddress;
    if (address == null) {
      return;
    }
    if (!address.hasPosition) {
      showToast(
        context,
        'Position manquante : placez un repère sur la carte avant de choisir un livreur.',
        isError: true,
      );
      return;
    }

    final label = address.label ?? address.fullAddress ?? address.city;
    final choice = await showCheckoutDriverSelection(
      context,
      widget.marketplace,
      addressId: address.id,
      addressLabel: label ?? 'votre adresse',
      initialDriverId: _selectedDriver?.id,
    );
    if (choice == null || !mounted) {
      return;
    }
    setState(() => _selectedDriver = choice.driver);
    await _loadSummary();
  }

  Future<void> _startPayment(Order order) async {
    if (order.isCash) {
      // Les commandes en espèces ne passent pas par la passerelle de paiement.
      _goToTracking(order, success: true);
      return;
    }
    if (!order.isAwaitingPayment) {
      _goToTracking(order, success: order.isPaid);
      return;
    }

    setState(() => _creating = true);
    try {
      final payload = await widget.marketplace.createPayment(order.id);
      if (!mounted) {
        return;
      }
      setState(() => _creating = false);

      final checkoutUrl = payload['checkout_url'];
      if (checkoutUrl is! String || checkoutUrl.isEmpty) {
        // Passerelle injoignable ou non configurée : on informe le client au
        // lieu d'enchaîner silencieusement vers le suivi.
        final message = payload['message']?.toString();
        if (message != null && message.isNotEmpty) {
          showToast(context, message, isError: false);
        }
        _goToTracking(order, success: false);
        return;
      }

      final paid = await Navigator.of(context).push<bool>(
        MaterialPageRoute<bool>(
          builder: (_) => FedaPayCheckoutScreen(
            marketplace: widget.marketplace,
            checkoutUrl: checkoutUrl,
            transactionId: payload['transaction_id']?.toString(),
          ),
        ),
      );
      if (!mounted) {
        return;
      }

      final fresh = await _refreshOrder(order);
      if (!mounted) {
        return;
      }
      _goToTracking(fresh, success: paid == true || fresh.isPaid);
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _creating = false);
        showToast(context, e.message, isError: true);
      }
    }
  }

  Future<Order> _refreshOrder(Order order) async {
    try {
      return await widget.marketplace.order(order.id);
    } on ApiException {
      return order;
    }
  }

  void _goToTracking(Order order, {required bool success}) {
    if (!mounted) {
      return;
    }
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (context) => TrackingResultScreen(
          marketplace: widget.marketplace,
          order: order,
          success: success,
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return BeninfoodPageScaffold(
      title: context.tr('Valider la commande'),
      api: widget.marketplace,
      body: _order != null ? _buildPaymentStep() : _buildAddressStep(),
    );
  }

  Widget _buildAddressStep() {
    if (_loadingAddresses) {
      return const Center(child: CircularProgressIndicator());
    }
    if (_addressesError != null) {
      return ErrorState(message: _addressesError!, onRetry: _loadAddresses);
    }

    return Column(
      children: [
        Expanded(
          child: ListView(
            padding: const EdgeInsets.all(16),
            children: [
              _SectionTitle(
                icon: Icons.storefront_outlined,
                title: context.tr('Mode de remise'),
              ),
              const SizedBox(height: 12),
              Card(
                child: RadioGroup<String>(
                  groupValue: _fulfillmentMethod,
                  onChanged: (value) => _changeFulfillment(value ?? 'delivery'),
                  child: Column(
                    children: [
                      RadioListTile<String>(
                        value: 'delivery',
                        activeColor: AppColors.orange,
                        title: Text(context.tr('Livraison')),
                        subtitle: const Text(
                          'Un livreur apporte la commande chez vous',
                        ),
                        secondary: const Icon(
                          Icons.delivery_dining_outlined,
                          color: AppColors.orange,
                        ),
                      ),
                      RadioListTile<String>(
                        value: 'pickup',
                        activeColor: AppColors.orange,
                        title: Text(context.tr('Retrait sur place')),
                        subtitle: const Text(
                          'Retirez votre commande chez le vendeur, sans frais de livraison',
                        ),
                        secondary: const Icon(
                          Icons.storefront_outlined,
                          color: AppColors.orange,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 24),
              if (_fulfillmentMethod != 'pickup') ...[
                _SectionTitle(
                  icon: Icons.location_on_outlined,
                  title: context.tr('Adresse de livraison'),
                ),
                const SizedBox(height: 12),
                if (_addresses.isEmpty)
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(20),
                      child: Column(
                        children: [
                          Icon(
                            Icons.add_location_alt_outlined,
                            size: 36,
                            color: AppColors.textSecondary,
                          ),
                          const SizedBox(height: 8),
                          Text(
                            'Aucune adresse enregistrée.',
                            style: TextStyle(color: AppColors.textSecondary),
                          ),
                        ],
                      ),
                    ),
                  )
                else ...[
                  for (final a in _addresses)
                    _AddressCard(
                      address: a,
                      selected: _selectedAddress?.id == a.id,
                      onTap: () => _selectAddress(a),
                    ),
                  if (_selectedAddress != null &&
                      !_selectedAddress!.hasPosition)
                    Card(
                      margin: const EdgeInsets.only(bottom: 8),
                      color: AppColors.orangeLight,
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Row(
                          children: [
                            const Icon(
                              Icons.location_off_outlined,
                              color: AppColors.orangeDark,
                            ),
                            const SizedBox(width: 8),
                            const Expanded(
                              child: Text(
                                'Confirmez votre position pour calculer la livraison',
                                style: TextStyle(
                                  fontSize: 12.5,
                                  color: AppColors.orangeDark,
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                            ),
                            TextButton(
                              onPressed: _pinSelectedAddress,
                              child: Text(context.tr('Positionner')),
                            ),
                          ],
                        ),
                      ),
                    ),
                  const SizedBox(height: 4),
                ],
                OutlinedButton.icon(
                  onPressed: () async {
                    final created = await showAddAddressSheet(
                      context,
                      widget.marketplace,
                    );
                    if (created != null && mounted) {
                      setState(() {
                        _addresses = [created, ..._addresses];
                        _selectedAddress = created;
                        _selectedDriver = null;
                      });
                      await _loadSummary();
                    }
                  },
                  icon: const Icon(Icons.add_location_alt_outlined),
                  label: Text(context.tr('Ajouter une nouvelle adresse')),
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.orange,
                    side: BorderSide(
                      color: AppColors.orange.withValues(alpha: 0.5),
                    ),
                    minimumSize: const Size.fromHeight(48),
                  ),
                ),
                const SizedBox(height: 24),
              ],
              if (_summaryError != null)
                Card(
                  color: Theme.of(context).colorScheme.errorContainer,
                  margin: const EdgeInsets.only(bottom: 16),
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Row(
                      children: [
                        Icon(
                          Icons.error_outline,
                          color: Theme.of(context).colorScheme.onErrorContainer,
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            _displaySummaryError(
                              _fulfillmentMethod,
                              _summaryError,
                            ),
                            style: TextStyle(
                              color: Theme.of(
                                context,
                              ).colorScheme.onErrorContainer,
                            ),
                          ),
                        ),
                        if (_checkoutErrorNeedsPin(_summaryErrorCode))
                          TextButton(
                            onPressed: _pinSelectedAddress,
                            child: Text(context.tr('Positionner')),
                          ),
                      ],
                    ),
                  ),
                ),
              if (_summaryLoading)
                const Center(child: CircularProgressIndicator())
              else if (_summary != null) ...[
                _SectionTitle(
                  icon: Icons.receipt_long_outlined,
                  title: context.tr('Récapitulatif'),
                ),
                const SizedBox(height: 8),
                if (!_summary!.isPickup)
                  _RouteInfoCard(
                    payload: _summaryPayload ?? const <String, dynamic>{},
                    distanceKm:
                        _summary!.deliveryDistanceKm ??
                        _asDouble(_summaryPayload?['delivery_distance_km']),
                    method: _distanceMethodLabel(_summaryPayload),
                    estimated: _isEstimatedTariff(_summaryPayload),
                    onPin: _pinSelectedAddress,
                  ),
                if (!_summary!.isPickup &&
                    _summaryPayload?['needs_pickup_pin'] == true)
                  Card(
                    color: AppColors.orangeLight,
                    margin: const EdgeInsets.only(bottom: 8),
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
                              'Cette boutique n’a pas encore placé son point de retrait : le tarif affiché est estimé. Vous pouvez tout de même commander.',
                              style: TextStyle(
                                fontSize: 12.5,
                                color: AppColors.orangeDark,
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                if (!_summary!.isPickup) const SizedBox(height: 8),
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      children: [
                        _SummaryRow(
                          label: context.tr('Sous-total'),
                          amount: _summary!.subtotal,
                        ),
                        if (!_summary!.isPickup) ...[
                          _SummaryRow(
                            label: context.tr('Livraison'),
                            amount: _summary!.deliveryFee,
                          ),
                          _SummaryRow(
                            label: context.tr('Approche livreur'),
                            amount: _summary!.approachFee,
                          ),
                          if (_summary!.approachDistanceKm != null)
                            Padding(
                              padding: const EdgeInsets.only(bottom: 6),
                              child: Align(
                                alignment: Alignment.centerRight,
                                child: Text(
                                  'Approche livreur : ${formatDistance(_summary!.approachDistanceKm)}',
                                  style: TextStyle(
                                    fontSize: 12,
                                    color: Theme.of(
                                      context,
                                    ).colorScheme.onSurfaceVariant,
                                  ),
                                ),
                              ),
                            ),
                          _SummaryRow(
                            label: context.tr('Commission client'),
                            amount: _summary!.serviceFee,
                          ),
                          if (_summary!.deliveryZoneName != null &&
                              _summaryPayload?['price_basis']?.toString() !=
                                  'distance')
                            Padding(
                              padding: const EdgeInsets.only(top: 2),
                              child: Align(
                                alignment: Alignment.centerRight,
                                child: Container(
                                  padding: const EdgeInsets.symmetric(
                                    horizontal: 10,
                                    vertical: 4,
                                  ),
                                  decoration: BoxDecoration(
                                    color: AppColors.greenLight,
                                    borderRadius: BorderRadius.circular(8),
                                  ),
                                  child: Text(
                                    'Zone : ${_summary!.deliveryZoneName}',
                                    style: TextStyle(
                                      fontSize: 12,
                                      fontWeight: FontWeight.w600,
                                      color: AppColors.green,
                                    ),
                                  ),
                                ),
                              ),
                            ),
                        ],
                        const Divider(height: 24),
                        _SummaryRow(
                          label: context.tr('Total'),
                          amount: _summary!.total,
                          emphasized: true,
                        ),
                      ],
                    ),
                  ),
                ),
                const SizedBox(height: 20),
                _SectionTitle(
                  icon: Icons.account_balance_wallet_outlined,
                  title: context.tr('Mode de paiement'),
                ),
                const SizedBox(height: 12),
                Card(
                  child: RadioGroup<String>(
                    groupValue: _paymentMethod,
                    onChanged: (value) =>
                        setState(() => _paymentMethod = value ?? 'online'),
                    child: Column(
                      children: [
                        RadioListTile<String>(
                          value: 'online',
                          activeColor: AppColors.orange,
                          title: Text(context.tr('Mobile Money (en ligne)')),
                          subtitle: Text(
                            'Réglez maintenant, la commande part aussitôt',
                          ),
                          secondary: Icon(
                            Icons.phone_android,
                            color: AppColors.orange,
                          ),
                        ),
                        RadioListTile<String>(
                          value: 'cash',
                          activeColor: AppColors.orange,
                          title: Text(
                            _fulfillmentMethod == 'pickup'
                                ? context.tr('Paiement au retrait')
                                : context.tr('Paiement à la livraison'),
                          ),
                          subtitle: Text(
                            _fulfillmentMethod == 'pickup'
                                ? 'Vous payez le vendeur en espèces'
                                : 'Vous payez le livreur en espèces',
                          ),
                          secondary: Icon(
                            Icons.payments_outlined,
                            color: AppColors.orange,
                          ),
                        ),
                        if (_paymentMethod == 'cash')
                          Padding(
                            padding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
                            child: Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Icon(
                                  Icons.info_outline,
                                  size: 16,
                                  color: AppColors.textSecondary,
                                ),
                                const SizedBox(width: 8),
                                Expanded(
                                  child: Text(
                                    'Prévoyez ${formatAmount(_summary!.total)} en espèces pour ${_fulfillmentMethod == 'pickup' ? 'le vendeur' : 'le livreur'}.',
                                    style: Theme.of(
                                      context,
                                    ).textTheme.bodySmall,
                                  ),
                                ),
                              ],
                            ),
                          ),
                      ],
                    ),
                  ),
                ),
                if (_fulfillmentMethod != 'pickup') ...[
                  const SizedBox(height: 20),
                  _SectionTitle(
                    icon: Icons.delivery_dining_outlined,
                    title: context.tr('Votre livreur'),
                  ),
                  const SizedBox(height: 8),
                  Card(
                    margin: EdgeInsets.zero,
                    child: ListTile(
                      onTap: _pickDriver,
                      leading: const Icon(
                        Icons.delivery_dining_outlined,
                        color: AppColors.orange,
                      ),
                      title: Text(
                        _selectedDriver?.displayName ?? 'Aucun livreur choisi',
                      ),
                      subtitle: Text(
                        _selectedDriver == null
                            ? 'La course sera proposée à tous les livreurs disponibles.'
                            : 'Approche ${formatDistance(_selectedDriver!.distanceToPickupKm)}'
                                  '${_selectedDriver!.approachFee != null ? ' · ${formatAmount(_selectedDriver!.approachFee!)}' : ''}',
                      ),
                      trailing: _selectedDriver == null
                          ? const Icon(Icons.chevron_right)
                          : IconButton(
                              tooltip: context.tr('Retirer le livreur'),
                              onPressed: () {
                                setState(() => _selectedDriver = null);
                                _loadSummary();
                              },
                              icon: const Icon(Icons.close),
                            ),
                    ),
                  ),
                ],
                const SizedBox(height: 20),
                AppButton(
                  label: _paymentMethod == 'cash'
                      ? (_fulfillmentMethod == 'pickup'
                            ? 'Commander et payer au retrait'
                            : 'Commander et payer à la livraison')
                      : 'Commander',
                  icon: Icons.shopping_bag_outlined,
                  onPressed: _creating ? null : _createOrder,
                  loading: _creating,
                ),
              ],
            ],
          ),
        ),
      ],
    );
  }

  Widget _buildPaymentStep() {
    final order = _order!;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          'Commande ${order.reference}',
          style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16),
        ),
        const SizedBox(height: 4),
        Text(
          'À régler : ${formatAmount(order.total)}',
          style: Theme.of(context).textTheme.bodyMedium,
        ),
        const SizedBox(height: 16),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                for (final item in order.items)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: Row(
                      children: [
                        Expanded(
                          child: Text(
                            '${item.quantity} × ${item.name}',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        const SizedBox(width: 8),
                        Flexible(
                          child: AmountText(
                            item.subtotal,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                      ],
                    ),
                  ),
                const Divider(height: 24),
                _SummaryRow(
                  label: context.tr('Sous-total'),
                  amount: order.subtotal,
                ),
                if (!order.isSelfPickup) ...[
                  _SummaryRow(
                    label: context.tr('Livraison (base)'),
                    amount: order.deliveryFee,
                  ),
                  if (order.approachFee > 0)
                    _SummaryRow(
                      label: context.tr('Approche livreur'),
                      amount: order.approachFee,
                    ),
                  if ((order.financials?.serviceFee ?? 0) > 0)
                    _SummaryRow(
                      label: context.tr('Commission client'),
                      amount: order.financials!.serviceFee!,
                    ),
                ],
                const SizedBox(height: 4),
                _SummaryRow(
                  label: context.tr('Total à payer'),
                  amount: order.total,
                  emphasized: true,
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 24),
        AppButton(
          label: order.isAwaitingPayment
              ? 'Payer maintenant'
              : 'Voir la commande',
          icon: Icons.payment,
          onPressed: () => _startPayment(order),
          loading: _creating,
        ),
      ],
    );
  }
}

double? _asDouble(Object? value) {
  if (value is num) {
    return value.toDouble();
  }
  if (value is String) {
    return double.tryParse(value.trim());
  }
  return null;
}

String? _firstText(Map<Object?, Object?> data, List<String> keys) {
  for (final key in keys) {
    final value = data[key];
    if (value is String && value.trim().isNotEmpty) {
      return value.trim();
    }
  }
  return null;
}

/// Libellé « quartier, commune » d'un lieu structuré renvoyé par le serveur.
String? _nestedPlaceLabel(dynamic raw, int depth) {
  if (depth > 3 || raw is! Map) {
    return null;
  }
  final data = raw as Map<Object?, Object?>;
  final quartier = _firstText(
    data,
    const <String>['quartier_nom', 'quartier', 'area', 'locality_name'],
  );
  final commune = _firstText(
    data,
    const <String>['commune_nom', 'commune', 'city', 'ville'],
  );
  if (quartier != null || commune != null) {
    return <String>[?quartier, ?commune].join(', ');
  }
  for (final key in <String>[
    'place',
    'shop_location',
    'vendor_location',
    'delivery_location',
    'delivery_address',
    'address',
  ]) {
    final nested = _nestedPlaceLabel(data[key], depth + 1);
    if (nested != null) {
      return nested;
    }
  }
  return null;
}

String _placeLabel(dynamic raw) =>
    _nestedPlaceLabel(raw, 0) ?? 'Non renseigné';

String _distanceMethodLabel(Map<String, dynamic>? payload) {
  final raw = payload?['delivery_distance_method']?.toString() ??
      payload?['distance_method']?.toString();
  if (raw == null || raw.trim().isEmpty) {
    return '—';
  }
  return switch (raw.trim().toLowerCase()) {
    'road' => 'route',
    'estimated' => 'estimée',
    _ => raw.trim(),
  };
}

const Set<String> _positionRequiredCodes = <String>{
  'delivery.position_required',
  'order.delivery.position_required',
};

/// Les commandes préfixent les codes de devis avec `order.`.
String _bareCode(String? code) {
  if (code == null) {
    return '';
  }
  return code.startsWith('order.') ? code.substring('order.'.length) : code;
}

/// Traduit les codes métier du devis en messages d'action, sans doubler le
/// préfixe ajouté par la carte d'erreur du checkout.
String _checkoutErrorMessage(ApiException exception) {
  final code = _bareCode(exception.code);
  if (_positionRequiredCodes.contains(code) ||
      _positionRequiredCodes.contains(exception.code)) {
    return 'Position manquante : placez un repère sur la carte avant de commander.';
  }

  switch (code) {
    case 'delivery.vendor_position_required':
      return "Le commerce n'a pas encore placé son point de retrait : livraison indisponible pour cette boutique.";
    case 'delivery.distance_too_far':
      const prefix = 'Livraison impossible : ';
      return exception.message.startsWith(prefix)
          ? exception.message.substring(prefix.length)
          : exception.message;
    default:
      return exception.message;
  }
}

bool _checkoutErrorNeedsPin(String? code) =>
    _positionRequiredCodes.contains(code) ||
    _positionRequiredCodes.contains(_bareCode(code));

String _displaySummaryError(String fulfillmentMethod, String? message) {
  if (message == null || message.isEmpty) {
    return '';
  }
  final prefix = fulfillmentMethod == 'pickup'
      ? 'Commande impossible'
      : 'Livraison impossible';
  if (message.startsWith(prefix) || message.startsWith('Position manquante')) {
    return message;
  }
  return '$prefix : $message';
}

bool _isEstimatedTariff(Map<String, dynamic>? payload) {
  if (payload == null) {
    return false;
  }
  if (payload['precision_low'] == true || payload['needs_pickup_pin'] == true) {
    return true;
  }
  final basis = payload['price_basis']?.toString().toLowerCase().trim();
  if (basis != null && basis.isNotEmpty && basis != 'distance') {
    return true;
  }
  final raw = (payload['delivery_distance_method'] ??
          payload['distance_method'])
      ?.toString()
      .toLowerCase();
  return raw == 'estimated';
}

class _RouteInfoCard extends StatelessWidget {
  const _RouteInfoCard({
    required this.payload,
    required this.distanceKm,
    required this.method,
    required this.estimated,
    required this.onPin,
  });

  final Map<String, dynamic> payload;
  final double? distanceKm;
  final String method;
  final bool estimated;
  final VoidCallback onPin;

  @override
  Widget build(BuildContext context) {
    return Card(
      color: estimated ? AppColors.orangeLight : null,
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Icon(
                  Icons.route_outlined,
                  size: 18,
                  color: AppColors.orangeDark,
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'Boutique : ${_placeLabel(payload['pickup_place'])} → Livraison : ${_placeLabel(payload['delivery_place'])}',
                    style: const TextStyle(
                      fontSize: 12.5,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Padding(
              padding: const EdgeInsets.only(left: 26),
              child: Text(
                distanceKm == null
                    ? 'Distance : — · Méthode : $method'
                    : 'Distance : ${distanceKm!.toStringAsFixed(2)} km · Méthode : $method',
                style: TextStyle(
                  fontSize: 12,
                  color: Theme.of(context).colorScheme.onSurfaceVariant,
                ),
              ),
            ),
            if (estimated) ...[
              const SizedBox(height: 8),
              Padding(
                padding: const EdgeInsets.only(left: 26),
                child: Row(
                  children: [
                    const Expanded(
                      child: Text(
                        'tarif estimé : précisez le repère de livraison pour un prix exact.',
                        style: TextStyle(
                          fontSize: 12,
                          color: AppColors.orangeDark,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                    TextButton(
                      onPressed: onPin,
                      child: Text(context.tr('Positionner')),
                    ),
                  ],
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle({required this.icon, required this.title});

  final IconData icon;
  final String title;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        Container(
          width: 34,
          height: 34,
          decoration: BoxDecoration(
            color: AppColors.greenLight,
            borderRadius: BorderRadius.circular(10),
          ),
          child: Icon(icon, size: 19, color: AppColors.green),
        ),
        const SizedBox(width: 10),
        Text(
          title,
          style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16),
        ),
      ],
    );
  }
}

class _AddressCard extends StatelessWidget {
  const _AddressCard({
    required this.address,
    required this.selected,
    required this.onTap,
  });

  final Address address;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Card(
      margin: const EdgeInsets.only(bottom: 8),
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: BorderSide(
          color: selected ? AppColors.orange : Colors.transparent,
          width: 1.5,
        ),
      ),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(16),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(
            children: [
              Container(
                width: 42,
                height: 42,
                decoration: BoxDecoration(
                  color: selected
                      ? AppColors.orangeLight
                      : AppColors.surfaceVariant,
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Icon(
                  selected ? Icons.location_on : Icons.location_on_outlined,
                  color: selected
                      ? AppColors.orangeDark
                      : AppColors.textSecondary,
                  size: 22,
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
                      _addressSummary(address),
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
              AnimatedContainer(
                duration: const Duration(milliseconds: 150),
                width: 22,
                height: 22,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: selected ? AppColors.orange : Colors.transparent,
                  border: Border.all(
                    color: selected
                        ? AppColors.orange
                        : AppColors.textSecondary.withValues(alpha: 0.5),
                    width: 2,
                  ),
                ),
                child: selected
                    ? const Icon(Icons.check, size: 14, color: Colors.white)
                    : null,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _SummaryRow extends StatelessWidget {
  const _SummaryRow({
    required this.label,
    this.amount,
    this.emphasized = false,
  });

  final String label;
  final int? amount;
  final bool emphasized;

  @override
  Widget build(BuildContext context) {
    final style = emphasized
        ? Theme.of(
            context,
          ).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.bold)
        : Theme.of(context).textTheme.bodyMedium;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 2),
      child: Row(
        children: [
          Text(label, style: style),
          const Spacer(),
          if (amount != null)
            AmountText(amount!, style: style)
          else
            Text('—', style: style),
        ],
      ),
    );
  }
}

String _addressSummary(Address address) {
  final parts = [
    address.fullAddress,
    address.city,
    if (address.landmark != null) 'près de ${address.landmark}',
  ].whereType<String>().where((p) => p.isNotEmpty).toList();
  return parts.join(' · ');
}
