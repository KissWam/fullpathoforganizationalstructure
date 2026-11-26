<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Controller;

use AuthLDAP;
use Glpi\Controller\AbstractController;
use GlpiPlugin\Fullpathoforganizationalstructure\Service\GroupBackupService;
use GlpiPlugin\Fullpathoforganizationalstructure\Service\LdapGroupReconciler;
use GlpiPlugin\Fullpathoforganizationalstructure\Service\MergeDuplicatesService;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Toolbox;

/**
 * Web UI for LDAP <-> GLPI group reconciliation.
 *
 * GET  /plugins/fullpathoforganizationalstructure/reconcile
 * POST same URL with one of:
 *   op=diff         read-only: build + show the diff
 *   op=csv          read-only: stream the diff as CSV
 *   op=backup       write (backup): snapshot glpi_groups to a private file
 *   op=apply        CONTROLLED write: high-confidence ADD/RENAME only
 *   op=apply_risky  CONTROLLED write: selected MOVE/DELETE, gated on a fresh backup
 *   op=merge_duplicates CONTROLLED write: merge selected duplicate shell groups
 *                       into their native counterparts (re-parent children,
 *                       physically delete the shell), gated on a fresh backup
 *   op=rollback     DESTRUCTIVE: restore glpi_groups from a selected fresh backup
 *
 * Security model:
 *  - Viewing requires config:READ; every write requires config:UPDATE.
 *  - CSRF is validated globally by GLPI for same-origin POSTs (the form carries
 *    the standard _glpi_csrf_token hidden field via csrf_token()).
 *  - Every write RE-BUILDS the diff/backup state server-side. No client-supplied
 *    DN, type, name or row content is ever trusted — only an opaque selection
 *    key that is matched back against the freshly computed server-side data.
 *  - MOVE/DELETE and rollback are additionally gated on a backup created within
 *    the last hour (GroupBackupService::MAX_AGE_SECONDS), plus an explicit
 *    confirmation phrase and a checkbox.
 *  - DELETE is a PHYSICAL removal (hardDelete); a fresh backup is mandatory so
 *    the operator can roll back the whole glpi_groups table if needed.
 */
final class ReconcileController extends AbstractController
{
    private const CONTEXT = 'fullpathoforganizationalstructure';
    private const CONFIRM_SAFE   = 'APPLY-ADD-RENAME';
    private const CONFIRM_RISKY  = 'APPLY-MOVE-DELETE';
    private const CONFIRM_BACKUP = 'ROLLBACK-GROUPS';
    private const CONFIRM_MERGE  = 'MERGE-DUPLICATES';

    #[Route('/reconcile', name: 'fpos_reconcile', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        // Read access to configuration is the minimum to even view a diff.
        Session::checkRight('config', READ);

        $backupSvc = new GroupBackupService();
        $servers   = $this->listLdapServers();
        $authId    = max(0, (int) $request->request->get('auth', $request->query->get('auth', 0)));
        $entity    = max(0, (int) $request->request->get('entity', $request->query->get('entity', 0)));

        if ($authId === 0 && count($servers) > 0) {
            $authId = (int) array_key_first($servers);
        }

        $op       = (string) $request->request->get('op', '');
        $diff     = null;
        $error    = null;
        $notice   = null;
        $applied  = null;
        $backups  = $backupSvc->listBackups();
        $freshBak = $backupSvc->getFreshBackup();
        $actor    = (string) ($_SESSION['glpiname'] ?? '?');

