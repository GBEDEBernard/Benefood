<?php

return [
    'array' => 'Le champ :attribute doit être un tableau.',
    'boolean' => 'Le champ :attribute doit être vrai ou faux.',
    'date' => 'Le champ :attribute doit être une date valide.',
    'exists' => 'La valeur sélectionnée pour :attribute est invalide.',
    'in' => 'La valeur sélectionnée pour :attribute est invalide.',
    'integer' => 'Le champ :attribute doit être un entier.',
    'max' => [
        'numeric' => 'Le champ :attribute ne doit pas être supérieur à :max.',
        'string' => 'Le champ :attribute ne doit pas dépasser :max caractères.',
    ],
    'min' => [
        'numeric' => 'Le champ :attribute doit être au moins :min.',
        'string' => 'Le champ :attribute doit contenir au moins :min caractères.',
    ],
    'numeric' => 'Le champ :attribute doit être un nombre.',
    'required' => 'Le champ :attribute est obligatoire.',
    'required_with' => 'Le champ :attribute est obligatoire quand :values est renseigné.',
    'size' => [
        'numeric' => 'Le champ :attribute doit valoir :size.',
        'string' => 'Le champ :attribute doit contenir :size caractères.',
    ],
    'string' => 'Le champ :attribute doit être une chaîne de caractères.',
    'uuid' => 'Le champ :attribute doit être un identifiant valide.',

    'custom' => [
        'place.pays' => [
            'required_with' => 'Le pays est obligatoire quand un lieu est sélectionné.',
            'string' => 'Le pays doit être un code ISO à deux lettres (ex. BJ).',
            'size' => 'Le pays doit être un code ISO à deux lettres (ex. BJ).',
            'exists' => 'Ce pays est inconnu ou inactif.',
        ],
        'place.*_id' => [
            'numeric' => 'L’identifiant du lieu doit être un nombre.',
        ],
    ],

    'attributes' => [
        'place' => 'lieu',
        'place.pays' => 'pays',
        'place.pays_nom' => 'nom du pays',
        'place.departement_id' => 'département',
        'place.departement_nom' => 'nom du département',
        'place.commune_id' => 'commune',
        'place.commune_nom' => 'nom de la commune',
        'place.arrondissement_id' => 'arrondissement',
        'place.arrondissement_nom' => 'nom de l’arrondissement',
        'place.quartier_id' => 'quartier',
        'place.quartier_nom' => 'nom du quartier',
        'place.adresse_complement' => 'complément d’adresse',
        'place.latitude' => 'latitude du lieu',
        'place.longitude' => 'longitude du lieu',
        'latitude' => 'latitude',
        'longitude' => 'longitude',
        'full_address' => 'adresse complète',
        'address' => 'adresse',
        'label' => 'libellé',
        'city' => 'ville',
        'area' => 'quartier',
    ],
];
