<?php

declare(strict_types=1);

use Core\ErrorHandler;
use Core\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestLogDir.php';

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

    /** @return array<string, array{int, string}> */
    public static function errosSemValorDigitado(): array
    {
        return [
            'coluna que falta' => [1054, "Unknown column 'tenant_id' in 'INSERT INTO'"],
            'tabela que falta' => [1146, "Table 'crm.google_accounts' doesn't exist"],
            'banco fora do ar' => [2002, 'Connection refused'],
        ];
    }

    #[DataProvider('errosSemValorDigitado')]
    public function testErroDeEstruturaOuDeConexaoLevaAMensagem(int $codigo, string $mensagem): void
    {
        // e o que diz qual migration faltou rodar, e so traz nome de coluna, de tabela ou de servidor.
        $erro = new \PDOException('SQLSTATE: ' . $mensagem);
        $erro->errorInfo = ['HY000', $codigo, $mensagem];

        $this->assertSame('SQLSTATE: ' . $mensagem, ErrorHandler::describe($erro)['message'] ?? null);
    }

    public function testErroInteiroEntregueAoLoggerSaiSemAMensagem(): void
    {
        $erro = new \PDOException("Duplicate entry 'joana@exemplo.com' for key 'uq_email'", 23000);
        $erro->errorInfo = ['23000', 1062, "Duplicate entry 'joana@exemplo.com' for key 'uq_email'"];
        $pasta = TestLogDir::path('dado');

        try {
            (new Logger($pasta))->error('falha', ['client_id' => 7, 'exception' => $erro, 'dados' => ['erro' => $erro]]);
            $log = implode('', array_map('file_get_contents', glob($pasta . '/*.log') ?: []));
        } finally {
            TestLogDir::remove($pasta);
        }

        $this->assertStringContainsString('"client_id":7,"exception":{"exception":"PDOException","code":23000,', $log);
        $this->assertStringContainsString('"dados":{"erro":{"exception":"PDOException"', $log);
        $this->assertStringNotContainsString('joana', $log);
    }

    /** @return array<string, array{string, bool}> linha de codigo e se ela leva a mensagem do erro */
    public static function linhasDeCodigo(): array
    {
        return [
            'getMessage'             => ["\$log->error('x', ['m' => \$e->getMessage()]);", true],
            'texto do erro'          => ["\$log->error('x', ['m' => (string) \$e]);", true],
            'erro dentro do texto'   => ['$log->error("falhou: {$e}");', true],
            'sem as chaves'          => ['$log->error("falhou: $e");', true],
            'juntado ao texto'       => ["\$log->error('falhou: ' . \$e);", true],
            'strval'                 => ["['m' => strval(\$e)]", true],
            'codigo juntado'         => ["'codigo ' . \$e->getCode()", false],
            'errorInfo inteiro'      => ["['sql' => \$e->errorInfo]", true],
            'errorInfo do statement' => ['$stmt->errorInfo()[2]', true],
            'codigo do driver'       => ['(int) ($e->errorInfo[1] ?? 0)', false],
            'codigo dentro do texto' => ['"codigo {$e->getCode()}"', false],
            'describe'               => ['ErrorHandler::describe($e)', false],
        ];
    }

    #[DataProvider('linhasDeCodigo')]
    public function testAGuardaReconheceAsFormasDeLevarAMensagem(string $linha, bool $leva): void
    {
        $this->assertSame($leva, self::levaAMensagem($linha));
    }

    private static function levaAMensagem(string $linha): bool
    {
        return preg_match(
            '/->(getMessage|getTrace|getTraceAsString|__toString)\(|errorInfo(?!\[1\])|(\(string\)|\.|strval\()\s*\$e\b(?!->)|"[^"]*\$e\b(?!->)[^"]*"/',
            $linha
        ) === 1;
    }

    public function testNenhumArquivoUsaAMensagemDoErroForaDosTresConhecidos(): void
    {
        $achados = [];
        foreach ([APP_PATH, CORE_PATH] as $pasta) {
            $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pasta, \FilesystemIterator::SKIP_DOTS));
            foreach ($arquivos as $arquivo) {
                if ($arquivo->getExtension() !== 'php') {
                    continue;
                }
                foreach (file($arquivo->getPathname()) as $linha) {
                    if (self::levaAMensagem($linha)) {
                        $achados[] = str_replace('\\', '/', substr($arquivo->getPathname(), strlen(ROOT_PATH) + 1)) . ' ' . trim($linha);
                    }
                }
            }
        }
        sort($achados);

        $this->assertSame([
            'app/Controllers/ProspectingController.php $msg = $e->getMessage();',
            "core/Database.php die('Erro de conexão com o banco de dados: ' . \$e->getMessage());",
            "core/ErrorHandler.php \$context['message'] = \$e->getMessage();",
        ], $achados, 'use ErrorHandler::describe() para registrar o erro sem a mensagem');
    }
}
