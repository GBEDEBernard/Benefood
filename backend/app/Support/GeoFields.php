<?php

namespace App\Support;

use App\Models\GeoCountry;
use App\Models\GeoDivision;
use App\Models\GeoLocality;
use App\Services\GeocodingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Validation et résolution partagées des champs géographiques des formulaires.
 *
 * Les anciens champs libres (`city`, `area`, `address_text`…) restent intact :
 * ce helper ne Produit que les colonnes de référence (pays, division, localité)
 * et les métadonnées GPS. Les niveaux inférieurs sont réinitialisés dès qu'un
 * parent change, afin qu'aucune localité ne reste rattachée à une autre commune.
 */
final class GeoFields
{
    /** Sources acceptées pour une position. */
    public const SOURCES = ['gps', 'map', 'geocoded', 'manual', 'mock'];

    /**
     * Règles de validation des champs géographiques communs.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(bool $required = false): array
    {
        $country = $required
            ? ['required', 'string', 'size:2', 'exists:geo_countries,code']
            : ['sometimes', 'nullable', 'string', 'size:2', 'exists:geo_countries,code'];

        return [
            'country_code' => $country,
            'division_id' => ['sometimes', 'nullable', 'integer', 'exists:geo_divisions,id'],
            'locality_id' => ['sometimes', 'nullable', 'integer', 'exists:geo_localities,id'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'coordinate_source' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::SOURCES)],
            'gps_accuracy_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000'],
            'location_source' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::SOURCES)],
            'location_recorded_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    /**
     * Règles spécifiques au point de retrait d'une boutique.
     *
     * @return array<string, array<int, string>>
     */
    public static function pickupRules(): array
    {
        return [
            'pickup_division_id' => ['sometimes', 'nullable', 'integer', 'exists:geo_divisions,id'],
            'pickup_locality_id' => ['sometimes', 'nullable', 'integer', 'exists:geo_localities,id'],
            'pickup_gps_accuracy_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000'],
        ];
    }

    /**
     * Règles du lieu structuré renvoyé par le sélecteur réutilisable.
     *
     * @return array<string, array<int, string>>
     */
    public static function placeRules(): array
    {
        return [
            'place' => ['sometimes', 'nullable', 'array'],
            // Le code pays est normalisé par normalizePlace() avant toute
            // résolution : `BJ`, `bj`, `BEN`, `Bénin` ou l'ID du référentiel
            // sont acceptés, les autres valeurs restent refusées en 422.
            'place.pays' => ['required_with:place', 'string', 'max:120'],
            'place.pays_nom' => ['sometimes', 'nullable', 'string', 'max:120'],
            'place.departement_id' => ['sometimes', 'nullable', 'numeric'],
            'place.departement_nom' => ['sometimes', 'nullable', 'string', 'max:120'],
            'place.commune_id' => ['sometimes', 'nullable', 'numeric'],
            'place.commune_nom' => ['sometimes', 'nullable', 'string', 'max:120'],
            'place.arrondissement_id' => ['sometimes', 'nullable', 'numeric'],
            'place.arrondissement_nom' => ['sometimes', 'nullable', 'string', 'max:120'],
            'place.quartier_id' => ['sometimes', 'nullable', 'numeric'],
            'place.quartier_nom' => ['sometimes', 'nullable', 'string', 'max:120'],
            'place.adresse_complement' => ['sometimes', 'nullable', 'string', 'max:500'],
            'place.latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'place.longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'place.coordinate_source' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::SOURCES)],
            'place.gps_accuracy_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000'],
        ];
    }

    /**
     * Résout les références géographiques d'une requête.
     *
     * @param  array<string, mixed>  $data  Données déjà validées par le contrôleur
     * @param  array{prefix?: string, current?: Model|array<string, mixed>|null, infer?: bool}  $options
     * @return array<string, mixed> Colonnes prêtes pour `update()`/`create()`
     */
    public static function resolve(array $data, array $options = []): array
    {
        $prefix = (string) ($options['prefix'] ?? '');
        $current = $options['current'] ?? null;
        $infer = (bool) ($options['infer'] ?? true);

        $countryKey = $prefix.'country_code';
        $divisionKey = $prefix.'division_id';
        $localityKey = $prefix.'locality_id';
        $latitudeKey = $prefix.'latitude';
        $longitudeKey = $prefix.'longitude';
        $accuracyKey = $prefix.'gps_accuracy_m';
        $sourceKey = $prefix === 'pickup_' ? 'location_source' : $prefix.'location_source';
        $recordedAtKey = $prefix === 'pickup_' ? 'location_recorded_at' : $prefix.'location_recorded_at';

        $countryProvided = array_key_exists($countryKey, $data)
            || array_key_exists($prefix.'country_id', $data);
        $divisionProvided = array_key_exists($divisionKey, $data);
        $localityProvided = array_key_exists($localityKey, $data);

        $countryValue = $data[$countryKey] ?? $data[$prefix.'country_id'] ?? null;
        $divisionValue = $data[$divisionKey] ?? null;
        $localityValue = $data[$localityKey] ?? null;
        $latitude = self::numeric($data[$latitudeKey] ?? null);
        $longitude = self::numeric($data[$longitudeKey] ?? null);
        $source = isset($data[$sourceKey]) ? (string) $data[$sourceKey] : null;

        if ($latitude !== null || $longitude !== null) {
            if ($latitude === null || $longitude === null) {
                throw self::error($latitudeKey, 'Latitude et longitude doivent être fournies ensemble.');
            }

            self::assertWithinBenin($latitude, $longitude, $latitudeKey);
        }

        $result = [];
        $country = null;

        if ($countryProvided) {
            if ($countryValue === null || $countryValue === '') {
                $result['country_id'] = null;
            } else {
                $country = is_numeric($countryValue)
                    ? GeoCountry::query()->active()->find((int) $countryValue)
                    : GeoCountry::query()->active()->where('code', strtoupper((string) $countryValue))->first();

                if ($country === null) {
                    throw self::error($countryKey, 'Pays inconnu ou inactif.');
                }

                $result['country_id'] = $country->id;
            }

            if (! $divisionProvided && ! $localityProvided) {
                $result['division_id'] = null;
                $result['locality_id'] = null;
            }
        } else {
            $countryId = self::currentValue($current, 'country_id');
            if ($countryId !== null) {
                $country = GeoCountry::query()->active()->find((int) $countryId);
            }
        }

        if ($divisionProvided) {
            if ($divisionValue === null || $divisionValue === '') {
                $result['division_id'] = null;
                $result['locality_id'] = null;
            } else {
                $division = GeoDivision::query()->active()
                    ->with('country')
                    ->find((int) $divisionValue);

                if ($division === null) {
                    throw self::error($divisionKey, 'Subdivision administrative inconnue.');
                }

                $explicitCountryId = self::explicitCountryId($result, $country, $current);
                if ($explicitCountryId !== null && (int) $explicitCountryId !== (int) $division->country_id) {
                    throw self::error($divisionKey, 'Cette subdivision n\'appartient pas au pays choisi.');
                }

                $result['division_id'] = $division->id;
                $result['country_id'] = $division->country_id;
                $country = $division->country;

                if (! $localityProvided) {
                    $result['locality_id'] = null;
                }
            }
        }

        if ($localityProvided) {
            if ($localityValue === null || $localityValue === '') {
                $result['locality_id'] = null;
            } else {
                $locality = GeoLocality::query()->active()
                    ->with('division.country')
                    ->find((int) $localityValue);

                if ($locality === null) {
                    throw self::error($localityKey, 'Localité inconnue.');
                }

                $explicitDivisionId = self::explicitId(
                    $result[$divisionKey] ?? null,
                    $divisionValue,
                    self::currentValue($current, $prefix.'division_id') ?? self::currentValue($current, 'division_id'),
                );
                if ($explicitDivisionId !== null && (int) $explicitDivisionId !== (int) $locality->division_id) {
                    throw self::error($localityKey, 'Cette localité n\'appartient pas à la subdivision choisie.');
                }

                $explicitCountryId = self::explicitCountryId($result, $country, $current);
                if ($explicitCountryId !== null && (int) $explicitCountryId !== (int) $locality->country_id) {
                    throw self::error($localityKey, 'Cette localité n\'appartient pas au pays choisi.');
                }

                $result['locality_id'] = $locality->id;
                $result['division_id'] = $locality->division_id;
                $result['country_id'] = $locality->country_id;
            }
        }

        if ($infer && ! $localityProvided && $latitude !== null && $longitude !== null && $source !== 'manual') {
            self::inferFromCoordinates(
                $result,
                $latitude,
                $longitude,
                $country?->code,
                $divisionProvided ? ($result[$divisionKey] ?? $divisionValue) : null,
                $divisionKey,
                $localityKey,
            );
        }

        if (array_key_exists($accuracyKey, $data)) {
            $result['gps_accuracy_m'] = $data[$accuracyKey] === null ? null : (float) $data[$accuracyKey];
        }

        if (array_key_exists($sourceKey, $data)) {
            if ($data[$sourceKey] !== null && ! in_array((string) $data[$sourceKey], self::SOURCES, true)) {
                throw self::error($sourceKey, 'Source de position invalide.');
            }
            $result['location_source'] = $data[$sourceKey] === null ? null : (string) $data[$sourceKey];
        }

        if (array_key_exists($recordedAtKey, $data)) {
            $result['location_recorded_at'] = $data[$recordedAtKey];
        }

        if ($source === 'gps' || $source === 'map') {
            if ($latitude === null || $longitude === null) {
                throw self::error($latitudeKey, 'Une position GPS est requise pour cette source.');
            }
            if (! array_key_exists($accuracyKey, $data) && $current === null) {
                $result['location_source'] = $source;
            }
        }

        return $result;
    }

    /**
     * Convertit un pays envoyé par le client en code ISO-2.
     *
     * Accepte `BJ`, `bj`, `BEN`, `Bénin`, `Benin` et l'ID numérique du pays
     * Bénin du référentiel. Un code ISO-2 inconnu est renvoyé tel quel pour
     * être refusé par normalizePlace() avec un message français.
     */
    public static function normalizeCountryCode(mixed $value): ?string
    {
        $raw = mb_strtoupper(trim((string) $value));

        if ($raw === '') {
            return null;
        }

        if (ctype_digit($raw)) {
            $country = GeoCountry::query()->active()->find((int) $raw);

            return $country?->code;
        }

        $normalized = strtr($raw, [
            'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'É' => 'E', 'È' => 'E',
            'Ê' => 'E', 'Ë' => 'E', 'Ç' => 'C', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
        ]);

        if ($normalized === 'BEN' || $normalized === 'BENIN') {
            return GeoCountry::query()->active()->where('code', 'BJ')->value('code') ?? 'BJ';
        }

        return $normalized;
    }

    /**
     * Contrôle la cohérence hiérarchique du lieu et remplace les noms envoyés
     * par le client par ceux du référentiel officiel.
     *
     * @param  array<string, mixed>  $place
     * @return array<string, mixed> Champs `pays`, `*_id`, `*_nom`, `adresse_complement`
     */
    public static function normalizePlace(array $place): array
    {
        $countryCode = self::normalizeCountryCode($place['pays'] ?? null);
        $country = $countryCode === null
            ? null
            : GeoCountry::query()->active()->where('code', $countryCode)->first();

        if ($country === null) {
            throw self::error('place.pays', 'Pays inconnu ou inactif. Utilisez un code ISO à deux lettres (ex. BJ).');
        }

        $result = [
            'pays' => $country->code,
            'pays_nom' => $country->name,
            'departement_id' => null,
            'departement_nom' => null,
            'commune_id' => null,
            'commune_nom' => null,
            'arrondissement_id' => null,
            'arrondissement_nom' => null,
            'quartier_id' => null,
            'quartier_nom' => null,
            'adresse_complement' => (string) ($place['adresse_complement'] ?? ''),
        ];

        $slugs = array_column($country->hierarchy(), 'slug');
        $keys = ['departement', 'commune', 'arrondissement'];
        $parentId = null;

        foreach ($keys as $index => $key) {
            $rawId = $place[$key.'_id'] ?? null;

            if ($rawId === null || $rawId === '') {
                continue;
            }

            $division = GeoDivision::query()->active()->find((int) $rawId);

            if ($division === null) {
                throw self::error('place.'.$key.'_id', 'Subdivision administrative inconnue.');
            }
            if ((int) $division->country_id !== (int) $country->id) {
                throw self::error('place.'.$key.'_id', 'Cette subdivision n\'appartient pas au pays choisi.');
            }
            if ($parentId !== null && (int) $division->parent_id !== $parentId) {
                throw self::error('place.'.$key.'_id', 'Cette subdivision n\'appartient pas au niveau supérieur choisi.');
            }

            $expectedLevel = $slugs[$index] ?? $key;
            if ($division->level !== $expectedLevel) {
                throw self::error('place.'.$key.'_id', 'Le niveau administratif ne correspond pas à ce champ.');
            }

            $result[$key.'_id'] = (int) $division->id;
            $result[$key.'_nom'] = $division->name;
            $parentId = (int) $division->id;
        }

        $rawLocalityId = $place['quartier_id'] ?? null;
        if ($rawLocalityId !== null && $rawLocalityId !== '') {
            $locality = GeoLocality::query()->active()->find((int) $rawLocalityId);

            if ($locality === null) {
                throw self::error('place.quartier_id', 'Localité inconnue.');
            }
            if ((int) $locality->country_id !== (int) $country->id) {
                throw self::error('place.quartier_id', 'Cette localité n\'appartient pas au pays choisi.');
            }
            if ($parentId !== null && (int) $locality->division_id !== $parentId) {
                throw self::error('place.quartier_id', 'Cette localité n\'appartient pas à la subdivision choisie.');
            }

            $result['quartier_id'] = (int) $locality->id;
            $result['quartier_nom'] = $locality->name;
        }

        self::assertPlacePointConsistency($result, $place, $countryCode);

        return $result;
    }

    /**
     * Le pin éventuellement envoyé avec le lieu doit tomber dans le Bénin et
     * dans la commune / l'arrondissement annoncés. Les noms sont déjà ceux du
     * référentiel officiel : aucune valeur du seeder ne survit ici.
     *
     * @param  array<string, mixed>  $place
     */
    private static function assertPlacePointConsistency(array $result, array $place, string $countryCode): void
    {
        $latitude = self::numeric($place['latitude'] ?? null);
        $longitude = self::numeric($place['longitude'] ?? null);

        if ($latitude === null && $longitude === null) {
            return;
        }

        if ($latitude === null || $longitude === null) {
            throw self::error('place.latitude', 'Latitude et longitude doivent être fournies ensemble.');
        }

        self::assertWithinBenin($latitude, $longitude, 'place.latitude');

        $reverse = app(GeocodingService::class)->reverseLocal($latitude, $longitude, $countryCode);

        if ($reverse === null) {
            throw self::error('place.latitude', 'Position introuvable dans le référentiel officiel.');
        }

        $components = is_array($reverse['components'] ?? null) ? $reverse['components'] : [];

        if ($result['commune_id'] !== null
            && (string) ($components['commune_id'] ?? '') !== (string) $result['commune_id']) {
            throw self::error('place.latitude', 'La position ne correspond pas à la commune choisie.');
        }

        if ($result['arrondissement_id'] !== null
            && (string) ($components['arrondissement_id'] ?? '') !== (string) $result['arrondissement_id']) {
            throw self::error('place.latitude', 'La position ne correspond pas à l\'arrondissement choisi.');
        }
    }

    private static function assertWithinBenin(float $latitude, float $longitude, string $field): void
    {
        $bounds = config('beninfood.geography.coordinate_bounds');

        if ($latitude < (float) $bounds['min_latitude'] || $latitude > (float) $bounds['max_latitude']
            || $longitude < (float) $bounds['min_longitude'] || $longitude > (float) $bounds['max_longitude']) {
            throw self::error($field, 'Position hors du Bénin.');
        }
    }

    /**
     * @param  array<string, mixed>  $place  Lieu déjà normalisé par `normalizePlace()`
     * @return array<string, mixed> Champs acceptés par `resolve()`
     */
    public static function placeGeoInput(array $place): array
    {
        $divisionId = $place['arrondissement_id'] ?? $place['commune_id'] ?? $place['departement_id'] ?? null;

        $input = [
            'country_code' => $place['pays'],
            'division_id' => $divisionId,
            'locality_id' => $place['quartier_id'] ?? null,
            'location_source' => 'manual',
        ];

        if (isset($place['latitude'], $place['longitude'])) {
            $input['latitude'] = $place['latitude'];
            $input['longitude'] = $place['longitude'];
            $input['coordinate_source'] = $place['coordinate_source'] ?? 'map';
            $input['location_source'] = $place['coordinate_source'] ?? 'map';
            $input['gps_accuracy_m'] = $place['gps_accuracy_m'] ?? null;
        }

        return $input;
    }

    /**
     * Prépare une adresse (ou un point de collecte) pour la tarification.
     *
     * Une position héritée marquée « à revoir » n'est jamais supprimée : elle
     * est simplement écartée du calcul au profit du centre officiel du lieu
     * structuré. Le tarif reste calculable mais porte une précision faible,
     * ce qui affiche « tarif estimé » côté client.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forPricing(array $data): array
    {
        $place = is_array($data['place'] ?? null) ? $data['place'] : [];
        $hasReference = ($place['quartier_id'] ?? null) !== null
            || ($place['arrondissement_id'] ?? null) !== null
            || ($place['commune_id'] ?? null) !== null;

        if (! (bool) ($data['needs_review'] ?? false) || ! $hasReference) {
            return $data;
        }

        $data['latitude'] = null;
        $data['longitude'] = null;
        $data['coordinate_source'] = ($place['quartier_id'] ?? null) !== null
            ? 'quartier'
            : (($place['arrondissement_id'] ?? null) !== null ? 'arrondissement' : 'commune');
        $data['location_source'] = $data['coordinate_source'];
        $data['gps_accuracy_m'] = null;
        $data['precision_m'] = null;

        return $data;
    }

    /**
     * Résout des coordonnées utilisables avec la priorité :
     * pin GPS/map confirmé > quartier > arrondissement > commune.
     *
     * Aucune coordonnée n'est inventée : les niveaux administratifs renvoient
     * leur point de référence IGN avec la précision correspondante. Une position
     * simulée n'est jamais utilisée pour le prix, elle est seulement signalée.
     *
     * @param  array<string, mixed>  $data
     * @return array{latitude: float, longitude: float, source: string, precision_m: int, mock: bool, resolved_from: ?string}|null
     */
    public static function resolveCoordinates(array $data, ?Model $model = null): ?array
    {
        $latitude = self::numeric($data['latitude'] ?? null);
        $longitude = self::numeric($data['longitude'] ?? null);
        $source = (string) ($data['coordinate_source'] ?? $data['location_source'] ?? 'manual');
        $mock = $source === 'mock';
        $countryCode = $data['pays'] ?? $data['country_code'] ?? null;
        $place = is_array($data['place'] ?? null) ? $data['place'] : [];
        $hasPlace = ($place['quartier_id'] ?? null) !== null
            || ($place['arrondissement_id'] ?? null) !== null
            || ($place['commune_id'] ?? null) !== null;
        // Une division ou une localité explicitement sélectionnée vaut
        // référence officielle même si le référentiel local n'a pas encore de
        // polygone permettant le géocodage inversé automatique.
        $hasOfficialReference = $hasPlace
            || ($data['division_id'] ?? null) !== null
            || ($data['locality_id'] ?? null) !== null;
        $structured = $countryCode !== null
            || $hasPlace
            || in_array($source, ['gps', 'map', 'geocoded'], true);

        if ($latitude !== null && $longitude !== null && ! $mock) {
            // Les coordonnées historiques sans pays ni référence officielle
            // restent utilisables, mais sont marquées à revoir. Les nouveaux
            // flux (GPS, carte, géocodage, `place_*`) sont, eux, vérifiés :
            // un point sans aucune division officielle (mer, lac, hors du
            // référentiel) est refusé plutôt que tarifé à l'aveugle.
            $unverified = ! $structured;

            if ($structured) {
                self::assertWithinBenin($latitude, $longitude, 'latitude');

                if ($countryCode !== null || $hasPlace) {
                    $reverse = app(GeocodingService::class)->reverseLocal($latitude, $longitude, $countryCode);

                    if ($reverse === null && ! $hasOfficialReference) {
                        throw self::error('latitude', 'Position introuvable dans le référentiel officiel.');
                    }

                    if (($place['quartier_id'] ?? null) !== null) {
                        $unverified = $reverse === null
                            || (string) ($reverse['locality'] ?? '') !== (string) $place['quartier_id'];
                    } elseif ($reverse === null) {
                        $unverified = true;
                    }
                }
            }

            $accuracy = self::numeric($data['gps_accuracy_m'] ?? null);
            $precisionKey = in_array($source, ['gps', 'map', 'geocoded', 'manual'], true) ? $source : 'map';
            $precision = $accuracy !== null && $source === 'gps'
                ? (int) round($accuracy)
                : (int) config('beninfood.geography.coordinate_precision_m.'.$precisionKey, 50);

            return [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'source' => $source,
                'precision_m' => $precision,
                'mock' => false,
                'resolved_from' => null,
                'needs_review' => $unverified,
            ];
        }

        $localityId = $place['quartier_id'] ?? self::modelAttribute($model, 'place_quartier_id');
        $arrondissementId = $place['arrondissement_id'] ?? self::modelAttribute($model, 'place_arrondissement_id');
        $communeId = $place['commune_id'] ?? self::modelAttribute($model, 'place_commune_id');

        if ($localityId !== null && $localityId !== '') {
            $point = self::cachedLocality((int) $localityId);
            $resolvedFrom = 'quartier';
        } elseif ($arrondissementId !== null && $arrondissementId !== '') {
            $point = self::cachedDivision((int) $arrondissementId);
            $resolvedFrom = 'arrondissement';
        } elseif ($communeId !== null && $communeId !== '') {
            $point = self::cachedDivision((int) $communeId);
            $resolvedFrom = 'commune';
        } else {
            throw self::error('latitude', 'Aucune coordonnée valide et aucun lieu officiel (quartier, arrondissement ou commune) disponible.');
        }

        if ($point === null) {
            throw self::error('latitude', 'Le lieu officiel sélectionné n\'a pas de coordonnées de référence.');
        }

        return [
            'latitude' => $point['latitude'],
            'longitude' => $point['longitude'],
            'source' => $mock ? 'mock' : $resolvedFrom,
            'precision_m' => (int) config('beninfood.geography.coordinate_precision_m.'.$resolvedFrom, 5000),
            'mock' => $mock,
            'resolved_from' => $resolvedFrom,
        ];
    }

    /**
     * Métadonnées à enregistrer à côté d'une coordonnée résolue.
     *
     * @param  array<string, mixed>  $coordinates
     * @return array<string, mixed>
     */
    public static function coordinateMeta(array $coordinates): array
    {
        $source = (string) ($coordinates['source'] ?? 'manual');
        $precision = self::numeric($coordinates['precision_m'] ?? null);
        $lowPrecision = in_array($source, (array) config('beninfood.geography.low_precision_sources', []), true)
            || ($precision !== null && $precision > (int) config('beninfood.geography.low_precision_max_m', 300))
            || (bool) ($coordinates['needs_review'] ?? false);

        return [
            'coordinate_source' => $source,
            'precision_m' => $precision ?? 0,
            'precision_low' => $lowPrecision,
            'needs_review' => $lowPrecision,
        ];
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private static function cachedLocality(int $id): ?array
    {
        return Cache::remember('geo:coords:locality:'.$id, self::cacheTtl(), static function () use ($id): ?array {
            $locality = GeoLocality::query()->active()->find($id);

            if ($locality === null || $locality->latitude === null || $locality->longitude === null) {
                return null;
            }

            return ['latitude' => (float) $locality->latitude, 'longitude' => (float) $locality->longitude];
        });
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private static function cachedDivision(int $id): ?array
    {
        return Cache::remember('geo:coords:division:'.$id, self::cacheTtl(), static function () use ($id): ?array {
            $division = GeoDivision::query()->active()->find($id);

            if ($division === null || $division->center_latitude === null || $division->center_longitude === null) {
                return null;
            }

            return ['latitude' => (float) $division->center_latitude, 'longitude' => (float) $division->center_longitude];
        });
    }

    private static function cacheTtl(): int
    {
        return (int) config('beninfood.geography.cache_ttl', 3600);
    }

    private static function modelAttribute(?Model $model, string $key): mixed
    {
        return $model?->getAttribute($key);
    }

    /**
     * @param  array<string, mixed>  $place
     * @return array<string, mixed> Colonnes `place_*` d'un profil client, livreur ou vendeur
     */
    public static function placeColumns(array $place): array
    {
        return [
            'place_country_code' => $place['pays'] ?? null,
            'place_country_name' => $place['pays_nom'] ?? null,
            'place_department_id' => $place['departement_id'] ?? null,
            'place_department_name' => $place['departement_nom'] ?? null,
            'place_commune_id' => $place['commune_id'] ?? null,
            'place_commune_name' => $place['commune_nom'] ?? null,
            'place_arrondissement_id' => $place['arrondissement_id'] ?? null,
            'place_arrondissement_name' => $place['arrondissement_nom'] ?? null,
            'place_quartier_id' => $place['quartier_id'] ?? null,
            'place_quartier_name' => $place['quartier_nom'] ?? null,
            'place_address_complement' => $place['adresse_complement'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed> Objet exact attendu par le client mobile
     */
    public static function placePayload(Model $model): array
    {
        $countryCode = $model->getAttribute('place_country_code');
        $country = $countryCode === null
            ? null
            : GeoCountry::query()->active()->where('code', $countryCode)->first();
        $department = self::activeDivision($model->getAttribute('place_department_id'));
        $commune = self::activeDivision($model->getAttribute('place_commune_id'));
        $arrondissement = self::activeDivision($model->getAttribute('place_arrondissement_id'));
        $locality = self::activeLocality($model->getAttribute('place_quartier_id'));

        // Les IDs restent ceux enregistrés, mais les noms sont toujours ceux du
        // référentiel officiel : un ancien profil seedé ne peut pas réimposer
        // ses libellés lors de la restauration du formulaire.
        return [
            'pays' => $country?->code ?? $countryCode,
            'pays_nom' => $country?->name ?? $model->getAttribute('place_country_name'),
            'departement_id' => $department?->id ?? $model->getAttribute('place_department_id'),
            'departement_nom' => $department?->name ?? $model->getAttribute('place_department_name'),
            'commune_id' => $commune?->id ?? $model->getAttribute('place_commune_id'),
            'commune_nom' => $commune?->name ?? $model->getAttribute('place_commune_name'),
            'arrondissement_id' => $arrondissement?->id ?? $model->getAttribute('place_arrondissement_id'),
            'arrondissement_nom' => $arrondissement?->name ?? $model->getAttribute('place_arrondissement_name'),
            'quartier_id' => $locality?->id ?? $model->getAttribute('place_quartier_id'),
            'quartier_nom' => $locality?->name ?? $model->getAttribute('place_quartier_name'),
            'adresse_complement' => $model->getAttribute('place_address_complement'),
            'precision_low' => $locality === null && ($arrondissement !== null || $commune !== null),
        ];
    }

    private static function activeDivision(mixed $id): ?GeoDivision
    {
        if ($id === null || $id === '') {
            return null;
        }

        return GeoDivision::query()->active()->find((int) $id);
    }

    private static function activeLocality(mixed $id): ?GeoLocality
    {
        if ($id === null || $id === '') {
            return null;
        }

        return GeoLocality::query()->active()->find((int) $id);
    }

    /**
     * Représentation API des références géographiques d'un modèle.
     *
     * @return array<string, mixed>
     */
    public static function payload(Model $model, string $prefix = ''): array
    {
        $country = $prefix === 'pickup_' ? null : $model->country;
        $division = $prefix === 'pickup_' ? $model->pickupDivision : $model->division;
        $locality = $prefix === 'pickup_' ? $model->pickupLocality : $model->locality;
        $country ??= $division?->country ?? $locality?->division?->country;

        $recordedAtKey = $prefix === 'pickup_' ? 'location_recorded_at' : $prefix.'location_recorded_at';
        $recordedAt = array_key_exists($recordedAtKey, $model->getAttributes())
            ? $model->getAttribute($recordedAtKey)
            : null;
        $sourceKey = $prefix === 'pickup_' ? 'pickup_coordinate_source' : $prefix.'coordinate_source';
        $precisionKey = $prefix === 'pickup_' ? 'pickup_precision_m' : $prefix.'precision_m';
        $source = $model->getAttribute($sourceKey) ?? $model->getAttribute('location_source');
        $precision = self::numeric($model->getAttribute($precisionKey));
        $precisionLow = in_array((string) $source, (array) config('beninfood.geography.low_precision_sources', []), true)
            || ($precision !== null && $precision > (int) config('beninfood.geography.low_precision_max_m', 300));

        return [
            'country' => $country === null ? null : [
                'code' => $country->code,
                'name' => $country->name,
            ],
            'division' => $division === null ? null : [
                'id' => $division->id,
                'name' => $division->name,
                'level' => $division->level,
                'code' => $division->code,
                'path' => $division->path(),
            ],
            'locality' => $locality === null ? null : [
                'id' => $locality->id,
                'name' => $locality->name,
                'kind' => $locality->kind,
                'code' => $locality->code,
            ],
            'geographic_path' => $locality?->displayPath() ?? $division?->displayPath(),
            'gps_accuracy_m' => $model->getAttribute($prefix.'gps_accuracy_m'),
            'coordinate_source' => $source,
            'precision_m' => $precision,
            'precision_low' => $precisionLow,
            'needs_review' => (bool) $model->getAttribute($prefix === 'pickup_' ? 'pickup_needs_review' : 'needs_review'),
            'location_source' => $model->getAttribute('location_source'),
            'location_recorded_at' => is_object($recordedAt) && method_exists($recordedAt, 'toIso8601String')
                ? $recordedAt->toIso8601String()
                : $recordedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private static function inferFromCoordinates(
        array &$result,
        float $latitude,
        float $longitude,
        ?string $countryCode,
        mixed $divisionId,
        string $divisionKey,
        string $localityKey,
    ): void {
        $reverse = app(GeocodingService::class)->reverseLocal($latitude, $longitude, $countryCode);
        if ($reverse === null) {
            return;
        }

        if ($divisionId !== null && (string) $divisionId !== (string) $reverse['division']) {
            // Le GPS ne correspond pas au choix manuel : on conserve le choix
            // explicite sans inventer de rattachement administratif.
            return;
        }

        if (! array_key_exists($divisionKey, $result)) {
            $result[$divisionKey] = $reverse['division'];
        }
        if (! array_key_exists('country_id', $result) && $countryCode === null) {
            $division = GeoDivision::query()->active()->find($reverse['division']);
            $result['country_id'] = $division?->country_id;
        }
        if (! array_key_exists($localityKey, $result) && $reverse['locality'] !== null) {
            $result[$localityKey] = $reverse['locality'];
        }
    }

    /**
     * @param  Model|array<string, mixed>|null  $current
     */
    private static function currentValue(Model|array|null $current, string $key): mixed
    {
        if ($current === null) {
            return null;
        }

        if (is_array($current)) {
            return $current[$key] ?? null;
        }

        return $current->getAttribute($key);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  Model|array<string, mixed>|null  $current
     */
    private static function explicitCountryId(array $result, ?GeoCountry $country, Model|array|null $current): mixed
    {
        if (array_key_exists('country_id', $result)) {
            return $result['country_id'];
        }

        return $country?->id ?? self::currentValue($current, 'country_id');
    }

    private static function explicitId(mixed ...$values): mixed
    {
        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private static function numeric(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private static function error(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }
}
