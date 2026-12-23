<?php

declare(strict_types=1);

use App\Controllers\ClientController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class ClientValidationTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Outra', 'outra')");
        $this->pdo->exec("INSERT INTO pipeline_stages (id, name, position, tenant_id) VALUES (90, 'De outra', 1, 2)");
        $this->pdo->exec("INSERT INTO clients (id, name, email, pipeline_stage_id, tenant_id, is_active) VALUES
            (10, 'Ana Ativa', 'ativa@exemplo.teste', 1, 1, 1),
            (11, 'Rui Removido', 'removido@exemplo.teste', 1, 1, 0),
            (20, 'Zeca Sigiloso', 'alheio@exemplo.teste', 90, 2, 1)");

        $_SESSION['tenant_id'] = 1;
        $_SESSION['user']      = ['id' => 1, 'role' => 'admin'];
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
    private function controller(): ClientController
    {
        return new class extends ClientController {
            public ?string $destino = null;

            protected function redirect(string $path): void
            {
                $this->destino = $path;
            }
        };
    }

    /** @param array<string, string> $campos */
    private function cadastrar(array $campos): string
    {
        $_POST = $campos + ['name' => 'Cliente Novo', 'pipeline_stage_id' => '1'];
        $controller = $this->controller();
        $controller->store();
        return (string) $controller->destino;
    }

    private function totalDeClientes(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn();
    }

    public function testEmailDeClienteRemovidoAvisaDeQuemEEmVezDeQuebrar(): void
    {
        $destino = $this->cadastrar(['email' => 'removido@exemplo.teste']);

        $this->assertSame('/clients/create', $destino);
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringContainsString('removido', $_SESSION['flash']['message']);
        $this->assertStringContainsString('Rui Removido', $_SESSION['flash']['message']);
        $this->assertSame(3, $this->totalDeClientes());
    }

    public function testEmailDeOutraOrganizacaoNaoMostraONomeDoCliente(): void
    {
        $destino = $this->cadastrar(['email' => 'alheio@exemplo.teste']);

        $this->assertSame('/clients/create', $destino);
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringNotContainsString('Zeca', $_SESSION['flash']['message']);
        $this->assertSame(3, $this->totalDeClientes());
    }

    public function testEmailRepetidoNaEdicaoTambemEConferido(): void
    {
        $_POST = ['name' => 'Ana Ativa', 'pipeline_stage_id' => '1', 'email' => 'removido@exemplo.teste'];
        $controller = $this->controller();

        $controller->update(['id' => 10]);

        $this->assertSame('/clients/10/edit', $controller->destino);
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertSame('ativa@exemplo.teste', $this->pdo->query('SELECT email FROM clients WHERE id = 10')->fetchColumn());
    }

    public function testClienteMantemOProprioEmailNaEdicao(): void
    {
        $_POST = ['name' => 'Ana Nova', 'pipeline_stage_id' => '1', 'email' => 'ativa@exemplo.teste'];
        $controller = $this->controller();

        $controller->update(['id' => 10]);

        $this->assertSame('/clients/10', $controller->destino);
        $this->assertSame('Ana Nova', $this->pdo->query('SELECT name FROM clients WHERE id = 10')->fetchColumn());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function camposInvalidos(): array
    {
        return [
            'nascimento que nao existe' => [['birth_date' => '2000-02-31'], 'nascimento'],
            'nascimento fora do formato' => [['birth_date' => '31/12/2000'], 'nascimento'],
            'telefone maior que a coluna' => [['phone' => '4199999000041988880000'], 'Telefone'],
            'nome maior que a coluna' => [['name' => str_repeat('a', 151)], 'Nome'],
        ];
    }

    /** @param array<string, string> $campos */
    #[DataProvider('camposInvalidos')]
    public function testCampoQueOBancoRecusariaVoltaComAviso(array $campos, string $trecho): void
    {
        $destino = $this->cadastrar($campos);

        $this->assertSame('/clients/create', $destino);
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringContainsString($trecho, $_SESSION['flash']['message']);
        $this->assertSame(3, $this->totalDeClientes());
    }

    public function testNomeAcentuadoNoTamanhoDaColunaPassa(): void
    {
        $nome = str_repeat('ã', 150);

        $destino = $this->cadastrar(['name' => $nome, 'birth_date' => '2000-02-29', 'phone' => '4133334444']);

        $this->assertMatchesRegularExpression('#^/clients/\d+$#', $destino);
        $this->assertSame($nome, $this->pdo->query('SELECT name FROM clients ORDER BY id DESC LIMIT 1')->fetchColumn());
    }
}
