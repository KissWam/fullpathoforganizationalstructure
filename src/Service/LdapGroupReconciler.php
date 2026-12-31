<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Service;

use AuthLDAP;
use Config;
use Group;
use Toolbox;

/**
 * Read-only reconciliation between the LDAP directory and GLPI groups.
 *
 * The diff builder NEVER writes to the database. It enumerates all LDAP
 * groups (both group objects and user memberOf/ou values), loads all GLPI
 * groups that carry an LDAP DN, and classifies the delta into four actions:
 *
 *   ADD    - DN present in LDAP, absent in GLPI            (high confidence)
 *   DELETE - DN present in GLPI, absent in LDAP            (high confidence)
 *   RENAME - same DN but CN differs from GLPI name         (high confidence)
 *   MOVE   - same CN appears as one ADD + one DELETE       (heuristic, medium)
 *
 * MOVE is inherently heuristic: GLPI stores only the DN (ldap_group_dn /
 * ldap_value), not a stable objectGUID/entryUUID. A rename or an OU move
 * both change the DN, so without a persistent identifier the two cannot be
 * distinguished with certainty. Such rows are flagged `needs-review=true`
 * and the CLI refuses to apply them without an explicit opt-in.
 *
 * Write operations are isolated in the apply* methods, which are invoked
 * only by the CLI after `--apply` and an interactive confirmation.
 */
final class LdapGroupReconciler
{
    private const CONTEXT = 'plugin:fullpathoforganizationalstructure';

    /** @var array<string,bool> DN normalised -> seen (guards apply-time recursion) */
    private static array $applying = [];

