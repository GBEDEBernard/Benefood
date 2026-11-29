<?php

use App\Support\Geo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Anciens libellés/identifiants de zone (« z1 », « Cadjèhoun »,
     * « Porto-Novo ») : on tente un rattachement au référentiel officiel sans
     * jamais écraser une valeur déjà structurée ni supprimer de ligne.
     *
     * @var array<string, string>
     */
    private const ZONE_ALIASES = [
        'z1' => 'Cotonou Cadjehoun',
        'z2' => 'Cotonou Akpakpa',
        'z3' => 'Cotonou Fidjrossè',
        'cadjehoun' => 'Cotonou Cadjehoun',
        'porto novo' => 'Porto-Novo Centre',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('driver_profiles') || ! Schema::hasColumn('driver_profiles', 'place_commune_id')) {
            return;
        }

        DB::table('driver_profiles')
            ->select([
                'id', 'city', 'area',
                'place_country_code', 'place_department_id', 'place_commune_id',
                'place_arrondissement_id', 'place_quartier_id',
            ])
            ->orderBy('id')
            ->chunkById(200, function ($profiles): void {
                foreach ($profiles as $profile) {
                    // Une ligne invalide ne doit jamais bloquer les autres.
                    try {
                        $this->backfillProfile($profile);
                    } catch (Throwable) {
                        continue;
                    }
                }
            });
    }

    public function down(): void
    {
        // Données only : les colonnes sont supprimées par la migration dédiée.
    }

    /**
     * @param  object{id: mixed, city: ?string, area: ?string, place_country_code: ?string, place_department_id: ?int, place_commune_id: ?int, place_arrondissement_id: ?int, place_quartier_id: ?int}  $profile
     */
    private function backfillProfile(object $profile): void
    {
        if ($profile->place_department_id !== null
            || $profile->place_commune_id !== null
            || $profile->place_arrondissement_id !== null
            || $profile->place_quartier_id !== null) {
            return;
        }

        $rawValues = array_filter(
            [$profile->city, $profile->area],
            static fn (?string $value): bool => $value !== null && trim($value) !== '',
        );

        $updates = [];
        foreach ($rawValues as $value) {
            $normalized = Geo::normalizeName($value);
            if ($normalized === '') {
                continue;
            }

            $aliases = [Geo::normalizeName(self::ZONE_ALIASES[$normalized] ?? $value)];
            $aliases[] = $normalized;

            foreach (array_unique($aliases) as $candidate) {
                $division = DB::table('geo_divisions')
                    ->where('name_normalized', $candidate)
                    ->where('is_active', true)
                    ->first(['id', 'level', 'name', 'country_id']);

                if ($division !== null) {
                    $updates = $this->fillDivision($updates, $division, $profile->place_country_code);
                    if ($updates !== []) {
                        break;
                    }

                    continue;
                }

                $locality = DB::table('geo_localities')
                    ->where('name_normalized', $candidate)
                    ->where('is_active', true)
                    ->first(['id', 'name', 'country_id']);

                if ($locality !== null) {
                    if ($profile->place_quartier_id === null) {
                        $updates['place_quartier_id'] = $locality->id;
                        $updates['place_quartier_name'] = $locality->name;
                        $this->fillCountry($updates, (int) $locality->country_id, $profile->place_country_code);
                    }

                    break;
                }
            }
        }

        if ($updates !== []) {
            DB::table('driver_profiles')->where('id', $profile->id)->update($updates);
        }
    }

    /**
     * @param  array<string, mixed>  $updates
     * @param  object{id: mixed, level: ?string, name: string, country_id: mixed}  $division
     * @return array<string, mixed>
     */
    private function fillDivision(array $updates, object $division, ?string $currentCountryCode): array
    {
        $column = match ($division->level) {
            'department' => 'place_department',
            'commune' => 'place_commune',
            'arrondissement' => 'place_arrondissement',
            default => null,
        };

        if ($column === null || isset($updates[$column.'_id'])) {
            return $updates;
        }

        $updates[$column.'_id'] = $division->id;
        $updates[$column.'_name'] = $division->name;
        $this->fillCountry($updates, (int) $division->country_id, $currentCountryCode);

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function fillCountry(array &$updates, int $countryId, ?string $currentCode): void
    {
        if ($currentCode !== null && $currentCode !== '') {
            return;
        }

        $country = DB::table('geo_countries')->where('id', $countryId)->first(['code', 'name']);

        if ($country !== null) {
            $updates['place_country_code'] = $country->code;
            $updates['place_country_name'] = $country->name;
        }
    }
};
