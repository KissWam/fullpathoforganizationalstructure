<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Service;

use Group;
use Toolbox;

/**
 * Snapshot-based backup and restore for the glpi_groups table.
 *
 * Backups are JSON row snapshots stored OUTSIDE the web root (GLPI's files/
 * directory is not reachable over HTTP in GLPI 12's single-entry layout).
 * Each snapshot captures every column of every row, so a restore is an exact
 * field-by-field replay rather than a lossy SQL text import.
 *
 * Restore is deliberately a DIFF, wrapped in a transaction:
 *   - rows present in the snapshot but currently absent -> insert
 *   - rows present in both -> update all captured columns back to snapshot
 *   - rows currently present but absent from the snapshot -> delete
 * This makes "restore to backup point" exact, including groups added after the
 * backup (they are removed) and changes to existing groups (they are reverted).
 *
 * IMPORTANT: restoring is destructive — it reverts ALL changes made after the
 * backup, not just reconciliation writes. Callers MUST gate it behind an
 * explicit confirmation phrase, a checkbox and a fresh-backup check.
 */
final class GroupBackupService
{
    private const TABLE = 'glpi_groups';
    private const PREFIX = 'fpos_groups_';
    private const SUFFIX = '.json';
    private const MAX_KEEP = 10;

    /** Validity window for the "recent backup" gate, in seconds. */
    public const MAX_AGE_SECONDS = 3600;

