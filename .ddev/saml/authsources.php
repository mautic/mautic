<?php

declare(strict_types=1);

// Users of the SAML identity provider started by "ddev saml on", as 'username:password' => attributes.
$config = [
    'admin' => ['core:AdminPassword'],

    'example-userpass' => [
        'exampleauth:UserPass',

        // Exists in Mautic already, so SAML logs in to that account.
        'admin:password' => [
            'username'  => 'admin',
            'email'     => 'mautic@ddev.local',
            'firstname' => 'Admin',
            'lastname'  => 'User',
        ],

        // Do not exist in Mautic, so they are created on the first SAML login.
        'user1:password' => [
            'username'  => 'user1',
            'email'     => 'user1@example.com',
            'firstname' => 'First',
            'lastname'  => 'User',
        ],
        'user2:password' => [
            'username'  => 'user2',
            'email'     => 'user2@example.com',
            'firstname' => 'Second',
            'lastname'  => 'User',
        ],
    ],
];
