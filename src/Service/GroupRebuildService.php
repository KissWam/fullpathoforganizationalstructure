<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Service;

use Config;
use DBmysql;
use Group;
use Toolbox;

/**
 * Shared backfill logic for the "rebuild hierarchy" feature.
 *
 * Scans flat groups (groups_id = 0), resolves their parent chain from the
 * LDAP DN stored by native import (ldap_group_dn / ldap_value), and attaches
 * each group to its direct parent. CommonTreeDropdown then recomputes level
 * and completename. Missing structural parents may be created on request.
 *
 * This service is used by BOTH the CLI command and the Web rebuild page so
 * behaviour cannot drift between the two entry points. It never touches
 * group membership (glpi_groups_users) — hierarchy and membership are
 * deliberately independent.
 */
final class GroupRebuildService
{
    private const CONTEXT = 'plugin:fullpathoforganizationalstructure';

    /**
     * Read the plugin configuration needed for DN resolution.
     *
     * @return array{create:bool,skip_dc:bool,base:string}
     */
    private static function settings(): array
    {
        $cfg = Config::getConfigurationValues(self::CONTEXT);
        return [
            'create'  => ($cfg['create_missing_parents'] ?? '1') === '1',
            'skip_dc' => ($cfg['skip_dc_levels'] ?? '1') === '1',
            'base'    => trim((string) ($cfg['root_search_base'] ?? '')),
        ];
    }

    /**
     * Pick the DN from either LDAP import mode.
     */
    private static function pickDn(array $row): ?string
    {
        foreach (['ldap_group_dn', 'ldap_value'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '' && str_contains($value, '=') && str_contains($value, ',')) {
                return $value;
            }
        }
        return null;
    }

