<?php

return [
    // Enable once live rental stock is available.
    'luxury_rentals' => env('LUXURY_RENTALS_ENABLED', false),

    // Public brokers directory stays off until more agents are on the roster.
    'brokers_directory' => env('BROKERS_DIRECTORY_ENABLED', false),
];
