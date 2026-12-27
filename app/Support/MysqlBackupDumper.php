<?php

namespace App\Support;

use PDO;
use Pdo\Mysql;
use Spatie\DbDumper\Databases\MySql as MysqldumpCommand;

/**
 * Writes the tables as SQL itself rather than with the mysqldump command, which the host's disabled proc_open cannot run.
 * Views, triggers and routines are left out, as the app has none.
 */
class MysqlBackupDumper extends MysqldumpCommand
{
    private const SESSION = "SET time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO', foreign_key_checks = 0, unique_checks = 0";

    /** Well below the smallest usual max_allowed_packet, the longest statement a server accepts. */
    private const STATEMENT_BYTES = 500_000;

    public function dumpToFile(string $dumpFile): void
    {
        $server = $this->socket !== '' ? "unix_socket={$this->socket}" : "host={$this->host};port={$this->port}";
        $pdo = new PDO("mysql:$server;dbname={$this->dbName};charset=utf8mb4", $this->userName, $this->password, [
            Mysql::ATTR_USE_BUFFERED_QUERY => false,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ]);
        $pdo->exec(self::SESSION);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $file = fopen($dumpFile, 'w');
        fwrite($file, "SET NAMES utf8mb4;\n".self::SESSION.";\n");

        foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $this->dumpTable($pdo, $file, "`$table`");
        }

        fclose($file);
    }

    /** @param  resource  $file */
    private function dumpTable(PDO $pdo, $file, string $table): void
    {
        $create = $pdo->query("SHOW CREATE TABLE $table")->fetchAll(PDO::FETCH_NUM)[0][1];
        fwrite($file, "\nDROP TABLE IF EXISTS $table;\n$create;\n");

        // The server works out generated columns itself and refuses a value for them.
        $columns = collect($pdo->query("SHOW COLUMNS FROM $table")->fetchAll(PDO::FETCH_ASSOC))
            ->reject(fn (array $column) => preg_match('/(VIRTUAL|STORED) GENERATED/i', $column['Extra']))
            ->map(fn (array $column) => "`{$column['Field']}`")
            ->implode(', ');
        $rows = '';

        foreach ($pdo->query("SELECT $columns FROM $table", PDO::FETCH_NUM) as $row) {
            $rows .= ($rows === '' ? "INSERT INTO $table ($columns) VALUES\n" : ",\n")
                .'('.implode(', ', array_map(fn (?string $value) => $value === null ? 'NULL' : $pdo->quote($value), $row)).')';

            if (strlen($rows) >= self::STATEMENT_BYTES) {
                fwrite($file, "$rows;\n");
                $rows = '';
            }
        }

        if ($rows !== '') {
            fwrite($file, "$rows;\n");
        }
    }
}
