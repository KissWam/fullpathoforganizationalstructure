<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Command;

use GlpiPlugin\Fullpathoforganizationalstructure\Service\GroupRebuildService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Backfill parent hierarchy for already-imported LDAP groups.
 *
 * All resolution/write logic lives in GroupRebuildService, shared with the
 * Web rebuild page, so CLI and Web behave identically.
 *
 * Command name MUST follow `plugins:<plugin_key>:<name>` or GLPI's
 * CommandLoader will refuse to register it.
 */
final class RebuildHierarchyCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('plugins:fullpathoforganizationalstructure:rebuild')
            ->setDescription('Rebuild group parent hierarchy from LDAP group DNs')
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Preview only. Missing parent groups are NOT created; only existing parents are reported.'
            )
            ->addOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum number of groups to process (0 = unlimited)',
                '0'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $dryRun  = (bool) $input->getOption('dry-run');
        $limit   = max(0, (int) $input->getOption('limit'));
        $service = new GroupRebuildService();

        $io->title('Full path of organizational structure — hierarchy rebuild');

        if ($dryRun) {
            $io->warning('DRY RUN: no writes will be performed; missing parents are not created.');
            $preview = $service->preview($limit);
            foreach ($preview['rows'] as $row) {
                if ($row['status'] === 'attachable') {
                    $io->writeln(sprintf('<info>[%d] %s: path = %s</>', $row['id'], $row['name'], $row['path']));
                } elseif ($row['status'] === 'top_level') {
                    $io->writeln(sprintf(
                        '<comment>[%d] %s: top-level group (no parent below the search base) — skipped</>',
                        $row['id'], $row['name']
                    ));
                } else {
                    $io->writeln(sprintf(
                        '<comment>[%d] %s: no usable hierarchy in DN — skipped</>',
                        $row['id'], $row['name']
                    ));
                }
            }
            $io->newLine();
            $io->table(
                ['Scanned', 'Attachable', 'Skipped'],
                [[$preview['scanned'], $preview['attachable'], $preview['skipped']]]
            );
            return Command::SUCCESS;
        }

        $result = $service->execute($limit, 'cli');
        // Per-row details are logged to files/_log/fpos.log by the service;
        // the console keeps a concise summary.
        $io->newLine();
        $io->table(
            ['Scanned', 'Updated', 'Skipped', 'Failed'],
            [[$result['scanned'], $result['updated'], $result['skipped'], $result['failed']]]
        );

        return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
