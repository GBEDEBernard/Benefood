<?php

namespace App\Services;

use App\Enums\ParcelStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Exceptions\DomainException;
use App\Models\DriverProfile;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Service colis (cahier de conception v1.0, phase 3) : création, tarification
 * par distance, frais fixe de création payé par l'expéditeur, validation du
 * paiement, attribution à un livreur et libération des fonds (80 % livreur /
 * 20 % plateforme sur la livraison).
 */
class ParcelService
{
    public function __construct(
        private readonly ParcelPricingService $pricing,
        private readonly DeliveryPricingService $delivery,
        private readonly FinanceService $finance,
        private readonly NotificationService $notifications,
        private readonly FavoriteDriverService $favoriteDrivers,
        private readonly CashService $cash,
        private readonly RefundService $refunds,
        private readonly ConfirmationCodeService $confirmationCodes,
        private readonly DriverAvailabilityService $availability,
        private readonly DriverSelectionService $driverSelection,
        private readonly ParcelReassignmentService $reassignments,
    ) {}

    /**
     * Devis d'un colis A → B (distance + répartition).
     *
     * @param  array<string, mixed>  $pickup
     * @param  array<string, mixed>  $dropoff
     * @return array<string, mixed>
     */
    public function quote(array $pickup, array $dropoff): array
    {
        $distance = $this->delivery->billableDistanceKm(
            $pickup['latitude'] ?? null,
            $pickup['longitude'] ?? null,
            $dropoff['latitude'] ?? null,
            $dropoff['longitude'] ?? null,
        );

        $quote = $this->pricing->quote($distance['distance_km'] ?? null);
        $quote['distance_method'] = $distance['method'] ?? null;
        $quote['distance_provider'] = $distance['provider'] ?? null;
        $quote['pricing_snapshot']['distance_method'] = $distance['method'] ?? null;
        $quote['pricing_snapshot']['distance_provider'] = $distance['provider'] ?? null;

        return $quote;
    }

