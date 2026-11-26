<?php

/**
 * ---------------------------------------------------------------------
 *
 * Full path of organizational structure plugin for GLPI
 *
 * Rebuilds the GLPI group hierarchy from LDAP group DNs so that leaf
 * groups display their full organizational path (completename).
 *
 * ---------------------------------------------------------------------
 * @license   GPL-3.0-or-later
 * @link      https://github.com/pannatek/fullpathoforganizationalstructure
 * ---------------------------------------------------------------------
 */

define('FPOS_VERSION', '0.3.0');
define('FPOS_MIN_GLPI', '11.0.0');
// 'max' is exclusive in GLPI: GLPI_VERSION < max. 12.0 must be written 12.0.99.
define('FPOS_MAX_GLPI', '12.0.99');
define('FPOS_KEY', 'fullpathoforganizationalstructure');

// hook.php is NOT auto-loaded by Plugin::load(); it must be required here.
require_once __DIR__ . '/hook.php';

/**
 * Initialize the plugin: register hooks.
 */
function plugin_init_fullpathoforganizationalstructure(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant'][FPOS_KEY] = true;

    // Inject groups_id BEFORE the group is stored. CommonTreeDropdown
    // then computes level/completename itself (no second update needed).
    $PLUGIN_HOOKS['pre_item_add'][FPOS_KEY] = [
        'Group' => 'plugin_pre_item_add_fullpathoforganizationalstructure',
    ];

    // Config page (wrench button in plugin list).
    $PLUGIN_HOOKS['config_page'][FPOS_KEY] = 'config';
}

/**
 * Plugin metadata.
 */
function plugin_version_fullpathoforganizationalstructure(): array
{
    return [
        'name'         => 'Full path of organizational structure',
        'version'      => FPOS_VERSION,
        'author'       => 'KISSWAM',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => 'https://github.com/pannatek/fullpathoforganizationalstructure',
        'requirements' => [
            'glpi' => [
                'min' => FPOS_MIN_GLPI,
                'max' => FPOS_MAX_GLPI,
            ],
            'php'  => [
                'min'  => '8.2',
                'exts' => [
                    'ldap' => ['required' => false],
                ],
            ],
        ],
    ];
}

/**
 * Prerequisites check.
 */
function plugin_fullpathoforganizationalstructure_check_prerequisites(): bool
{
    return true;
}

/**
 * Configuration state.
 */
function plugin_fullpathoforganizationalstructure_check_config($verbose = false): bool
{
    return true;
}
