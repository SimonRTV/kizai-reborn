<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Station team role
    |--------------------------------------------------------------------------
    |
    | Baseline Spatie role granted to every station member. It holds every
    | material permission; station membership (manager, technician, member)
    | decides what a user may do inside a given station.
    |
    */

    'team_role' => 'Équipe de station',

    'default_timezone' => 'Europe/Zurich',

    'invitation_expiry_days' => 7,

    /*
    |--------------------------------------------------------------------------
    | Automatic membership (single-company installs)
    |--------------------------------------------------------------------------
    |
    | When enabled and exactly one non-archived station exists, accounts
    | created by an administrator join that station as plain members.
    | Public self-registration never joins a station automatically: it
    | keeps requiring an invitation.
    |
    */

    'auto_join' => (bool) env('STATIONS_AUTO_JOIN', true),

    'default_location' => 'Local matériel principal',

    'default_categories' => ['Caméras', 'Objectifs', 'Audio', 'Éclairage', 'Machinerie'],
];