    /**
     * Crée un colis et son paiement en attente.
     *
     * @param  array<string, mixed>  $pickup
     * @param  array<string, mixed>  $dropoff
     */
    public function create(
        User $client,
        array $pickup,
        array $dropoff,
        ?string $description = null,
        ?string $targetedDriverProfileId = null,
        string $paymentMethod = 'online',
    ): Parcel {
        $breakdown = $this->quote($pickup, $dropoff);

        $method = PaymentMethod::from($paymentMethod);
        $isCash = $method->isCash();

        $targetedDriver = $targetedDriverProfileId !== null
            ? $this->favoriteDrivers->acceptedDriverFor($client, $targetedDriverProfileId)
            : null;

        $approachQuote = $targetedDriver !== null
            ? $this->delivery->approachQuoteForPoint(
                $targetedDriver,
                isset($pickup['latitude']) ? (float) $pickup['latitude'] : null,
                isset($pickup['longitude']) ? (float) $pickup['longitude'] : null,
            )
            : null;
        $approachFee = (int) ($approachQuote['fee'] ?? 0);
        $approachCommission = (int) round($approachFee * (int) $breakdown['commission_rate'] / 100);
        $approachPartner = $approachFee - $approachCommission;
        $totalAmount = (int) $breakdown['total_amount'] + $approachFee;
        $approachPaid = $targetedDriver !== null && $approachFee === 0;

        $confirmationCode = null;

        $parcel = DB::transaction(function () use ($client, $pickup, $dropoff, $description, $breakdown, $targetedDriver, $method, $isCash, $approachQuote, $approachFee, $approachCommission, $approachPartner, $totalAmount, $approachPaid, &$confirmationCode): Parcel {
            /** @var Parcel $parcel */
            $parcel = Parcel::create([
                'reference' => $this->generateReference(),
                'user_id' => $client->id,
                'targeted_driver_profile_id' => $targetedDriver?->id,
                'status' => ($isCash ? ParcelStatus::Paid : ParcelStatus::AwaitingPayment)->value,
                'payment_status' => ($isCash ? PaymentStatus::Pending : PaymentStatus::Initiated)->value,
                'payment_method' => $method->value,
                'currency' => config('beninfood.currency', 'XOF'),
                'description' => $description,
                'pickup_snapshot' => $pickup,
                'dropoff_snapshot' => $dropoff,
                'distance_km' => $breakdown['distance_km'],
                'delivery_fee' => $breakdown['delivery_fee'],
                'creation_fee' => $breakdown['creation_fee'],
                'pricing_snapshot' => $breakdown['pricing_snapshot'],
                'commission_rate' => $breakdown['commission_rate'],
                'commission_amount' => $breakdown['commission_amount'],
                'partner_amount' => (int) $breakdown['partner_amount'] + $approachPartner,
                'platform_amount' => (int) $breakdown['platform_amount'] + $approachCommission,
                'approach_fee' => $approachFee,
                'approach_distance_km' => $approachQuote['distance_km'] ?? null,
                'approach_pricing_snapshot' => $approachQuote['snapshot'] ?? null,
                'approach_commission_amount' => $approachCommission,
                'approach_partner_amount' => $approachPartner,
                'approach_payment_method' => $targetedDriver !== null ? $method->value : null,
                'approach_payment_status' => $targetedDriver !== null
                    ? ($approachPaid ? PaymentStatus::Confirmed->value : PaymentStatus::Pending->value)
                    : null,
                'approach_driver_profile_id' => $targetedDriver?->id,
                'approach_paid_at' => $approachPaid ? now() : null,
                'payment_deadline_at' => $isCash ? null : now()->addMinutes((int) config('beninfood.orders.payment_deadline_minutes', 15)),
            ]);

            if (! $isCash) {
                $parcel->payment()->create([
                    'reference' => 'PAY-'.Str::upper(Str::random(12)),
                    'purpose' => PaymentPurpose::Parcel->value,
                    'gateway' => 'fedapay',
                    'amount' => $totalAmount,
                    'status' => PaymentStatus::Initiated->value,
                    'expires_at' => $parcel->payment_deadline_at,
                ]);
            }

            $this->logTransition(
                $parcel,
                ParcelStatus::AwaitingPayment,
                $parcel->status,
                'system',
                null,
                $isCash ? 'Paiement à la livraison (espèces)' : null,
            );

            $confirmationCode = $this->confirmationCodes->generate($parcel, 'parcel');

            return $parcel->fresh(['payment']);
        });

        if ($confirmationCode !== null) {
            $this->notifications->notifyEvent('parcel.confirmation_code', [$client], [
                'reference' => $parcel->reference,
                'parcel_id' => $parcel->id,
                'code' => $confirmationCode,
            ]);
        }

        if ($isCash && $targetedDriver?->user !== null) {
            $this->notifications->notifyEvent('parcel.offered', [$targetedDriver->user], [
                'reference' => $parcel->reference,
                'parcel_id' => $parcel->id,
            ]);
        }

        return $parcel;
    }

    /** Confirme le paiement du colis (awaiting_payment → paid). */
    public function confirmPayment(Parcel $parcel, int $amount): Parcel
    {
        if ($parcel->isCash()) {
            throw new DomainException('parcel.cash_not_online', 'Ce colis est payé en espèces à la livraison.', 422);
        }

        if (! $parcel->status->isAwaitingPayment()) {
            throw new DomainException('parcel.payment_not_expected', 'Ce colis n\'attend pas de paiement.', 422);
        }

        $parcel->update([
            'status' => ParcelStatus::Paid->value,
            'payment_status' => PaymentStatus::Confirmed->value,
        ]);

        $parcel->payment?->update([
            'status' => PaymentStatus::Confirmed->value,
            'paid_at' => now(),
        ]);

        if ($parcel->approach_payment_method === PaymentMethod::Online && ! $parcel->approachIsPaid()) {
            $parcel->update([
                'approach_payment_status' => PaymentStatus::Confirmed->value,
                'approach_paid_at' => now(),
            ]);
        }

        $this->logTransition($parcel, ParcelStatus::AwaitingPayment, ParcelStatus::Paid, 'system', null, 'Paiement confirmé');

        $this->finance->recordParcelPayment($parcel->fresh());

        if ($parcel->targeted_driver_profile_id !== null) {
            $parcel->loadMissing('targetedDriverProfile.user');
            $driverUser = $parcel->targetedDriverProfile?->user;

            if ($driverUser !== null) {
                $this->notifications->notifyEvent('parcel.offered', [$driverUser], [
                    'reference' => $parcel->reference,
                    'parcel_id' => $parcel->id,
                ]);
            }
        }

        return $parcel->fresh(['payment', 'statusHistory']);
    }