        if ($op !== '') {
            try {
                $reconciler = new LdapGroupReconciler();

                if ($op === 'csv') {
                    return $this->streamCsv($reconciler->buildDiff($authId, $entity), $servers[$authId] ?? ('auth-' . $authId));
                }

                if ($op === 'backup') {
                    Session::checkRight('config', UPDATE);
                    $bak   = $backupSvc->createBackup($actor);
                    $backups  = $backupSvc->listBackups();
                    $freshBak = $backupSvc->getFreshBackup();
                    $notice = sprintf(
                        __('Backup created: %s (%d groups, %s). Valid for %d minutes.', self::CONTEXT),
                        $bak['name'], $bak['rows'], date('Y-m-d H:i:s', $bak['created']),
                        (int) (GroupBackupService::MAX_AGE_SECONDS / 60)
                    );
                    Toolbox::logInFile('fpos', sprintf(
                        "Web backup created (actor=%s): %s rows=%d%s",
                        addslashes($actor), $bak['name'], $bak['rows'], PHP_EOL
                    ));
                } elseif ($op === 'apply') {
                    // Safe path: stronger permission + explicit confirmations.
                    Session::checkRight('config', UPDATE);

                    if ($request->request->get('confirm_phrase') !== self::CONFIRM_SAFE) {
                        $error = sprintf(
                            __('Confirmation phrase mismatch; nothing was written. Please enter: %s', self::CONTEXT),
                            self::CONFIRM_SAFE
                        );
                    } elseif ($request->request->get('backup_ack') !== '1') {
                        $error = __('Please confirm that glpi_groups has been backed up before continuing; nothing was written.', self::CONTEXT);
                    } else {
                        // Rebuild the diff server-side: never trust rows from the browser.
                        $fresh   = $reconciler->buildDiff($authId, $entity);
                        $applied = $this->applyControlled($reconciler, $fresh, $entity);
                        $this->logApply($applied, $authId, $entity);
                        $notice  = sprintf(
                            __('Applied: ADD %d, RENAME %d; failed %d; skipped %d. Please review group hierarchy.', self::CONTEXT),
                            $applied['added'], $applied['renamed'], $applied['failed'], $applied['skipped']
                        );
                        $diff = $fresh;
                    }
                } elseif ($op === 'apply_risky') {
                    // MOVE / DELETE: gated on a fresh backup + selection + phrase.
                    Session::checkRight('config', UPDATE);

                    if ($freshBak === null) {
                        $error = __('No backup created within the last hour. Click "Back up groups" first; nothing was written.', self::CONTEXT);
                    } elseif ($request->request->get('confirm_phrase') !== self::CONFIRM_RISKY) {
                        $error = sprintf(
                            __('Confirmation phrase mismatch; nothing was written. Please enter: %s', self::CONTEXT),
                            self::CONFIRM_RISKY
                        );
                    } elseif ($request->request->get('risk_ack') !== '1') {
                        $error = __('Please confirm you reviewed the selected rows; nothing was written.', self::CONTEXT);
                    } else {
                        $fresh   = $reconciler->buildDiff($authId, $entity);
                        // Symfony InputBag::get() only accepts scalar defaults/values.
                        // "selected[]" is an array parameter — use all(), which
                        // returns [] when absent and never throws on array values.
                        $keys    = $request->request->all('selected');
                        if (!is_array($keys) || count($keys) === 0) {
                            $error = __('No rows were selected; nothing was written.', self::CONTEXT);
                            $diff  = $fresh;
                        } else {
                            $applied = $this->applyRisky($reconciler, $fresh, $keys, $entity, $actor);
                            $notice  = sprintf(
                                __('Applied MOVE %d, DELETE(removed) %d; skipped %d, failed %d. DELETE physically removes groups; restore from a backup if needed.', self::CONTEXT),
                                $applied['moved'], $applied['deleted'], $applied['skipped'], $applied['failed']
                            );
                            $this->logRisky($applied, $authId, $entity, $actor);
                            $diff = $fresh;
                        }
                    }
                } elseif ($op === 'merge_duplicates') {
                    // Duplicate merge: re-parent shell children to the native
                    // group, physically delete the shell. Gated on a fresh
                    // backup + selection + phrase.
                    Session::checkRight('config', UPDATE);

                    if ($freshBak === null) {
                        $error = __('No backup created within the last hour. Click "Back up groups" first; nothing was merged.', self::CONTEXT);
                    } elseif ($request->request->get('confirm_phrase') !== self::CONFIRM_MERGE) {
                        $error = sprintf(
                            __('Confirmation phrase mismatch; nothing was merged. Please enter: %s', self::CONTEXT),
                            self::CONFIRM_MERGE
                        );
                    } elseif ($request->request->get('merge_ack') !== '1') {
                        $error = __('Please confirm you reviewed the selected duplicate pairs; nothing was merged.', self::CONTEXT);
                    } else {
                        $keys = $request->request->all('shells');
                        if (!is_array($keys) || count($keys) === 0) {
                            $error = __('No duplicate pairs were selected; nothing was merged.', self::CONTEXT);
                        } else {
                            $res    = (new MergeDuplicatesService())->execute($keys, $actor);
                            $notice = sprintf(
                                __('Merged %d duplicate pairs: re-parented %d child groups, removed %d shell groups; skipped %d, failed %d.', self::CONTEXT),
                                $res['merged'], $res['children_moved'], $res['removed'], $res['skipped'], $res['failed']
                            );
                        }
                    }
                } elseif ($op === 'rollback') {
                    // DESTRUCTIVE: full restore from a selected fresh backup.
                    Session::checkRight('config', UPDATE);

                    if ($freshBak === null) {
                        $error = __('No backup created within the last hour. Click "Back up groups" first; nothing was restored.', self::CONTEXT);
                    } elseif ($request->request->get('confirm_phrase') !== self::CONFIRM_BACKUP) {
                        $error = sprintf(
                            __('Confirmation phrase mismatch; nothing was restored. Please enter: %s', self::CONTEXT),
                            self::CONFIRM_BACKUP
                        );
                    } elseif ($request->request->get('rollback_ack') !== '1') {
                        $error = __('Please confirm you understand that ALL changes after the backup will be reverted; nothing was restored.', self::CONTEXT);
                    } else {
                        $chosen = (string) $request->request->get('backup_name', '');
                        // Only allow a backup that is in the list AND still fresh.
                        $target = null;
                        foreach ($backups as $b) {
                            if ($b['name'] === $chosen && $b['fresh'] && $b['valid']) {
                                $target = $b;
                                break;
                            }
                        }
                        if ($target === null) {
                            $error = __('The selected backup is invalid or older than one hour; nothing was restored.', self::CONTEXT);
                        } else {
                            $res    = $backupSvc->restore($target['name'], $actor);
                            $notice = sprintf(
                                __('Restored glpi_groups from %s: updated %d, inserted %d, removed %d (snapshot rows %d).', self::CONTEXT),
                                $target['name'], $res['restored'], $res['inserted'], $res['removed'], $res['rows']
                            );
                            Toolbox::logInFile('fpos', sprintf(
                                "Web rollback (actor=%s): %s%s", addslashes($actor), $target['name'], PHP_EOL
                            ));
                        }
                    }
                } elseif ($op === 'diff') {
                    $diff = $reconciler->buildDiff($authId, $entity);
                }
            } catch (\Throwable $e) {
                $error = sprintf(
                    __('Operation failed: %s', self::CONTEXT),
                    $e->getMessage()
                );
                Toolbox::logInFile('fpos', 'Web reconcile error: ' . $e->getMessage() . PHP_EOL);
            }
        }

