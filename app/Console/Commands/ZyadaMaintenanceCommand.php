<?php

namespace App\Console\Commands;

use App\Models\PendingOrderCheckout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class ZyadaMaintenanceCommand extends Command
{
    protected $signature = 'zyada:maintenance
                            {--dry-run : Report counts without modifying records, files, or backups}
                            {--skip-backup : Skip the daily compressed MySQL dump}';

    protected $description = 'Run daily Zyada maintenance: expire stale checkouts, prune expired tokens/logs, and create a compressed DB backup.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $skipBackup = (bool) $this->option('skip-backup');

        $this->expirePendingCheckouts($dryRun);
        $this->pruneOauthTokens($dryRun);
        $this->pruneOldLogFiles($dryRun);

        if (! $skipBackup) {
            $this->runDatabaseBackup($dryRun);
        }

        return self::SUCCESS;
    }

    private function expirePendingCheckouts(bool $dryRun): void
    {
        if (! Schema::hasTable('pending_order_checkouts')) {
            return;
        }

        $query = PendingOrderCheckout::where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now());

        if ($dryRun) {
            $this->info('Stale pending_order_checkouts to expire: ' . $query->count());
            return;
        }

        $expired = $query->update([
            'status' => 'expired',
            'updated_at' => now(),
        ]);

        $this->info("Expired {$expired} stale pending_order_checkouts.");
    }

    private function pruneOauthTokens(bool $dryRun): void
    {
        if (! Schema::hasTable('oauth_access_tokens')) {
            return;
        }

        $cutoff = now()->subDays(30);
        $query = DB::table('oauth_access_tokens')
            ->where(function ($q) {
                $q->where('revoked', 1)
                    ->orWhere('expires_at', '<', now());
            })
            ->where('updated_at', '<', $cutoff);

        if ($dryRun) {
            $this->info('Expired/revoked oauth_access_tokens (>30d) to prune: ' . $query->count());
            return;
        }

        $deleted = $query->delete();
        $this->info("Pruned {$deleted} old oauth_access_tokens.");
    }

    private function pruneOldLogFiles(bool $dryRun): void
    {
        $logDir = storage_path('logs');
        if (! File::isDirectory($logDir)) {
            return;
        }

        $cutoffTs = now()->subDays(14)->getTimestamp();
        $files = glob($logDir . '/laravel-*.log') ?: [];
        $pruned = 0;

        foreach ($files as $file) {
            if (@filemtime($file) !== false && filemtime($file) < $cutoffTs) {
                if (! $dryRun) {
                    @unlink($file);
                }
                $pruned++;
            }
        }

        $this->info(($dryRun ? 'Log files (>14d) eligible for pruning: ' : 'Pruned old log files: ') . $pruned);
    }

    private function runDatabaseBackup(bool $dryRun): void
    {
        $defaultConnection = (string) config('database.default');
        $conn = config("database.connections.{$defaultConnection}", []);

        if (($conn['driver'] ?? '') !== 'mysql' || empty($conn['database'])) {
            $this->info('Skipping MySQL backup (active driver is not mysql).');
            return;
        }

        $home = rtrim((string) (getenv('HOME') ?: storage_path('app')), '/');
        $backupDir = $home . '/backups';
        $dbName = (string) $conn['database'];

        if ($dryRun) {
            $this->info("Would write compressed MySQL backup for [{$dbName}] to {$backupDir}.");
            return;
        }

        File::ensureDirectoryExists($backupDir, 0700, true);

        $stamp = now()->format('Ymd_His');
        $targetFile = "{$backupDir}/{$dbName}-daily-{$stamp}.sql.gz";

        $gz = @gzopen($targetFile, 'wb6');
        if ($gz === false) {
            $this->error("Unable to open backup file for writing: {$targetFile}");
            return;
        }

        try {
            $pdo = DB::connection($defaultConnection)->getPdo();
            gzwrite($gz, "-- Zyada Daily Backup for `{$dbName}` at " . now()->toIso8601String() . "\n");
            gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

            $tablesStmt = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"');
            $tables = $tablesStmt ? $tablesStmt->fetchAll(\PDO::FETCH_NUM) : [];

            foreach ($tables as $tableRow) {
                $table = (string) ($tableRow[0] ?? '');
                if ($table === '') {
                    continue;
                }

                $quotedTable = '`' . str_replace('`', '``', $table) . '`';
                $createStmt = $pdo->query("SHOW CREATE TABLE {$quotedTable}");
                $createRow = $createStmt ? $createStmt->fetch(\PDO::FETCH_ASSOC) : null;
                $createSql = $createRow['Create Table'] ?? null;

                if (! $createSql) {
                    continue;
                }

                gzwrite($gz, "DROP TABLE IF EXISTS {$quotedTable};\n{$createSql};\n\n");

                $offset = 0;
                $chunkSize = 500;
                while (true) {
                    $rowsStmt = $pdo->query("SELECT * FROM {$quotedTable} LIMIT {$chunkSize} OFFSET {$offset}");
                    $rows = $rowsStmt ? $rowsStmt->fetchAll(\PDO::FETCH_ASSOC) : [];
                    if (empty($rows)) {
                        break;
                    }

                    $columns = array_map(
                        static fn (string $col): string => '`' . str_replace('`', '``', $col) . '`',
                        array_keys($rows[0])
                    );
                    $colList = implode(', ', $columns);

                    $valueLines = [];
                    foreach ($rows as $row) {
                        $vals = [];
                        foreach ($row as $val) {
                            if ($val === null) {
                                $vals[] = 'NULL';
                            } elseif (is_int($val) || is_float($val)) {
                                $vals[] = (string) $val;
                            } else {
                                $vals[] = $pdo->quote((string) $val);
                            }
                        }
                        $valueLines[] = '(' . implode(', ', $vals) . ')';
                    }

                    gzwrite($gz, "INSERT INTO {$quotedTable} ({$colList}) VALUES\n" . implode(",\n", $valueLines) . ";\n");

                    if (count($rows) < $chunkSize) {
                        break;
                    }
                    $offset += $chunkSize;
                }

                gzwrite($gz, "\n");
            }

            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
            gzclose($gz);
            $gz = false;

            @chmod($targetFile, 0600);
            $this->info("Created daily backup: {$targetFile}");

            // Prune daily backups older than 14 days
            $cutoffTs = now()->subDays(14)->getTimestamp();
            foreach (glob("{$backupDir}/{$dbName}-daily-*.sql.gz") ?: [] as $oldFile) {
                if (@filemtime($oldFile) !== false && filemtime($oldFile) < $cutoffTs) {
                    @unlink($oldFile);
                }
            }
        } catch (\Throwable $e) {
            if (is_resource($gz)) {
                @gzclose($gz);
            }
            @unlink($targetFile);
            $this->error('MySQL backup failed: ' . $e->getMessage());
        }
    }
}