    /** Un livreur accepte le colis (paid → assigned) et sa part est séquestrée. */
    public function assignDriver(Parcel $parcel, DriverProfile $driver, ?string $actorId = null): Parcel
    {
        $this->assertTransition($parcel, ParcelStatus::Assigned);
        $this->availability->assertCanAccept($driver);

        $platformDue = (int) $parcel->platform_amount + (int) $parcel->creation_fee;

        if ($parcel->isCash() && ! $this->cash->hasFloat($driver, $platformDue)) {
            throw new DomainException(
                'parcel.cash_insufficient_float',
                'Flottant insuffisant pour accepter ce colis payé en espèces ('.$platformDue.' F requis).',
                409,
            );
        }

        $from = $parcel->status;

        $parcel->update([
            'status' => ParcelStatus::Assigned->value,
            'driver_profile_id' => $driver->id,
            'targeted_driver_profile_id' => null,
            'assigned_at' => now(),
        ]);

        // Colis en ligne : la part livreur (prix de livraison brut) est séquestrée
        // ici. En espèces, aucune somme n'est prélevée en amont : elle sera portée
        // par le flottant.
        if (! $parcel->isCash()) {
            $this->finance->creditPending(
                $this->finance->walletFor($driver),
                (int) $parcel->delivery_fee + (int) $parcel->approach_fee,
                'parcel_driver_credit',
                $parcel->id,
                'Prix de livraison colis (en attente) — '.$parcel->reference,
            );
        }

        $this->logTransition($parcel, $from, ParcelStatus::Assigned, 'driver', $actorId, null);

        return $parcel->fresh(['driverProfile.user', 'statusHistory']);
    }

    /**
     * Acceptation d'une offre colis avec verrouillage (double affectation
     * impossible) et clôture de la demande ciblée éventuelle.
     */
    public function acceptOffer(Parcel $parcel, DriverProfile $driver): Parcel
    {
        return DB::transaction(function () use ($parcel, $driver): Parcel {
            $locked = Parcel::query()->whereKey($parcel->id)->lockForUpdate()->firstOrFail();
            $lockedDriver = DriverProfile::query()->whereKey($driver->id)->lockForUpdate()->firstOrFail();

            $this->assertOfferOpen($locked, $lockedDriver);

            $locked = $this->assignDriver($locked, $lockedDriver, $lockedDriver->user_id);
            $this->driverSelection->markAccepted($locked, $lockedDriver);

            return $locked;
        });
    }

    /**
     * Refus d'une offre colis : la demande ciblée est close et le colis reste
     * disponible pour les autres livreurs.
     */
    public function declineOffer(Parcel $parcel, DriverProfile $driver, ?string $reason = null): Parcel
    {
        return DB::transaction(function () use ($parcel, $driver, $reason): Parcel {
            $locked = Parcel::query()->whereKey($parcel->id)->lockForUpdate()->firstOrFail();
            $lockedDriver = DriverProfile::query()->whereKey($driver->id)->lockForUpdate()->firstOrFail();

            if ($locked->driver_profile_id !== null) {
                if ($locked->driver_profile_id !== $lockedDriver->id) {
                    throw new DomainException('parcel.not_owned', 'Ce colis ne vous appartient pas.', 404);
                }

                if ($locked->status !== ParcelStatus::Assigned) {
                    throw new DomainException(
                        'parcel.decline_not_allowed',
                        'Vous ne pouvez plus décliner après avoir démarré vers la collecte. Signalez un incident.',
                        409,
                    );
                }

                $grossAmount = (int) $locked->delivery_fee + (int) $locked->approach_fee;

                if (! $locked->isCash() && $grossAmount > 0) {
                    $this->finance->debitPending(
                        $this->finance->walletFor($lockedDriver),
                        $grossAmount,
                        'parcel_driver_release',
                        $locked->id,
                        'Colis libéré avant collecte — '.$locked->reference,
                    );
                }

                $locked->update([
                    'status' => ParcelStatus::Paid->value,
                    'driver_profile_id' => null,
                    'targeted_driver_profile_id' => null,
                    'assigned_at' => null,
                ]);

                $this->driverSelection->markRefused($locked->fresh(), $lockedDriver, $reason);

                $this->logTransition(
                    $locked,
                    ParcelStatus::Assigned,
                    ParcelStatus::Paid,
                    'driver',
                    $lockedDriver->user_id,
                    $reason !== null && $reason !== '' ? 'Colis décliné avant collecte : '.$reason : 'Colis décliné avant collecte',
                );

                return $locked->fresh(['driverProfile.user', 'statusHistory']);
            }

            $this->assertOfferOpen($locked, $lockedDriver);

            $this->driverSelection->markRefused($locked, $lockedDriver, $reason);

            $this->logTransition(
                $locked,
                ParcelStatus::Paid,
                ParcelStatus::Paid,
                'driver',
                $lockedDriver->user_id,
                $reason !== null && $reason !== '' ? 'Colis décliné : '.$reason : 'Colis décliné par le livreur',
            );

            return $locked->fresh(['driverProfile.user', 'statusHistory']);
        });
    }