    /**
     * Build the full read-only diff. No writes are performed anywhere here.
     *
     * @param int $authsId  glpi_authldaps id to read from.
     * @param int $entityId Entity id to reconcile against.
     *
     * @return array{
     *   ldap_count:int, glpi_count:int, actions:array<int,array>,
     *   counts:array<string,int>, warnings:array<int,string>,
     *   auth_name:string, basedn:string
     * }
     */
    public function buildDiff(int $authsId, int $entityId): array
    {
        $warnings = [];

        // Resolve this LDAP server's search base once. BOTH sides of the diff
        // are scoped to the same subtree so that groups belonging to another
        // domain, an AD built-in container or an unrelated OU are excluded
        // symmetrically (otherwise filtering only LDAP turns such groups into
        // false DELETE rows on the GLPI side).
        $auth     = new AuthLDAP();
        $authName = '';
        $basedn   = '';
        if ($auth->getFromDB($authsId)) {
            $authName = (string) ($auth->fields['name'] ?? '');
            $basedn   = trim((string) ($auth->fields['basedn'] ?? ''));
        }
        $scopeRdns = $basedn !== '' ? GroupHierarchyService::parseDn($basedn) : [];

        $ldapRaw  = $this->enumerateLdap($authsId, $warnings);
        $glpiRaw  = $this->loadGlpi($entityId, $scopeRdns);
        $cfg      = Config::getConfigurationValues(self::CONTEXT);
        $skipDc   = ($cfg['skip_dc_levels'] ?? '1') === '1';
        $base     = trim((string) ($cfg['root_search_base'] ?? ''));

        // Normalise keys: DN comparison is case-insensitive on attribute names
        // and, for this deployment, on values too. Trim around commas.
        $ldap = [];
        foreach ($ldapRaw as $dn => $info) {
            $key           = self::dnKey($dn);
            $ldap[$key]    = [
                'dn'          => $dn,
                'cn'          => (string) ($info['cn'] ?? ''),
                'search_type' => (string) ($info['search_type'] ?? ''),
            ];
        }

        $glpi = [];
        foreach ($glpiRaw as $row) {
            $key          = self::dnKey($row['dn']);
            // A DN is unique per entity in practice; keep the first row and
            // surface duplicates as a warning rather than silently dropping.
            if (isset($glpi[$key])) {
                $warnings[] = sprintf(
                    'GLPI has duplicate DN in entity %d: %s (ids %d, %d)',
                    $entityId,
                    $row['dn'],
                    $glpi[$key]['id'],
                    $row['id']
                );
                continue;
            }
            $glpi[$key] = $row;
        }

        $actions  = [];
        $ldapKeys = array_keys($ldap);
        $glpiKeys = array_keys($glpi);

        // 1) RENAME in place — same DN, different CN.
        foreach ($ldapKeys as $key) {
            if (!isset($glpi[$key])) {
                continue;
            }
            $cn  = trim($ldap[$key]['cn']);
            $nm  = trim($glpi[$key]['name']);
            if ($cn === '' || $nm === '' || strcasecmp($cn, $nm) === 0) {
                continue;
            }
            $actions[] = [
                'type'        => 'RENAME',
                'confidence'  => 'high',
                'needs_review'=> false,
                'ldap_dn'     => $ldap[$key]['dn'],
                'ldap_cn'     => $cn,
                'glpi_id'     => $glpi[$key]['id'],
                'glpi_name'   => $nm,
                'glpi_dn'     => $glpi[$key]['dn'],
                'old_path'    => $glpi[$key]['completename'],
                'new_path'    => $this->previewPath($ldap[$key]['dn'], $cn, $skipDc, $base),
                'reason'      => 'Same DN, display name differs from GLPI name',
            ];
        }

        // 2) Set differences on DN.
        $addedKeys   = array_values(array_diff($ldapKeys, $glpiKeys));
        $removedKeys = array_values(array_diff($glpiKeys, $ldapKeys));

        // 3) MOVE detection — pair an ADD with a DELETE sharing the same CN.
        //    Heuristic only: no stable LDAP object id is stored in GLPI.
        $removedByCn = [];
        foreach ($removedKeys as $key) {
            $cnKey = self::cnKey($glpi[$key]['name']);
            if ($cnKey !== '') {
                $removedByCn[$cnKey][] = $key;
            }
        }
        $usedRemoved = [];
        $remainingAdded = [];

        foreach ($addedKeys as $key) {
            $cnKey = self::cnKey($ldap[$key]['cn']);
            $match = null;
            if ($cnKey !== '' && !empty($removedByCn[$cnKey])) {
                foreach ($removedByCn[$cnKey] as $rkey) {
                    if (!isset($usedRemoved[$rkey])) {
                        $match = $rkey;
                        break;
                    }
                }
            }
            if ($match !== null) {
                $usedRemoved[$match] = true;
                $actions[] = [
                    'type'        => 'MOVE',
                    'confidence'  => 'medium',
                    'needs_review'=> true,
                    'ldap_dn'     => $ldap[$key]['dn'],
                    'ldap_cn'     => $ldap[$key]['cn'],
                    'glpi_id'     => $glpi[$match]['id'],
                    'glpi_name'   => $glpi[$match]['name'],
                    'glpi_dn'     => $glpi[$match]['dn'],
                    'old_path'    => $glpi[$match]['completename'],
                    'new_path'    => $this->previewPath($ldap[$key]['dn'], $ldap[$key]['cn'], $skipDc, $base),
                    'reason'      => 'Same CN under a different DN - likely OU move or rename (review required)',
                ];
            } else {
                $remainingAdded[] = $key;
            }
        }

        // 3b) RENAME detection — pair an ADD with a DELETE sharing the same
        //     parent chain (only the leaf RDN differs). Because the LDAP CN
        //     is also the RDN, an in-place rename changes the DN; without a
        //     stable object id this is the best available signal. Flagged for
        //     manual review (medium confidence).
        $removedByParent = [];
        foreach ($removedKeys as $key) {
            if (isset($usedRemoved[$key])) {
                continue;
            }
            $p = self::parentChainKey($glpi[$key]['dn']);
            if ($p !== '') {
                $removedByParent[$p][] = $key;
            }
        }
        $renamedAdded = [];
        foreach ($remainingAdded as $key) {
            $p     = self::parentChainKey($ldap[$key]['dn']);
            $match = null;
            if ($p !== '' && !empty($removedByParent[$p])) {
                foreach ($removedByParent[$p] as $rkey) {
                    if (!isset($usedRemoved[$rkey])) {
                        $match = $rkey;
                        break;
                    }
                }
            }
            if ($match !== null) {
                $usedRemoved[$match] = true;
                $actions[] = [
                    'type'        => 'RENAME',
                    'confidence'  => 'medium',
                    'needs_review'=> true,
                    'ldap_dn'     => $ldap[$key]['dn'],
                    'ldap_cn'     => $ldap[$key]['cn'],
                    'glpi_id'     => $glpi[$match]['id'],
                    'glpi_name'   => $glpi[$match]['name'],
                    'glpi_dn'     => $glpi[$match]['dn'],
                    'old_path'    => $glpi[$match]['completename'],
                    'new_path'    => $this->previewPath($ldap[$key]['dn'], $ldap[$key]['cn'], $skipDc, $base),
                    'reason'      => 'Same parent OU, leaf CN changed - likely in-place rename (review required)',
                ];
            } else {
                $renamedAdded[] = $key;
            }
        }
        $remainingAdded = $renamedAdded;

        // 4) Plain ADD.
        foreach ($remainingAdded as $key) {
            $actions[] = [
                'type'        => 'ADD',
                'confidence'  => 'high',
                'needs_review'=> false,
                'ldap_dn'     => $ldap[$key]['dn'],
                'ldap_cn'     => $ldap[$key]['cn'],
                'glpi_id'     => 0,
                'glpi_name'   => '',
                'glpi_dn'     => '',
                'old_path'    => '',
                'new_path'    => $this->previewPath($ldap[$key]['dn'], $ldap[$key]['cn'], $skipDc, $base),
                'reason'      => 'New LDAP DN not present in GLPI',
            ];
        }

        // 5) Plain DELETE (unpaired removals).
        foreach ($removedKeys as $key) {
            if (isset($usedRemoved[$key])) {
                continue;
            }
            $actions[] = [
                'type'        => 'DELETE',
                'confidence'  => 'high',
                'needs_review'=> true,
                'ldap_dn'     => '',
                'ldap_cn'     => '',
                'glpi_id'     => $glpi[$key]['id'],
                'glpi_name'   => $glpi[$key]['name'],
                'glpi_dn'     => $glpi[$key]['dn'],
                'old_path'    => $glpi[$key]['completename'],
                'new_path'    => '',
                'reason'      => 'GLPI group DN no longer found in LDAP',
            ];
        }

        $order = ['ADD'=>0, 'RENAME'=>1, 'MOVE'=>2, 'DELETE'=>3];
        usort($actions, static function (array $a, array $b) use ($order): int {
            $t = $order[$a['type']] <=> $order[$b['type']];
            if ($t !== 0) {
                return $t;
            }
            return strcasecmp($a['ldap_cn'] !== '' ? $a['ldap_cn'] : $a['glpi_name'], $b['ldap_cn'] !== '' ? $b['ldap_cn'] : $b['glpi_name']);
        });

        $counts = ['ADD'=>0, 'RENAME'=>0, 'MOVE'=>0, 'DELETE'=>0];
        foreach ($actions as $a) {
            $counts[$a['type']]++;
        }

        return [
            'ldap_count' => count($ldap),
            'glpi_count' => count($glpi),
            'actions'    => $actions,
            'counts'     => $counts,
            'warnings'   => $warnings,
            'auth_name'  => $authName,
            'basedn'     => $basedn,
        ];
    }

