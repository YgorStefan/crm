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
}
