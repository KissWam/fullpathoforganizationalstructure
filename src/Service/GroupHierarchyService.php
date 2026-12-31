<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Service;

use Config;
use Group;
use Toolbox;

/**
 * Rebuilds the GLPI group hierarchy from LDAP group DNs.
 *
 * Native GLPI LDAP group import (AuthLDAP::ldapImportGroup) writes
 * `ldap_group_dn` (or `ldap_value` in "users" mode) but never sets
 * `groups_id`, so groups land flat. This service walks the DN's
 * ancestor chain, ensures a native Group exists for each organizational
 * level, and returns the direct parent id for injection before INSERT.
 * CommonTreeDropdown then computes level + completename on its own.
 */
final class GroupHierarchyService
{
    private const CONTEXT = 'plugin:fullpathoforganizationalstructure';

    /** @var bool Re-entrancy guard: parent groups are created via Group::add(). */
    private static bool $processing = false;

    /**
     * Entry point used by the pre_item_add hook.
     * Mutates $input['groups_id'] in place when a parent can be found.
     *
     * @param array $input The Group add input (by reference).
     */
    public static function applyParentFromDn(array &$input): void
    {
        if (self::$processing) {
            return;
        }

        $cfg         = Config::getConfigurationValues(self::CONTEXT);
        $create      = ($cfg['create_missing_parents'] ?? '1') === '1';
        $skipDc      = ($cfg['skip_dc_levels'] ?? '1') === '1';
        $searchBase  = trim((string) ($cfg['root_search_base'] ?? ''));

        $dn = self::extractDn($input);
        if ($dn === null) {
            return;
        }

        $entities_id  = (int) ($input['entities_id'] ?? 0);
        $has_explicit = array_key_exists('is_recursive', $input);
        // Provisional flag used for the structural parents created below:
        // the caller's explicit value, otherwise the entity's usual setting.
        $provisional  = $has_explicit
            ? ((int) $input['is_recursive'] === 1 ? 1 : 0)
            : self::inheritedIsRecursive($entities_id);

        self::$processing = true;
        try {
            $parent_id = self::resolveParentId($dn, $entities_id, $provisional, $create, $skipDc, $searchBase);
            if ($parent_id > 0) {
                $input['groups_id'] = $parent_id;
            }
            // New groups without an explicit flag inherit the recursion
            // setting: from their parent group when attached, otherwise the
            // majority setting of the entity's existing groups. This keeps
            // LDAP-imported / reconciled groups visible in sub-entities.
            if (!$has_explicit) {
                $input['is_recursive'] = self::inheritedIsRecursive(
                    $entities_id,
                    $parent_id > 0 ? $parent_id : null
                );
            }
        } finally {
            self::$processing = false;
        }
    }

    /**
     * Resolve the recursion flag a newly created group should inherit.
     *
     * Order of precedence:
     *  1. An explicitly supplied value (caller knows best).
     *  2. The parent group's flag when the new group is attached to one.
     *  3. The majority flag among the entity's existing groups, so a fresh
     *     import follows the convention already in place (GLPI default 0
     *     when the entity has no group at all).
     *
     * @param int      $entities_id Entity the new group belongs to.
     * @param int|null $parent_id   Direct parent id when already resolved.
     * @param int|null $explicit    Value explicitly requested by the caller.
     */
    public static function inheritedIsRecursive(
        int $entities_id,
        ?int $parent_id = null,
        ?int $explicit = null
    ): int {
        if ($explicit !== null) {
            return $explicit === 1 ? 1 : 0;
        }

        if ($parent_id !== null && $parent_id > 0) {
            $parent_flag = self::parentIsRecursive($parent_id);
            if ($parent_flag !== null) {
                return $parent_flag;
            }
        }

        return self::entityMajorityIsRecursive($entities_id);
    }

    /**
     * Read the recursion flag of an existing group, null when it is gone.
     */
    private static function parentIsRecursive(int $parent_id): ?int
    {
        global $DB;

        $iter = $DB->request([
            'SELECT' => ['is_recursive'],
            'FROM'   => Group::getTable(),
            'WHERE'  => ['id' => $parent_id],
            'LIMIT'  => 1,
        ]);
        foreach ($iter as $row) {
            return (int) $row['is_recursive'] === 1 ? 1 : 0;
        }

        return null;
    }