    /**
     * Preview the full organizational path for a DN (ancestors + leaf CN).
     * Pure string work — no DB/LDAP writes and no parent creation.
     */
    private function previewPath(string $dn, string $leafCn, bool $skipDc, string $base): string
    {
        $ancestors = GroupHierarchyService::parseHierarchy($dn, $skipDc, $base);
        $names     = array_reverse(array_column($ancestors, 'value'));
        $names[]   = $leafCn;
        return implode(' > ', array_values(array_filter($names, static fn ($n) => $n !== '')));
    }

    /**
     * Enumerate ALL LDAP groups via GLPI's own AuthLDAP API.
     *
     * Replicates the two-pass collection used by AuthLDAP::getAllGroups()
     * (group objects + user memberOf/ou values) but deliberately does NOT
     * subtract groups already present in GLPI — reconciliation needs the
     * complete directory picture.
     *
     * @return array<string,array{cn:string,search_type:string}>
     */
    private function enumerateLdap(int $authsId, array &$warnings): array
    {
        $ldap = new AuthLDAP();
        if (!$ldap->getFromDB($authsId)) {
            throw new \RuntimeException("LDAP server #$authsId not found");
        }

        $ds = $ldap->connect();
        if (!$ds) {
            throw new \RuntimeException('Cannot connect to LDAP server #' . $authsId . ' (' . $ldap->fields['host'] . ')');
        }

        $limited = false;
        $infos   = [];
        $filter  = '';
        $filter2 = '';

        $searchType = (int) ($ldap->fields['group_search_type'] ?? AuthLDAP::GROUP_SEARCH_USER);
        if (in_array($searchType, [AuthLDAP::GROUP_SEARCH_GROUP, AuthLDAP::GROUP_SEARCH_BOTH], true)) {
            $infos = AuthLDAP::getGroupsFromLDAP($ds, $ldap, $filter, $limited, true, $infos);
        }
        if (in_array($searchType, [AuthLDAP::GROUP_SEARCH_USER, AuthLDAP::GROUP_SEARCH_BOTH], true)) {
            $infos = AuthLDAP::getGroupsFromLDAP($ds, $ldap, $filter2, $limited, false, $infos);
        }
        if ($limited) {
            $warnings[] = 'LDAP result limit was reached; the diff may be incomplete.';
        }

        // Scope guard -------------------------------------------------------
        // group_search_type=BOTH + a memberOf search walks the whole domain
        // (and referrals), so the enumeration returns groups OUTSIDE this
        // server's search base: AD built-in containers (CN=Users,DC=...) and
        // groups from a different domain (e.g. DC=cz,DC=panna,DC=com when
        // reconciling the Panna server). Those are not part of this server's
        // organizational tree and must never become ADD suggestions.
        //
        // Filter by THIS server's own basedn (not the plugin-wide
        // root_search_base) so each LDAP server stays within its own subtree
        // and servers never steal each other's groups. Suffix match on RDN
        // pairs, case-insensitive — matching the hierarchy parser's rules.
        $basedn = trim((string) ($ldap->fields['basedn'] ?? ''));
        if ($basedn !== '') {
            $baseRdns = GroupHierarchyService::parseDn($basedn);
            if (count($baseRdns) > 0) {
                $kept    = [];
                $dropped = 0;
                foreach ($infos as $dn => $info) {
                    if (self::isInSubtree((string) $dn, $baseRdns)) {
                        $kept[$dn] = $info;
                    } else {
                        $dropped++;
                    }
                }
                if ($dropped > 0) {
                    $warnings[] = sprintf(
                        'Filtered %d LDAP group(s) outside search base "%s" (other domain or built-in container).',
                        $dropped,
                        $basedn
                    );
                }
                $infos = $kept;
            }
        }

        return $infos;
    }

