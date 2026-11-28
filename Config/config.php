<?php

declare(strict_types=1);

return [
    'name'        => 'DNC Domain Inspector',
    'description' => 'Lista kontaktów z blokadą komunikacji (Do Not Contact) z podsumowaniem i filtrowaniem po domenach e-mail, eksportem CSV i przywracaniem kontaktu.',
    'version'     => '1.0.0',
    'author'      => 'Fundacja FEER',

    'routes' => [
        'main' => [
            'mautic_dncdomain_index' => [
                'path'       => '/dnc-domains',
                'controller' => 'MauticPlugin\MauticDncDomainBundle\Controller\DncDomainController::indexAction',
                'method'     => 'GET',
            ],
            'mautic_dncdomain_export' => [
                'path'       => '/dnc-domains/export',
                'controller' => 'MauticPlugin\MauticDncDomainBundle\Controller\DncDomainController::exportAction',
                'method'     => 'GET',
            ],
            'mautic_dncdomain_remove' => [
                'path'       => '/dnc-domains/remove/{dncId}',
                'controller' => 'MauticPlugin\MauticDncDomainBundle\Controller\DncDomainController::removeAction',
                'method'     => 'POST',
                'requirements' => [
                    'dncId' => '\d+',
                ],
            ],
        ],
    ],

    'menu' => [
        'main' => [
            'mautic.dncdomain.menu.index' => [
                'route'     => 'mautic_dncdomain_index',
                'access'    => ['lead:leads:viewown', 'lead:leads:viewother'],
                'iconClass' => 'ri-mail-forbid-line',
                'priority'  => 75,
            ],
        ],
    ],
];
