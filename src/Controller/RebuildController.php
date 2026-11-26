<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Controller;

use Glpi\Controller\AbstractController;
use GlpiPlugin\Fullpathoforganizationalstructure\Service\GroupBackupService;
use GlpiPlugin\Fullpathoforganizationalstructure\Service\GroupRebuildService;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Toolbox;

/**
 * Web UI for backfilling the hierarchy of already-imported flat groups.
 *
 * GET  /plugins/fullpathoforganizationalstructure/rebuild  -> read-only preview
 * POST same URL with one of:
 *   op=backup  write (backup): snapshot glpi_groups
 *   op=apply   CONTROLLED write: run the rebuild, gated on a fresh backup
 *
 * Security model (mirrors the reconciliation page):
 *  - Viewing requires config:READ; the backup and rebuild require config:UPDATE.
 *  - CSRF is validated globally by GLPI for same-origin POSTs (forms carry the
 *    standard _glpi_csrf_token hidden field).
 *  - The rebuild is gated on a backup created within the last hour, an explicit
 *    confirmation phrase and an acknowledgement checkbox. That backup is the
 *    only undo path, via the reconciliation page's rollback.
 *  - No client-supplied row content is trusted. The limit is clamped server-side.
 */
final class RebuildController extends AbstractController
{
    private const CONTEXT       = 'fullpathoforganizationalstructure';
    private const CONFIRM_REBUILD = 'REBUILD-HIERARCHY';

    #[Route('/rebuild', name: 'fpos_rebuild', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        // Read access is the minimum to view a preview.
        Session::checkRight('config', READ);

        $backupSvc = new GroupBackupService();
        $rebuild   = new GroupRebuildService();
        $actor     = (string) ($_SESSION['glpiname'] ?? '?');

        $op       = (string) $request->request->get('op', '');
        $limit    = max(0, (int) $request->request->get('limit', 0));
        $error    = null;
        $notice   = null;
        $result   = null;

        $backups  = $backupSvc->listBackups();
        $freshBak = $backupSvc->getFreshBackup();
        $stats    = $rebuild->stats();

        // Preview is always computed read-only for display.
        $preview = $rebuild->preview($limit);

        if ($op !== '') {
            try {
                if ($op === 'preview') {
                    // Explicit read-only refresh: preview/limit already recomputed above.
                    $notice = sprintf(
                        __('Preview refreshed for %d group(s); no changes were written.', self::CONTEXT),
                        $preview['scanned']
                    );
                } elseif ($op === 'backup') {
                    Session::checkRight('config', UPDATE);
                    $bak = $backupSvc->createBackup($actor);
                    $backups  = $backupSvc->listBackups();
                    $freshBak = $backupSvc->getFreshBackup();
                    $notice = sprintf(
                        __('Backup created: %s (%d groups, %s). Valid for %d minutes.', self::CONTEXT),
                        $bak['name'], $bak['rows'], date('Y-m-d H:i:s', $bak['created']),
                        (int) (GroupBackupService::MAX_AGE_SECONDS / 60)
                    );
                    Toolbox::logInFile('fpos', sprintf(
                        "Rebuild page backup (actor=%s): %s rows=%d%s",
                        addslashes($actor), $bak['name'], $bak['rows'], PHP_EOL
                    ));
                } elseif ($op === 'apply') {
                    // Controlled write: stronger permission + fresh backup + phrase + ack.
                    Session::checkRight('config', UPDATE);

                    if ($freshBak === null) {
                        $error = __('No backup created within the last hour. Click "Back up groups" first; nothing was written.', self::CONTEXT);
                    } elseif ($request->request->get('confirm_phrase') !== self::CONFIRM_REBUILD) {
                        $error = sprintf(
                            __('Confirmation phrase mismatch; nothing was written. Please enter: %s', self::CONTEXT),
                            self::CONFIRM_REBUILD
                        );
                    } elseif ($request->request->get('rebuild_ack') !== '1') {
                        $error = __('Please confirm you reviewed the preview before continuing; nothing was written.', self::CONTEXT);
                    } else {
                        $result = $rebuild->execute($limit, $actor);
                        // Refresh read-only views after the write.
                        $stats   = $rebuild->stats();
                        $preview = $rebuild->preview($limit);
                        $notice  = sprintf(
                            __('Rebuild complete: scanned %d, attached %d, skipped %d, failed %d. Review group hierarchy; roll back from the reconciliation page if needed.', self::CONTEXT),
                            $result['scanned'], $result['updated'], $result['skipped'], $result['failed']
                        );
                    }
                }
            } catch (\Throwable $e) {
                $error = sprintf(__('Operation failed: %s', self::CONTEXT), $e->getMessage());
                Toolbox::logInFile('fpos', 'Web rebuild error: ' . $e->getMessage() . PHP_EOL);
            }
        }

        return $this->render('@fullpathoforganizationalstructure/rebuild.html.twig', [
            'error'           => $error,
            'notice'          => $notice,
            'result'          => $result,
            'preview'         => $preview,
            'stats'           => $stats,
            'limit'           => $limit,
            'can_write'       => Session::haveRight('config', UPDATE),
            'backups'         => $backups,
            'fresh_backup'    => $freshBak,
            'max_age_minutes' => (int) (GroupBackupService::MAX_AGE_SECONDS / 60),
            'confirm_rebuild' => self::CONFIRM_REBUILD,
        ]);
    }
}
