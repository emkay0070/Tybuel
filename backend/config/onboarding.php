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

    /*
    |--------------------------------------------------------------------------
    | Canonical wizard scenes
    |--------------------------------------------------------------------------
    |
    | The ordered scene identifiers the onboarding wizard renders. This is the
    | single stable vocabulary used to persist resume position
    | (onboarding_sessions.current_scene); the legacy six-value `current_step`
    | vocabulary is kept only for existing drafts and the checklist.
    |
    | The frontend SCENES array must stay in sync with this list.
    */
    'scenes' => [
        'welcome',
        'provider-identity',
        'provider-story',
        'provider-contact',
        'business-profile',
        'services',
        'team',
        'workspace',
        'launch-preview',
        'membership',
        'celebration',
    ],

];