    /**
     * Majority recursion flag among the groups of one entity.
     * No groups yet (or a tie) keeps the GLPI default of 0.
     */
    private static function entityMajorityIsRecursive(int $entities_id): int
    {
        global $DB;

        $counts = [0 => 0, 1 => 0];
        $iter   = $DB->request([
            'SELECT'   => ['is_recursive'],
            'COUNT'    => 'c',
            'FROM'     => Group::getTable(),
            'WHERE'    => ['entities_id' => $entities_id],
            'GROUPBY'  => 'is_recursive',
        ]);
        foreach ($iter as $row) {
            $flag = (int) $row['is_recursive'] === 1 ? 1 : 0;
            $counts[$flag] += (int) $row['c'];
        }

        return $counts[1] > $counts[0] ? 1 : 0;
    }

    /**
     * Resolve (or create) the direct parent group for a given LDAP DN.
     *
     * @param string $dn           Full LDAP DN of the leaf group (leaf-to-root order).
     * @param int    $entities_id  Entity the leaf group belongs to.
     * @param int    $is_recursive Recursion flag inherited by created parents.
     * @param bool   $create       Whether missing ancestors should be created.
     * @param bool   $skipDc       Whether dc= RDNs are excluded from the tree.
     * @param string $searchBase   Optional LDAP search base DN to strip.
     *
     * @return int The direct parent group id, or 0 if none could be resolved.
     */
    public static function resolveParentId(
        string $dn,
        int $entities_id,
        int $is_recursive,
        bool $create,
        bool $skipDc,
        string $searchBase
    ): int {
        $rdns = self::parseHierarchy($dn, $skipDc, $searchBase);
        if (count($rdns) === 0) {
            return 0;
        }

        // Build from root to leaf; keep the running parent id.
        $rdns         = array_reverse($rdns);
        $parent_id    = 0;
        $runningDn    = '';
        $runningChain = [];

        foreach ($rdns as $rdn) {
            $runningDn = self::composeDn($rdn['raw'], $runningDn);
            $found_id  = self::findGroup($runningDn, $rdn['value'], $parent_id, $entities_id);

            if ($found_id > 0) {
                $parent_id = $found_id;
                $runningChain[] = $rdn['value'];
                continue;
            }

            // Reuse an existing NATIVE group at this level when its LDAP DN
            // path matches the composed path. Without this the resolver would
            // create a duplicate shell group next to the native one.
            $reused = self::findReusableNative(
                $rdn['value'],
                $entities_id,
                array_merge($runningChain, [$rdn['value']]),
                $parent_id,
                $skipDc,
                $searchBase
            );
            if ($reused > 0) {
                $parent_id      = $reused;
                $runningChain[] = $rdn['value'];
                continue;
            }

            if (!$create) {
                return 0;
            }

            $parent_id = self::createParentGroup(
                $rdn['value'],
                $runningDn,
                $parent_id,
                $entities_id,
                $is_recursive
            );
            if ($parent_id === 0) {
                return 0;
            }
            $runningChain[] = $rdn['value'];
        }

        return $parent_id;
    }

    /**
     * Parse a DN into the ordered list of ANCESTOR RDNs (leaf-side first),
     * excluding the leaf itself, dc levels (optional) and the search base.
     * Shared by the resolver and the CLI dry-run preview.
     *
     * @return array<int, array{attr: string, value: string, raw: string}>
     */
    public static function parseHierarchy(
        string $dn,
        bool $skipDc,
        string $searchBase
    ): array {
        $rdns = self::parseDn($dn);
        if (count($rdns) < 2) {
            return [];
        }

        if ($searchBase !== '') {
            $rdns = self::stripBase($rdns, $searchBase);
        }

        // Drop the leaf RDN — we want its parent chain.
        $leaf = array_shift($rdns);

        // LDAP stores many groups as CN=<name>,OU=<same name>,...  When the
        // immediate parent OU duplicates the leaf's name, it is the group's
        // own container, not an organizational level. Skip it too, otherwise
        // we create a same-named parent ("Dept > X > X").
        if (
            $leaf !== null
            && count($rdns) > 0
            && strcasecmp($rdns[0]['value'], $leaf['value']) === 0
        ) {
            array_shift($rdns);
        }

        if ($skipDc) {
            $rdns = array_values(array_filter(
                $rdns,
                static fn (array $rdn): bool => $rdn['attr'] !== 'dc'
            ));
        }

        return $rdns;
    }

