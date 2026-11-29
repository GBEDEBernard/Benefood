<?php

namespace App\Services;

use App\Enums\DeliveryStatus;
use App\Enums\DriverAssignmentRequestStatus;
use App\Enums\FulfillmentMethod;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Exceptions\DomainException;
use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CommissionRate;
use App\Models\DeliveryAssignment;
use App\Models\DriverAssignmentRequest;
use App\Models\DriverProfile;
use App\Models\Order;
use App\Models\Vendor;
use App\Support\GeoFields;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Commandes (M5 — J82 à J85).
 *
 * Les montants (sous-total, livraison, commission interne, total) sont
 * recalculés côté serveur : le client n'envoie que les identifiants. Toutes
 * les informations clients sont figées en snapshot (J84).
 */
class OrderService
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly PromotionService $promotions,
        private readonly DeliveryPricingService $delivery,
        private readonly CatalogService $catalog,
        private readonly RefundService $refunds,
        private readonly NotificationService $notifications,
        private readonly FinanceService $finance,
        private readonly CashService $cash,
        private readonly FavoriteDriverService $favoriteDrivers,
        private readonly ConfirmationCodeService $confirmationCodes,
        private readonly DriverSelectionService $driverSelection,
        private readonly DeliveryAssignmentService $assignments,
    ) {}

    // ------------------------------------------------------------------ J82
    /**
     * Résumé calculé serveur pour un panier : sous-total, livraison, commission et total.
     *
     * @param  array{address?: Address, addressData?: array<string, mixed>, fulfillment_method?: FulfillmentMethod}  $options
     * @return array<string, mixed>
     */
    public function summary(Cart $cart, array $options = []): array
    {
        $this->assertCartOpen($cart);

        $cart->loadMissing('items.product.activePromotion', 'vendor', 'user');

        $this->assertVendorSellable($cart->vendor);
        $this->assertItemsOrderable($cart->items);

        $paymentMethod = $this->normalizePaymentMethod($options['payment_method'] ?? 'online');
        $fulfillment = $options['fulfillment_method'] ?? FulfillmentMethod::Delivery;
        $isPickup = $fulfillment->isPickup();

        $entries = [];
        $subtotal = 0;
        $originalSubtotal = 0;

        foreach ($cart->items as $item) {
            $originalPrice = (int) $item->product->price;
            $unitPrice = $this->promotions->effectivePrice($item->product);
            $lineSubtotal = $unitPrice * $item->quantity;
            $subtotal += $lineSubtotal;
            $originalSubtotal += $originalPrice * $item->quantity;
            $entries[] = [
                'product_id' => $item->product->id,
                'name' => $item->product->name,
                'quantity' => $item->quantity,
                'original_price' => $originalPrice,
                'unit_price' => $unitPrice,
                'discount_percent' => $this->promotions->activeFor($item->product)?->discountPercent() ?? 0,
                'subtotal' => $lineSubtotal,
            ];
        }

        $discount = $originalSubtotal - $subtotal;

        $delivery = $isPickup
            ? ['fee' => 0, 'zone_id' => null, 'rate_snapshot' => [], 'distance_km' => null]
            : $this->deliveryQuote($cart, $options);
        $selectedDriver = $isPickup
            ? null
            : $this->resolveCheckoutDriver(
                $cart,
                $cart->vendor,
                isset($options['driver_profile_id']) ? (string) $options['driver_profile_id'] : null,
                true,
            );
        $approach = $isPickup
            ? ['fee' => 0, 'distance_km' => null, 'snapshot' => null]
            : $this->approachQuote($cart->vendor, $selectedDriver);

        $commissionRate = $this->resolveCommissionRate($cart->vendor);
        $breakdown = $this->finance->breakdown($subtotal, (int) $delivery['fee'], $commissionRate, (int) $approach['fee']);

        if ($isPickup) {
            $breakdown = $this->withoutDeliveryCosts($breakdown, $subtotal);
        }

        return [
            'vendor' => [
                'id' => $cart->vendor->id,
                'business_name' => $cart->vendor->business_name,
            ],
            'fulfillment_method' => $fulfillment->value,
            'items' => $entries,
            'subtotal' => $subtotal,
            'original_subtotal' => $originalSubtotal,
            'discount' => $discount,
            'savings' => $discount,
            'delivery_fee' => $breakdown['delivery_fee'],
            'approach_fee' => $breakdown['approach_fee'],
            'delivery_total' => $breakdown['delivery_total'],
            'approach_distance_km' => $approach['distance_km'],
            'selected_driver' => $selectedDriver === null ? null : [
                'id' => $selectedDriver->id,
                'name' => $selectedDriver->user?->name,
            ],
            'delivery_distance_km' => $delivery['distance_km'] !== null ? round($delivery['distance_km'], 2) : null,
            'delivery_distance_method' => $delivery['distance_method'] ?? null,
            'precision_low' => (bool) ($delivery['precision_low'] ?? false)
                || (bool) ($delivery['needs_pickup_pin'] ?? false),
            'pickup_place' => GeoFields::placePayload($cart->vendor),
            'delivery_place' => $delivery['place'] ?? null,
            'delivery_zone' => [
                'id' => $delivery['zone_id'],
                'name' => $delivery['rate_snapshot']['zone_name'] ?? null,
                'city' => $delivery['rate_snapshot']['zone_city'] ?? null,
            ],
            'price_basis' => $delivery['price_basis'] ?? null,
            'needs_pickup_pin' => (bool) ($delivery['needs_pickup_pin'] ?? false),
            'currency' => config('beninfood.currency', 'XOF'),
            'payment_method' => $paymentMethod->value,
            'commission' => [
                'rate' => $commissionRate,
                'amount' => $breakdown['commission_amount'],
                'internal' => true,
            ],
            // Commission client (taux dynamique, sur le sous-total produits) et part livreur.
            'service_fee' => $breakdown['service_fee'],
            'delivery_commission' => $breakdown['delivery_commission_amount'],
            'total' => $breakdown['total_client'],
        ];
    }

    // ------------------------------------------------------------------ J83/J84
    /**
     * Crée la commande à partir du panier, dans une transaction.
     *
     * @throws DomainException order.*  si une contrainte n'est pas satisfaite
     */
    public function createFromCart(Cart $cart, ?Address $address, ?string $notes = null, string $paymentMethod = 'online', ?string $preferredDriverProfileId = null, bool $allowNearbyDriver = false, FulfillmentMethod $fulfillment = FulfillmentMethod::Delivery): Order
    {
        $this->assertCartOpen($cart);

        $cart->loadMissing(['items.product.activePromotion', 'vendor']);

        $vendor = $cart->vendor;

        $this->assertVendorSellable($vendor);
        $this->assertItemsOrderable($cart->items);
        $this->assertItemsStocked($cart->items);

        $isPickup = $fulfillment->isPickup();

        $cart->loadMissing('user');
        $preferredDriver = $isPickup
            ? null
            : $this->resolveCheckoutDriver($cart, $vendor, $preferredDriverProfileId, $allowNearbyDriver);

        $delivery = $isPickup
            ? ['fee' => 0, 'zone_id' => null, 'rate_snapshot' => null]
            : $this->deliveryQuote($cart, ['address' => $address]);
        $approach = $isPickup
            ? ['fee' => 0, 'distance_km' => null, 'snapshot' => null]
            : $this->approachQuote($vendor, $preferredDriver);
        $paymentMethod = $this->normalizePaymentMethod($paymentMethod);

        $subtotal = 0;
        $discount = 0;
        $lines = [];

        foreach ($cart->items as $item) {
            $unitPrice = $this->promotions->effectivePrice($item->product);
            $lineSubtotal = $unitPrice * $item->quantity;
            $subtotal += $lineSubtotal;
            $discount += $this->promotions->savings($item->product, $item->quantity);
            $lines[] = [
                'product' => $item->product,
                'quantity' => $item->quantity,
                'unit_price' => $unitPrice,
                'subtotal' => $lineSubtotal,
                'name' => $item->product->name,
            ];
        }

        $commissionRate = $this->resolveCommissionRate($vendor);
        $breakdown = $this->finance->breakdown($subtotal, (int) $delivery['fee'], $commissionRate, (int) $approach['fee']);

        if ($isPickup) {
            $breakdown = $this->withoutDeliveryCosts($breakdown, $subtotal);
        }

        $deliveryFee = $breakdown['delivery_fee'];
        $total = $breakdown['total_client'];

        $reference = $this->generateReference();

        $paymentDeadline = $paymentMethod->isCash() ? null : now()->addMinutes((int) config('beninfood.orders.payment_deadline_minutes', 15));

        $confirmationCode = null;

        $order = DB::transaction(function () use ($cart, $address, $notes, $delivery, $approach, $lines, $subtotal, $discount, $commissionRate, $breakdown, $deliveryFee, $total, $reference, $paymentMethod, $paymentDeadline, $preferredDriver, $fulfillment, $isPickup, &$confirmationCode) {
            $order = Order::create([
                'reference' => $reference,
                'user_id' => $cart->user_id,
                'vendor_id' => $cart->vendor_id,
                'cart_id' => $cart->id,
                'zone_id' => $isPickup ? null : $delivery['zone_id'],
                'fulfillment_method' => $fulfillment->value,
                'preferred_driver_profile_id' => $preferredDriver?->id,
                'status' => OrderStatus::AwaitingPayment->value,
                'payment_method' => $paymentMethod->isCash()
                    ? PaymentMethod::Cash->value
                    : PaymentMethod::Online->value,
                'payment_status' => PaymentStatus::Initiated->value,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_fee' => $deliveryFee,
                'approach_fee' => (int) $breakdown['approach_fee'],
                'approach_distance_km' => $approach['distance_km'],
                'approach_pricing_snapshot' => $approach['snapshot'],
                'approach_payment_method' => $preferredDriver !== null ? $paymentMethod->value : null,
                'approach_payment_status' => $preferredDriver === null
                    ? null
                    : ((int) $breakdown['approach_fee'] > 0
                        ? ($paymentMethod->isCash() ? PaymentStatus::Pending->value : PaymentStatus::Initiated->value)
                        : PaymentStatus::Confirmed->value),
                'approach_driver_profile_id' => $preferredDriver?->id,
                'approach_paid_at' => $preferredDriver !== null && (int) $breakdown['approach_fee'] === 0 ? now() : null,
                'total' => $total,
                'address_snapshot' => $isPickup ? null : $this->snapshotAddress($address, $notes),
                'delivery_rate_snapshot' => $isPickup ? null : $delivery['rate_snapshot'],
                'notes' => $notes,
                'payment_deadline_at' => $paymentDeadline,
            ]);

            foreach ($lines as $line) {
                $order->items()->create([
                    'product_id' => $line['product']->id,
                    'name_snapshot' => $line['name'],
                    'unit_price_snapshot' => $line['unit_price'],
                    'quantity' => $line['quantity'],
                    'subtotal' => $line['subtotal'],
                    'variant_label' => null,
                ]);

                $this->catalog->adjustStock($line['product'], -$line['quantity'], 'order', 'order', $order->id);
            }

            $this->logTransition($order, null, OrderStatus::AwaitingPayment, 'system', null, null);

            $order->financials()->create([
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_fee' => $deliveryFee,
                'approach_fee' => (int) $breakdown['approach_fee'],
                'delivery_total' => (int) $breakdown['delivery_total'],
                'service_fee' => $breakdown['service_fee'],
                'payment_fee' => $breakdown['payment_fee'],
                'commission_base' => $breakdown['commission_base'],
                'commission_rate' => $commissionRate,
                'commission_amount' => $breakdown['commission_amount'],
                'vendor_amount' => $breakdown['vendor_amount'],
                'delivery_commission_rate' => $breakdown['delivery_commission_rate'],
                'delivery_commission_amount' => $breakdown['delivery_commission_amount'],
                'delivery_partner_amount' => $breakdown['delivery_partner_amount'],
                'base_partner_amount' => $breakdown['base_partner_amount'],
                'approach_partner_amount' => $breakdown['approach_partner_amount'],
                'platform_amount' => $breakdown['platform_amount'],
                'total_client' => $breakdown['total_client'],
            ]);

            if (! $paymentMethod->isCash()) {
                $order->payment()->create([
                    'reference' => 'PAY-'.Str::upper(Str::random(12)),
                    'purpose' => PaymentPurpose::Order->value,
                    'gateway' => 'fedapay',
                    'amount' => $total,
                    'status' => PaymentStatus::Initiated->value,
                    'expires_at' => $order->payment_deadline_at,
                ]);
            }

            $this->cartService->markConverted($cart);

            $confirmationCode = $this->confirmationCodes->generate($order, 'order');

            return $order->fresh([
                'items',
                'financials',
                'payment',
                'vendor',
                'statusHistory',
            ]);
        });

        if ($confirmationCode !== null) {
            $this->notifications->notifyEvent('order.confirmation_code', [$order->user], [
                'reference' => $order->reference,
                'order_id' => $order->id,
                'code' => $confirmationCode,
                'image_url' => $this->firstItemImageUrl($order),
            ]);
        }

        return $order;
    }

    // ------------------------------------------------------------------ J85
    /** Le vendeur valide une commande déjà payée (paid → accepted). */
    public function acceptVendorOrder(Order $order, ?string $actorId = null): Order
    {
        // Une commande cash est encaissée sur place : aucun paiement en ligne
        // n'est exigé avant l'acceptation. Tout paiement en ligne doit être
        // confirmé avant que le vendeur ne puisse accepter la commande.
        if (! $order->payment_method?->isCash() && $order->status !== OrderStatus::Paid) {
            throw new DomainException('order.not_paid', 'La commande doit être payée avant d\'être acceptée.', 409);
        }

        $this->assertTransition($order, OrderStatus::Accepted);

        $from = $order->status;

        $order->update([
            'status' => OrderStatus::Accepted->value,
            'accepted_at' => now(),
            'vendor_acceptance_deadline_at' => null,
        ]);

        $this->logTransition($order, $from, OrderStatus::Accepted, 'vendor', $actorId, null);

        $this->notifications->notifyEvent('order.accepted', [$order->user], [
            'reference' => $order->reference,
            'order_id' => $order->id,
            'image_url' => $this->firstItemImageUrl($order),
        ]);

        return $order->fresh('statusHistory');
    }

    /** Le vendeur refuse la commande (awaiting_payment/paid → cancelled, motif obligatoire). */
    public function refuseVendorOrder(Order $order, ?string $actorId = null, ?string $reason = null): Order
    {
        $this->assertVendorRefusable($order);
        $reason = $this->requireCancellationReason($reason);
        $statusBefore = $order->status;

        $this->markCancelled($order, $actorId, $reason, 'vendor');

        $this->restoreStock($order);

        $this->refunds->handleOrderCancellation($order, 'vendor', $actorId, $reason, $statusBefore);

        return $order->fresh('statusHistory');
    }

    /** Le client annule sa commande (motif obligatoire). */
    public function cancelClientOrder(Order $order, ?string $actorId = null, ?string $reason = null): Order
    {
        $this->assertCancellationAllowed($order, 'client');
        $reason = $this->requireCancellationReason($reason, 'Annulation par le client.');
        $statusBefore = $order->status;

        $this->markCancelled($order, $actorId, $reason, 'client');

        $this->restoreStock($order);

        $this->refunds->handleOrderCancellation($order, 'client', $actorId, $reason, $statusBefore);

        return $order->fresh('statusHistory');
    }

    /** Le vendeur annule une commande acceptée ou en préparation (motif obligatoire). */
    public function cancelVendorOrder(Order $order, ?string $actorId = null, ?string $reason = null): Order
    {
        $this->assertCancellationAllowed($order, 'vendor');
        $reason = $this->requireCancellationReason($reason, 'Annulation par le vendeur.');
        $statusBefore = $order->status;

        $this->markCancelled($order, $actorId, $reason, 'vendor');

        $this->restoreStock($order);

        $this->refunds->handleOrderCancellation($order, 'vendor', $actorId, $reason, $statusBefore);

        return $order->fresh('statusHistory');
    }

    /** La porteuse annule une commande (tous statuts, motif obligatoire, remboursement décidé). */
    public function cancelByPorteuse(Order $order, ?string $actorId = null, ?string $reason = null, ?int $refundOverride = null): Order
    {
        $this->assertCancellationAllowed($order, 'porteuse');
        $reason = $this->requireCancellationReason($reason, 'Annulation par la porteuse.');
        $statusBefore = $order->status;

        $this->markCancelled($order, $actorId, $reason, 'porteuse');

        $this->restoreStock($order);

        $this->refunds->handleOrderCancellation($order, 'porteuse', $actorId, $reason, $statusBefore, $refundOverride);

        return $order->fresh('statusHistory');
    }

    /** Confirme le paiement et transitionne la commande (awaiting_payment → paid). */
    public function confirmPayment(Order $order, int $amount): Order
    {
        if (! $order->isAwaitingPayment()) {
            throw new DomainException('order.payment_not_expected', 'Cette commande n\'attend pas de paiement.', 422);
        }

        $order->update([
            'payment_status' => PaymentStatus::Confirmed->value,
            'status' => OrderStatus::Paid->value,
            'vendor_acceptance_deadline_at' => now()->addMinutes((int) config('beninfood.orders.vendor_acceptance_minutes', 5)),
        ]);

        if ($order->hasApproachFee()) {
            $order->update([
                'approach_payment_status' => PaymentStatus::Confirmed->value,
                'approach_paid_at' => now(),
            ]);
        }

        $this->logTransition($order, OrderStatus::AwaitingPayment, OrderStatus::Paid, 'system', null, 'Paiement confirmé');

        // Cahier v1.0 : répartition interne — part vendeur créditée en attente.
        $this->finance->distributeOrderPayment($order);

        $this->notifications->notifyEvent('order.paid', [$order->vendor?->user], [
            'reference' => $order->reference,
            'order_id' => $order->id,
            'items_count' => (int) $order->items()->count(),
            'image_url' => $this->firstItemImageUrl($order),
            'total' => $order->total,
        ]);

        return $order->fresh(['payment', 'statusHistory']);
    }

    // ------------------------------------------------------------------ J97-J106
    /** Le vendeur passe la commande en préparation (accepted → preparing). */
    public function markPreparing(Order $order, ?string $actorId = null): Order
    {
        $this->assertTransition($order, OrderStatus::Preparing);

        $from = $order->status;

        $order->update(['status' => OrderStatus::Preparing->value]);

        $this->logTransition($order, $from, OrderStatus::Preparing, 'vendor', $actorId, null);

        return $order->fresh('statusHistory');
    }

    /** Le vendeur signale la commande prête (preparing → ready) et ouvre une course pour la livraison. */
    public function markReady(Order $order, ?string $actorId = null, ?string $targetDriverProfileId = null, bool $overrideDriver = false): Order
    {
        $this->assertTransition($order, OrderStatus::Ready);

        $from = $order->status;
        $isPickup = $order->fulfillment_method === FulfillmentMethod::Pickup;
        $target = $isPickup ? null : $this->resolveTargetDriver($order, $targetDriverProfileId, $overrideDriver);

        DB::transaction(function () use ($order, $from, $actorId, $target, $isPickup): void {
            $order->update(['status' => OrderStatus::Ready->value]);

            $this->logTransition(
                $order,
                $from,
                OrderStatus::Ready,
                'vendor',
                $actorId,
                $isPickup ? 'Commande prête pour retrait' : null,
            );

            // Un retrait sur place n'ouvre aucune course et n'implique aucun livreur.
            if ($isPickup || $order->delivery()->exists()) {
                return;
            }

            $order->loadMissing(['vendor', 'user']);
            $address = $order->address_snapshot ?? [];

            $delivery = $order->delivery()->create([
                'driver_profile_id' => null,
                'targeted_driver_profile_id' => $target?->id,
                'vendor_id' => $order->vendor_id,
                'zone_id' => $order->zone_id,
                'status' => DeliveryStatus::Assigned->value,
                'fee' => (int) $order->delivery_fee + (int) $order->approach_fee,
                'partner_amount' => (int) ($order->financials?->delivery_partner_amount ?? 0),
                'pickup_latitude' => $order->vendor?->pickup_latitude ?? $order->vendor?->latitude,
                'pickup_longitude' => $order->vendor?->pickup_longitude ?? $order->vendor?->longitude,
                'dropoff_latitude' => $address['latitude'] ?? null,
                'dropoff_longitude' => $address['longitude'] ?? null,
                'dropoff_landmark' => $address['landmark'] ?? null,
                'dropoff_phone' => $address['contact_phone'] ?? $order->user?->phone,
                'pickup_coordinate_source' => $order->vendor?->coordinate_source
                    ?? $order->vendor?->location_source
                    ?? 'map',
                'pickup_precision_m' => $order->vendor?->precision_m,
                'coordinate_source' => $address['coordinate_source'] ?? $address['location_source'] ?? 'manual',
                'precision_m' => $address['precision_m'] ?? null,
                'needs_review' => (bool) ($address['needs_review'] ?? false),
                ...GeoFields::placeColumns(is_array($address['place'] ?? null) ? $address['place'] : []),
                'assigned_at' => now(),
            ]);

            // PIN remis par le vendeur au livreur pour prouver la collecte.
            $this->confirmationCodes->generate($delivery, 'delivery', 'pickup_code');
        });

        if ($isPickup) {
            return $order->fresh(['statusHistory', 'delivery']);
        }

        $this->driverSelection->markOfferedForOrder($order);

        if ($target?->user !== null) {
            $this->notifications->notifyEvent('delivery.offered', [$target->user], [
                'reference' => $order->reference,
                'order_id' => $order->id,
                'delivery_id' => $order->delivery()->value('id'),
            ]);
        }

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /**
     * Retrait sur place : le client présente son code au vendeur, qui valide
     * la remise effective. La commande passe en livrée et les fonds sont libérés.
     */
    public function confirmPickupByClient(Order $order, ?string $confirmationCode, ?string $actorId = null): Order
    {
        if ($order->fulfillment_method !== FulfillmentMethod::Pickup) {
            throw new DomainException('order.not_pickup', 'Cette commande n\'est pas à retirer sur place.', 422);
        }

        if ($order->status !== OrderStatus::Ready) {
            throw new DomainException('order.pickup_not_ready', 'La commande n\'est pas encore prête pour le retrait.', 409);
        }

        $this->confirmationCodes->validate($order, $confirmationCode, 'order');

        DB::transaction(function () use ($order, $actorId): void {
            $order->update(['status' => OrderStatus::PickedUp->value]);
            $this->logTransition($order, OrderStatus::Ready, OrderStatus::PickedUp, 'client', $actorId, 'Code de retrait validé');

            $isCash = (bool) $order->payment_method?->isCash();

            $order->update([
                'status' => OrderStatus::Delivered->value,
                'delivered_at' => now(),
                'delivery_confirmed_at' => $isCash ? null : now(),
                'auto_confirm_at' => null,
            ]);

            $this->logTransition($order, OrderStatus::PickedUp, OrderStatus::Delivered, 'client', $actorId, 'Colis récupéré sur place');

            if (! $isCash) {
                $this->finance->releaseOrderFunds($order->fresh(['financials', 'vendor', 'delivery.driverProfile']));
            }

            $this->confirmationCodes->markConfirmed($order);
        });

        $this->notifications->notifyEvent('order.delivered', [$order->user], [
            'reference' => $order->reference,
            'order_id' => $order->id,
            'image_url' => $this->firstItemImageUrl($order),
        ]);

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /**
     * Détermine le livreur visé pour la course : choix vendeur (override) sinon
     * le favori exprimé par le client à la commande.
     */
    private function resolveTargetDriver(Order $order, ?string $targetDriverProfileId, bool $overrideDriver): ?DriverProfile
    {
        // Une demande explicite du client reste prioritaire sur le choix du
        // vendeur : elle a été enregistrée après le paiement et attend l'offre.
        if (DriverAssignmentRequest::query()
            ->where('assignable_type', Order::class)
            ->where('assignable_id', $order->id)
            ->where('status', DriverAssignmentRequestStatus::Pending->value)
            ->exists()) {
            return $order->preferred_driver_profile_id !== null
                ? DriverProfile::find($order->preferred_driver_profile_id)
                : null;
        }

        if (! $overrideDriver) {
            return $order->preferred_driver_profile_id !== null
                ? DriverProfile::find($order->preferred_driver_profile_id)
                : null;
        }

        if ($targetDriverProfileId === null) {
            return null;
        }

        $order->loadMissing('vendor.user');

        if ($order->vendor?->user === null) {
            throw new DomainException('order.vendor_missing', 'Boutique introuvable.', 404);
        }

        return $this->favoriteDrivers->acceptedDriverFor($order->vendor->user, $targetDriverProfileId);
    }

    /** Un livreur accepte la course (ready → assigned). */
    public function assignDriver(Order $order, string $driverProfileId, ?string $actorId = null): Order
    {
        $this->assertTransition($order, OrderStatus::Assigned);

        $from = $order->status;

        // Cahier v1.0 (cash) : le livreur doit avoir un flottant suffisant pour
        // garantir l'encaissement avant de se voir proposer/accepter la course.
        $driver = DriverProfile::find($driverProfileId);

        if ($order->payment_method?->isCash() && ($driver === null || ! $this->cash->hasCoverage($driver, $order->fresh()))) {
            throw new DomainException(
                'cash.insufficient_float',
                'Flottant insuffisant pour accepter cette commande payée en espèces ('.(int) $order->total.' F requis).',
                409,
            );
        }

        if (! $order->payment_method?->isCash()
            && $order->approach_payment_method?->isCash()
            && ! $order->approachIsPaid()
            && ($driver === null || ! $this->cash->hasFloat($driver, (int) $order->approach_fee))) {
            throw new DomainException(
                'approach.cash_insufficient_float',
                'Flottant insuffisant pour encaisser les frais d\'approche en espèces ('.(int) $order->approach_fee.' F requis).',
                409,
            );
        }

        $order->update(['status' => OrderStatus::Assigned->value]);

        if ($order->delivery->exists()) {
            $order->delivery->update([
                'driver_profile_id' => $driverProfileId,
                'targeted_driver_profile_id' => null,
                'status' => DeliveryStatus::Assigned->value,
                'assigned_at' => now(),
            ]);
        }

        $this->logTransition($order, $from, OrderStatus::Assigned, 'driver', $actorId, null);

        // Le livreur n'est connu qu'à l'assignation : on crédite sa part en attente
        // et on fige son segment de livraison.
        if ($driver !== null) {
            $delivery = $order->fresh('delivery')->delivery;

            if ($delivery !== null) {
                $this->assignments->start($delivery, $driver);
            } else {
                $this->finance->creditDriverForDelivery($order, $driver);
            }
        }

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /**
     * Le livreur décline la course après l'avoir acceptée mais avant de
     * démarrer vers la collecte : la commande redevient disponible.
     */
    public function releaseDriverBeforePickup(Order $order, ?string $actorId = null, ?string $reason = null): Order
    {
        $this->assertTransition($order, OrderStatus::Ready);

        $from = $order->status;

        $order->update(['status' => OrderStatus::Ready->value]);

        $this->logTransition(
            $order,
            $from,
            OrderStatus::Ready,
            'driver',
            $actorId,
            $reason !== null && $reason !== '' ? 'Livreur décliné avant collecte : '.$reason : 'Livreur décliné avant collecte',
        );

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /** Le livreur récupère le colis (assigned → picked_up). */
    public function markPickedUp(Order $order, ?string $actorId = null): Order
    {
        $this->assertTransition($order, OrderStatus::PickedUp);

        $from = $order->status;

        $order->update(['status' => OrderStatus::PickedUp->value]);

        if ($order->delivery->exists()) {
            $order->delivery->update([
                'status' => DeliveryStatus::PickedUp->value,
                'picked_up_at' => now(),
            ]);
        }

        $this->logTransition($order, $from, OrderStatus::PickedUp, 'driver', $actorId, null);

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /** Le livreur démarre la course vers le client (picked_up → in_delivery). */
    public function markInDelivery(Order $order, ?string $actorId = null): Order
    {
        $this->assertTransition($order, OrderStatus::InDelivery);

        $from = $order->status;

        $order->update(['status' => OrderStatus::InDelivery->value]);

        if ($order->delivery->exists()) {
            $order->delivery->update(['status' => DeliveryStatus::InDelivery->value]);
        }

        $this->logTransition($order, $from, OrderStatus::InDelivery, 'driver', $actorId, null);

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /**
     * Le livreur confirme la livraison avec le code fourni par le client.
     *
     * Aucun séquestre n'est libéré sans code valide. Le code est à usage
     * unique, expire et bloque après trop de tentatives.
     */
    public function markDelivered(Order $order, ?string $confirmationCode = null, ?string $actorId = null): Order
    {
        $this->assertTransition($order, OrderStatus::Delivered);

        $this->confirmationCodes->validate($order, $confirmationCode, 'order');

        $from = $order->status;
        $isCash = (bool) $order->payment_method?->isCash();

        DB::transaction(function () use ($order, $from, $actorId, $isCash): void {
            $order->update([
                'status' => OrderStatus::Delivered->value,
                'delivered_at' => now(),
                'auto_confirm_at' => null,
            ]);

            if ($order->delivery->exists()) {
                $order->delivery->update([
                    'status' => DeliveryStatus::Delivered->value,
                    'delivered_at' => now(),
                ]);
            }

            $this->logTransition($order, $from, OrderStatus::Delivered, 'driver', $actorId, 'Code de confirmation validé');

            if ($order->delivery !== null) {
                $this->assignments->completeActive($order->delivery);
            }

            if ($isCash) {
                // Commande cash : le livreur encaisse sur place, le règlement est
                // immédiat (flottant débité, parts vendeur/livreur payées).
                if ($order->delivery?->driverProfile) {
                    $this->cash->settle($order->fresh('financials'), $order->delivery->driverProfile);
                }
            } else {
                // Paiement en ligne déjà encaissé : le code validé libère les
                // séquestres vendeur + livreur et crédite la plateforme.
                $order->update([
                    'delivery_confirmed_at' => now(),
                    'auto_confirm_at' => null,
                ]);

                if ($order->approach_payment_method?->isCash()
                    && ! $order->approachIsPaid()
                    && $order->delivery?->driverProfile !== null) {
                    app(ApproachFeeService::class)->settleCash(
                        $order->fresh('financials'),
                        $order->delivery->driverProfile,
                    );
                }

                $this->finance->releaseOrderFunds($order->fresh(['financials', 'vendor', 'delivery.driverProfile']));
            }

            $this->confirmationCodes->markConfirmed($order);
        });

        $this->notifications->notifyEvent('order.delivered', [$order->user], [
            'reference' => $order->reference,
            'order_id' => $order->id,
            'image_url' => $this->firstItemImageUrl($order),
        ]);

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /**
     * Confirme la réception par le client (ou automatiquement) : libère les
     * séquestres vendeur et livreur. Idempotent.
     */
    public function confirmDelivery(Order $order, string $actorType = 'client', ?string $actorId = null, ?string $confirmationCode = null): Order
    {
        if ($order->status !== OrderStatus::Delivered) {
            throw new DomainException('order.not_delivered', 'Cette commande n\'est pas livrée.', 422);
        }

        if ($order->delivery_confirmed_at !== null) {
            return $order->fresh(['statusHistory', 'delivery']);
        }

        if ($order->disputed_at !== null) {
            throw new DomainException('order.disputed', 'Un litige est en cours sur cette commande.', 409);
        }

        if ($actorType !== 'system') {
            $this->confirmationCodes->validate($order, $confirmationCode, 'order');
        }

        $order->update([
            'delivery_confirmed_at' => now(),
            'auto_confirm_at' => null,
        ]);

        $this->confirmationCodes->markConfirmed($order);

        $this->logTransition($order, OrderStatus::Delivered, OrderStatus::Delivered, $actorType, $actorId, 'Réception confirmée');

        $this->finance->releaseOrderFunds($order);

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /**
     * Ouvre un litige : bloque la libération des soldes jusqu'à décision.
     */
    public function openDispute(Order $order, string $actorType, ?string $actorId, string $reason): Order
    {
        if (! in_array($order->status, [OrderStatus::InDelivery, OrderStatus::Delivered], true)) {
            throw new DomainException('order.cannot_dispute', 'Un litige ne peut être ouvert que sur une commande en livraison ou livrée.', 409);
        }

        if ($order->disputed_at !== null) {
            throw new DomainException('order.already_disputed', 'Un litige est déjà ouvert sur cette commande.', 409);
        }

        $from = $order->status;

        $order->update([
            'status' => OrderStatus::Disputed->value,
            'disputed_at' => now(),
            'dispute_reason' => $reason,
            'auto_confirm_at' => null,
        ]);

        $this->logTransition($order, $from, OrderStatus::Disputed, $actorType, $actorId, $reason);

        return $order->fresh(['statusHistory', 'delivery']);
    }

    /**
     * Décision du back-office sur un litige : libération (« release ») ou
     * remboursement (« refund »).
     */
    public function resolveDispute(Order $order, string $resolution, ?string $actorId = null, ?int $refundAmount = null): Order
    {
        if ($order->status !== OrderStatus::Disputed) {
            throw new DomainException('order.not_disputed', 'Cette commande n\'est pas en litige.', 422);
        }

        if (! in_array($resolution, ['release', 'refund'], true)) {
            throw new DomainException('order.invalid_resolution', 'Décision de litige inconnue.', 422);
        }

        if ($resolution === 'release') {
            $order->update([
                'status' => OrderStatus::Delivered->value,
                'disputed_at' => null,
                'dispute_reason' => null,
                'dispute_resolution' => 'release',
                'delivery_confirmed_at' => now(),
            ]);

            $this->logTransition($order, OrderStatus::Disputed, OrderStatus::Delivered, 'porteuse', $actorId, 'Litige résolu : fonds libérés');

            $this->finance->releaseOrderFunds($order);

            return $order->fresh(['statusHistory', 'delivery']);
        }

        // Remboursement intégral ou partiel : contre-passe les séquestres.
        $statusBefore = OrderStatus::Delivered;

        $order->update(['dispute_resolution' => 'refund']);

        $this->finance->reverseOrderDistribution($order, $actorId);

        $order->update([
            'status' => OrderStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancelled_by' => $actorId,
            'cancellation_reason' => 'Litige résolu : remboursement',
        ]);

        $this->logTransition($order, OrderStatus::Disputed, OrderStatus::Cancelled, 'porteuse', $actorId, 'Litige résolu : remboursement');

        $this->refunds->handleOrderCancellation($order, 'porteuse', $actorId, 'Litige résolu : remboursement', $statusBefore, $refundAmount);

        return $order->fresh(['statusHistory', 'delivery', 'refunds']);
    }

    /**
     * Auto-confirme les livraisons non confirmées dont le délai est écoulé.
     *
     * @return int Nombre de commandes confirmées
     */
    public function autoConfirmDeliveries(): int
    {
        $orders = Order::query()
            ->where('status', OrderStatus::Delivered->value)
            ->whereNull('delivery_confirmed_at')
            ->whereNull('disputed_at')
            ->whereNotNull('auto_confirm_at')
            ->where('auto_confirm_at', '<=', now())
            ->get();

        foreach ($orders as $order) {
            $this->confirmDelivery($order, 'system');
        }

        return $orders->count();
    }

    /**
     * Expire les commandes non payées au-delà de leur délai.
     *
     * @return int Nombre de commandes expirées
     */
    public function expireUnpaidOrders(): int
    {
        $orders = Order::query()
            ->where('status', OrderStatus::AwaitingPayment->value)
            ->where('payment_deadline_at', '<', now())
            ->get();

        foreach ($orders as $order) {
            $this->assertCancellationAllowed($order, 'system');

            $order->update([
                'status' => OrderStatus::Cancelled->value,
                'payment_status' => PaymentStatus::Expired->value,
                'cancelled_at' => now(),
                'cancellation_reason' => 'Paiement non reçu avant la date limite.',
            ]);

            $this->logTransition($order, OrderStatus::AwaitingPayment, OrderStatus::Cancelled, 'system', null, 'paiement expiré');

            if ($order->payment()->exists()) {
                $order->payment->update(['status' => PaymentStatus::Expired->value]);
            }

            $this->restoreStock($order);
        }

        return $orders->count();
    }

    // -----------------------------------------------------------------------
    /**
     * Récupère le taux de commission applicable (surcharge vendeur, taux actif, défaut).
     */
    public function resolveCommissionRate(Vendor $vendor): int
    {
        if (($exceptionRate = $vendor->settings?->commission_exception_rate) !== null) {
            return (int) $exceptionRate;
        }

        $rate = CommissionRate::query()
            ->where('is_active', true)
            ->where('effective_from', '<=', now())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', now()))
            ->orderByDesc('effective_from')
            ->first();

        return $rate !== null
            ? (int) $rate->rate
            : app(PlatformPricingSettings::class)->get('vendor_commission_rate');
    }

    // -----------------------------------------------------------------------
    /**
     * Livreur choisi au checkout : favori accepté en priorité, sinon livreur
     * actif et disponible autour du commerce.
     */
    private function resolveCheckoutDriver(Cart $cart, Vendor $vendor, ?string $driverProfileId, bool $allowNearbyDriver = true): ?DriverProfile
    {
        if ($driverProfileId === null || $driverProfileId === '') {
            return null;
        }

        $driver = DriverProfile::query()->whereKey($driverProfileId)->with('user')->first();

        if ($driver === null) {
            throw new DomainException('order.driver_not_found', 'Livreur introuvable.', 404);
        }

        try {
            return $this->favoriteDrivers->acceptedDriverFor($cart->user, $driverProfileId);
        } catch (DomainException $exception) {
            if (! $allowNearbyDriver) {
                throw $exception;
            }
            // Pas un favori accepté : le checkout permet aussi de choisir un
            // livreur proche parmi ceux proposés par la plateforme.
        }

        $pickupLatitude = $vendor->pickup_latitude ?? $vendor->latitude;
        $pickupLongitude = $vendor->pickup_longitude ?? $vendor->longitude;

        if ($pickupLatitude === null || $pickupLongitude === null) {
            throw new DomainException(
                'order.pickup_location_required',
                'La position du commerce est indisponible pour calculer les frais d\'approche.',
                422,
            );
        }

        $this->driverSelection->assertSelectableAt($driver, (float) $pickupLatitude, (float) $pickupLongitude);

        return $driver;
    }

    /**
     * @return array{fee: int, distance_km: ?float, snapshot: ?array<string, mixed>}
     */
    private function approachQuote(Vendor $vendor, ?DriverProfile $driver): array
    {
        if ($driver === null) {
            return ['fee' => 0, 'distance_km' => null, 'snapshot' => null];
        }

        $quote = $this->delivery->approachQuote($driver, $vendor);

        return [
            'fee' => (int) $quote['fee'],
            'distance_km' => $quote['distance_km'],
            'snapshot' => $quote['snapshot'],
        ];
    }

    /**
     * @param  array{address?: Address, addressData?: array<string, mixed>, driver_profile_id?: string|null}  $options
     * @return array{fee: int, zone_id: string|null, rate_snapshot: array<string, mixed>, distance_km: ?float, distance_method: ?string, precision_low: bool, place: ?array<string, mixed>, price_basis: string, needs_pickup_pin: bool}
     */
    private function deliveryQuote(Cart $cart, array $options): array
    {
        $addressData = GeoFields::forPricing($this->extractAddressData($options));

        try {
            $point = GeoFields::resolveCoordinates($addressData);
        } catch (ValidationException $exception) {
            throw new DomainException(
                'order.delivery.position_required',
                'Position manquante : placez un repère sur la carte avant de commander.',
                422,
            );
        }

        $addressData['latitude'] = $point['latitude'];
        $addressData['longitude'] = $point['longitude'];
        $meta = GeoFields::coordinateMeta($point);

        try {
            $quote = $this->delivery->quoteForVendor($cart->vendor, $addressData);
            $snapshot = $this->delivery->snapshotForOrder($quote);
            $snapshot = array_merge($snapshot, $meta, [
                'resolved_from' => $point['resolved_from'],
                'place' => $addressData['place'] ?? null,
                'vendor_place' => GeoFields::placePayload($cart->vendor),
            ]);

            return [
                'fee' => $quote['delivery_fee'],
                'zone_id' => $quote['zone']?->id,
                'distance_km' => $quote['distance_km'],
                'distance_method' => $quote['distance_method'] ?? null,
                'precision_low' => $meta['precision_low'],
                'place' => $addressData['place'] ?? null,
                'price_basis' => $quote['price_basis'],
                'needs_pickup_pin' => $quote['needs_pickup_pin'],
                'rate_snapshot' => $snapshot,
            ];
        } catch (DomainException $e) {
            throw new DomainException('order.'.$e->errorCode, $e->getMessage(), $e->status);
        }
    }

    /**
     * @param  array{address?: Address, addressData?: array<string, mixed>}  $options
     * @return array{city: ?string, area: ?string, address_text: ?string, latitude: float|string|null, longitude: float|string|null}
     */
    private function extractAddressData(array $options): array
    {
        if (isset($options['address']) && $options['address'] instanceof Address) {
            return $options['address']->toHierarchy();
        }

        $data = $options['addressData'] ?? [];

        return [
            'city' => $data['city'] ?? null,
            'area' => $data['area'] ?? null,
            'address_text' => $data['address_text'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'country_code' => $data['country_code'] ?? null,
            'coordinate_source' => $data['coordinate_source'] ?? $data['location_source'] ?? null,
            'gps_accuracy_m' => $data['gps_accuracy_m'] ?? null,
            'precision_m' => $data['precision_m'] ?? null,
            'needs_review' => (bool) ($data['needs_review'] ?? false),
            'place' => $data['place'] ?? null,
        ];
    }

    /**
     * Normalise le mode de paiement (online | cash) — cahier v1.0.
     */
    private function normalizePaymentMethod(string $value): PaymentMethod
    {
        return PaymentMethod::tryFrom($value) ?? PaymentMethod::Online;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotAddress(Address $address, ?string $notes): array
    {
        $hierarchy = $address->toHierarchy();
        $place = $hierarchy['place'] ?? [];
        $meta = GeoFields::coordinateMeta([
            'source' => $hierarchy['coordinate_source'] ?? 'manual',
            'precision_m' => $hierarchy['precision_m'] ?? 0,
        ]);

        return [
            'label' => $address->label,
            'full_address' => $address->full_address,
            'landmark' => $address->landmark,
            'contact_phone' => $address->contact_phone,
            'city' => $address->city,
            'area' => $address->area,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
            'zone_id' => $address->zone_id,
            'notes' => $notes,
            'place' => $place,
            ...GeoFields::placeColumns($place),
            ...$meta,
        ];
    }

    private function assertCartOpen(Cart $cart): void
    {
        if (! $cart->isOpen()) {
            throw new DomainException('order.cart_closed', 'Le panier est fermé ou expiré.', 422);
        }
    }

    private function assertVendorSellable(Vendor $vendor): void
    {
        if (! $vendor->isOpenNow()) {
            throw new DomainException('order.vendor_closed', 'Cette boutique est actuellement fermée.', 422);
        }
    }

    /**
     * @param  Collection<int, CartItem>  $items
     */
    private function assertItemsOrderable($items): void
    {
        foreach ($items as $item) {
            if (! $item->product->isOrderable()) {
                throw new DomainException('order.product_unavailable', 'Un article du panier n\'est plus disponible ('.$item->product->name.').', 422);
            }
        }
    }

    /**
     * @param  Collection<int, CartItem>  $items
     */
    private function assertItemsStocked($items): void
    {
        foreach ($items as $item) {
            if ($item->product->stock_qty !== null && $item->product->stock_qty < $item->quantity) {
                throw new DomainException('order.insufficient_stock', 'Stock insuffisant pour '.$item->product->name.'.', 422);
            }
        }
    }

    /** Matrice des annulations par acteur et par statut (J12 §3). */
    private const CANCELLATION_MATRIX = [
        'client' => ['draft', 'awaiting_payment', 'paid', 'accepted', 'preparing', 'ready', 'assigned'],
        'vendor' => ['paid', 'accepted', 'preparing', 'ready'],
        'porteuse' => ['draft', 'awaiting_payment', 'paid', 'accepted', 'preparing', 'ready', 'assigned', 'picked_up', 'in_delivery', 'delivered'],
        'system' => ['awaiting_payment'],
    ];

    private function assertCancellationAllowed(Order $order, string $actorType): void
    {
        $allowed = self::CANCELLATION_MATRIX[$actorType] ?? [];

        if (! in_array($order->status->value, $allowed, true)) {
            throw new DomainException('order.cannot_cancel', 'Cette commande ne peut pas être annulée à ce stade.', 409);
        }
    }

    private function requireCancellationReason(?string $reason): string
    {
        $reason = trim((string) $reason);

        if ($reason === '') {
            throw new DomainException('order.reason_required', 'Le motif de l\'annulation est obligatoire.', 422);
        }

        return $reason;
    }

    private function markCancelled(Order $order, ?string $actorId, ?string $reason, string $actorType): void
    {
        $from = $order->status;

        $order->update([
            'status' => OrderStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancelled_by' => $actorId,
            'cancellation_reason' => $reason,
        ]);

        $this->logTransition($order, $from, OrderStatus::Cancelled, $actorType, $actorId, $reason);

        $this->cancelDelivery($order);

        // Contre-passe les séquestres non encore libérés (commande payée annulée).
        $this->finance->reverseOrderDistribution($order, $actorId);

        if ($order->payment()->exists() && in_array($order->payment->status, [PaymentStatus::Initiated, PaymentStatus::Pending], true)) {
            $order->payment->update(['status' => PaymentStatus::Cancelled->value]);
        }
    }

    /**
     * Clôt la course éventuellement ouverte : le livreur ne doit plus pouvoir
     * accepter ou poursuivre une commande annulée.
     */
    private function cancelDelivery(Order $order): void
    {
        $delivery = $order->delivery()->first();

        if ($delivery === null || in_array($delivery->status, [DeliveryStatus::Delivered, DeliveryStatus::Cancelled], true)) {
            return;
        }

        $from = $delivery->status;

        $delivery->update([
            'status' => DeliveryStatus::Cancelled->value,
            'targeted_driver_profile_id' => null,
        ]);

        $delivery->statusHistory()->create([
            'from_status' => $from->value,
            'to_status' => DeliveryStatus::Cancelled->value,
            'actor' => 'system',
            'reason' => 'Commande annulée',
            'created_at' => now(),
        ]);

        $delivery->assignments()
            ->whereIn('status', [DeliveryAssignment::STATUS_ACTIVE, DeliveryAssignment::STATUS_PENDING_HANDOVER])
            ->update([
                'status' => DeliveryAssignment::STATUS_CANCELLED,
                'completed_at' => now(),
            ]);
    }

    private function assertVendorRefusable(Order $order): void
    {
        if (! in_array($order->status->value, [OrderStatus::AwaitingPayment->value, OrderStatus::Paid->value], true)) {
            throw new DomainException('order.cannot_cancel', 'Cette commande ne peut pas être annulée à ce stade.', 409);
        }
    }

    private function assertTransition(Order $order, OrderStatus $target): void
    {
        $allowed = [
            OrderStatus::AwaitingPayment->value => [OrderStatus::Accepted->value, OrderStatus::Cancelled->value],
            OrderStatus::Paid->value => [OrderStatus::Accepted->value, OrderStatus::Cancelled->value],
            OrderStatus::Accepted->value => [OrderStatus::Preparing->value, OrderStatus::Cancelled->value],
            OrderStatus::Preparing->value => [OrderStatus::Ready->value, OrderStatus::Cancelled->value],
            OrderStatus::Ready->value => [OrderStatus::Assigned->value, OrderStatus::PickedUp->value, OrderStatus::Cancelled->value],
            OrderStatus::Assigned->value => [OrderStatus::Ready->value, OrderStatus::PickedUp->value, OrderStatus::Cancelled->value],
            OrderStatus::PickedUp->value => [OrderStatus::InDelivery->value, OrderStatus::Delivered->value, OrderStatus::Cancelled->value],
            OrderStatus::InDelivery->value => [OrderStatus::Delivered->value, OrderStatus::Cancelled->value],
            OrderStatus::Delivered->value => [OrderStatus::Refunded->value],
        ];

        $from = $order->status->value;

        if (! in_array($target->value, $allowed[$from] ?? [], true)) {
            throw new DomainException('order.invalid_transition', 'Transition de statut non autorisée ('.$from.' → '.$target->value.').', 409);
        }
    }

    private function logTransition(Order $order, ?OrderStatus $from, OrderStatus $to, ?string $actorType, ?string $actorId, ?string $reason): void
    {
        $order->statusHistory()->create([
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    /** Photo du premier article de la commande (aperçu notification). */
    private function firstItemImageUrl(Order $order): ?string
    {
        $item = $order->items()->with('product')->first();

        $path = $item?->product?->image_main;

        if ($path === null || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return Storage::disk('public')->url($path);
    }

    /** Restaure le stock des articles déduits lors de la création. */
    private function restoreStock(Order $order): void
    {
        foreach ($order->items as $item) {
            if ($item->product_id !== null) {
                $this->catalog->adjustStock($item->product, $item->quantity, 'order_cancelled', 'order', $order->id);
            }
        }
    }

    /**
     * Retrait sur place : le client ne règle que la valeur des produits.
     * Aucun frais de livraison, d'approche ni de service n'est facturé.
     *
     * @param  array<string, int>  $breakdown
     * @return array<string, int>
     */
    private function withoutDeliveryCosts(array $breakdown, int $subtotal): array
    {
        $breakdown['delivery_fee'] = 0;
        $breakdown['approach_fee'] = 0;
        $breakdown['delivery_total'] = 0;
        $breakdown['service_fee'] = 0;
        $breakdown['payment_fee'] = 0;
        $breakdown['delivery_commission_amount'] = 0;
        $breakdown['delivery_partner_amount'] = 0;
        $breakdown['base_partner_amount'] = 0;
        $breakdown['approach_partner_amount'] = 0;
        $breakdown['platform_amount'] = $breakdown['commission_amount'];
        $breakdown['total_client'] = $subtotal;

        return $breakdown;
    }

    private function generateReference(): string
    {
        do {
            $reference = 'BEN-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Order::where('reference', $reference)->exists());

        return $reference;
    }
}
