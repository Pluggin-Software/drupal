<?php

/**
 * Drupal (core 2.113.0): a connector — a client class (DrupalAPI) and this
 * declaration, nothing a person opens. Added and managed from Admin →
 * Integrations (docs/architecture/integrations.md, "The connector shape").
 */
$config = [
    // Bump the patch digit for a fix, the minor one only for a feature;
    // never renumber a released version. Keep module.json's "version" the same.
    "version_number" => '1.0.0',
    "module_name" => "Drupal",
    "author" => "Kevin Bruce",

    'integrations' => [
        'drupal' => [
            'label'   => 'Drupal (JSON:API basic auth)',
            'kind'    => 'none',
            'secrets' => [
                'base_url' => [
                    'label'         => 'Drupal site address (https://…)',
                    'required'      => true,
                    'legacy_config' => 'api.drupal_base_url',
                ],
                'username' => [
                    'label'         => 'API username',
                    'required'      => true,
                    'legacy_config' => 'api.drupal_admin_un',
                ],
                'password' => [
                    'label'         => 'API password',
                    'required'      => true,
                    'legacy_config' => 'api.drupal_admin_pw',
                ],
            ],
            // Resolves to estuaries_modules\Drupal\Drupal (Integrations::provider_class()).
            'provider'     => 'Drupal',
            'probe'        => 'probe',
            'probe_static' => true,
            'roles'        => [1, 2],
        ],
    ],
];
