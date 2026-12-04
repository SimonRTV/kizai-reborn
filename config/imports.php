<?php

use App\Actions\Equipment\ImportEquipment;
use App\Actions\Pages\ImportPages;
use App\Actions\Users\ImportUsers;

return [
    'resources' => [
        'pages' => ImportPages::class,
        'users' => ImportUsers::class,
        'equipment' => ImportEquipment::class,
    ],
];
