<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// roda o config/app.php e o bootstrap de verdade num processo proprio, numa copia
// sem .env, porque as constantes so se definem uma vez e o .env local tem APP_ENV.
final class AppEnvDefaultTest extends TestCase
{
    private string $raiz = '';

    protected function setUp(): void
    {
        $this->raiz = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm-test-env-' . bin2hex(random_bytes(6));
        foreach (['config/app.php', 'core/bootstrap.php', 'core/ErrorHandler.php', 'core/Logger.php', 'core/helpers.php',
                  'core/Http/CrossSiteRequest.php', 'core/Http/ApiResponse.php'] as $arquivo) {
            $destino = $this->raiz . '/' . $arquivo;
            if (!is_dir(dirname($destino))) {
                mkdir(dirname($destino), 0755, true);
            }
            copy(ROOT_PATH . '/' . $arquivo, $destino);
        }
    }

    protected function tearDown(): void
    {
        $itens = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->raiz, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($itens as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->raiz);
    }

    /** @return array{seguro: string, erros: string} */
    private function subir(?string $appEnv): array
    {
        $ambiente = array_diff_key(getenv(), ['APP_ENV' => 1]);
        if ($appEnv !== null) {
            $ambiente['APP_ENV'] = $appEnv;
        }
        $codigo = 'require "core/bootstrap.php"; echo json_encode(["seguro" => ini_get("session.cookie_secure"), "erros" => ini_get("display_errors")]);';
        $processo = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-r', $codigo], [1 => ['pipe', 'w']], $canos, $this->raiz, $ambiente);
        $this->assertIsResource($processo);
        $saida = (string) stream_get_contents($canos[1]);
        proc_close($processo);
        return json_decode($saida, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{?string}> */
    public static function ambientesQueNaoSaoDesenvolvimento(): array
    {
        return ['ausente' => [null], 'production' => ['production'], 'escrito diferente' => ['Production']];
    }

    #[DataProvider('ambientesQueNaoSaoDesenvolvimento')]
    public function testForaDoDesenvolvimentoOCookieESeguroEOErroNaoVaiParaATela(?string $appEnv): void
    {
        $this->assertSame(['seguro' => '1', 'erros' => '0'], $this->subir($appEnv));
    }

    public function testDesenvolvimentoMostraOErroEAceitaHttp(): void
    {
        $this->assertSame(['seguro' => '0', 'erros' => '1'], $this->subir('development'));
    }
}