        // Duplicate-name scan (native vs plugin-created shells) — read-only,
        // shown as a maintenance card; failure must not break the page.
        $duplicates = null;
        try {
            $duplicates = (new MergeDuplicatesService())->preview();
        } catch (\Throwable $e) {
            Toolbox::logInFile('fpos', 'Duplicate scan error: ' . $e->getMessage() . PHP_EOL);
        }

        return $this->render('@fullpathoforganizationalstructure/reconcile.html.twig', [
            'servers'          => $servers,
            'auth'             => $authId,
            'entity'           => $entity,
            'diff'             => $diff,
            'error'            => $error,
            'notice'           => $notice,
            'applied'          => $applied,
            'can_write'        => Session::haveRight('config', UPDATE),
            'backups'          => $backups,
            'fresh_backup'     => $freshBak,
            'max_age_minutes'  => (int) (GroupBackupService::MAX_AGE_SECONDS / 60),
            'confirm_safe'     => self::CONFIRM_SAFE,
            'confirm_risky'    => self::CONFIRM_RISKY,
            'confirm_backup'   => self::CONFIRM_BACKUP,
            'confirm_merge'    => self::CONFIRM_MERGE,
            'duplicates'       => $duplicates,
        ]);
    }

    /**
     * Apply ONLY high-confidence, non-review ADD / RENAME rows from a freshly
     * computed diff. MOVE / DELETE / anything needs_review is skipped.
     *
     * @return array{added:int,renamed:int,failed:int,skipped:int}
     */
    private function applyControlled(LdapGroupReconciler $r, array $diff, int $entity): array
    {
        $out = ['added' => 0, 'renamed' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($diff['actions'] as $action) {
            $type = (string) ($action['type'] ?? '');
            $safe = in_array($type, ['ADD', 'RENAME'], true)
                && ($action['confidence'] ?? '') === 'high'
                && empty($action['needs_review']);

            if (!$safe) {
                $out['skipped']++;
                continue;
            }

            if ($type === 'ADD') {
                $newId = $r->applyAdd($action, $entity);
                $newId > 0 ? $out['added']++ : $out['failed']++;
            } else {
                $r->applyMoveOrRename($action, $entity) ? $out['renamed']++ : $out['failed']++;
            }
        }

        return $out;
    }

    /**
     * Apply a CLIENT-SELECTED subset of MOVE / DELETE rows.
     *
     * Selection keys are opaque indexes into the freshly rebuilt diff. For each
     * selected key we re-verify the row still exists in the diff, is of an
     * allowed type (MOVE/DELETE) and — for DELETE — carries a valid glpi_id.
     * All row content (DN/name) comes from the server-side diff, never the POST.
     * DELETE physically removes the group via hardDelete(); the caller has
     * already enforced a fresh backup so the change can be rolled back.
     *
     * @param array $keys Client-selected diff indexes.
     * @return array{moved:int,deleted:int,skipped:int,failed:int}
     */
    private function applyRisky(LdapGroupReconciler $r, array $diff, array $keys, int $entity, string $actor): array
    {
        $out = ['moved' => 0, 'deleted' => 0, 'skipped' => 0, 'failed' => 0];

        $seen = [];
        foreach ($keys as $key) {
            $idx = filter_var($key, FILTER_VALIDATE_INT);
            if ($idx === false || isset($seen[$idx])) {
                $out['skipped']++;
                continue;
            }
            $seen[$idx] = true;
            $action = $diff['actions'][$idx] ?? null;
            if (!is_array($action)) {
                $out['skipped']++;
                continue;
            }
            $type = (string) ($action['type'] ?? '');
            if ($type === 'MOVE') {
                $r->applyMoveOrRename($action, $entity) ? $out['moved']++ : $out['failed']++;
                Toolbox::logInFile('fpos', sprintf(
                    "Web MOVE (actor=%s): glpi_id=%d dn=%s%s",
                    addslashes($actor), (int) ($action['glpi_id'] ?? 0),
                    addslashes((string) ($action['ldap_dn'] ?? '')), PHP_EOL
                ));
            } elseif ($type === 'DELETE') {
                if ((int) ($action['glpi_id'] ?? 0) <= 0) {
                    $out['failed']++;
                    continue;
                }
                $ok = $r->hardDelete($action);
                $ok ? $out['deleted']++ : $out['failed']++;
                Toolbox::logInFile('fpos', sprintf(
                    "Web DELETE (actor=%s): %s glpi_id=%d name=%s%s",
                    addslashes($actor),
                    $ok ? 'REMOVED' : 'FAILED',
                    (int) ($action['glpi_id'] ?? 0),
                    addslashes((string) ($action['glpi_name'] ?? '')),
                    PHP_EOL
                ));
            } else {
                // Never apply ADD/RENAME through this path.
                $out['skipped']++;
            }
        }

        return $out;
    }

    /** @return array<int,string> id => name */
    private function listLdapServers(): array
    {
        global $DB;
        $servers = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => AuthLDAP::getTable(), 'ORDER' => 'name']) as $row) {
            $servers[(int) $row['id']] = (string) $row['name'];
        }
        return $servers;
    }

    private function streamCsv(array $diff, string $authName): StreamedResponse
    {
        $filename = 'fpos_reconcile_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $authName) . '_' . date('Ymd_His') . '.csv';

        $response = new StreamedResponse(function () use ($diff): void {
            $fh = fopen('php://output', 'w');
            fputcsv($fh, ['needs_review', 'type', 'confidence', 'glpi_id', 'glpi_name', 'glpi_dn', 'ldap_cn', 'ldap_dn', 'old_path', 'new_path', 'reason']);
            foreach ($diff['actions'] as $a) {
                fputcsv($fh, [
                    $a['needs_review'] ? 1 : 0,
                    $a['type'], $a['confidence'], $a['glpi_id'], $a['glpi_name'], $a['glpi_dn'],
                    $a['ldap_cn'], $a['ldap_dn'], $a['old_path'], $a['new_path'], $a['reason'],
                ]);
            }
            fclose($fh);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        return $response;
    }

    private function logApply(array $applied, int $authId, int $entity): void
    {
        Toolbox::logInFile('fpos', sprintf(
            "Web reconcile APPLY (web=%s): auth=%d entity=%d added=%d renamed=%d failed=%d skipped=%d%s",
            addslashes((string) ($_SESSION['glpiname'] ?? '?')),
            $authId, $entity, $applied['added'], $applied['renamed'], $applied['failed'], $applied['skipped'],
            PHP_EOL
        ));
    }

    private function logRisky(array $applied, int $authId, int $entity, string $actor): void
    {
        Toolbox::logInFile('fpos', sprintf(
            "Web reconcile RISKY (actor=%s): auth=%d entity=%d moved=%d deleted=%d failed=%d skipped=%d%s",
            addslashes($actor), $authId, $entity,
            $applied['moved'], $applied['deleted'], $applied['failed'], $applied['skipped'], PHP_EOL
        ));
    }
}