    private function assertOfferOpen(Parcel $parcel, DriverProfile $driver): void
    {
        if ($parcel->driver_profile_id !== null) {
            throw new DomainException('parcel.not_available', 'Ce colis a déjà été pris en charge.', 409);
        }

        if ($parcel->status !== ParcelStatus::Paid) {
            throw new DomainException('parcel.not_available', 'Ce colis n\'est plus disponible.', 409);
        }

        if ($parcel->targeted_driver_profile_id !== null && $parcel->targeted_driver_profile_id !== $driver->id) {
            throw new DomainException('parcel.reserved', 'Ce colis est réservé à un autre livreur.', 409);
        }

        if ($parcel->hasApproachFee()
            && $parcel->approach_payment_method?->isOnline()
            && ! $parcel->approachIsPaid()) {
            throw new DomainException(
                'parcel.approach_pending',
                'Les frais d\'approche doivent être réglés avant de prendre ce colis.',
                409,
            );
        }
    }

    public function markEnRoutePickup(Parcel $parcel, ?string $actorId = null): Parcel
    {
        return $this->transition($parcel, ParcelStatus::EnRoutePickup, 'driver', $actorId);
    }

    public function markPickedUp(Parcel $parcel, ?string $actorId = null): Parcel
    {
        return $this->transition($parcel, ParcelStatus::PickedUp, 'driver', $actorId, ['picked_up_at' => now()]);
    }

    public function markInDelivery(Parcel $parcel, ?string $actorId = null): Parcel
    {
        return $this->transition($parcel, ParcelStatus::InDelivery, 'driver', $actorId);
    }

    /** Encaisse l'approche cash d'un colis payé en ligne (débit flottant). */
    private function settleCashApproach(Parcel $parcel, DriverProfile $driver): void
    {
        if (! $parcel->approach_payment_method?->isCash()
            || $parcel->approachIsPaid()
            || ! $parcel->hasApproachFee()) {
            return;
        }

        if (! $this->cash->hasFloat($driver, (int) $parcel->approach_fee)) {
            throw new DomainException(
                'approach.cash_insufficient_float',
                'Flottant insuffisant pour encaisser les frais d\'approche ('.(int) $parcel->approach_fee.' F requis).',
                409,
            );
        }

        $this->cash->debitFloat(
            $driver,
            (int) $parcel->approach_fee,
            'parcel_approach_cash',
            $parcel->id,
            'Frais d\'approche cash colis — '.$parcel->reference,
        );

        $parcel->update([
            'approach_payment_status' => PaymentStatus::Confirmed->value,
            'approach_paid_at' => now(),
        ]);
    }

