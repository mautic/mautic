<?php

declare(strict_types=1);

use Mautic\PageBundle\Controller\Api\PageApiController;
use Mautic\PageBundle\Entity\Page;

return [
    'routes' => [
        'api' => [
            'mautic_api_pagesstandard' => [
                'standard_entity' => true,
                'name'            => 'pages',
                'path'            => '/pages',
                'controller'      => PageApiController::class,
            ],
        ],
    ],

    'menu' => [
        'main' => [
            'items' => [
                'mautic.page.pages' => [
                    'route'    => 'mautic_page_index',
                    'access'   => ['page:pages:viewown', 'page:pages:viewother'],
                    'parent'   => 'mautic.core.components',
                    'priority' => 100,
                ],
            ],
        ],
    ],

    'categories' => [
        'page' => [
            'class' => Page::class,
        ],
    ],

    'parameters' => [
        'cat_in_page_url'                       => false,
        'google_analytics'                      => null,
        'track_contact_by_ip'                   => false,
        'google_analytics_id'                   => null,
        'google_analytics_trackingpage_enabled' => false,
        'google_analytics_landingpage_enabled'  => false,
        'google_analytics_anonymize_ip'         => false,
        'facebook_pixel_id'                     => null,
        'facebook_pixel_trackingpage_enabled'   => false,
        'facebook_pixel_landingpage_enabled'    => false,
        'do_not_track_404_anonymous'            => false,
        'append_segment_id_tracking_url'        => false,
        'aggregate_analytics'                   => true,
        'track_asset_downloads'                 => true,
        'track_link_clicks'                     => true,
        'respect_global_privacy_control'        => true,
        'respect_do_not_track'                  => true,
        'validate_page_hit_required_data'       => false,
    ],
];