    /**
     * Full DN value chain, root -> leaf, lowercased (all RDNs kept, no leaf
     * drop, no same-name dedup). dc= levels and the search base are stripped
     * according to the given settings.
     *
     * @return string[] e.g. ['研究院', '软件技术部', '软件技术部']
     */
    public static function dnChain(string $dn, bool $skipDc, string $searchBase): array
    {
        $rdns = self::parseDn($dn);

        if ($searchBase !== '') {
            $rdns = self::stripBase($rdns, $searchBase);
        }

        if ($skipDc) {
            $rdns = array_values(array_filter(
                $rdns,
                static fn (array $rdn): bool => $rdn['attr'] !== 'dc'
            ));
        }

        // parseDn() is leaf-first; reverse to root-first for chain comparison.
        $chain = array_reverse($rdns);

        return array_map(
            static fn (array $rdn): string => mb_strtolower($rdn['value']),
            $chain
        );
    }

    /**
     * True when $nodeChain (root -> node) describes the same tree position as
     * a group whose own LDAP chain is $nativeChain (root -> leaf). The group
     * itself IS the node, so either:
     *  - the chains are identical (native group IS the org node), or
     *  - the node chain equals the native chain minus its leaf (the common
     *    AD pattern CN=X sitting inside its same-named OU=X).
     * Comparison is case-insensitive.
     */
    public static function chainsMatchAtNode(array $nodeChain, array $nativeChain): bool
    {
        if (count($nodeChain) === 0 || count($nativeChain) === 0) {
            return false;
        }

        if (count($nodeChain) === count($nativeChain)) {
            return self::chainEquals($nodeChain, $nativeChain);
        }

        if (count($nodeChain) === count($nativeChain) - 1) {
            return self::chainEquals($nodeChain, array_slice($nativeChain, 0, -1));
        }

        return false;
    }

