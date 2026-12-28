<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Mysql;
use Spatie\DbDumper\Databases\MySql as MysqldumpCommand;

/**
 * Writes the tables as SQL with Laravel's query builder rather than with the mysqldump command, which the host's disabled
 * proc_open cannot run. Views, triggers and routines are left out, as the app has none.
 * The file never drops a table, so importing it into a database that still has its tables stops instead of replacing them.
 */
class MysqlBackupDumper extends MysqldumpCommand
{
    private const string SESSION = "SET time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO'";

    public function dumpToFile(string $dumpFile): void
    {
        /** @var Connection $database */
        $database = DB::build([
            'name' => 'mysql-backup',
            'driver' => 'mysql',
            'host' => $this->host,
            'port' => $this->port,
            'unix_socket' => $this->socket,
            'database' => $this->dbName,
            'username' => $this->userName,
            'password' => $this->password,
            'charset' => 'utf8mb4',
            'isolation_level' => 'REPEATABLE READ',
            'options' => [
                Mysql::ATTR_USE_BUFFERED_QUERY => false,
                PDO::ATTR_EMULATE_PREPARES => true,
                PDO::ATTR_STRINGIFY_FETCHES => true,
            ],
        ]);
        $database->statement(self::SESSION);
        $database->transaction(fn () => $this->writeTables($database, $dumpFile));
    }

    private function writeTables(Connection $database, string $dumpFile): void
    {
        // Values are written in hexadecimal, so nothing in one can end its quotes: escaping depends on the server's character set.
        $literal = fn (?string $value) => $database->raw(
            ($value !== null && mb_check_encoding($value, 'UTF-8') ? '_utf8mb4 ' : '').$database->escape($value, binary: true)
        );

        // The server works out generated columns itself and refuses a value for them.
        $columns = $database->table('information_schema.columns')
            ->where('table_schema', $this->dbName)
            ->where('extra', 'not like', '% GENERATED%')
            ->orderBy('ordinal_position')
            ->get(['table_name as table', 'column_name as name'])
            ->groupBy('table');

        $file = fopen($dumpFile, 'w');
        fwrite($file, "SET NAMES utf8mb4;\n".self::SESSION.";\nSET foreign_key_checks = 0, unique_checks = 0;\n");

        foreach ($database->getSchemaBuilder()->getTableListing($this->dbName, schemaQualified: false) as $table) {
            $query = $database->table($table);
            $grammar = $query->getGrammar();
            $create = $database->selectOne('SHOW CREATE TABLE '.$grammar->wrapTable($table))->{'Create Table'};
            fwrite($file, "\n$create;\n");

            foreach ($query->select($columns[$table]->pluck('name')->all())->cursor()->chunk(100) as $rows) {
                $values = $rows->map(fn (object $row) => array_map($literal, (array) $row))->values()->all();
                fwrite($file, $grammar->compileInsert($query, $values).";\n");
            }
        }

        fclose($file);
    }
}
