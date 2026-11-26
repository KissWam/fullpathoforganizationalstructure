<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Service;

use DBmysql;
use Glpi\DBAL\QueryExpression;
use Group;
use Toolbox;

/**
 * Detects and merges duplicate GLPI groups caused by two overlapping
 * mechanisms:
 *
 *  - GLPI native LDAP import creates one group per AD object (department OUs
 *    AND the same-named CN security groups inside them). These carry the
 *    group MEMBERS via memberOf synchronization.
 *  - The rebuild resolver used to create empty shell groups for hierarchy
 *    levels when it could not reuse the native ones. These shells carry the
 *    hierarchy CHILDREN but no members.
 *
 * A merge re-parents the shell's child groups to the matching native group
 * and physically deletes the shell, so one real group holds both members and
 * hierarchy. Pairs whose LDAP DN paths do not point at the same tree position
 * (same name in different AD branches) are NEVER merged automatically — they
 * are listed for manual review only.
 *
 * Safety: execute() re-validates every pair server-side; the caller enforces
 * config:UPDATE + CSRF + a fresh backup + confirmation phrase.
 */
final class MergeDuplicatesService
{
    public const MARKER = 'Auto-created by fullpathoforganizationalstructure';

    /**
     * Read-only scan of duplicate-name clusters.
     *
     * @return array{
     *   pairs: array<int, array{
     *     shell_id:int, shell_name:string, shell_children:int, shell_members:int, shell_dn:string,
     *     native_id:int, native_name:string, native_members:int, native_dn:string,
     *     eligible:bool, reason:string
     *   }>,
     *   unmatched: array<int, array{id:int,name:string,children:int,members:int,dn:string,reason:string}>,
     *   clusters:int, eligible:int
     * }
     */
    public function preview(): array
    {
        global $DB;

        $cfg = \Config::getConfigurationValues('plugin:fullpathoforganizationalstructure');
        $skipDc     = ($cfg['skip_dc_levels'] ?? '1') === '1';
        $searchBase = trim((string) ($cfg['root_search_base'] ?? ''));

        $groups = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'groups_id', 'comment', 'entities_id', 'ldap_group_dn', 'ldap_value'],
            'FROM'   => Group::getTable(),
            'ORDER'  => ['id ASC'],
        ]) as $row) {
            $groups[(int) $row['id']] = $row;
        }

        // member + children counts in two aggregate queries.
        $members = [];
        foreach ($DB->request([
            'SELECT' => ['groups_id', new QueryExpression('COUNT(*) AS c')],
            'FROM'   => 'glpi_groups_users',
            'GROUPBY' => 'groups_id',
        ]) as $row) {
            $members[(int) $row['groups_id']] = (int) $row['c'];
        }
        $children = [];
        foreach ($DB->request([
            'SELECT' => ['groups_id', new QueryExpression('COUNT(*) AS c')],
            'FROM'   => Group::getTable(),
            'WHERE'  => ['groups_id' => ['>', 0]],
            'GROUPBY' => 'groups_id',
        ]) as $row) {
            $children[(int) $row['groups_id']] = (int) $row['c'];
        }

        // Cluster by name + entity (only duplicated names).
        $byName = [];
        foreach ($groups as $id => $row) {
            $key = mb_strtolower((string) $row['name']) . '#' . (int) $row['entities_id'];
            $byName[$key][] = (int) $id;
        }

        $pairs      = [];
        $unmatched  = [];
        $clusters   = 0;
        $eligible   = 0;

        foreach ($byName as $key => $ids) {
            if (count($ids) < 2) {
                continue;
            }
            $clusters++;

            $shells  = [];
            $natives = [];
            foreach ($ids as $id) {
                $row = $groups[$id];
                $isShell = str_contains((string) ($row['comment'] ?? ''), self::MARKER);
                if ($isShell) {
                    $shells[] = $id;
                } else {
                    $natives[] = $id;
                }
            }

            if (count($shells) === 0 || count($natives) === 0) {
                // Same-name groups but no plugin shell involved (pure AD-side
                // duplicates) — not our scope; list for manual review.
                foreach ($shells as $sid) {
                    $unmatched[] = $this->unmatchedRow($groups, $children, $members, $sid, 'shell_without_native');
                }
                continue;
            }

            $takenNatives = [];
            foreach ($shells as $sid) {
                $shellRow   = $groups[$sid];
                $shellChain = $this->chainOf($shellRow, $skipDc, $searchBase);

                $best = null;
                foreach ($natives as $nid) {
                    if (isset($takenNatives[$nid])) {
                        continue;
                    }
                    $nativeRow = $groups[$nid];
                    $nativeChain = $this->chainOf($nativeRow, $skipDc, $searchBase);
                    if (
                        $nativeChain !== null
                        && $shellChain !== null
                        && GroupHierarchyService::chainsMatchAtNode($shellChain, $nativeChain)
                    ) {
                        $best = $nid;
                        break;
                    }
                }

                if ($best === null) {
                    $unmatched[] = $this->unmatchedRow($groups, $children, $members, $sid, 'no_matching_native');
                    continue;
                }

                $takenNatives[$best] = true;
                $nativeRow = $groups[$best];

                // Cycle guard: shell must not sit on the native's parent chain
                // and vice versa (possible in manually re-arranged trees).
                if (
                    GroupHierarchyService::isAncestorOf($sid, $best)
                    || GroupHierarchyService::isAncestorOf($best, $sid)
                ) {
                    $unmatched[] = $this->unmatchedRow($groups, $children, $members, $sid, 'cycle_risk');
                    continue;
                }

                $eligible++;
                $pairs[] = [
                    'shell_id'       => $sid,
                    'shell_name'     => (string) $shellRow['name'],
                    'shell_children' => $children[$sid] ?? 0,
                    'shell_members'  => $members[$sid] ?? 0,
                    'shell_dn'       => (string) ($shellRow['ldap_group_dn'] ?? ''),
                    'native_id'      => $best,
                    'native_name'    => (string) $nativeRow['name'],
                    'native_members' => $members[$best] ?? 0,
                    'native_dn'      => $this->displayDn($nativeRow),
                    'eligible'       => true,
                    'reason'         => '',
                ];
            }
        }

        return [
            'pairs'      => $pairs,
            'unmatched'  => $unmatched,
            'clusters'   => $clusters,
            'eligible'   => $eligible,
        ];
    }

    /**
     * Execute merges for the given shell group ids. Every shell is
     * re-validated against a freshly computed preview; only currently
     * eligible pairs are processed.
     *
     * @param int[]  $shellIds
     * @param string $actor
     * @return array{merged:int,children_moved:int,removed:int,skipped:int,failed:int}
     */
    public function execute(array $shellIds, string $actor): array
    {
        $out = ['merged' => 0, 'children_moved' => 0, 'removed' => 0, 'skipped' => 0, 'failed' => 0];

        $eligibleShells = [];
        foreach ($this->preview()['pairs'] as $pair) {
            if ($pair['eligible']) {
                $eligibleShells[(int) $pair['shell_id']] = $pair;
            }
        }

        $seen = [];
        foreach ($shellIds as $id) {
            $sid = filter_var($id, FILTER_VALIDATE_INT);
            if ($sid === false || $sid <= 0 || isset($seen[$sid])) {
                $out['skipped']++;
                continue;
            }
            $seen[$sid] = true;

            $pair = $eligibleShells[$sid] ?? null;
            if ($pair === null) {
                // Not (or no longer) an eligible pair — refuse, never trust POST.
                $out['skipped']++;
                Toolbox::logInFile('fpos', sprintf(
                    'Merge SKIPPED (actor=%s): shell #%d is not an eligible pair%s',
                    addslashes($actor), $sid, PHP_EOL
                ));
                continue;
            }

            $nativeId = (int) $pair['native_id'];

            $shell = new Group();
            if (!$shell->getFromDB($sid)) {
                $out['skipped']++;
                continue;
            }

            // 1) Re-parent the shell's children to the native group.
            $moved = 0;
            foreach ($this->childIdsOf($sid) as $childId) {
                $child = new Group();
                if (!$child->getFromDB((int) $childId)) {
                    continue;
                }
                if ($child->update(['id' => (int) $childId, 'groups_id' => $nativeId])) {
                    $moved++;
                } else {
                    $out['failed']++;
                }
            }

            // 2) Physically delete the now childless shell (purge).
            $deleted = $shell->delete(['id' => $sid], true);

            if ($deleted) {
                $out['merged']++;
                $out['children_moved'] += $moved;
                $out['removed']++;
                Toolbox::logInFile('fpos', sprintf(
                    'Web MERGE (actor=%s): shell #%d "%s" merged into native #%d "%s"; children_moved=%d%s',
                    addslashes($actor), $sid, addslashes((string) $pair['shell_name']),
                    $nativeId, addslashes((string) $pair['native_name']), $moved, PHP_EOL
                ));
            } else {
                $out['failed']++;
                Toolbox::logInFile('fpos', sprintf(
                    'Web MERGE FAILED (actor=%s): shell #%d children_moved=%d%s',
                    addslashes($actor), $sid, $moved, PHP_EOL
                ));
            }
        }

        return $out;
    }

    /**
     * Direct child group ids of $parentId.
     *
     * @return int[]
     */
    private function childIdsOf(int $parentId): array
    {
        global $DB;

        $ids = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => Group::getTable(),
            'WHERE'  => ['groups_id' => $parentId],
        ]) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /**
     * DN value chain (root -> leaf) for a group row, or null when the row
     * carries no usable DN.
     *
     * @return string[]|null
     */
    private function chainOf(array $row, bool $skipDc, string $searchBase): ?array
    {
        $dn = GroupHierarchyService::rowDn($row);
        if ($dn === null) {
            return null;
        }
        // Single-RDN DNs ("OU=行政管理部") are allowed: they identify the
        // TOP-level node directly below the search base, which is globally
        // unique, so matching them against a native full-DN chain (minus its
        // leaf) is safe.
        return GroupHierarchyService::dnChain($dn, $skipDc, $searchBase);
    }

    private function displayDn(array $row): string
    {
        foreach (['ldap_group_dn', 'ldap_value'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    private function unmatchedRow(array $groups, array $children, array $members, int $id, string $reason): array
    {
        $row = $groups[$id];
        return [
            'id'       => $id,
            'name'     => (string) $row['name'],
            'children' => $children[$id] ?? 0,
            'members'  => $members[$id] ?? 0,
            'dn'       => $this->displayDn($row),
            'reason'   => $reason,
        ];
    }
}