    private static function backupDir(): string
    {
        $dir = GLPI_ROOT . '/files/_fpos_backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /**
     * Create a full snapshot of glpi_groups.
     *
     * @return array{path:string,name:string,created:int,rows:int,size:int,sha256:string}
     */
    public function createBackup(string $actor): array
    {
        global $DB;

        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => 'id ASC']) as $row) {
            $rows[] = $row;
        }

        $now  = time();
        $name = self::PREFIX . date('Ymd_His', $now) . '_' . substr(bin2hex(random_bytes(3)), 0, 6) . self::SUFFIX;
        $path = self::backupDir() . '/' . $name;

        $payload = [
            'format'   => 'fpos-group-snapshot/1',
            'table'    => self::TABLE,
            'created'  => $now,
            'created_human' => date('Y-m-d H:i:s', $now),
            'actor'    => $actor,
            'row_count'=> count($rows),
            'rows'     => $rows,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode group snapshot: ' . json_last_error_msg());
        }
        $payload['sha256'] = hash('sha256', $json);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if (file_put_contents($path, $json, LOCK_EX) === false) {
            throw new \RuntimeException('Failed to write backup file: ' . $path);
        }
        @chmod($path, 0600);
        // Ensure ownership is the web user even if created via CLI.
        if (function_exists('posix_getuid') && posix_getuid() !== 0) {
            @chown($path, posix_getuid());
        }

        $this->pruneOld();

        return [
            'path'   => $path,
            'name'   => $name,
            'created'=> $now,
            'rows'   => count($rows),
            'size'   => strlen($json),
            'sha256' => $payload['sha256'],
        ];
    }

    /**
     * List available snapshots, newest first.
     *
     * @return array<int,array{name:string,created:int,rows:int,size:int,age:int,fresh:bool,sha256:string}>
     */
    public function listBackups(): array
    {
        $dir  = self::backupDir();
        $out  = [];
        $now  = time();
        foreach (glob($dir . '/' . self::PREFIX . '*' . self::SUFFIX) ?: [] as $path) {
            $raw = @file_get_contents($path);
            if ($raw === false) {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data) || ($data['format'] ?? '') !== 'fpos-group-snapshot/1') {
                continue;
            }
            $created = (int) ($data['created'] ?? 0);
            $storedHash = (string) ($data['sha256'] ?? '');
            // Integrity check: recompute hash over the payload without sha256.
            $check = $data;
            unset($check['sha256']);
            $checkJson = json_encode($check, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $valid = ($storedHash !== '' && hash_equals($storedHash, hash('sha256', (string) $checkJson)));
            $out[] = [
                'name'    => basename($path),
                'created' => $created,
                'rows'    => (int) ($data['row_count'] ?? 0),
                'size'    => filesize($path) ?: 0,
                'age'     => $now - $created,
                'fresh'   => ($now - $created) <= self::MAX_AGE_SECONDS,
                'valid'   => $valid,
                'actor'   => (string) ($data['actor'] ?? ''),
                'sha256'  => $storedHash,
            ];
        }
        usort($out, static fn (array $a, array $b): int => $b['created'] <=> $a['created']);
        return $out;
    }

    /**
     * Return the newest VALID snapshot that is within the freshness window.
     * Used by the MOVE/DELETE + rollback gate.
     */
    public function getFreshBackup(): ?array
    {
        foreach ($this->listBackups() as $b) {
            if ($b['fresh'] && $b['valid']) {
                return $b;
            }
        }
        return null;
    }

    /** Find a specific backup by (validated) file name. */
    public function findBackup(string $name): ?array
    {
        // Strict name validation: no path traversal, exact naming pattern.
        if (!preg_match('/^' . preg_quote(self::PREFIX, '/') . '\d{8}_\d{6}_[0-9a-f]{6}' . preg_quote(self::SUFFIX, '/') . '$/', $name)) {
            return null;
        }
        foreach ($this->listBackups() as $b) {
            if ($b['name'] === $name) {
                return $b;
            }
        }
        return null;
    }

    /**
     * Restore glpi_groups to the exact state captured in a snapshot.
     * Transactional: on any failure, all changes are rolled back.
     *
     * @return array{restored:int,inserted:int,removed:int,rows:int}
     */
    public function restore(string $name, string $actor): array
    {
        global $DB;

        $backup = $this->findBackup($name);
        if ($backup === null) {
            throw new \RuntimeException('Backup not found or invalid name.');
        }
        if (!$backup['valid']) {
            throw new \RuntimeException('Backup integrity check failed (checksum mismatch).');
        }

        $path = self::backupDir() . '/' . $name;
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            throw new \RuntimeException('Backup file is unreadable.');
        }

        $snapshotRows = [];
        foreach ($data['rows'] as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $snapshotRows[(int) $row['id']] = $row;
        }

        $DB->beginTransaction();
        try {
            // Current ids.
            $currentIds = [];
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => self::TABLE]) as $row) {
                $currentIds[(int) $row['id']] = true;
            }

            $restored = 0;
            $inserted = 0;
            foreach ($snapshotRows as $id => $row) {
                $values = [];
                foreach ($row as $col => $val) {
                    $values[$col] = $val;
                }
                // Never try to write columns that no longer exist in the table.
                $values = $this->filterExistingColumns($values);
                if (isset($currentIds[$id])) {
                    $DB->update(self::TABLE, $values, ['id' => $id]);
                    $restored++;
                } else {
                    $DB->insert(self::TABLE, $values);
                    $inserted++;
                }
            }

            // Remove rows created after the backup.
            $removed = 0;
            foreach (array_keys($currentIds) as $id) {
                if (!isset($snapshotRows[$id])) {
                    $DB->delete(self::TABLE, ['id' => $id]);
                    $removed++;
                }
            }

            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            Toolbox::logInFile('fpos', 'Group restore FAILED (actor=' . $actor . '): ' . $e->getMessage() . PHP_EOL);
            throw $e;
        }

        Toolbox::logInFile('fpos', sprintf(
            "Group RESTORE OK (actor=%s): backup=%s restored=%d inserted=%d removed=%d%s",
            $actor, $name, $restored, $inserted, $removed, PHP_EOL
        ));

        return [
            'restored' => $restored,
            'inserted' => $inserted,
            'removed'  => $removed,
            'rows'     => count($snapshotRows),
        ];
    }

    /** Drop columns that are not present in the live table (schema drift safety). */
    private function filterExistingColumns(array $values): array
    {
        static $columns = null;
        if ($columns === null) {
            global $DB;
            $columns = [];
            // Derive the live column set from an actual row of the table.
            foreach ($DB->request(['FROM' => self::TABLE, 'LIMIT' => 1]) as $row) {
                $columns = array_fill_keys(array_keys($row), true);
                break;
            }
            if (count($columns) === 0) {
                // Empty table fallback: known GLPI 12.0.0 column set.
                foreach (['id','entities_id','is_recursive','name','code','comment','ldap_field','ldap_value',
                    'ldap_group_dn','date_mod','groups_id','completename','level','ancestors_cache','sons_cache',
                    'is_requester','is_watcher','is_assign','is_task','is_notify','is_itemgroup','is_usergroup',
                    'is_manager','date_creation','2fa_enforced','recursive_membership'] as $c) {
                    $columns[$c] = true;
                }
            }
        }
        return array_intersect_key($values, $columns);
    }

    /** Keep only the most recent snapshots to avoid unbounded disk usage. */
    private function pruneOld(): void
    {
        $dir = self::backupDir();
        $files = glob($dir . '/' . self::PREFIX . '*' . self::SUFFIX) ?: [];
        if (count($files) <= self::MAX_KEEP) {
            return;
        }
        usort($files, static function (string $a, string $b): int {
            return (int) filemtime($b) <=> (int) filemtime($a);
        });
        foreach (array_slice($files, self::MAX_KEEP) as $old) {
            @unlink($old);
        }
    }
}
