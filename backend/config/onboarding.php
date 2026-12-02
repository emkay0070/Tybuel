<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Launch-enabled business types
    |--------------------------------------------------------------------------
    |
    | Business types offered at the Business entry for the CURRENT launch,
    | keyed by business_category slug => user-facing label.
    |
    | This is a launch gate, not the Provider Type Registry: a business
    | category (and the provider type it maps to) may be fully registered and
    | active in the database and still not be offered until it is listed here.
    | The Business entry is therefore provider-type-neutral — it presents only
    | the types enabled for launch and lets the user choose.
    |
    | Extend this list to introduce new business types (for example
    | wholesalers) later without redesigning the entry flow: add the
    | business_category slug and its label.
    */
    'launch_business_categories' => [
        'hair_salon' => 'Salon',
        'barbershop' => 'Barbershop',
    ],

];
