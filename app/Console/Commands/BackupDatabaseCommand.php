<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;

/**
 * Offline-safe atomic database backup command for Cardiac Hospital Gilgit HMIS.
 * Supports SQLite (VACUUM INTO + PRAGMA integrity_check), PostgreSQL (pg_dump), and MySQL (mysqldump).
 */
class BackupDatabaseCommand extends Command
{
    protected $signature = 'hmis:backup-db {--dir= : Optional custom output directory (defaults to storage/app/backups)}';

    protected $description = 'Create a verified, checksummed backup of the active HMIS database';

    public function handle(AuditLogger $auditLogger): int
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver", $connection);
        $timestamp = Carbon::now(config('hmis.display_timezone', 'Asia/Karachi'))->format('Ymd_His');

        $backupDir = trim((string) ($this->option('dir') ?? ''));
        if ($backupDir === '') {
            $backupDir = storage_path('app'.DIRECTORY_SEPARATOR.'backups');
        }

        File::ensureDirectoryExists($backupDir);

        $backupPath = null;

        if ($driver === 'sqlite') {
            $sourceDb = (string) config("database.connections.{$connection}.database");
            if ($sourceDb === '' || $sourceDb === ':memory:' || ! is_file($sourceDb)) {
                $this->error("SQLite database file not found: '{$sourceDb}'.");

                return self::FAILURE;
            }

            $backupPath = $backupDir.DIRECTORY_SEPARATOR."hmis_sqlite_{$timestamp}.sqlite";

            // Use SQLite online atomic snapshot (VACUUM INTO) so WAL/journal state is cleanly consolidated
            $escapedTarget = str_replace("'", "''", str_replace('\\', '/', $backupPath));
            DB::connection($connection)->statement("VACUUM INTO '{$escapedTarget}'");

            // Verify backup integrity directly on the newly written snapshot
            $verifyPdo = new PDO('sqlite:'.$backupPath);
            $integrity = (string) $verifyPdo->query('PRAGMA integrity_check')->fetchColumn();
            $tableCount = (int) $verifyPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn();
            $verifyPdo = null;

            if (strtolower(trim($integrity)) !== 'ok') {
                $this->error("Backup integrity check failed: {$integrity}");

                return self::FAILURE;
            }

            $this->info("SQLite atomic backup verified (PRAGMA integrity_check = ok, {$tableCount} tables).");
        } elseif ($driver === 'pgsql') {
            $backupPath = $backupDir.DIRECTORY_SEPARATOR."hmis_pgsql_{$timestamp}.dump";
            $cfg = (array) config("database.connections.{$connection}");
            $env = ['PGPASSWORD' => (string) ($cfg['password'] ?? '')];
            $cmd = sprintf(
                'pg_dump -h %s -p %s -U %s -Fc -f %s %s',
                escapeshellarg((string) ($cfg['host'] ?? '127.0.0.1')),
                escapeshellarg((string) ($cfg['port'] ?? '5432')),
                escapeshellarg((string) ($cfg['username'] ?? '')),
                escapeshellarg($backupPath),
                escapeshellarg((string) ($cfg['database'] ?? '')),
            );
            $exit = $this->runDumpProcess($cmd, $env);
            if ($exit !== 0 || ! is_file($backupPath)) {
                $this->error('pg_dump failed. Verify PostgreSQL client tools are installed and credentials are valid.');

                return self::FAILURE;
            }
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $backupPath = $backupDir.DIRECTORY_SEPARATOR."hmis_mysql_{$timestamp}.sql";
            $cfg = (array) config("database.connections.{$connection}");
            $env = ['MYSQL_PWD' => (string) ($cfg['password'] ?? '')];
            $cmd = sprintf(
                'mysqldump --single-transaction --routines --triggers -h %s -P %s -u %s %s > %s',
                escapeshellarg((string) ($cfg['host'] ?? '127.0.0.1')),
                escapeshellarg((string) ($cfg['port'] ?? '3306')),
                escapeshellarg((string) ($cfg['username'] ?? '')),
                escapeshellarg((string) ($cfg['database'] ?? '')),
                escapeshellarg($backupPath),
            );
            $exit = $this->runDumpProcess($cmd, $env);
            if ($exit !== 0 || ! is_file($backupPath)) {
                $this->error('mysqldump failed. Verify MySQL client tools are installed and credentials are valid.');

                return self::FAILURE;
            }
        } else {
            $this->error("Unsupported database driver for automated backup: {$driver}");

            return self::FAILURE;
        }

        $sizeBytes = filesize($backupPath) ?: 0;
        $sha256 = hash_file('sha256', $backupPath);
        $checksumPath = $backupPath.'.sha256';
        file_put_contents($checksumPath, "{$sha256}  ".basename($backupPath).PHP_EOL);

        try {
            $auditLogger->log(
                action: 'system.database.backup_created',
                actor: null,
                newValues: [
                    'driver' => $driver,
                    'filename' => basename($backupPath),
                    'size_bytes' => $sizeBytes,
                    'sha256' => $sha256,
                ],
            );
        } catch (\Throwable) {
            // Do not fail backup if audit_logs table is not yet migrated
        }

        $this->line('Backup file : '.$backupPath);
        $this->line('Checksum    : '.$checksumPath);
        $this->line('SHA-256     : '.$sha256);
        $this->line('Size        : '.number_format($sizeBytes / 1024, 1).' KB');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $env
     */
    private function runDumpProcess(string $command, array $env): int
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $mergedEnv = array_merge($_ENV, $env);
        $process = proc_open($command, $descriptors, $pipes, base_path(), $mergedEnv);
        if (! is_resource($process)) {
            return 1;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        if ($exitCode !== 0 && is_string($stderr) && trim($stderr) !== '') {
            $this->error(trim($stderr));
        }

        return $exitCode;
    }
}
