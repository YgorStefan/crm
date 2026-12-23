<?php

declare(strict_types=1);

use App\Controllers\ProfileController;
use App\Controllers\UserController;
use App\Models\User;
use Core\Middleware\AuthMiddleware;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class SessionRevalidationTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        $hash = password_hash('Senha@1234', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->pdo->prepare("INSERT INTO users (id, name, email, password_hash, role, tenant_id) VALUES
            (10, 'Ana', 'ana@exemplo.teste', :h1, 'admin', 1), (11, 'Rui', 'rui@exemplo.teste', :h2, 'seller', 1)")
            ->execute([':h1' => $hash, ':h2' => $hash]);
        $_SERVER['REQUEST_URI'] = '/clients';
        $this->entrarComo(11);
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            SchemaTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        $_POST = [];
        unset($_SERVER['REQUEST_URI']);
        $_SESSION = [];
    }

    private function entrarComo(int $id): void
    {
        $linha = $this->pdo->query("SELECT * FROM users WHERE id = {$id}")->fetch();
        $_SESSION = ['user' => User::sessionData($linha), 'tenant_id' => (int) $linha['tenant_id'], 'last_activity' => time()];
    }

    /** destino do redirect do middleware, ou null quando o pedido passa */
    private function pedir(): ?string
    {
        $middleware = new class extends AuthMiddleware {
            public ?string $destino = null;

            protected function redirect(string $url): void
            {
                $this->destino ??= $url;
            }

            protected function destroySession(): void
            {
                $_SESSION = [];
            }
        };
        $middleware->handle();
        return $middleware->destino;
    }

    public function testSessaoDeUsuarioAtivoPassa(): void
    {
        $this->assertNull($this->pedir());
        $this->assertSame(11, $_SESSION['user']['id']);
    }

    public function testUsuarioDesativadoPerdeASessao(): void
    {
        $this->pdo->exec('UPDATE users SET is_active = 0 WHERE id = 11');

        $this->assertSame(APP_URL . '/login?ended=1', $this->pedir());
        $this->assertSame([], $_SESSION);
    }

    public function testUsuarioApagadoPerdeASessao(): void
    {
        $this->pdo->exec('DELETE FROM users WHERE id = 11');

        $this->assertSame(APP_URL . '/login?ended=1', $this->pedir());
    }

    public function testPapelNovoValeNoPedidoSeguinteSemNovoLogin(): void
    {
        $this->pdo->exec("UPDATE users SET role = 'viewer' WHERE id = 11");

        $this->assertNull($this->pedir());
        $this->assertSame('viewer', $_SESSION['user']['role']);
    }

    public function testSenhaTrocadaPorOutraPessoaDerrubaASessao(): void
    {
        $this->pdo->prepare('UPDATE users SET password_hash = :h WHERE id = 11')
            ->execute([':h' => password_hash('Outra@1234', PASSWORD_BCRYPT, ['cost' => 4])]);

        $this->assertSame(APP_URL . '/login?ended=1', $this->pedir());
    }

    public function testSessaoAntigaSemAMarcaDaSenhaPedeNovoLogin(): void
    {
        unset($_SESSION['user']['auth_mark']);

        $this->assertSame(APP_URL . '/login?ended=1', $this->pedir());
    }

    public function testAMarcaGuardadaNaSessaoNaoEOHashDaSenha(): void
    {
        $hash = $this->pdo->query('SELECT password_hash FROM users WHERE id = 11')->fetchColumn();

        $this->assertStringNotContainsString($hash, serialize($_SESSION));
    }

    public function testQuemTrocaAPropriaSenhaContinuaLogado(): void
    {
        $_POST = ['current_password' => 'Senha@1234', 'new_password' => 'Nova@12345', 'confirm_password' => 'Nova@12345'];
        $controller = new class extends ProfileController {
            protected function redirect(string $path): void
            {
            }

            protected function renewSessionId(): void
            {
            }
        };

        $controller->changePassword();

        $this->assertSame('success', $_SESSION['flash']['type']);
        $this->assertNull($this->pedir());
    }

    public function testAdminQueTrocaAPropriaSenhaPelaTelaDeUsuariosContinuaLogado(): void
    {
        $this->entrarComo(10);
        $_POST = ['name' => 'Ana', 'email' => 'ana@exemplo.teste', 'role' => 'admin', 'is_active' => '1', 'password' => 'Nova@12345'];
        $controller = new class extends UserController {
            protected function redirect(string $path): void
            {
            }
        };

        $controller->update(['id' => 10]);

        $this->assertSame('success', $_SESSION['flash']['type']);
        $this->assertNull($this->pedir());
    }
}
