<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Version de l'API
    |--------------------------------------------------------------------------
    */
    'version' => env('BENINFOOD_VERSION', '0.1.0'),

    /*
    |--------------------------------------------------------------------------
    | Compte administrateur créé au déploiement
    |--------------------------------------------------------------------------
    | ADMIN_PASSWORD n'a pas de valeur par défaut : le seeder de production ne
    | crée aucun compte avec un mot de passe connu de tous.
    */
    'admin_seed' => [
        'name' => env('ADMIN_NAME', 'GBEDE Bernard'),
        'email' => env('ADMIN_EMAIL', 'gbedebernard60@gmail.com'),
        // Hash du compte du porteur de projet, utilisé seulement si
        // ADMIN_PASSWORD n'est pas défini dans l'environnement de production.
        'password' => env('ADMIN_PASSWORD', '$2y$12$hwE1PE.y8ezwbL/6egviQuwsqdRwwRbsY5KTgae/4eQYkCYx1wOH6'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Devise et précision monétaire
    |--------------------------------------------------------------------------
    | Tous les montants sont stockés en XOF entiers (FCFA, sans décimales).
    */
    'currency' => env('BENINFOOD_CURRENCY', 'XOF'),
    'currency_precision' => 0,
    // Parité fixe du franc CFA : 1 EUR = 655,957 XOF. Utilisée uniquement
    // pour l'affichage indicatif en euros (les débits restent en XOF).
    'eur_rate' => (float) env('BENINFOOD_EUR_RATE', 655.957),

    /*
    |--------------------------------------------------------------------------
    | Commission porteuse
    |--------------------------------------------------------------------------
    | Taux par défaut en pourcentage (10 = 10 %) de la base commissionnable.
    */
    'commission' => [
        'default_rate' => (int) env('BENINFOOD_COMMISSION_RATE', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Commission client (cahier de conception v1.0)
    |--------------------------------------------------------------------------
    | Taux en pourcentage prélevé au client sur le sous-total produits.
    */
    'service_fee' => [
        'rate' => (int) env('BENINFOOD_SERVICE_FEE_RATE', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Commission livreur
    |--------------------------------------------------------------------------
    | Taux en pourcentage prélevé par la plateforme sur le prix de livraison.
    | (Le livreur reçoit donc 80 % de la livraison.)
    */
    'delivery_commission' => [
        'rate' => (int) env('BENINFOOD_DELIVERY_COMMISSION_RATE', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tarification de la livraison selon la distance (boutique → client)
    |--------------------------------------------------------------------------
    | Le prix dépend de la distance réelle boutique → adresse client :
    | - jusqu'à `flat_km`         : prix minimum `min_fee` (ex. 2 km = 500) ;
    | - de `flat_km` à `base_km`  : progressif jusqu'à `base_fee` (ex. 8 km = 1000) ;
    | - jusqu'à `included_km`     : `base_fee` (ex. 10 km = 1000) ;
    | - au-delà de `included_km`  : +`per_km` par km (ex. 11 km = 1125, 12 km = 1250) ;
    | - au-delà de `discount_km`  : +`discounted_per_km` par km (tarif réduit).
    | Si la distance n'est pas calculable (coordonnées manquantes), on retombe
    | sur le tarif de la zone configurée, sinon `default_fee`.
    */
    'delivery_pricing' => [
        // Frais d'approche du livreur vers le commerce : les premiers km sont
        // offerts, puis facturés au tarif configuré. Le client les paie une
        // seule fois, même en cas de réassignation.
        'approach_free_km' => (int) env('DELIVERY_APPROACH_FREE_KM', 3),
        'approach_per_km' => (int) env('DELIVERY_APPROACH_PER_KM', 50),
        'min_fee' => (int) env('BENINFOOD_DELIVERY_MIN_FEE', 500),
        'flat_km' => (float) env('BENINFOOD_DELIVERY_FLAT_KM', 3),
        'base_km' => (float) env('BENINFOOD_DELIVERY_BASE_KM', 8),
        'base_fee' => (int) env('BENINFOOD_DELIVERY_BASE_FEE', 1000),
        'included_km' => (float) env('BENINFOOD_DELIVERY_INCLUDED_KM', 10),
        'per_km' => (int) env('BENINFOOD_DELIVERY_PER_KM', 125),
        'discount_km' => (float) env('BENINFOOD_DELIVERY_DISCOUNT_KM', 15),
        'discounted_per_km' => (int) env('BENINFOOD_DELIVERY_DISCOUNTED_PER_KM', 75),
        'default_fee' => (int) env('BENINFOOD_DELIVERY_DEFAULT_FEE', 1000),
        // Le tarif utilise l'itinéraire routier ; en cas d'échec on retombe sur
        // Haversine × ce coefficient et on enregistre distance_method.
        'road_distance_enabled' => (bool) env('BENINFOOD_DELIVERY_ROAD_DISTANCE', true),
        'fallback_distance_coefficient' => (float) env('BENINFOOD_DELIVERY_FALLBACK_DISTANCE_COEFFICIENT', 1.0),
        // Au-delà de cette distance, la livraison est refusée proprement :
        // ni devis ni commande ne peuvent être calculés à l'aveugle.
        'max_delivery_km' => (float) env('BENINFOOD_MAX_DELIVERY_KM', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Frais de la passerelle de paiement (coût plateforme)
    |--------------------------------------------------------------------------
    | Taux en pourcentage du montant payé par le client, absorbé par la
    | plateforme. Stocké à titre informatif (non refacturé au client).
    | Le taux est exprimé en points de base (120 = 1,2 %) pour éviter les
    | problèmes de flottants.
    */
    'payment_gateway' => [
        'fee_rate_basis_points' => (int) env('BENINFOOD_GATEWAY_FEE_BASIS_POINTS', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Envoi de colis (cahier de conception v1.0, phase 3)
    |--------------------------------------------------------------------------
    | Prix du colis selon la distance (paliers), commission livreur, frais de
    | création payés par l'expéditeur et tarif par défaut.
    */
    'parcels' => [
        'commission_rate' => (int) env('BENINFOOD_PARCEL_COMMISSION_RATE', 20),
        'creation_fee' => (int) env('BENINFOOD_PARCEL_CREATION_FEE', 150),
        'default_fee' => (int) env('BENINFOOD_PARCEL_DEFAULT_FEE', 1000),
        'tiers' => [
            ['max_km' => 3, 'fee' => 500],
            ['max_km' => 7, 'fee' => 1000],
            ['max_km' => null, 'fee' => 2000],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Wallets & retraits
    |--------------------------------------------------------------------------
    | min_payout : montant minimum d'un retrait (évite les petits virements).
    */
    'wallet' => [
        'min_payout' => (int) env('BENINFOOD_WALLET_MIN_PAYOUT', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Deadlines métier (minutes / secondes)
    |--------------------------------------------------------------------------
    */
    'orders' => [
        'payment_deadline_minutes' => (int) env('BENINFOOD_PAYMENT_DEADLINE_MINUTES', 15),
        'vendor_acceptance_minutes' => (int) env('BENINFOOD_VENDOR_ACCEPTANCE_MINUTES', 5),
        'client_withdrawal_minutes' => (int) env('BENINFOOD_CLIENT_WITHDRAWAL_MINUTES', 10),
        'driver_offer_seconds' => (int) env('BENINFOOD_DRIVER_OFFER_SECONDS', 60),
        'driver_acceptance_seconds' => (int) env('BENINFOOD_DRIVER_ACCEPTANCE_SECONDS', 45),
        // Délai historique de validation automatique (commandes legacy).
        // Les nouvelles livraisons exigent le code de confirmation du client.
        'delivery_auto_confirm_minutes' => (int) env('BENINFOOD_DELIVERY_AUTO_CONFIRM_MINUTES', 30),
        // Code de confirmation remis au client / destinataire.
        'confirmation_code_ttl_hours' => (int) env('BENINFOOD_CONFIRMATION_CODE_TTL_HOURS', 72),
        'confirmation_code_max_attempts' => (int) env('BENINFOOD_CONFIRMATION_CODE_MAX_ATTEMPTS', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Annulations (J118) : frais appliqués au remboursement selon le statut
    |--------------------------------------------------------------------------
    | Montants en centimes XOF retenus sur le remboursement lorsque l'annulation
    | intervient après le début de la préparation ou après l'affectation d'un livreur.
    */
    'cancel' => [
        'preparation_fee' => (int) env('BENINFOOD_CANCEL_PREPARATION_FEE', 1000),
        'assignment_fee' => (int) env('BENINFOOD_CANCEL_ASSIGNMENT_FEE', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Remboursements (J120/J121)
    |--------------------------------------------------------------------------
    | automatic_execution : exécution directe via la passerelle à l'annulation,
    | sinon le remboursement reste en attente et la porteuse l'exécute manuellement.
    */
    'refunds' => [
        'automatic_execution' => (bool) env('BENINFOOD_REFUNDS_AUTOMATIC_EXECUTION', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications push FCM (J126)
    |--------------------------------------------------------------------------
    | enabled : active l'envoi des push (désactivé tant que FIREBASE_CREDENTIALS
    | n'est pas fourni). Le canal « in-app » reste toujours actif.
    */
    'push' => [
        'enabled' => (bool) env('BENINFOOD_PUSH_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Double authentification (cahier v1.0, sécurité back-office)
    |--------------------------------------------------------------------------
    | Rôles soumis à la double authentification OTP à chaque connexion, et
    | durée de validité (minutes) du jeton de défi émis avant validation.
    */
    'two_factor' => [
        'admin_roles' => ['porteuse', 'admin-technique'],
        'challenge_ttl_minutes' => (int) env('BENINFOOD_TWO_FACTOR_TTL_MINUTES', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pagination par défaut
    |--------------------------------------------------------------------------
    */
    'pagination' => [
        'per_page' => 15,
        'max_per_page' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Disques de stockage par domaine
    |--------------------------------------------------------------------------
    */
    'storage' => [
        'images_disk' => env('BENINFOOD_IMAGES_DISK', 'public'),
        'documents_disk' => env('BENINFOOD_DOCUMENTS_DISK', 'private'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Calcul d'itinéraires (navigation GPS livreur / suivi client)
    |--------------------------------------------------------------------------
    | Le tracé routier est calculé côté serveur puis renvoyé à l'app sous forme
    | de polyligne. Fournisseurs, par ordre de priorité : Google Routes API
    | (mode deux-roues), OpenRouteService, puis OSRM. Le serveur public de
    | démonstration OSRM est interdit en production (quotas et disponibilité).
    | Un repli « ligne droite » signé `straight` n'est utilisé qu'en dernier
    | recours réseau, jamais comme tracé principal.
    */
    'routing' => [
        'google_key' => env('GOOGLE_MAPS_API_KEY'),
        'google_url' => env('BENINFOOD_GOOGLE_ROUTES_URL', 'https://routes.googleapis.com/directions/v2:computeRoutes'),
        'ors_key' => env('OPENROUTESERVICE_API_KEY'),
        'ors_url' => rtrim((string) env('BENINFOOD_ORS_URL', 'https://api.openrouteservice.org/v2/directions'), '/'),
        'osrm_url' => rtrim((string) env('BENINFOOD_OSRM_URL', 'https://router.project-osrm.org'), '/'),
        // Autorise explicitement le serveur OSRM public (démo) hors production.
        'allow_public_osrm' => (bool) env('BENINFOOD_ROUTING_ALLOW_PUBLIC_OSRM', env('APP_ENV') !== 'production'),
        'timeout' => (int) env('BENINFOOD_ROUTING_TIMEOUT', 6),
        'cache_ttl' => (int) env('BENINFOOD_ROUTING_CACHE_TTL', 120),
        // Vitesse moyenne de repli (km/h) pour l'estimation « ligne droite ».
        'fallback_speed_kmh' => (int) env('BENINFOOD_ROUTING_FALLBACK_SPEED', 22),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sélection d'un livreur proche
    |--------------------------------------------------------------------------
    | Recherche autour du point de collecte, fraîcheur GPS exigée, extension
    | progressive du rayon et délai de réponse avant expiration de la demande.
    */
    'driver_selection' => [
        'radius_km' => (float) env('BENINFOOD_DRIVER_SELECTION_RADIUS_KM', 3),
        'max_radius_km' => (float) env('BENINFOOD_DRIVER_SELECTION_MAX_RADIUS_KM', 15),
        'location_max_age_s' => (int) env('BENINFOOD_DRIVER_SELECTION_LOCATION_MAX_AGE_S', 300),
        'request_ttl_s' => (int) env('BENINFOOD_DRIVER_SELECTION_REQUEST_TTL_S', 120),
        'max_candidates' => (int) env('BENINFOOD_DRIVER_SELECTION_MAX_CANDIDATES', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Suivi temps réel des livraisons
    |--------------------------------------------------------------------------
    | Seuils partagés par l'API et l'app mobile : fraîcheur de la position,
    | coefficient d'ETA, rayon d'arrivée, recalcul d'itinéraire et conservation
    | de l'historique GPS (purge quotidienne).
    */
    'tracking' => [
        'eta_coefficient' => (float) env('BENINFOOD_ETA_COEFFICIENT', 1.3),
        'stale_warn_s' => (int) env('BENINFOOD_STALE_WARN_S', 30),
        'stale_hide_eta_s' => (int) env('BENINFOOD_STALE_HIDE_ETA_S', 120),
        'reroute_deviation_m' => (int) env('BENINFOOD_REROUTE_DEVIATION_M', 50),
        'reroute_min_interval_s' => (int) env('BENINFOOD_REROUTE_MIN_INTERVAL_S', 45),
        'arrival_radius_m' => (int) env('BENINFOOD_ARRIVAL_RADIUS_M', 120),
        'max_active_missions' => (int) env('BENINFOOD_MAX_ACTIVE_MISSIONS', 2),
        'history_retention_days' => (int) env('BENINFOOD_HISTORY_RETENTION_DAYS', 30),
        // Hors mission, le heartbeat de présence peut être plus espacé : on ne
        // conserve pas le même rythme que pour un suivi client en direct.
        'idle_min_interval_s' => (int) env('BENINFOOD_TRACKING_IDLE_MIN_INTERVAL_S', 15),
        // Événement broadcast-ready pour une activation Reverb ultérieure.
        // FCM + polling restent le canal temps réel actif par défaut.
        'broadcast_enabled' => (bool) env('BENINFOOD_TRACKING_BROADCAST_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Référentiel géographique centralisé
    |--------------------------------------------------------------------------
    | Source administrative : IGN Bénin, GeoJSON WGS84, licence Etalab 2.0.
    | Le fournisseur de géocodage est interchangeable : aucune clé n'est
    | exposée au client mobile.
    */
    'geography' => [
        'source' => 'IGN Bénin',
        'source_url' => 'https://ign.bj/donnees',
        'data_updated_at' => '2026-09-20',
        'data_path' => database_path('seeders/data/geo'),
        'cache_ttl' => (int) env('BENINFOOD_GEO_CACHE_TTL', 3600),
        'search_per_page' => (int) env('BENINFOOD_GEO_SEARCH_PER_PAGE', 20),
        'geocoding' => [
            'provider' => env('BENINFOOD_GEOCODING_PROVIDER', 'nominatim'),
            'nominatim_url' => rtrim((string) env('BENINFOOD_NOMINATIM_URL', 'https://nominatim.openstreetmap.org'), '/'),
            'user_agent' => env('BENINFOOD_NOMINATIM_USER_AGENT', 'Beninfood/1.0 (contact@beninfood.bj)'),
            'mapbox_token' => env('MAPBOX_ACCESS_TOKEN'),
            'mapbox_url' => rtrim((string) env('BENINFOOD_MAPBOX_GEOCODING_URL', 'https://api.mapbox.com/geocoding/v5/mapbox.places'), '/'),
            'google_key' => env('GOOGLE_GEOCODING_API_KEY'),
            'google_url' => rtrim((string) env('BENINFOOD_GOOGLE_GEOCODING_URL', 'https://maps.googleapis.com/maps/api/geocode/json'), '/'),
            'timeout' => (int) env('BENINFOOD_GEOCODING_TIMEOUT', 5),
            'cache_ttl' => (int) env('BENINFOOD_GEOCODING_CACHE_TTL', 86400),
            // Politique Nominatim : au maximum une requête par seconde.
            'min_interval_ms' => (int) env('BENINFOOD_GEOCODING_MIN_INTERVAL_MS', 1100),
        ],
        'tracking' => [
            'min_interval_s' => (int) env('BENINFOOD_TRACKING_MIN_INTERVAL_S', 4),
            'max_accuracy_m' => (int) env('BENINFOOD_TRACKING_MAX_ACCURACY_M', 100),
            'max_speed_mps' => (float) env('BENINFOOD_TRACKING_MAX_SPEED_MPS', 40),
        ],
        // Limites du Bénin et précision associée à chaque source de
        // coordonnées. Les centres administratifs ne sont jamais présentés
        // comme un pin exact : ils alimentent seulement un tarif estimé.
        'coordinate_bounds' => [
            'min_latitude' => (float) env('BENINFOOD_MIN_LATITUDE', 6.20),
            'max_latitude' => (float) env('BENINFOOD_MAX_LATITUDE', 9.40),
            'min_longitude' => (float) env('BENINFOOD_MIN_LONGITUDE', 1.60),
            'max_longitude' => (float) env('BENINFOOD_MAX_LONGITUDE', 3.80),
        ],
        'coordinate_precision_m' => [
            'gps' => (int) env('BENINFOOD_PRECISION_GPS_M', 20),
            'map' => (int) env('BENINFOOD_PRECISION_MAP_M', 50),
            'geocoded' => (int) env('BENINFOOD_PRECISION_GEOCODED_M', 100),
            'quartier' => (int) env('BENINFOOD_PRECISION_QUARTIER_M', 300),
            'arrondissement' => (int) env('BENINFOOD_PRECISION_ARRONDISSEMENT_M', 1500),
            'commune' => (int) env('BENINFOOD_PRECISION_COMMUNE_M', 5000),
        ],
        'low_precision_sources' => ['quartier', 'arrondissement', 'commune', 'geocoded'],
        'low_precision_max_m' => (int) env('BENINFOOD_LOW_PRECISION_MAX_M', 300),
        'place_consistency_km' => [
            'urban' => (float) env('BENINFOOD_PLACE_CONSISTENCY_URBAN_KM', 2),
            'rural' => (float) env('BENINFOOD_PLACE_CONSISTENCY_RURAL_KM', 5),
        ],
        // Rayon maximal entre un point GPS et le centre IGN d'une localité
        // pour que le géocodage inversé rattache cette localité au point.
        'reverse_locality_max_km' => (float) env('BENINFOOD_REVERSE_LOCALITY_MAX_KM', 3),
        // Candidats officiels proposés à la confirmation : voisinage resserré,
        // triés du plus proche au plus éloigné. Le premier est présélectionné.
        'reverse_candidate_max_m' => (int) env('BENINFOOD_REVERSE_CANDIDATE_MAX_M', 300),
        'reverse_candidate_limit' => (int) env('BENINFOOD_REVERSE_CANDIDATE_LIMIT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Téléphonie / internationalisation
    |--------------------------------------------------------------------------
    */
    'telephony' => [
        'default_country_code' => env('BENINFOOD_DEFAULT_COUNTRY_CODE', '229'),
    ],

];