    /**
     * True when the group carries an LDAP identity RDN but no resolvable
     * parent chain. GLPI stores ldap_group_dn RELATIVE to the search base,
     * so a top-level OU (direct child of the base) is a single RDN such as
     * "OU=制造中心" — it has "=" but no comma. Such groups are org roots:
     * there is no parent to attach them to.
     */
    private static function hasIdentityRdn(array $row): bool
    {
        foreach (['ldap_group_dn', 'ldap_value'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '' && str_contains($value, '=') && !str_contains($value, ',')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Count how many flat groups exist and how many of them carry a usable DN.
     *
     * @return array{flat:int,with_dn:int,attached:int}
     */
    public function stats(): array
    {
        global $DB;

        $flat = 0;
        $withDn = 0;
        foreach ($DB->request([
            'SELECT' => ['id', 'ldap_group_dn', 'ldap_value'],
            'FROM'   => Group::getTable(),
            'WHERE'  => ['groups_id' => 0],
        ]) as $row) {
            $flat++;
            if (self::pickDn($row) !== null) {
                $withDn++;
            }
        }

        $iter = $DB->request([
            'COUNT' => 'c',
            'FROM'  => Group::getTable(),
            'WHERE' => ['groups_id' => ['>', 0]],
        ]);
        $attached = 0;
        foreach ($iter as $row) {
            $attached = (int) ($row['c'] ?? 0);
        }

        return ['flat' => $flat, 'with_dn' => $withDn, 'attached' => $attached];
    }

    /**
     * Read-only preview of what a rebuild would do. No writes, no parent
     * creation: resolution stops where a parent does not yet exist.
     *
     * @param int $limit Maximum rows to inspect (0 = unlimited).
     * @return array{rows:array<int,array{id:int,name:string,path:string,status:string}>,scanned:int,attachable:int,skipped:int}
     */
    public function preview(int $limit = 0): array
    {
        global $DB;

        $limit = max(0, $limit);
        $s = self::settings();

        $criteria = [
            'SELECT' => ['id', 'name', 'ldap_group_dn', 'ldap_value'],
            'FROM'   => Group::getTable(),
            'WHERE'  => ['groups_id' => 0],
            'ORDER'  => ['id ASC'],
        ];
        if ($limit > 0) {
            $criteria['LIMIT'] = $limit;
        }

        $rows = [];
        $scanned = 0;
        $attachable = 0;
        $skipped = 0;

        foreach ($DB->request($criteria) as $row) {
            $scanned++;
            $dn = self::pickDn($row);
            if ($dn === null) {
                $rows[] = [
                    'id'     => (int) $row['id'],
                    'name'   => (string) $row['name'],
                    'path'   => '',
                    'status' => self::hasIdentityRdn($row) ? 'top_level' : 'no_dn',
                ];
                $skipped++;
                continue;
            }

            $ancestors = GroupHierarchyService::parseHierarchy($dn, $s['skip_dc'], $s['base']);
            $path = implode(' > ', array_reverse(array_column($ancestors, 'value')));
            if ($path === '') {
                $rows[] = [
                    'id'     => (int) $row['id'],
                    'name'   => (string) $row['name'],
                    'path'   => '',
                    'status' => 'no_hierarchy',
                ];
                $skipped++;
                continue;
            }

            $rows[] = [
                'id'     => (int) $row['id'],
                'name'   => (string) $row['name'],
                'path'   => $path,
                'status' => 'attachable',
            ];
            $attachable++;
        }

        return [
            'rows'       => $rows,
            'scanned'    => $scanned,
            'attachable' => $attachable,
            'skipped'    => $skipped,
        ];
    }

    /**
     * Execute the rebuild: create missing parents (if enabled) and attach
     * each resolvable flat group to its direct parent.
     *
     * @param int $limit Maximum rows to process (0 = unlimited).
     * @return array{scanned:int,updated:int,skipped:int,failed:int,actor:string}
     */
    public function execute(int $limit = 0, string $actor = '?'): array
    {
        global $DB;

        $limit = max(0, $limit);
        $s = self::settings();
        $create = $s['create'];

        $criteria = [
            'SELECT' => ['id', 'name', 'ldap_group_dn', 'ldap_value', 'entities_id', 'is_recursive'],
            'FROM'   => Group::getTable(),
            'WHERE'  => ['groups_id' => 0],
            'ORDER'  => ['id ASC'],
        ];
        if ($limit > 0) {
            $criteria['LIMIT'] = $limit;
        }

        $total = 0;
        $done = 0;
        $skip = 0;
        $fail = 0;

        foreach ($DB->request($criteria) as $row) {
            $total++;
            $dn = self::pickDn($row);
            if ($dn === null) {
                $skip++;
                continue;
            }

            try {
                // Missing ancestors follow the entity convention (inherited
                // recursion) rather than the flat group's possibly stale flag.
                $parent_id = GroupHierarchyService::resolveParentId(
                    $dn,
                    (int) $row['entities_id'],
                    GroupHierarchyService::inheritedIsRecursive((int) $row['entities_id']),
                    $create,
                    $s['skip_dc'],
                    $s['base']
                );
            } catch (\Throwable $e) {
                $fail++;
                Toolbox::logInFile('fpos', sprintf(
                    'Rebuild resolve failed id=%d name=%s: %s%s',
                    (int) $row['id'], addslashes((string) $row['name']), $e->getMessage(), PHP_EOL
                ));
                continue;
            }

            if ($parent_id <= 0 || $parent_id === (int) $row['id']) {
                $skip++;
                continue;
            }

            $group = new Group();
            if (!$group->getFromDB((int) $row['id'])) {
                $fail++;
                continue;
            }

            $update = [
                'id'        => (int) $row['id'],
                'groups_id' => $parent_id,
            ];
            // The attached group inherits its parent's recursion flag so the
            // branch stays consistent and visible in sub-entities.
            $inherited = GroupHierarchyService::inheritedIsRecursive((int) $row['entities_id'], $parent_id);
            if ((int) $row['is_recursive'] !== $inherited) {
                $update['is_recursive'] = $inherited;
            }

            $updated = $group->update($update);

            if ($updated) {
                $done++;
            } else {
                $fail++;
            }
        }

        Toolbox::logInFile('fpos', sprintf(
            "Rebuild EXEC (actor=%s): scanned=%d updated=%d skipped=%d failed=%d%s",
            addslashes($actor), $total, $done, $skip, $fail, PHP_EOL
        ));

        return [
            'scanned' => $total,
            'updated' => $done,
            'skipped' => $skip,
            'failed'  => $fail,
            'actor'   => $actor,
        ];
    }
}
