<?php

declare(strict_types=1);

use Core\ErrorHandler;
use PHPUnit\Framework\TestCase;

// a mensagem de erro do banco repete o valor que a pessoa digitou, e o log fica 90 dias guardado.
final class LogWithoutCustomerDataTest extends TestCase
{
    public function testErroDoBancoVaiParaOLogSemOValorDoCliente(): void
    {
        $erro = new \PDOException("SQLSTATE[23000]: Duplicate entry 'joana@exemplo.com' for key 'uq_email'", 23000);
        $erro->errorInfo = ['23000', 1062, "Duplicate entry 'joana@exemplo.com' for key 'uq_email'"];
        $linha = __LINE__ - 2;

        $this->assertSame([
            'exception'   => 'PDOException',
            'code'        => 23000,
            'at'          => 'tests/LogWithoutCustomerDataTest.php:' . $linha,
            'driver_code' => 1062,
        ], ErrorHandler::describe($erro));
    }

    public function testErroQueNaoEDoBancoSaiSemCodigoDoDriver(): void
    {
        $registro = ErrorHandler::describe(new \RuntimeException('joana@exemplo.com', 503));

        $this->assertSame([
            'exception' => 'RuntimeException',
            'code'      => 503,
            'at'        => 'tests/LogWithoutCustomerDataTest.php:' . (__LINE__ - 5),
        ], $registro);
    }

    public function testNenhumArquivoUsaAMensagemDoErroForaDosDoisQueNaoGravam(): void
    {
        $achados = [];
        foreach ([APP_PATH, CORE_PATH] as $pasta) {
            $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pasta, \FilesystemIterator::SKIP_DOTS));
            foreach ($arquivos as $arquivo) {
                if ($arquivo->getExtension() !== 'php') {
                    continue;
                }
                foreach (file($arquivo->getPathname()) as $linha) {
                    if (preg_match('/->(getMessage|getTrace|getTraceAsString|__toString)\(|errorInfo\[2\]/', $linha)) {
                        $achados[] = str_replace('\\', '/', substr($arquivo->getPathname(), strlen(ROOT_PATH) + 1)) . ' ' . trim($linha);
                    }
                }
            }
        }
        sort($achados);

        $this->assertSame([
            'app/Controllers/ProspectingController.php $msg = $e->getMessage();',
            "core/Database.php die('Erro de conexão com o banco de dados: ' . \$e->getMessage());",
        ], $achados, 'use ErrorHandler::describe() para registrar o erro sem a mensagem');
    }
}
