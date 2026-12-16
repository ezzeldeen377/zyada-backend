<?php

namespace App\Console\Commands;

use App\Models\PendingOrderCheckout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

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

        $cnfFile = tempnam(sys_get_temp_dir(), 'zyada_my_');
        if ($cnfFile === false) {
            $this->error('Unable to create temporary MySQL defaults file.');
            return;
        }

        @chmod($cnfFile, 0600);

        $host = ltrim((string) ($conn['host'] ?? 'localhost'), 'p:');
        $port = (string) ($conn['port'] ?? '3306');
        $user = (string) ($conn['username'] ?? '');
        $pass = (string) ($conn['password'] ?? '');

        $quote = static fn (string $v): string => '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $v) . '"';
        $ini = "[client]\n"
            . 'host=' . $quote($host) . "\n"
            . 'port=' . $quote($port) . "\n"
            . 'user=' . $quote($user) . "\n"
            . 'password=' . $quote($pass) . "\n";

        file_put_contents($cnfFile, $ini);

        $stamp = now()->format('Ymd_His');
        $targetFile = "{$backupDir}/{$dbName}-daily-{$stamp}.sql.gz";

        try {
            $cmd = sprintf(
                'mysqldump --defaults-extra-file=%s --single-transaction --no-tablespaces %s | gzip > %s',
                escapeshellarg($cnfFile),
                escapeshellarg($dbName),
                escapeshellarg($targetFile)
            );

            $process = Process::fromShellCommandline($cmd);
            $process->setTimeout(300);
            $process->run();

            if (! $process->isSuccessful()) {
                @unlink($targetFile);
                $this->error('MySQL backup failed: ' . trim($process->getErrorOutput()));
                return;
            }

            @chmod($targetFile, 0600);
            $this->info("Created daily backup: {$targetFile}");

            // Prune daily backups older than 14 days
            $cutoffTs = now()->subDays(14)->getTimestamp();
            foreach (glob("{$backupDir}/{$dbName}-daily-*.sql.gz") ?: [] as $oldFile) {
                if (@filemtime($oldFile) !== false && filemtime($oldFile) < $cutoffTs) {
                    @unlink($oldFile);
                }
            }
        } finally {
            @unlink($cnfFile);
        }
    }
}