    /**
     * Case-insensitive element-wise chain comparison.
     */
    public static function chainEquals(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        $count = count($a);
        for ($i = 0; $i < $count; $i++) {
            if (mb_strtolower($a[$i]) !== mb_strtolower($b[$i])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Extract a usable LDAP DN string from a group DB row (either import mode).
     * Accepts single-RDN values ("OU=X") for reuse purposes.
     */
    public static function rowDn(array $row): ?string
    {
        foreach (['ldap_group_dn', 'ldap_value'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '' && str_contains($value, '=')) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Find an existing NATIVE group that can serve as the hierarchy node for
     * the given path, instead of creating a new shell group. The candidate
     * must carry an LDAP DN whose chain matches the node path, and moving it
     * must not create a cycle.
     *
     * @param string[] $chainValues Node path root -> node, raw values.
     */
    private static function findReusableNative(
        string $name,
        int $entities_id,
        array $chainValues,
        int $parent_id,
        bool $skipDc,
        string $searchBase
    ): int {
        global $DB;

        $iter = $DB->request([
            'SELECT' => ['id', 'groups_id', 'ldap_group_dn', 'ldap_value'],
            'FROM'   => Group::getTable(),
            'WHERE'  => [
                'name'        => $name,
                'entities_id' => $entities_id,
            ],
        ]);

        foreach ($iter as $row) {
            $dn = self::rowDn($row);
            if ($dn === null) {
                continue;
            }

            $nativeChain = self::dnChain($dn, $skipDc, $searchBase);
            if (!self::chainsMatchAtNode($chainValues, $nativeChain)) {
                continue;
            }

            $candidate = (int) $row['id'];
            if ($candidate === $parent_id) {
                return $candidate; // already the parent
            }

            // Cycle guard: never move a group under its own descendant.
            if ($parent_id > 0 && self::isAncestorOf($candidate, $parent_id)) {
                continue;
            }

            if ((int) $row['groups_id'] !== $parent_id) {
                $group = new Group();
                if (!$group->getFromDB($candidate)) {
                    continue;
                }
                if (!$group->update(['id' => $candidate, 'groups_id' => $parent_id])) {
                    Toolbox::logInFile('fpos', sprintf(
                        'Reusing native group #%d failed: could not move under #%d%s',
                        $candidate, $parent_id, PHP_EOL
                    ));
                    continue;
                }
                Toolbox::logInFile('fpos', sprintf(
                    'Reused native group #%d (%s) as hierarchy node under #%d%s',
                    $candidate, addslashes($name), $parent_id, PHP_EOL
                ));
            }

            return $candidate;
        }

        return 0;
    }

    /**
     * True when $ancestorId is on the parent chain of $childId.
     */
    public static function isAncestorOf(int $ancestorId, int $childId): bool
    {
        global $DB;

        $seen    = [];
        $current = $childId;
        while ($current > 0 && !isset($seen[$current])) {
            $seen[$current] = true;
            if ($current === $ancestorId) {
                return true;
            }
            $iter = $DB->request([
                'SELECT' => ['groups_id'],
                'FROM'   => Group::getTable(),
                'WHERE'  => ['id' => $current],
                'LIMIT'  => 1,
            ]);
            foreach ($iter as $row) {
                $current = (int) ($row['groups_id'] ?? 0);
                continue 2;
            }
            break;
        }

        return false;
    }

    /**
     * Extract the LDAP DN from a Group input, supporting both LDAP import modes.
     *
     * - "groups" mode: ldap_group_dn holds the full DN.
     * - "users" mode:  ldap_value holds the DN when ldap_field points at dn/memberof.
     *
     * @param array $input
     * @return string|null
     */
    private static function extractDn(array $input): ?string
    {
        foreach (['ldap_group_dn', 'ldap_value'] as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            if ($value !== '' && str_contains($value, '=') && str_contains($value, ',')) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Parse an LDAP DN into an ordered list of RDNs (leaf first).
     * Handles escaped commas, escaped equals, and \XX hex escapes.
     *
     * @return array<int, array{attr: string, value: string, raw: string}>
     */
    public static function parseDn(string $dn): array
    {
        $segments = self::splitUnescaped($dn, ',');
        $result   = [];

        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            // A multi-valued RDN (cn=a+ou=b) — take the first attribute for naming.
            $first   = self::splitUnescaped($segment, '+')[0] ?? $segment;
            $pair    = self::splitUnescaped($first, '=');
            if (count($pair) < 2) {
                continue;
            }

            $attr  = strtolower(trim(array_shift($pair)));
            $value = self::unescapeDn(implode('=', $pair));
            if ($attr === '' || $value === '') {
                continue;
            }

            $result[] = [
                'attr'  => $attr,
                'value' => $value,
                'raw'   => $segment,
            ];
        }

        return $result;
    }

    /**
     * Strip the directory-structure prefix from a parsed DN so that only
     * organizational levels remain.
     *
     * Two specifications are accepted:
     *  - A single OU/CN name, e.g. `SHPannatek` or `ou=SHPannatek`: locate
     *    that RDN and drop it plus everything above it (rootward). This is
     *    the common case — no need to know the dc= suffix.
     *  - A full base DN, e.g. `ou=SHPannatek,dc=example,dc=com`: exact suffix
     *    match, dropped only when the DN ends with those RDNs.
     *
     * When nothing matches, the DN is left untouched (safe fallback).
     *
     * @param array  $rdns      Leaf-first RDNs of the group.
     * @param string $baseSpec  Configured hierarchy root / search base.
     * @return array
     */
    private static function stripBase(array $rdns, string $baseSpec): array
    {
        $baseSpec = trim($baseSpec);
        if ($baseSpec === '') {
            return $rdns;
        }

        $baseRdns = self::parseDn($baseSpec);
        if (count($baseRdns) === 0) {
            // A bare name such as "SHPannatek" has no '=', so parseDn()
            // yields nothing. Treat the whole spec as a single RDN value.
            $baseRdns = [[
                'attr'  => '',
                'value' => self::unescapeDn($baseSpec),
                'raw'   => $baseSpec,
            ]];
        }

        // Single RDN (bare name or "ou=SHPannatek"): locate by value and
        // cut from there rootward.
        if (count($baseRdns) === 1) {
            $needle = $baseRdns[0]['value'];
            foreach ($rdns as $index => $rdn) {
                if (strcasecmp($rdn['value'], $needle) === 0) {
                    return array_slice($rdns, 0, $index);
                }
            }
            return $rdns; // Root OU not present in this DN — keep everything.
        }

        // Full base DN: exact suffix match from the root end.
        $baseCount = count($baseRdns);
        if (count($rdns) <= $baseCount) {
            return $rdns;
        }

        for ($i = 1; $i <= $baseCount; $i++) {
            $groupRdn = $rdns[count($rdns) - $i];
            $baseRdn  = $baseRdns[count($baseRdns) - $i];
            if (
                $groupRdn['attr'] !== $baseRdn['attr']
                || $groupRdn['value'] !== $baseRdn['value']
            ) {
                return $rdns; // Base does not match — keep everything.
            }
        }

        return array_slice($rdns, 0, count($rdns) - $baseCount);
    }

    /**
     * Compose a child RDN onto a running parent DN.
     */
    private static function composeDn(string $rdn, string $parentDn): string
    {
        return $parentDn === '' ? $rdn : $rdn . ',' . $parentDn;
    }

    /**
     * Find an existing group by DN first, then by name + parent + entity.
     *
     * Uses DBAL queries taking the first row rather than getFromDBByCrit(),
     * which throws TooManyResultsException when duplicates exist (possible
     * for the name+parent fallback with same-named imported groups).
     */
    private static function findGroup(
        string $dn,
        string $name,
        int $parent_id,
        int $entities_id
    ): int {
        global $DB;

        // DN is the strongest identity: the same DN maps to one group per entity.
        $iter = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => Group::getTable(),
            'WHERE'  => [
                'ldap_group_dn' => $dn,
                'entities_id'   => $entities_id,
            ],
            'LIMIT'  => 1,
        ]);
        if (count($iter) > 0) {
            return (int) ($iter->current()['id'] ?? 0);
        }

        // Fallback for pre-existing manually-created hierarchy nodes.
        $iter = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => Group::getTable(),
            'WHERE'  => [
                'name'             => $name,
                'groups_id'         => $parent_id,
                'entities_id'      => $entities_id,
            ],
            'LIMIT'  => 1,
        ]);
        if (count($iter) > 0) {
            return (int) ($iter->current()['id'] ?? 0);
        }

        return 0;
    }

    /**
     * Create a structural parent group. Functional flags are set to 0 so that
     * intermediate levels do not pollute ticket actor dropdowns; the tree
     * itself still renders in Administration > Groups.
     */
    private static function createParentGroup(
        string $name,
        string $dn,
        int $parent_id,
        int $entities_id,
        int $is_recursive
    ): int {
        $group = new Group();
        $input = [
            'name'             => $name,
            'ldap_group_dn'    => $dn,
            'groups_id'         => $parent_id,
            'entities_id'      => $entities_id,
            'is_recursive'     => $is_recursive,
            'is_requester'     => 0,
            'is_assign'        => 0,
            'is_watcher'       => 0,
            'is_task'          => 0,
            'is_notify'        => 0,
            'is_itemgroup'     => 0,
            'is_usergroup'     => 0,
            'is_manager'       => 0,
            'comment'          => 'Auto-created by fullpathoforganizationalstructure (LDAP DN hierarchy)',
        ];

        $id = $group->add($input);

        if ($id === false || $id === 0) {
            Toolbox::logInFile('fpos', 'Failed to create parent group for DN: ' . $dn . PHP_EOL);
            return 0;
        }

        return (int) $id;
    }

    /**
     * Split a string on an unescaped delimiter.
     *
     * @return string[]
     */
    private static function splitUnescaped(string $value, string $delimiter): array
    {
        $parts   = [];
        $current = '';
        $escaped = false;
        $length  = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];

            if ($escaped) {
                $current .= $char;
                $escaped = false;
                continue;
            }

            if ($char === '\\') {
                $current .= $char;
                $escaped = true;
                continue;
            }

            if ($char === $delimiter) {
                $parts[] = $current;
                $current = '';
                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;
        return $parts;
    }

    /**
     * Decode LDAP DN escapes: \XX hex escapes and escaped literal characters.
     */
    private static function unescapeDn(string $value): string
    {
        return preg_replace_callback(
            '/\\\\([0-9a-fA-F]{2}|.)/u',
            static function (array $m): string {
                $token = $m[1];
                if (strlen($token) === 2 && ctype_xdigit($token)) {
                    return chr(hexdec($token));
                }
                return $token;
            },
            $value
        ) ?? $value;
    }
}
