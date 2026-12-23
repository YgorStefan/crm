<?php

declare(strict_types=1);

use Core\Database;
use PHPUnit\Framework\Assert;

// monta o database/schema.sql inteiro no banco de teste, para o que depende do
// tamanho das colunas e das restricoes de verdade, que as tabelas minimas do
// GoogleTestDb nao tem. as etapas do funil e o usuario inicial vem do proprio schema.
final class SchemaTestDb
{
    public static function setUp(): \PDO
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $user = getenv('DB_USER') ?: 'root';
        $pass = ($p = getenv('DB_PASS')) !== false ? $p : '';
        $dbName = testDatabaseName();

        try {
            $pdo = new \PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
                \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `{$dbName}`");
        } catch (\PDOException $e) {
            Assert::markTestSkipped('MySQL indisponivel para teste de integracao: ' . $e->getMessage());
        }

        self::dropAll($pdo);
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(ROOT_PATH . '/database/schema.sql'));
        foreach (preg_split('/;\s*$/m', (string) $sql) ?: [] as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
        // o schema troca o sql_mode da sessao, e sem o modo estrito de volta o
        // banco cortaria calado o valor que em producao da erro.
        $pdo->exec('SET SESSION sql_mode = @@GLOBAL.sql_mode');
        $pdo->exec("SET time_zone = '-03:00'");

        (new \ReflectionClass(Database::class))->getProperty('instance')->setValue(null, $pdo);

        return $pdo;
    }

    public static function tearDown(\PDO $pdo): void
    {
        self::dropAll($pdo);
        (new \ReflectionClass(Database::class))->getProperty('instance')->setValue(null, null);
    }

    private static function dropAll(\PDO $pdo): void
    {
        $tables = $pdo->query('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()')
            ->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}
