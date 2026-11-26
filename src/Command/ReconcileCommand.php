<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Command;

use GlpiPlugin\Fullpathoforganizationalstructure\Service\LdapGroupReconciler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reconcile GLPI groups against the LDAP directory.
 *
 * DEFAULT IS READ-ONLY. It prints a diff of ADD / RENAME / MOVE / DELETE
 * actions and never writes to the database.
 *
 * Writes happen only with `--apply` AND an interactive confirmation.
 * DELETE physically removes the group (GLPI core reparents any children).
 * The legacy `--delete` flag is kept as a no-op for command compatibility.
 *
 * Command name MUST follow `plugins:<plugin_key>:<name>`.
 */
final class ReconcileCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('plugins:fullpathoforganizationalstructure:reconcile')
            ->setDescription('Diff GLPI groups against LDAP (read-only by default)')
            ->addOption('auth', null, InputOption::VALUE_REQUIRED, 'glpi_authldaps id to reconcile against', '1')
            ->addOption('entity', null, InputOption::VALUE_REQUIRED, 'GLPI entity id', '0')
            ->addOption('csv', null, InputOption::VALUE_REQUIRED, 'Write the diff to this CSV path (read-only)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Apply the diff after confirmation (writes to GLPI)')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Restrict apply to a comma list: ADD,RENAME,MOVE,DELETE')
            ->addOption('delete', null, InputOption::VALUE_NONE, 'Deprecated no-op: DELETE now always physically removes groups');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $authId    = max(0, (int) $input->getOption('auth'));
        $entityId  = max(0, (int) $input->getOption('entity'));
        $csv       = (string) ($input->getOption('csv') ?? '');
        $apply     = (bool) $input->getOption('apply');
        // Legacy --delete is accepted but no longer changes behaviour: DELETE
        // is now always a physical removal (see hardDelete()).
        $typeOpt   = trim((string) ($input->getOption('type') ?? ''));

        if ($authId <= 0) {
            $io->error('--auth must be a valid glpi_authldaps id (> 0).');
            return Command::INVALID;
        }

        $reconciler = new LdapGroupReconciler();
        $io->title('Full path of organizational structure - LDAP reconcile');

        try {
            $diff = $reconciler->buildDiff($authId, $entityId);
        } catch (\Throwable $e) {
            $io->error('Reconciliation failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $io->text(sprintf(
            'LDAP server: %s (#%d)  basedn: %s',
            $diff['auth_name'],
            $authId,
            $diff['basedn']
        ));
        $io->text(sprintf(
            'LDAP groups: %d   GLPI groups with DN: %d   Entity: %d',
            $diff['ldap_count'],
            $diff['glpi_count'],
            $entityId
        ));

        foreach ($diff['warnings'] as $w) {
            $io->warning($w);
        }

        $c = $diff['counts'];
        $io->table(
            ['ADD', 'RENAME', 'MOVE (review)', 'DELETE (review)'],
            [[$c['ADD'], $c['RENAME'], $c['MOVE'], $c['DELETE']]]
        );

        $this->printActions($io, $diff['actions']);

        if ($csv !== '') {
            $written = $this->writeCsv($csv, $diff['actions']);
            if ($written) {
                $io->text('CSV written to: ' . $csv);
            } else {
                $io->warning('Could not write CSV to: ' . $csv);
            }
        }

        if (!$apply) {
            $io->success('READ-ONLY MODE - no changes were made. Re-run with --apply to write.');
            $this->printApplyHint($io, $authId, $entityId);
            return Command::SUCCESS;
        }

        // ---- Apply path: explicit confirmation required ----
        $types = ['ADD', 'RENAME', 'MOVE', 'DELETE'];
        if ($typeOpt !== '') {
            $types = array_values(array_filter(array_map('strtoupper', array_map('trim', explode(',', $typeOpt))),
                static fn ($t) => in_array($t, ['ADD', 'RENAME', 'MOVE', 'DELETE'], true)));
            if (count($types) === 0) {
                $io->error('--type did not contain any valid action type.');
                return Command::INVALID;
            }
        }

        $io->warning('APPLY MODE - this will modify GLPI groups. A backup of glpi_groups is strongly recommended.');
        $io->text('Action types to apply: ' . implode(', ', $types));
        $review = $c['MOVE'] + $c['DELETE'];
        if ($review > 0 && count(array_intersect($types, ['MOVE', 'DELETE'])) > 0) {
            $io->caution(sprintf(
                '%d action(s) are heuristic/review-flagged (MOVE or DELETE). Verify the diff above before continuing.',
                $review
            ));
        }

        $helper = $this->getHelper('question');
        $q      = new ConfirmationQuestion('Type YES to apply the selected actions: ', false);
        if (!$helper->ask($input, $output, $q)) {
            $io->comment('Aborted. No changes were made.');
            return Command::SUCCESS;
        }

        $applied = 0;
        $failed  = 0;
        $skipped = 0;
        foreach ($diff['actions'] as $action) {
            if (!in_array($action['type'], $types, true)) {
                $skipped++;
                continue;
            }
            if ($action['needs_review'] && !$this->confirmReview($input, $output, $io, $action)) {
                $skipped++;
                continue;
            }

            $ok = false;
            switch ($action['type']) {
                case 'ADD':
                    $newId = $reconciler->applyAdd($action, $entityId);
                    $ok    = $newId > 0;
                    $io->writeln(sprintf(
                        '<info>[ADD] %s</> -> new group #%d (%s)',
                        $action['ldap_cn'],
                        $newId,
                        $action['new_path']
                    ));
                    break;
                case 'RENAME':
                case 'MOVE':
                    $ok = $reconciler->applyMoveOrRename($action, $entityId);
                    $io->writeln(sprintf(
                        $ok ? '<info>[%s] #%d %s -> %s</>' : '<error>[%s] #%d FAILED</>',
                        $action['type'],
                        $action['glpi_id'],
                        $action['glpi_name'],
                        $action['ldap_cn']
                    ));
                    break;
                case 'DELETE':
                    $ok = $reconciler->hardDelete($action);
                    $io->writeln(sprintf(
                        $ok ? '<error>[DELETE] #%d %s REMOVED</>' : '<error>[DELETE] #%d FAILED</>',
                        $action['glpi_id'],
                        $action['glpi_name']
                    ));
                    break;
            }
            if ($ok) {
                $applied++;
            } else {
                $failed++;
            }
        }

        $io->newLine();
        $io->table(['Applied', 'Failed', 'Skipped'], [[$applied, $failed, $skipped]]);
        if (in_array('DELETE', $types, true) && $c['DELETE'] > 0) {
            $io->caution('DELETE physically removes groups. Verify glpi_groups and restore from backup if needed.');
        }
        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /** Per-action confirmation for review-flagged rows. */
    private function confirmReview($input, $output, SymfonyStyle $io, array $action): bool
    {
        $io->writeln(sprintf(
            '  <comment>REVIEW %s: #%d %s (%s) -> %s</>',
            $action['type'],
            $action['glpi_id'],
            $action['glpi_name'],
            $action['old_path'],
            $action['new_path']
        ));
        $helper = $this->getHelper('question');
        $q      = new ConfirmationQuestion('    Apply this review-flagged action? [y/N] ', false);
        return (bool) $helper->ask($input, $output, $q);
    }

    /** Render the full action list as a table. */
    private function printActions(SymfonyStyle $io, array $actions): void
    {
        if (count($actions) === 0) {
            $io->success('No differences. LDAP and GLPI are in sync.');
            return;
        }
        $rows = [];
        foreach ($actions as $a) {
            $flag = $a['needs_review'] ? '!' : ' ';
            $rows[] = [
                $flag,
                $a['type'],
                $a['confidence'],
                $a['glpi_id'] ? '#' . $a['glpi_id'] . ' ' . $a['glpi_name'] : '-',
                $a['ldap_cn'],
                $a['old_path'] !== '' ? $a['old_path'] : '-',
                $a['new_path'] !== '' ? $a['new_path'] : '-',
            ];
        }
        $io->table(
            ['!', 'Type', 'Conf', 'GLPI group', 'LDAP cn', 'Old path', 'New path'],
            $rows
        );
        $io->comment('! = needs manual review (heuristic MOVE or DELETE). DEFAULT mode never writes.');
    }

    private function printApplyHint(SymfonyStyle $io, int $authId, int $entityId): void
    {
        $io->text([
            'Apply all high-confidence adds/renames:',
            sprintf('  php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=%d --entity=%d --apply --type=ADD,RENAME', $authId, $entityId),
            'Include review-flagged moves (prompts each one):',
            sprintf('  php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=%d --entity=%d --apply --type=MOVE', $authId, $entityId),
            'Physically delete groups (prompts each one; restore from backup if needed):',
            sprintf('  php bin/console plugins:fullpathoforganizationalstructure:reconcile --auth=%d --entity=%d --apply --type=DELETE', $authId, $entityId),
        ]);
    }

    private function writeCsv(string $path, array $actions): bool
    {
        $fh = @fopen($path, 'w');
        if ($fh === false) {
            return false;
        }
        fputcsv($fh, ['needs_review', 'type', 'confidence', 'glpi_id', 'glpi_name', 'glpi_dn', 'ldap_cn', 'ldap_dn', 'old_path', 'new_path', 'reason']);
        foreach ($actions as $a) {
            fputcsv($fh, [
                $a['needs_review'] ? 1 : 0,
                $a['type'],
                $a['confidence'],
                $a['glpi_id'],
                $a['glpi_name'],
                $a['glpi_dn'],
                $a['ldap_cn'],
                $a['ldap_dn'],
                $a['old_path'],
                $a['new_path'],
                $a['reason'],
            ]);
        }
        fclose($fh);
        return true;
    }
}
