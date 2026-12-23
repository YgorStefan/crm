<?php

declare(strict_types=1);

use App\Controllers\UserController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class UserAdminRulesTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec("INSERT INTO users (id, name, email, password_hash, role, tenant_id, is_active) VALUES
            (10, 'Ana', 'ana@exemplo.teste', 'x', 'admin', 1, 1), (11, 'Rui', 'rui@exemplo.teste', 'x', 'seller', 1, 1),
            (12, 'Eva', 'eva@exemplo.teste', 'x', 'seller', 1, 0)");
        $_SESSION['tenant_id'] = 1;
        $_SESSION['user']      = ['id' => 10, 'role' => 'admin', 'name' => 'Ana', 'email' => 'ana@exemplo.teste'];
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            SchemaTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        $_POST = [];
        unset($_SESSION['tenant_id'], $_SESSION['user'], $_SESSION['flash']);
    }

    /** o redirect de verdade da exit, e aqui ele so guarda o destino */
    private function controller(): UserController
    {
        return new class extends UserController {
            public ?string $destino = null;

            protected function redirect(string $path): void
            {
                $this->destino = $path;
            }
        };
    }

    /** @return array<string, mixed> */
    private function usuario(int $id): array
    {
        return $this->pdo->query("SELECT name, email, role, is_active FROM users WHERE id = {$id}")->fetch();
    }

    /** @return array<string, array{string}> */
    public static function emailsOcupados(): array
    {
        return ['de usuario ativo' => ['rui@exemplo.teste'], 'de usuario desativado' => ['eva@exemplo.teste']];
    }

    #[DataProvider('emailsOcupados')]
    public function testCadastroComEmailOcupadoAvisaEmVezDeQuebrar(string $email): void
    {
        $_POST = ['name' => 'Novo', 'email' => $email, 'password' => 'Senha@1234', 'role' => 'seller'];
        $controller = $this->controller();

        $controller->store();

        $this->assertSame('/admin/users/create', $controller->destino);
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringContainsString('já está em uso', $_SESSION['flash']['message']);
    }

    #[DataProvider('emailsOcupados')]
    public function testEdicaoComEmailOcupadoAvisaEmVezDeQuebrar(string $email): void
    {
        $_POST = ['name' => 'Ana', 'email' => $email, 'role' => 'admin', 'is_active' => '1'];
        $controller = $this->controller();

        $controller->update(['id' => 10]);

        $this->assertSame('/admin/users/10/edit', $controller->destino);
        $this->assertStringContainsString('já está em uso', $_SESSION['flash']['message']);
        $this->assertSame('ana@exemplo.teste', $this->usuario(10)['email']);
    }

    public function testEdicaoSemNomeERecusada(): void
    {
        $_POST = ['name' => ' ', 'email' => 'rui@exemplo.teste', 'role' => 'seller', 'is_active' => '1'];
        $controller = $this->controller();

        $controller->update(['id' => 11]);

        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertSame('Rui', $this->usuario(11)['name']);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function edicoesQueTiramOProprioAcesso(): array
    {
        return [
            'desativar'          => [['role' => 'admin']],
            'virar vendedor'     => [['role' => 'seller', 'is_active' => '1']],
        ];
    }

    /** @param array<string, string> $campos */
    #[DataProvider('edicoesQueTiramOProprioAcesso')]
    public function testAdminNaoTiraOProprioAcessoPelaEdicao(array $campos): void
    {
        $_POST = $campos + ['name' => 'Ana', 'email' => 'ana@exemplo.teste'];
        $controller = $this->controller();

        $controller->update(['id' => 10]);

        $this->assertSame('/admin/users/10/edit', $controller->destino);
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertSame(['admin', 1], [$this->usuario(10)['role'], (int) $this->usuario(10)['is_active']]);
    }

    public function testAdminEditaOsPropriosDadosEOsDeOutraPessoa(): void
    {
        $_POST = ['name' => 'Ana Maria', 'email' => 'ana@exemplo.teste', 'role' => 'admin', 'is_active' => '1'];
        $this->controller()->update(['id' => 10]);
        $_POST = ['name' => 'Rui', 'email' => 'rui@exemplo.teste', 'role' => 'viewer'];
        $this->controller()->update(['id' => 11]);

        $this->assertSame('Ana Maria', $this->usuario(10)['name']);
        $this->assertSame(['viewer', 0], [$this->usuario(11)['role'], (int) $this->usuario(11)['is_active']]);
    }
}
