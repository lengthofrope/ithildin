<?php

namespace App\Backups;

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
        $process = $this->process('pg_dump', ['--format=custom', '--no-owner']);
        $process->setTimeout(null);
        $process->run(function (string $type, string $buffer) use ($out): void {
            if ($type === Process::OUT) {
                fwrite($out, $buffer);
            }
        });

        if (! $process->isSuccessful()) {
            throw new BackupException('pg_dump failed: '.trim($process->getErrorOutput()));
        }
    }

    /**
     * Builds a process for a PostgreSQL client tool against the default connection.
     *
     * @param string $binary Client tool name.
     * @param list<string> $arguments Extra arguments placed before the database name.
     */
    private function process(string $binary, array $arguments): Process
    {
        $config = config('database.connections.'.config('database.default'));

        return new Process(
            [$binary, '--host='.$config['host'], '--port='.$config['port'], '--username='.$config['username'], ...$arguments, $config['database']],
            null,
            ['PGPASSWORD' => $config['password']],
        );
    }
}
