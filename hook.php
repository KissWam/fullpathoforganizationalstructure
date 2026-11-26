<?php

/**
 * Hooks for the Full path of organizational structure plugin.
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Fullpathoforganizationalstructure\Service\GroupHierarchyService;

/**
 * Install: only configuration values are stored (no new DB tables —
 * the group tree reuses native glpi_groups fields).
 */
function plugin_fullpathoforganizationalstructure_install(): bool
{
    $default = [
        'enabled'                => '1',
        'create_missing_parents' => '1',
        'skip_dc_levels'         => '1',
        'root_search_base'       => 'SHPannatek',
    ];
    $existing = Config::getConfigurationValues('plugin:' . FPOS_KEY);

    foreach ($default as $key => $value) {
        if (!array_key_exists($key, $existing)) {
            Config::setConfigurationValues('plugin:' . FPOS_KEY, [$key => $value]);
        }
    }

    return true;
}

/**
 * Uninstall: remove configuration values. Group tree data is intentionally
 * left in place (non-destructive rollback).
 */
function plugin_fullpathoforganizationalstructure_uninstall(): bool
{
    $config = new Config();
    $keys   = array_keys(Config::getConfigurationValues('plugin:' . FPOS_KEY));
    if (count($keys) > 0) {
        $config->deleteConfigurationValues('plugin:' . FPOS_KEY, $keys);
    }

    return true;
}

/**
 * pre_item_add hook on Group.
 *
 * LDAP group import writes ldap_group_dn (or ldap_value in "users" mode) but
 * never sets groups_id, so imported groups land flat at the root.
 * Here we parse the DN, ensure ancestor groups exist, and inject the direct
 * parent id before INSERT. CommonTreeDropdown::prepareInputForAdd() then
 * computes level + completename ("Parent > Child") automatically.
 *
 * @param Group $item The group being added.
 */
function plugin_pre_item_add_fullpathoforganizationalstructure($item): void
{
    if (!($item instanceof Group)) {
        return;
    }

    try {
        $cfg = Config::getConfigurationValues('plugin:' . FPOS_KEY);
        if (($cfg['enabled'] ?? '1') !== '1') {
            return;
        }

        $input = &$item->input;

        // Respect an explicitly provided parent (manual/tree import).
        if (isset($input['groups_id']) && (int) $input['groups_id'] > 0) {
            return;
        }

        GroupHierarchyService::applyParentFromDn($input);
    } catch (Throwable $e) {
        // Never let a hook abort the LDAP import. Log and continue flat.
        Toolbox::logInFile(
            'fpos',
            'pre_item_add failed: ' . $e->getMessage() . PHP_EOL
        );
    }
}
