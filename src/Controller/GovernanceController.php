<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Controller;

use Config;
use Glpi\Controller\AbstractController;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Read-only LDAP group governance overview across the three cooperating plugins.
 *
 * The plugins remain independently installable/upgradable: this page uses only
 * glpi_plugins / glpi_configs / native group tables and degrades gracefully when
 * a companion plugin is not installed.
 */
final class GovernanceController extends AbstractController
{
    #[Route('/governance', name: 'fpos_governance', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        global $DB;

        Session::checkRight('config', READ);

        $keys = [
            'fullpathoforganizationalstructure',
            'ldapdefaultgroup',
            'autogroupfromuser',
        ];

        $plugins = [];
        foreach ($keys as $key) {
            $plugins[$key] = ['version' => '', 'state' => 0, 'active' => false];
        }
        $it = $DB->request([
            'SELECT' => ['directory', 'version', 'state'],
            'FROM'   => 'glpi_plugins',
            'WHERE'  => ['directory' => $keys],
        ]);
        foreach ($it as $row) {
            $state = (int) $row['state'];
            $plugins[$row['directory']] = [
                'version' => (string) $row['version'],
                'state'   => $state,
                'active'  => $state === 1,
            ];
        }

        $fposCfg = Config::getConfigurationValues('plugin:fullpathoforganizationalstructure');
        $ldgCfg  = Config::getConfigurationValues('ldapdefaultgroup');
        $agfuCfg = Config::getConfigurationValues('plugin:autogroupfromuser');

        $protected = is_array($agfuCfg['protected_group_ids'] ?? null)
            ? implode(',', array_map('intval', $agfuCfg['protected_group_ids']))
            : (string) ($agfuCfg['protected_group_ids'] ?? '');

        return $this->render('@fullpathoforganizationalstructure/governance.html.twig', [
            'plugins' => [
                'fpos' => [
                    'active'  => $plugins['fullpathoforganizationalstructure']['active'],
                    'version' => $plugins['fullpathoforganizationalstructure']['version'],
                    'config'  => '/plugins/fullpathoforganizationalstructure/config',
                    'extra'   => [
                        ['label' => 'Open backfill page', 'href' => '/plugins/fullpathoforganizationalstructure/rebuild'],
                        ['label' => 'Open reconciliation page', 'href' => '/plugins/fullpathoforganizationalstructure/reconcile'],
                    ],
                ],
                'ldg' => [
                    'active'  => $plugins['ldapdefaultgroup']['active'],
                    'version' => $plugins['ldapdefaultgroup']['version'],
                    'config'  => '/plugins/ldapdefaultgroup/front/config.form.php',
                    'extra'   => [],
                ],
                'agfu' => [
                    'active'  => $plugins['autogroupfromuser']['active'],
                    'version' => $plugins['autogroupfromuser']['version'],
                    'config'  => '/plugins/autogroupfromuser/front/config.php',
                    'extra'   => [],
                ],
            ],
            'policy' => [
                'fpos_enabled'      => (string) ($fposCfg['enabled'] ?? '1') === '1',
                'fpos_root_ou'      => (string) ($fposCfg['root_search_base'] ?? 'SHPannatek'),
                'ldg_strategy'      => (string) ($ldgCfg['selection_strategy'] ?? 'dynamic_first'),
                'ldg_only_empty'    => (int) ($ldgCfg['only_when_empty'] ?? 1) === 1,
                'agfu_respect_lock' => (int) ($agfuCfg['respect_locked_fields'] ?? 1) === 1,
                'agfu_protected'    => $protected,
            ],
            'preview' => self::computeStrategyDiff($DB),
        ]);
    }

    /**
     * Read-only diff between dynamic-first and deepest-first default group selection.
     * Mirrors the LDAP Default Group rule without depending on its source files.
     *
     * @return array{total:int, rows:array}
     */
    private static function computeStrategyDiff($DB): array
    {
        $users = [];
        $it = $DB->request([
            'SELECT' => ['id', 'name', 'groups_id'],
            'FROM'   => 'glpi_users',
            'WHERE'  => ['auths_id' => ['>', 0]],
        ]);
        foreach ($it as $row) {
            $users[(int) $row['id']] = [
                'name'      => (string) $row['name'],
                'groups_id' => (int) $row['groups_id'],
            ];
        }
        if (count($users) === 0) {
            return ['total' => 0, 'rows' => []];
        }

        $rels = [];
        $it = $DB->request([
            'SELECT' => ['id', 'users_id', 'groups_id', 'is_dynamic'],
            'FROM'   => 'glpi_groups_users',
            'WHERE'  => ['users_id' => array_keys($users)],
        ]);
        foreach ($it as $row) {
            $rels[(int) $row['users_id']][] = [
                'rel_id'     => (int) $row['id'],
                'groups_id'  => (int) $row['groups_id'],
                'is_dynamic' => (int) $row['is_dynamic'],
            ];
        }

        $groups = [];
        $it = $DB->request([
            'SELECT' => ['id', 'level', 'completename'],
            'FROM'   => 'glpi_groups',
        ]);
        foreach ($it as $row) {
            $groups[(int) $row['id']] = [
                'level'        => (int) $row['level'],
                'completename' => (string) $row['completename'],
            ];
        }

        $diff = [];
        foreach ($users as $uid => $u) {
            if (empty($rels[$uid])) {
                continue;
            }
            $candidates = $rels[$uid];
            foreach ($candidates as &$c) {
                $c['level'] = $groups[$c['groups_id']]['level'] ?? 1;
            }
            unset($c);

            $dyn = $candidates;
            usort($dyn, static function ($a, $b) {
                return $a['is_dynamic'] !== $b['is_dynamic']
                    ? $b['is_dynamic'] <=> $a['is_dynamic']
                    : $a['rel_id'] <=> $b['rel_id'];
            });
            $deep = $candidates;
            usort($deep, static function ($a, $b) {
                if ($a['level'] !== $b['level']) {
                    return $b['level'] <=> $a['level'];
                }
                return $a['is_dynamic'] !== $b['is_dynamic']
                    ? $b['is_dynamic'] <=> $a['is_dynamic']
                    : $a['rel_id'] <=> $b['rel_id'];
            });

            $dynId  = (int) $dyn[0]['groups_id'];
            $deepId = (int) $deep[0]['groups_id'];
            if ($dynId === $deepId) {
                continue;
            }
            $diff[] = [
                'users_id'      => $uid,
                'name'          => $u['name'],
                'current'       => $u['groups_id'],
                'dynamic_first' => $dynId,
                'deepest_first' => $deepId,
                'dynamic_name'  => $groups[$dynId]['completename'] ?? ('#' . $dynId),
                'deepest_name'  => $groups[$deepId]['completename'] ?? ('#' . $deepId),
            ];
        }

        return ['total' => count($diff), 'rows' => array_slice($diff, 0, 50)];
    }
}