    /**
     * Livraison confirmée par le code du destinataire : la part livreur
     * devient retirable et la commission plateforme est encaissée.
     */
    public function markDelivered(Parcel $parcel, ?string $confirmationCode = null, ?string $actorId = null): Parcel
    {
        $this->confirmationCodes->validate($parcel, $confirmationCode, 'parcel');

        $parcel = DB::transaction(function () use ($parcel, $actorId): Parcel {
            $parcel = $this->transition($parcel, ParcelStatus::Delivered, 'driver', $actorId, ['delivered_at' => now()]);

            $driver = $parcel->driverProfile;

            if ($driver !== null) {
                if ($parcel->assignments()->exists()) {
                    $this->reassignments->completeAssignments($parcel);

                    if ($parcel->isCash()) {
                        $this->cash->debitFloat(
                            $driver,
                            (int) $parcel->platform_amount + (int) $parcel->creation_fee,
                            'parcel_cash_settle',
                            $parcel->id,
                            'Commission et frais de création colis espèces — '.$parcel->reference,
                        );

                        $parcel->update(['payment_status' => PaymentStatus::Confirmed->value]);
                    } elseif ($parcel->approach_payment_method === PaymentMethod::Cash && ! $parcel->approachIsPaid()) {
                        $this->settleCashApproach($parcel, $driver);
                    }

                    $this->finance->releaseParcelAssignments($parcel->fresh('assignments.driverProfile'));
                } elseif ($parcel->isCash()) {
                    // Espèces : le livreur a encaissé les frais ; la commission
                    // plateforme est déduite de son flottant et son gain lui est
                    // crédité directement (aucun séquestre en amont).
                    $this->cash->debitFloat(
                        $driver,
                        (int) $parcel->platform_amount + (int) $parcel->creation_fee,
                        'parcel_cash_settle',
                        $parcel->id,
                        'Commission et frais de création colis espèces — '.$parcel->reference,
                    );

                    $this->finance->creditDriverEarning(
                        $this->finance->walletFor($driver),
                        (int) $parcel->delivery_fee + (int) $parcel->approach_fee,
                        (int) $parcel->commission_amount + (int) $parcel->approach_commission_amount,
                        'parcel_driver_earning',
                        $parcel->id,
                        $parcel->reference,
                    );

                    $parcel->update(['payment_status' => PaymentStatus::Confirmed->value]);
                } else {
                    if ($parcel->approach_payment_method === PaymentMethod::Cash && ! $parcel->approachIsPaid()) {
                        $this->settleCashApproach($parcel, $driver);
                    }

                    $this->finance->releaseDriverEarning(
                        $this->finance->walletFor($driver),
                        (int) $parcel->delivery_fee + (int) $parcel->approach_fee,
                        (int) $parcel->commission_amount + (int) $parcel->approach_commission_amount,
                        'parcel_driver_release',
                        $parcel->id,
                        $parcel->reference,
                    );
                }

                if ($parcel->approach_payment_method === PaymentMethod::Cash && ! $parcel->approachIsPaid()) {
                    $parcel->update([
                        'approach_payment_status' => PaymentStatus::Confirmed->value,
                        'approach_paid_at' => now(),
                    ]);
                }

                $this->finance->recordParcelDelivery($parcel, $driver);
            }

            $this->finance->creditPlatform(
                (int) $parcel->platform_amount + (int) $parcel->creation_fee,
                'parcel_platform_credit',
                $parcel->id,
                'Commission et frais de création — '.$parcel->reference,
            );

            $this->confirmationCodes->markConfirmed($parcel);

            return $parcel->fresh(['driverProfile.user', 'statusHistory']);
        });

        // Notification « colis » dédiée : le mobile ouvre le suivi du colis
        // (et non une commande) via `parcel_id`.
        $this->notifications->notifyEvent('parcel.delivered', [$parcel->user], [
            'reference' => $parcel->reference,
            'parcel_id' => $parcel->id,
        ]);

        return $parcel;
    }

    /** Annule un colis (rembourse si payé) et contre-passe les séquestres. */
    public function cancel(Parcel $parcel, string $actorType, ?string $actorId, string $reason): Parcel
    {
        $allowed = [
            ParcelStatus::AwaitingPayment,
            ParcelStatus::Paid,
            ParcelStatus::Assigned,
            ParcelStatus::EnRoutePickup,
        ];

        if (! in_array($parcel->status, $allowed, true)) {
            throw new DomainException('parcel.cannot_cancel', 'Ce colis ne peut pas être annulé à ce stade.', 409);
        }

        $from = $parcel->status;

        $parcel->update([
            'status' => ParcelStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ]);

        $driver = $parcel->driverProfile;

        // Colis en ligne déjà payé : contre-passe les séquestres internes puis
        // déclenche le remboursement client via la passerelle.
        if (! $parcel->isCash() && $parcel->isPaid()) {
            $grossAmount = (int) $parcel->delivery_fee + (int) $parcel->approach_fee;

            if ($driver !== null && $grossAmount > 0) {
                $this->finance->debitPending(
                    $this->finance->walletFor($driver),
                    $grossAmount,
                    'parcel_driver_reversal',
                    $parcel->id,
                    'Annulation colis — '.$parcel->reference,
                );
            }

            $this->finance->recordParcelCancellation($parcel, $driver, $actorId);
            $this->refunds->handleParcelCancellation($parcel->fresh('payment'), $actorType, $actorId, $reason);
        }

        $this->logTransition($parcel, $from, ParcelStatus::Cancelled, $actorType, $actorId, $reason);

        return $parcel->fresh(['statusHistory']);
    }

