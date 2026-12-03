<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

class BackupDatabaseCommand extends Command
{
    protected $signature = 'energy:backup
                            {--keep= : Number of backups to keep (default: ENERGY_BACKUP_KEEP)}
                            {--dir= : Output directory (default: storage/app/backups)}
                            {--binary= : Path to mysqldump when it is not on PATH}';

    protected $description = 'Write a consistent database backup and remove backups beyond the keep count';

    public function handle(): int
    {
        $name = (string) config('database.default');
        $config = config('database.connections.'.$name);

        if (! is_array($config)) {
            $this->error("Unknown database connection [{$name}].");

            return self::FAILURE;
        }

        $directory = (string) ($this->option('dir') ?: storage_path('app/backups'));
        $keep = max(1, (int) ($this->option('keep') ?: config('energy.backup_keep', 7)));
        $stamp = now()->format('Ymd-His');

        File::ensureDirectoryExists($directory);

        try {
            $path = match ((string) ($config['driver'] ?? '')) {
                'sqlite' => $this->backupSqlite($name, $config, $directory, $stamp),
                'mysql', 'mariadb' => $this->backupMysql($config, $directory, $stamp),
                default => throw new RuntimeException('Backups are not implemented for the ['.($config['driver'] ?? 'unknown').'] driver. Use that database\'s own dump tool.'),
            };
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Backup written: '.$path);
        $this->line('  Size: '.number_format(File::size($path) / 1024, 1).' KiB');

        $removed = $this->pruneOldBackups($directory, $keep);

        if ($removed > 0) {
            $this->line("  Removed {$removed} backup(s) beyond the keep count of {$keep}.");
        }

        $this->line('  Copy backups off the server (object storage, another host) so they survive a disk failure.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function backupSqlite(string $name, array $config, string $directory, string $stamp): string
    {
        $database = (string) ($config['database'] ?? '');

        if ($database === '' || $database === ':memory:') {
            throw new RuntimeException('Nothing to back up: the sqlite database is in memory.');
        }

        $target = $directory.'/energy-'.$stamp.'.sqlite';
        $temporary = $target.'.tmp';

        if (File::exists($temporary)) {
            File::delete($temporary);
        }

        // VACUUM INTO writes a consistent snapshot even while the app is serving requests.
        DB::connection($name)->statement('VACUUM INTO ?', [$temporary]);

        File::move($temporary, $target);

        return $target;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function backupMysql(array $config, string $directory, string $stamp): string
    {
        $binary = (string) ($this->option('binary') ?: 'mysqldump');
        $database = (string) ($config['database'] ?? '');

        if ($database === '') {
            throw new RuntimeException('The mysql connection has no database name.');
        }

        $target = $directory.'/energy-'.$stamp.'.sql';

        $command = [
            $binary,
            '--host='.($config['host'] ?? '127.0.0.1'),
            '--port='.($config['port'] ?? 3306),
            '--user='.($config['username'] ?? 'root'),
            '--single-transaction',
            '--routines',
            '--triggers',
            '--no-tablespaces',
            $database,
        ];

        $handle = fopen($target, 'wb');

        if ($handle === false) {
            throw new RuntimeException("Could not open {$target} for writing.");
        }

        // The password goes through the environment so it never shows in the process list.
        $process = new Process($command, null, ['MYSQL_PWD' => (string) ($config['password'] ?? '')]);
        $process->setTimeout(3600);
        $exitCode = $process->run(static function (string $type, string $buffer) use ($handle): void {
            if ($type === Process::OUT) {
                fwrite($handle, $buffer);
            }
        });

        fclose($handle);

        if ($exitCode !== 0) {
            File::delete($target);

            throw new RuntimeException('mysqldump failed: '.trim($process->getErrorOutput()));
        }

        return $target;
    }

    private function pruneOldBackups(string $directory, int $keep): int
    {
        $files = collect(File::files($directory))
            ->filter(fn ($file) => str_starts_with($file->getFilename(), 'energy-'))
            ->sortByDesc(fn ($file) => $file->getMTime())
            ->values();

        $removed = 0;

        foreach ($files->slice($keep) as $file) {
            File::delete($file->getRealPath());
            $removed++;
        }

        return $removed;
    }
}
