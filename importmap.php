<?php

declare(strict_types=1);

$appEntrypoint = file_exists(__DIR__.'/docroot/app/bundles/CoreBundle/Assets/app.js')
    ? './docroot/app/bundles/CoreBundle/Assets/app.js'
    : './app/bundles/CoreBundle/Assets/app.js';

return [
    'app' => [
        'path'       => $appEntrypoint,
        'entrypoint' => true,
    ],
    'zxcvbn' => ['version' => '4.4.2'],
];
