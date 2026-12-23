<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

// roda o bin/migrate.php de verdade num processo proprio, numa copia sem .env e so com
// a migration do teste, porque ele le a pasta inteira e encerra o php no fim.
final class MigrateRunnerTest extends TestCase
{
    private string $raiz = '';
    private ?\PDO $pdo   = null;

    protected function setUp(): void
    {
        $this->raiz = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm-test-migrate-' . bin2hex(random_bytes(6));
        mkdir($this->raiz . '/database/migrations', 0755, true);
        foreach (['bin/migrate.php', 'config/app.php', 'core/Database.php', 'core/ErrorHandler.php'] as $arquivo) {
            $destino = $this->raiz . '/' . $arquivo;
            if (!is_dir(dirname($destino))) {
                mkdir(dirname($destino), 0755, true);
            }
            copy(ROOT_PATH . '/' . $arquivo, $destino);
        }
        copy(ROOT_PATH . '/config/database.php.example', $this->raiz . '/config/database.php');
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            SchemaTestDb::tearDown($this->pdo);
        }
        $itens = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->raiz, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($itens as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->raiz);
    }

    /**
     * @param  array<string, string>  $ambiente
     * @param  list<string>           $opcoes  opcoes do php
     * @return array{codigo: int, saida: string, erro: string}
     */
    private function rodar(array $ambiente, array $opcoes = []): array
    {
        $processo = proc_open(
            [PHP_BINARY, ...$opcoes, '-d', 'variables_order=EGPCS', 'bin/migrate.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $canos,
            $this->raiz,
            $ambiente + ['DB_NAME' => testDatabaseName()] + getenv()
        );
        $this->assertIsResource($processo);
        $saida = (string) stream_get_contents($canos[1]);
        $erro  = (string) stream_get_contents($canos[2]);
        return ['codigo' => proc_close($processo), 'saida' => $saida, 'erro' => $erro];
    }

    /** @return array<string, array{string}> */
    public static function ambientes(): array
    {
        return ['producao' => ['production'], 'desenvolvimento' => ['development']];
    }

    #[DataProvider('ambientes')]
    public function testBancoForaDoArMostraACausaESaiComErro(string $appEnv): void
    {
        $fim = $this->rodar(['APP_ENV' => $appEnv, 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']);

        $this->assertSame(1, $fim['codigo'], $fim['saida'] . $fim['erro']);
        $this->assertSame('', $fim['saida']);
        $this->assertStringContainsString('[migrate] ERRO conexão DB', $fim['erro']);
        $this->assertStringContainsString('2002', $fim['erro']);
    }

    #[DataProvider('ambientes')]
    public function testSenhaRecusadaMostraOCodigoSemOUsuarioNemOEndereco(string $appEnv): void
    {
        $this->pdo = SchemaTestDb::setUp();

        $fim = $this->rodar(['APP_ENV' => $appEnv, 'DB_USER' => 'usuario_de_teste', 'DB_PASS' => 'senha-errada-de-teste']);

        $this->assertSame(1, $fim['codigo'], $fim['saida'] . $fim['erro']);
        $this->assertStringContainsString('1045', $fim['erro']);
        $this->assertStringNotContainsString('usuario_de_teste', $fim['saida'] . $fim['erro']);
        $this->assertStringNotContainsString('Access denied', $fim['saida'] . $fim['erro']);
    }

    public function testPhpSemODriverDoBancoDizQualExtensaoFalta(): void
    {
        // o -n sobe o php sem o php.ini, que e quem carrega o pdo_mysql.
        $fim = $this->rodar(['APP_ENV' => 'production', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1'], ['-n']);

        $this->assertSame(1, $fim['codigo'], $fim['saida'] . $fim['erro']);
        $this->assertStringContainsString('pdo_mysql', $fim['erro']);
    }

    public function testMigrationSqlComComentarioEmCimaDoComandoERodada(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        file_put_contents($this->raiz . '/database/migrations/901_teste.sql', <<<'SQL'
            -- Migração 901: comentário em cima; com 'aspas, d'água, ? e :nome;
            --
            -- 1. a tabela
            CREATE TABLE teste_migrate (
                -- comentario dentro do comando
                id INT NOT NULL,
                texto VARCHAR(20) NOT NULL DEFAULT 'a -- b; ? :c'
            );

            -- 2. a linha
            INSERT INTO teste_migrate (id) VALUES (7);

            -- 3. texto de varias linhas, com uma que parece comentario
            INSERT INTO teste_migrate (id, texto) VALUES (8, 'um
            -- dois
            tres');
            -- fim
            SQL);

        $fim = $this->rodar(['APP_ENV' => 'production']);

        $this->assertSame(0, $fim['codigo'], $fim['saida'] . $fim['erro']);
        $this->assertSame(
            [['id' => 7, 'texto' => 'a -- b; ? :c'], ['id' => 8, 'texto' => "um\n-- dois\ntres"]],
            $this->pdo->query('SELECT id, texto FROM teste_migrate ORDER BY id')->fetchAll()
        );
        $this->assertSame('901_teste.sql', $this->pdo->query('SELECT name FROM _migrations')->fetchColumn());
    }

    // separar o arquivo pelo ponto e virgula cortava o comando aqui, e o delete rodava sem o where.
    public function testPontoEVirgulaNoComentarioNaoCortaOComando(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        file_put_contents($this->raiz . '/database/migrations/903_teste.sql', <<<'SQL'
            CREATE TABLE teste_migrate (id INT NOT NULL, situacao VARCHAR(20) NOT NULL);
            INSERT INTO teste_migrate VALUES (1, 'aberta'), (2, 'cancelada'), (3, 'aberta');
            -- limpa as canceladas
            DELETE FROM teste_migrate
            -- so as canceladas, as abertas ficam;
            WHERE situacao = 'cancelada';
            SQL);

        $fim = $this->rodar(['APP_ENV' => 'production']);

        $this->assertSame([1, 3], $this->pdo->query('SELECT id FROM teste_migrate ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame(0, $fim['codigo'], $fim['saida'] . $fim['erro']);
    }

    public function testMigrationSqlQueComecaComSelectRodaUmaVezSo(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec('CREATE TABLE teste_migrate (valor INT NOT NULL)');
        $this->pdo->exec('INSERT INTO teste_migrate VALUES (100)');
        file_put_contents($this->raiz . '/database/migrations/904_teste.sql', "-- confere antes\nSELECT * FROM teste_migrate;\nUPDATE teste_migrate SET valor = valor * 2;\n");

        $primeira = $this->rodar(['APP_ENV' => 'production']);
        $segunda  = $this->rodar(['APP_ENV' => 'production']);

        $this->assertSame(0, $primeira['codigo'], $primeira['saida'] . $primeira['erro']);
        $this->assertSame(0, $segunda['codigo'], $segunda['saida'] . $segunda['erro']);
        $this->assertSame(200, $this->pdo->query('SELECT valor FROM teste_migrate')->fetchColumn());
    }

    /** @return array<string, array{string}> */
    public static function migrationsQueNaoRodamInteiras(): array
    {
        $tabela = "CREATE TABLE teste_migrate (id INT NOT NULL PRIMARY KEY);\nINSERT INTO teste_migrate VALUES (1), (2);\n";
        return [
            'erro no primeiro comando'     => ["ALTER TABLE nao_existe ADD COLUMN x INT;\n{$tabela}"],
            'erro depois de um que rodou'  => ["{$tabela}-- comentario\nALTER TABLE nao_existe ADD COLUMN x INT;\nSELECT 1;\n"],
            // estes dois erram depois de comecar a responder, e o exec() do pdo nao acusava.
            'erro num insert com returning' => ["{$tabela}INSERT INTO teste_migrate VALUES (9), (1) RETURNING id;\nSELECT 1;\n"],
            'erro no meio de um select'    => ["{$tabela}SELECT (SELECT id FROM teste_migrate);\nSELECT 1;\n"],
            'select com erro no comeco'    => ["SELECT (SELECT 1 UNION SELECT 2);\n{$tabela}"],
            'arquivo vazio'                => ["\n"],
        ];
    }

    #[DataProvider('migrationsQueNaoRodamInteiras')]
    public function testMigrationSqlQueNaoRodaInteiraNaoFicaRegistrada(string $sql): void
    {
        $this->pdo = SchemaTestDb::setUp();
        file_put_contents($this->raiz . '/database/migrations/902_teste.sql', $sql);

        $fim = $this->rodar(['APP_ENV' => 'production']);

        $this->assertSame(1, $fim['codigo'], $fim['saida'] . $fim['erro']);
        $this->assertStringContainsString('FALHA em 902_teste.sql', $fim['erro']);
        $this->assertFalse($this->pdo->query('SELECT name FROM _migrations')->fetchColumn());
    }
}
