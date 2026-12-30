<?php

return [
    // Spazio massimo, in MB, per le immagini delle mappe caricate da ciascun utente.
    'storage_quota_mb' => env('MAP_STORAGE_QUOTA_MB', 300),

    // Lato lungo massimo, in pixel: le immagini più grandi vengono ridotte al caricamento.
    'max_dimension' => env('MAP_MAX_DIMENSION', 2048),
];