    /**
     * Whether a DN lies inside the subtree defined by a base RDN chain.
     *
     * Compares the trailing RDN pairs of the DN against the full base chain,
     * case-insensitively. Values are already unescaped by parseDn(). This is a
     * pure structural check: it does not depend on the plugin's hierarchy
     * root (which controls path rendering, not directory membership).
     *
     * @param string $dn       Full group DN.
     * @param array  $baseRdns Parsed base DNs (leaf-first) from parseDn().
     */
    private static function isInSubtree(string $dn, array $baseRdns): bool
    {
        $count = count($baseRdns);
        if ($count === 0) {
            return true;
        }
        $dnRdns = GroupHierarchyService::parseDn($dn);
        if (count($dnRdns) < $count) {
            return false;
        }
        $offset = count($dnRdns) - $count;
        for ($i = 0; $i < $count; $i++) {
            $d = $dnRdns[$offset + $i];
            $b = $baseRdns[$i];
            if (
                strcasecmp($d['attr'], $b['attr']) !== 0
                || strcasecmp($d['value'], $b['value']) !== 0
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Load every GLPI group in the entity that carries an LDAP DN.
     *
     * When $scopeRdns is non-empty, groups whose DN lies outside that subtree
     * are skipped. This mirrors the LDAP-side scope guard so both sides are
     * compared over the same directory portion (e.g. only ou=SHPannatek).
     *
     * @param array $scopeRdns Parsed base RDNs (leaf-first) to scope by.
     * @return array<int,array{id:int,name:string,dn:string,field:string,groups_id:int,completename:string}>
     */
    private function loadGlpi(int $entityId, array $scopeRdns = []): array
    {
        global $DB;

        // Two explicit queries instead of a top-level OR: GLPI's DBAL OR
        // precedence with mixed criteria is ambiguous across versions.
        //
        // IMPORTANT: exclude structural parent groups auto-created by this
        // plugin. They were synthesised from the DN's OU chain, not imported
        // from an LDAP group object, so they must never be treated as
        // "deleted" just because the LDAP group enumeration (which returns
        // group objects / memberOf values only) does not list the OU nodes.
        $seen = [];
        $rows = [];
        foreach (['ldap_group_dn', 'ldap_value'] as $field) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name', $field, 'groups_id', 'completename', 'comment'],
                'FROM'   => Group::getTable(),
                'WHERE'  => [
                    'entities_id' => $entityId,
                    $field        => ['!=', ''],
                ],
            ]) as $row) {
                $dn = trim((string) ($row[$field] ?? ''));
                // Skip plugin-created structural parents (PHP-side check also
                // handles NULL comments, which SQL NOT LIKE would drop).
                $comment = (string) ($row['comment'] ?? '');
                if (str_contains($comment, 'Auto-created by fullpath')) {
                    continue;
                }
                if ($dn === '' || strpos($dn, '=') === false || isset($seen[(int) $row['id']])) {
                    continue;
                }
                // Scope guard: ignore GLPI groups outside this server's
                // subtree so they do not become false DELETE rows.
                if (count($scopeRdns) > 0 && !self::isInSubtree($dn, $scopeRdns)) {
                    continue;
                }
                $seen[(int) $row['id']] = true;
                $rows[] = [
                    'id'            => (int) $row['id'],
                    'name'          => (string) $row['name'],
                    'dn'            => $dn,
                    'field'         => $field,
                    'groups_id'     => (int) $row['groups_id'],
                    'completename'  => (string) $row['completename'],
                ];
            }
        }
        return $rows;
    }

    /** Normalise a DN for case-insensitive set comparison. */
    private static function dnKey(string $dn): string
    {
        $dn = preg_replace('/\s*,\s*/', ',', trim($dn)) ?? $dn;
        return strtolower($dn);
    }

    /** Normalise a CN for pairing heuristics. */
    private static function cnKey(string $cn): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $cn) ?? $cn));
    }

    /**
     * Return the parent chain of a DN (everything after the first RDN),
     * normalised. Used to detect in-place renames: same parents, new leaf.
     */
    private static function parentChainKey(string $dn): string
    {
        $parts = preg_split('/(?<!\\\\)\,/', $dn) ?: [];
        array_shift($parts); // drop leaf RDN
        if (count($parts) === 0) {
            return '';
        }
        return self::dnKey(implode(',', $parts));
    }

    /* ------------------------------------------------------------------ *
     * Apply operations — called ONLY by the CLI after explicit opt-in.
     * ------------------------------------------------------------------ */

    /**
     * Create a new GLPI group from an ADD action. The pre_item_add hook
     * injects groups_id so the core computes level + completename.
     *
     * @return int New group id, or 0 on failure.
     */
    public function applyAdd(array $action, int $entityId): int
    {
        $dn = (string) ($action['ldap_dn'] ?? '');
        $cn = (string) ($action['ldap_cn'] ?? '');
        if ($dn === '' || $cn === '') {
            return 0;
        }
        $key = self::dnKey($dn);
        if (isset(self::$applying[$key])) {
            return 0;
        }
        self::$applying[$key] = true;
        try {
            $group = new Group();
            // is_recursive is intentionally left to the pre_item_add hook,
            // which inherits it from the parent group / entity convention
            // instead of forcing 0 (so new groups stay visible in sub-entities).
            $id = $group->add([
                'name'          => $cn,
                'ldap_group_dn' => $dn,
                'entities_id'   => $entityId,
            ]);
            if ($id === false || $id === 0) {
                Toolbox::logInFile('fpos', 'reconcile ADD failed: ' . $dn . PHP_EOL);
                return 0;
            }
            return (int) $id;
        } catch (\Throwable $e) {
            Toolbox::logInFile('fpos', 'reconcile ADD error: ' . $e->getMessage() . PHP_EOL);
            return 0;
        } finally {
            unset(self::$applying[$key]);
        }
    }

    /**
     * Apply a RENAME or MOVE: update the name/DN and recompute the parent
     * from the new DN so completename reflects the new location.
     */
    public function applyMoveOrRename(array $action, int $entityId): bool
    {
        global $DB;

        $gid = (int) ($action['glpi_id'] ?? 0);
        $dn  = (string) ($action['ldap_dn'] ?? '');
        $cn  = (string) ($action['ldap_cn'] ?? '');
        if ($gid <= 0 || $dn === '' || $cn === '') {
            return false;
        }

        $group = new Group();
        if (!$group->getFromDB($gid)) {
            return false;
        }

        $cfg     = Config::getConfigurationValues(self::CONTEXT);
        $skipDc  = ($cfg['skip_dc_levels'] ?? '1') === '1';
        $base    = trim((string) ($cfg['root_search_base'] ?? ''));
        $create  = ($cfg['create_missing_parents'] ?? '1') === '1';

        $parentId = 0;
        try {
            $parentId = GroupHierarchyService::resolveParentId(
                $dn,
                $entityId,
                (int) ($group->fields['is_recursive'] ?? 0),
                $create,
                $skipDc,
                $base
            );
        } catch (\Throwable $e) {
            Toolbox::logInFile('fpos', 'reconcile MOVE parent resolution failed: ' . $e->getMessage() . PHP_EOL);
            return false;
        }

        // Determine which DN column this group uses, so we update the right one.
        $row = [];
        foreach ($DB->request([
            'SELECT' => ['ldap_group_dn', 'ldap_value'],
            'FROM'   => Group::getTable(),
            'WHERE'  => ['id' => $gid],
            'LIMIT'  => 1,
        ]) as $r) {
            $row = $r;
        }
        $dnField = !empty($row['ldap_group_dn']) ? 'ldap_group_dn' : 'ldap_value';

        $input = [
            'id'      => $gid,
            'name'    => $cn,
            $dnField  => $dn,
        ];
        if ($parentId > 0 && $parentId !== $gid) {
            $input['groups_id'] = $parentId;
        }

        try {
            return (bool) $group->update($input);
        } catch (\Throwable $e) {
            Toolbox::logInFile('fpos', 'reconcile MOVE update failed: ' . $e->getMessage() . PHP_EOL);
            return false;
        }
    }

    /**
     * Physically delete a GLPI group. DANGEROUS and IRREVERSIBLE.
     * Called by both Web (apply_risky) and CLI (--apply --type=DELETE) after
     * their respective confirmation gates. GLPI core (pre_deleteItem)
     * reparents direct children to the deleted group's parent; structural
     * parent groups are left intact.
     */
    public function hardDelete(array $action): bool
    {
        $gid = (int) ($action['glpi_id'] ?? 0);
        if ($gid <= 0) {
            return false;
        }
        $group = new Group();
        if (!$group->getFromDB($gid)) {
            return false;
        }
        try {
            return (bool) $group->delete(['id' => $gid], true);
        } catch (\Throwable $e) {
            Toolbox::logInFile('fpos', 'reconcile hard delete failed: ' . $e->getMessage() . PHP_EOL);
            return false;
        }
    }

    /**
     * Soft-delete marker: prepend a flag to the group comment. This is
     * reversible and does NOT remove the group or its children.
     */
    public function markDelete(array $action): bool
    {
        $gid = (int) ($action['glpi_id'] ?? 0);
        if ($gid <= 0) {
            return false;
        }
        $group = new Group();
        if (!$group->getFromDB($gid)) {
            return false;
        }
        $comment = (string) ($group->fields['comment'] ?? '');
        if (str_contains($comment, '[FPOS:LDAP-GONE]')) {
            return true;
        }
        $prefix = '[FPOS:LDAP-GONE] ';
        try {
            return (bool) $group->update([
                'id'      => $gid,
                'comment' => $prefix . $comment,
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('fpos', 'reconcile DELETE mark failed: ' . $e->getMessage() . PHP_EOL);
            return false;
        }
    }
}