    /** Colis payés en attente d'un livreur. @return Collection<int, Parcel> */
    public function availableOffers(?DriverProfile $driver = null): Collection
    {
        $this->driverSelection->expireStale();

        return Parcel::query()
            ->whereNull('driver_profile_id')
            ->where('status', ParcelStatus::Paid->value)
            ->where(function ($query): void {
                $query->where('approach_fee', 0)
                    ->orWhere('approach_payment_status', PaymentStatus::Confirmed->value)
                    ->orWhere('approach_payment_method', PaymentMethod::Cash->value);
            })
            ->when($driver !== null, fn ($query) => $query->where(function ($inner) use ($driver): void {
                $inner->whereNull('targeted_driver_profile_id')
                    ->orWhere('targeted_driver_profile_id', $driver->id);
            }))
            ->orderByDesc('created_at')
            ->get();
    }

    /** Colis du livreur. @return Collection<int, Parcel> */
    public function driverParcels(DriverProfile $driver): Collection
    {
        return Parcel::query()
            ->where('driver_profile_id', $driver->id)
            ->orderByDesc('created_at')
            ->get();
    }

    /** Expire les colis non payés. @return int */
    public function expireUnpaidParcels(): int
    {
        $parcels = Parcel::query()
            ->where('status', ParcelStatus::AwaitingPayment->value)
            ->where('payment_deadline_at', '<', now())
            ->get();

        foreach ($parcels as $parcel) {
            $parcel->update([
                'status' => ParcelStatus::Cancelled->value,
                'payment_status' => PaymentStatus::Expired->value,
                'cancelled_at' => now(),
                'cancellation_reason' => 'Paiement non reçu avant la date limite.',
            ]);

            $parcel->payment?->update(['status' => PaymentStatus::Expired->value]);

            $this->logTransition($parcel, ParcelStatus::AwaitingPayment, ParcelStatus::Cancelled, 'system', null, 'paiement expiré');
        }

        return $parcels->count();
    }

    /** @param array<string, mixed> $extra */
    private function transition(Parcel $parcel, ParcelStatus $target, string $actorType, ?string $actorId, array $extra = []): Parcel
    {
        $this->assertTransition($parcel, $target);

        $from = $parcel->status;

        $parcel->update(array_merge(['status' => $target->value], $extra));

        $this->logTransition($parcel, $from, $target, $actorType, $actorId, null);

        return $parcel->fresh(['statusHistory']);
    }

    private function assertTransition(Parcel $parcel, ParcelStatus $target): void
    {
        $allowed = [
            ParcelStatus::Paid->value => [ParcelStatus::Assigned->value, ParcelStatus::Cancelled->value],
            ParcelStatus::Assigned->value => [ParcelStatus::EnRoutePickup->value, ParcelStatus::PickedUp->value, ParcelStatus::Cancelled->value],
            ParcelStatus::EnRoutePickup->value => [ParcelStatus::PickedUp->value, ParcelStatus::Cancelled->value],
            ParcelStatus::PickedUp->value => [ParcelStatus::InDelivery->value, ParcelStatus::Cancelled->value],
            ParcelStatus::InDelivery->value => [ParcelStatus::Delivered->value, ParcelStatus::Cancelled->value],
        ];

        if (! in_array($target->value, $allowed[$parcel->status->value] ?? [], true)) {
            throw new DomainException('parcel.invalid_transition', 'Transition de statut non autorisée ('.$parcel->status->value.' → '.$target->value.').', 409);
        }
    }

    private function logTransition(Parcel $parcel, ?ParcelStatus $from, ParcelStatus $to, ?string $actorType, ?string $actorId, ?string $reason): void
    {
        $parcel->statusHistory()->create([
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    private function generateReference(): string
    {
        do {
            $reference = 'COL-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Parcel::where('reference', $reference)->exists());

        return $reference;
    }
}
