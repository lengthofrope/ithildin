<?php

namespace App\Backups;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * Dumps the application's PostgreSQL database with pg_dump.
 */
final class PostgresDatabase
{
    /**
     * Writes a custom-format dump of the default connection's database to the stream.
     *
     * @param resource $out Writable stream.
     *
     * @throws BackupException When pg_dump fails.
     */
    public function dump($out): void
    {
        $process = $this->process('pg_dump', ['--format=custom', '--no-owner', $this->config()['database']]);
        $process->setTimeout(null);
        $writeFailed = false;
        $process->run(function (string $type, string $buffer) use ($out, &$writeFailed): void {
            if ($type === Process::OUT && fwrite($out, $buffer) !== strlen($buffer)) {
                $writeFailed = true;
            }
        });

        if ($writeFailed) {
            throw new BackupException('Writing the pg_dump output to the temporary buffer failed.');
        }

        if (! $process->isSuccessful()) {
            throw new BackupException('pg_dump failed: '.trim($process->getErrorOutput()));
        }
    }

    /**
     * Tells whether the default connection's database holds no tables.
     */
    public function isEmpty(): bool
    {
        return DB::table('information_schema.tables')->where('table_schema', 'public')->doesntExist();
    }

    /**
     * Drops every table so a restore starts from an empty database.
     */
    public function wipe(): void
    {
        Schema::dropAllTables();
    }

    /**
     * Restores a custom-format dump file into the default connection's database.
     *
     * @param string $file Path of the plain dump file.
     *
     * @throws BackupException When pg_restore fails.
     */
    public function restore(string $file): void
    {
        $process = $this->process('pg_restore', ['--no-owner', '--exit-on-error', '--dbname='.$this->config()['database'], $file]);
        $process->setTimeout(null);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new BackupException('pg_restore failed: '.trim($process->getErrorOutput()));
        }
    }

    /**
     * The default connection's settings.
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return config('database.connections.'.config('database.default'));
    }

    /**
     * Builds a process for a PostgreSQL client tool against the default connection.
     *
     * @param string $binary Client tool name.
     * @param list<string> $arguments Arguments after the connection options.
     */
    private function process(string $binary, array $arguments): Process
    {
        $config = $this->config();

        return new Process(
            [$binary, '--host='.$config['host'], '--port='.$config['port'], '--username='.$config['username'], ...$arguments],
            null,
            ['PGPASSWORD' => $config['password']],
        );
    }
}
