<?php

use App\Models\GeoDivision;
use App\Models\GeoLocality;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajoute la provenance des coordonnées et les références `place_*` là où
     * une adresse ou une course est figée. Toutes les colonnes sont nullable
     * et réversibles : les anciens champs libres restent intacts.
     */
    public function up(): void
    {
        $this->addAddressColumns();
        $this->addDeliveryColumns();
        $this->addVendorColumns();
        $this->backfillAddresses();
    }

    public function down(): void
    {
        $this->dropVendorColumns();
        $this->dropDeliveryColumns();
        $this->dropAddressColumns();
    }

    private function addAddressColumns(): void
    {
        Schema::table('addresses', function (Blueprint $table): void {
            if (! Schema::hasColumn('addresses', 'coordinate_source')) {
                $table->string('coordinate_source', 20)->nullable()->after('location_source');
            }
            if (! Schema::hasColumn('addresses', 'precision_m')) {
                $table->unsignedInteger('precision_m')->nullable()->after('coordinate_source');
            }
            if (! Schema::hasColumn('addresses', 'needs_review')) {
                $table->boolean('needs_review')->default(false)->after('precision_m');
            }

            $this->addPlaceColumns($table);
        });
    }

    private function addDeliveryColumns(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            if (! Schema::hasColumn('deliveries', 'pickup_coordinate_source')) {
                $table->string('pickup_coordinate_source', 20)->nullable();
            }
            if (! Schema::hasColumn('deliveries', 'pickup_precision_m')) {
                $table->unsignedInteger('pickup_precision_m')->nullable();
            }
            if (! Schema::hasColumn('deliveries', 'coordinate_source')) {
                $table->string('coordinate_source', 20)->nullable();
            }
            if (! Schema::hasColumn('deliveries', 'precision_m')) {
                $table->unsignedInteger('precision_m')->nullable();
            }
            if (! Schema::hasColumn('deliveries', 'needs_review')) {
                $table->boolean('needs_review')->default(false);
            }

            $this->addPlaceColumns($table);
        });
    }

    private function addVendorColumns(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            if (! Schema::hasColumn('vendors', 'coordinate_source')) {
                $table->string('coordinate_source', 20)->nullable();
            }
            if (! Schema::hasColumn('vendors', 'precision_m')) {
                $table->unsignedInteger('precision_m')->nullable();
            }
            if (! Schema::hasColumn('vendors', 'pickup_coordinate_source')) {
                $table->string('pickup_coordinate_source', 20)->nullable();
            }
            if (! Schema::hasColumn('vendors', 'pickup_precision_m')) {
                $table->unsignedInteger('pickup_precision_m')->nullable();
            }
            if (! Schema::hasColumn('vendors', 'pickup_needs_review')) {
                $table->boolean('pickup_needs_review')->default(false);
            }
        });
    }

    /**
     * Les mêmes références sont ajoutées aux adresses et aux courses figées.
     * Le suffixe distingue le point de collecte du point de livraison dans
     * `deliveries` sans toucher aux colonnes `latitude`/`longitude` existantes.
     */
    private function addPlaceColumns(Blueprint $table): void
    {
        $tableName = $table->getTable();

        if (! Schema::hasColumn($tableName, 'place_country_code')) {
            $table->string('place_country_code', 2)->nullable();
        }
        if (! Schema::hasColumn($tableName, 'place_country_name')) {
            $table->string('place_country_name', 120)->nullable();
        }
        if (! Schema::hasColumn($tableName, 'place_department_id')) {
            $table->foreignId('place_department_id')->nullable()->constrained('geo_divisions')->nullOnDelete();
        }
        if (! Schema::hasColumn($tableName, 'place_department_name')) {
            $table->string('place_department_name', 120)->nullable();
        }
        if (! Schema::hasColumn($tableName, 'place_commune_id')) {
            $table->foreignId('place_commune_id')->nullable()->constrained('geo_divisions')->nullOnDelete();
        }
        if (! Schema::hasColumn($tableName, 'place_commune_name')) {
            $table->string('place_commune_name', 120)->nullable();
        }
        if (! Schema::hasColumn($tableName, 'place_arrondissement_id')) {
            $table->foreignId('place_arrondissement_id')->nullable()->constrained('geo_divisions')->nullOnDelete();
        }
        if (! Schema::hasColumn($tableName, 'place_arrondissement_name')) {
            $table->string('place_arrondissement_name', 120)->nullable();
        }
        if (! Schema::hasColumn($tableName, 'place_quartier_id')) {
            $table->foreignId('place_quartier_id')->nullable()->constrained('geo_localities')->nullOnDelete();
        }
        if (! Schema::hasColumn($tableName, 'place_quartier_name')) {
            $table->string('place_quartier_name', 120)->nullable();
        }
        if (! Schema::hasColumn($tableName, 'place_address_complement')) {
            $table->text('place_address_complement')->nullable();
        }
    }

    /**
     * Anciennes adresses : on conserve leurs coordonnées mais on les marque
     * explicitement à revoir, avec un rattachement officiel quand il existe.
     * Chaque ligne est traitée séparément pour qu'un référentiel incomplet ne
     * bloque pas la migration.
     */
    private function backfillAddresses(): void
    {
        DB::table('addresses')->orderBy('created_at')->chunkById(200, function ($addresses): void {
            foreach ($addresses as $address) {
                try {
                    $place = $this->placeForLegacyAddress($address);

                    DB::table('addresses')->where('id', $address->id)->update([
                        'coordinate_source' => $address->coordinate_source
                            ?? $address->location_source
                            ?? 'manual',
                        'precision_m' => $address->precision_m
                            ?? ($address->location_source === 'gps' && $address->gps_accuracy_m !== null
                                ? (int) round((float) $address->gps_accuracy_m)
                                : null),
                        'needs_review' => true,
                    ] + $place);
                } catch (Throwable $exception) {
                    // Rétrofit best effort : une adresse sans référentiel reste
                    // simplement marquée à revoir, sans interrompre la migration.
                    DB::table('addresses')->where('id', $address->id)->update(['needs_review' => true]);
                }
            }
        });
    }

    /**
     * @param  object{division_id: mixed, locality_id: mixed}  $address
     * @return array<string, mixed>
     */
    private function placeForLegacyAddress(object $address): array
    {
        $place = [];

        $locality = $address->locality_id !== null
            ? GeoLocality::query()->find((int) $address->locality_id)
            : null;
        $divisionId = $locality?->division_id ?? $address->division_id;
        $division = $divisionId !== null ? GeoDivision::query()->find((int) $divisionId) : null;

        if ($locality !== null) {
            $place['place_quartier_id'] = $locality->id;
            $place['place_quartier_name'] = $locality->name;
        }

        $country = null;

        while ($division !== null) {
            $country ??= $division->country;

            $key = match ($division->level) {
                'department' => 'place_department',
                'commune' => 'place_commune',
                'arrondissement' => 'place_arrondissement',
                default => null,
            };

            if ($key !== null && ! array_key_exists($key.'_id', $place)) {
                $place[$key.'_id'] = $division->id;
                $place[$key.'_name'] = $division->name;
            }

            $division = $division->parent;
        }

        if ($country !== null) {
            $place['place_country_code'] = $country->code;
            $place['place_country_name'] = $country->name;
        }

        return $place;
    }

    private function dropAddressColumns(): void
    {
        Schema::table('addresses', function (Blueprint $table): void {
            $this->dropPlaceColumns($table);

            foreach (['needs_review', 'precision_m', 'coordinate_source'] as $column) {
                if (Schema::hasColumn('addresses', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function dropDeliveryColumns(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $this->dropPlaceColumns($table);

            foreach ([
                'needs_review',
                'precision_m',
                'coordinate_source',
                'pickup_precision_m',
                'pickup_coordinate_source',
            ] as $column) {
                if (Schema::hasColumn('deliveries', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function dropVendorColumns(): void
    {
        Schema::table('vendors', function (Blueprint $table): void {
            foreach ([
                'pickup_needs_review',
                'pickup_precision_m',
                'pickup_coordinate_source',
                'precision_m',
                'coordinate_source',
            ] as $column) {
                if (Schema::hasColumn('vendors', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function dropPlaceColumns(Blueprint $table): void
    {
        $tableName = $table->getTable();
        $foreignKeys = [];
        $columns = [];

        foreach (['department', 'commune', 'arrondissement'] as $level) {
            $key = 'place_'.$level.'_id';

            if (Schema::hasColumn($tableName, $key)) {
                $foreignKeys[] = $key;
                $columns[] = $key;
            }
        }

        if (Schema::hasColumn($tableName, 'place_quartier_id')) {
            $foreignKeys[] = 'place_quartier_id';
            $columns[] = 'place_quartier_id';
        }

        foreach ([
            'place_country_code',
            'place_country_name',
            'place_department_name',
            'place_commune_name',
            'place_arrondissement_name',
            'place_quartier_name',
            'place_address_complement',
        ] as $column) {
            if (Schema::hasColumn($tableName, $column)) {
                $columns[] = $column;
            }
        }

        // Chaque `constrained()` a créé sa propre contrainte : un tableau
        // générerait un nom composite inexistant et casserait le rollback.
        foreach ($foreignKeys as $foreignKey) {
            $name = $tableName.'_'.$foreignKey.'_foreign';

            if ($this->hasForeignKey($tableName, $name)) {
                $table->dropForeign($name);
            }
        }

        if ($columns !== []) {
            $table->dropColumn($columns);
        }
    }

    private function hasForeignKey(string $table, string $name): bool
    {
        $constraints = DB::select(
            'select CONSTRAINT_NAME from information_schema.TABLE_CONSTRAINTS where CONSTRAINT_SCHEMA = ? and TABLE_NAME = ? and CONSTRAINT_NAME = ? and CONSTRAINT_TYPE = ? limit 1',
            [DB::connection()->getDatabaseName(), $table, $name, 'FOREIGN KEY'],
        );

        return $constraints !== [];
    }
};
