<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Models\User;
use PHPUnit\Framework\TestCase;

final class LoginTimingTest extends TestCase
{
    protected function setUp(): void
    {
        // a view imprime o nonce que o CspMiddleware define na requisicao.
        if (!defined('CSP_NONCE')) {
            define('CSP_NONCE', 'nonce-de-teste');
        }
    }

    protected function tearDown(): void
    {
        $_POST = [];
    }

    /** tempo do login recusado, em ms; o menor de tres, que e o menos afetado pela maquina */
    private function tempoDoLogin(array|false $usuario): float
    {
        $model = new class($usuario) extends User {
            public function __construct(private array|false $usuario)
            {
            }

            public function findByEmail(string $email): array|bool
            {
                return $this->usuario;
            }
        };
        $_POST = ['email' => 'pessoa@exemplo.teste', 'password' => 'senha-errada'];
        $tempos = [];
        for ($i = 0; $i < 3; $i++) {
            ob_start();
            $inicio = hrtime(true);
            (new AuthController($model))->login();
            $tempos[] = (hrtime(true) - $inicio) / 1e6;
            $this->assertStringContainsString('E-mail ou senha incorretos.', (string) ob_get_clean());
        }
        return min($tempos);
    }

    public function testEmailSemContaDemoraOMesmoQueSenhaErrada(): void
    {
        $comConta = $this->tempoDoLogin(['password_hash' => password_hash('Senha@1234', PASSWORD_BCRYPT, ['cost' => 12])]);
        $semConta = $this->tempoDoLogin(false);

        $this->assertGreaterThan($comConta / 2, $semConta);
    }
}
