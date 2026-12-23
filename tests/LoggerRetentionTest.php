<?php

declare(strict_types=1);

use Core\Logger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestLogDir.php';

final class LoggerRetentionTest extends TestCase
{
    private string $pasta;

    protected function setUp(): void
    {
        $this->pasta = TestLogDir::path('retencao');
        mkdir($this->pasta);
    }

    protected function tearDown(): void
    {
        // a limpeza da pasta nao enxerga arquivo que comeca com ponto.
        unlink($this->pasta . DIRECTORY_SEPARATOR . '.htaccess');
        TestLogDir::remove($this->pasta);
    }

    private function arquivo(string $nome): string
    {
        $caminho = $this->pasta . DIRECTORY_SEPARATOR . $nome;
        file_put_contents($caminho, 'linha');
        return $caminho;
    }

    private static function doDia(int $diasAtras): string
    {
        return 'logger-' . date('Y-m-d', strtotime("-{$diasAtras} days")) . '.log';
    }

    public function testPrimeiraLinhaDoDiaApagaOLogComMaisDeNoventaDias(): void
    {
        $velho    = $this->arquivo(self::doDia(91));
        $noPrazo  = $this->arquivo(self::doDia(90));
        $htaccess = $this->arquivo('.htaccess');
        $outro    = $this->arquivo('logger-antigo.log');

        (new Logger($this->pasta))->error('teste');

        $this->assertFileDoesNotExist($velho);
        $this->assertFileExists($noPrazo);
        $this->assertFileExists($htaccess);
        $this->assertFileExists($outro);
        $this->assertStringContainsString('teste', (string) file_get_contents($this->pasta . DIRECTORY_SEPARATOR . self::doDia(0)));
    }
}
