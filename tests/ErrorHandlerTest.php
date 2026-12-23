<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestLogDir.php';

final class ErrorHandlerTest extends TestCase
{
    private string $logDir = '';

    protected function setUp(): void
    {
        $this->logDir = TestLogDir::path('erro');
    }

    protected function tearDown(): void
    {
        TestLogDir::remove($this->logDir);
    }

    private function quebrar(string $falha): string
    {
        $processo = proc_open(
            [PHP_BINARY, __DIR__ . '/Support/crash.php', $this->logDir, $falha],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $canos
        );
        $this->assertIsResource($processo);
        $saida = (string) stream_get_contents($canos[1]) . stream_get_contents($canos[2]);
        proc_close($processo);
        return $saida;
    }

    private function log(): string
    {
        return implode('', array_map('file_get_contents', glob($this->logDir . '/*.log') ?: []));
    }

    public function testExcecaoNaoTratadaViraPaginaDeErroEVaiParaOLog(): void
    {
        $saida = $this->quebrar('excecao');

        $this->assertStringContainsString('Algo deu errado', $saida);
        $this->assertStringContainsString('[status=500]', $saida);
        $log = $this->log();
        $this->assertStringContainsString('RuntimeException', $log);
        $this->assertStringContainsString('crash.php:', $log);
        $this->assertStringContainsString('POST /clients/store', $log);
        $this->assertStringContainsString('"user_id":42', $log);
    }

    public function testMensagemEQueryStringNaoVaoParaATelaNemParaOLog(): void
    {
        $tudo = $this->quebrar('excecao') . $this->log();

        $this->assertStringContainsString('RuntimeException', $tudo);
        $this->assertStringNotContainsString('segredo-da-excecao', $tudo);
        $this->assertStringNotContainsString('segredo-da-url', $tudo);
    }

    public function testPedidoDaApiRecebeOErroEmJson(): void
    {
        $saida = $this->quebrar('ajax');

        $json = json_decode((string) strtok($saida, "\n"), true);
        $this->assertFalse($json['success']);
        $this->assertNotEmpty($json['error']);
        $this->assertStringContainsString('[status=500]', $saida);
    }

    public function testErroNoMeioDaTelaDescartaOQueJaTinhaSidoMontado(): void
    {
        $saida = $this->quebrar('no-meio-da-tela');

        $this->assertStringNotContainsString('pedaco da tela', $saida);
        $this->assertStringContainsString('Algo deu errado', $saida);
    }

    public function testErroFatalTambemMostraAPaginaEVaiParaOLog(): void
    {
        $saida = $this->quebrar('fatal');

        $this->assertStringContainsString('Algo deu errado', $saida);
        $this->assertStringContainsString('[status=500]', $saida);
        $this->assertStringContainsString('Allowed memory size', $this->log());
    }
}
