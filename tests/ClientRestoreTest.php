<?php

declare(strict_types=1);

use App\Controllers\ClientController;
use App\Models\Client;
use App\Models\Task;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class ClientRestoreTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        if (!defined('CSP_NONCE')) {
            define('CSP_NONCE', 'nonce-de-teste');
        }
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Outra', 'outra')");
        $this->pdo->exec("INSERT INTO pipeline_stages (id, name, position, tenant_id) VALUES (90, 'De outra', 1, 2)");
        $this->pdo->exec("INSERT INTO users (id, name, email, password_hash, role, tenant_id) VALUES (50, 'Pessoa', 'pessoa@exemplo.teste', 'x', 'admin', 1)");
        $this->pdo->exec("INSERT INTO clients (id, name, email, phone, pipeline_stage_id, tenant_id, is_active) VALUES
            (10, 'Ana Ativa', 'ativa@exemplo.teste', '41999990000', 1, 1, 1),
            (11, 'Rui Repetido', 'repetido@exemplo.teste', '41999990000', 2, 1, 0),
            (12, 'Bia Sozinha', NULL, '41988887777', 1, 1, 0),
            (13, 'Caio Sem Fone', NULL, NULL, 1, 1, 0),
            (20, 'Zeca Alheio', NULL, '41988887777', 90, 2, 0)");
        $this->pdo->exec("INSERT INTO tasks (id, client_id, assigned_to, created_by, tenant_id, title, due_date, status, google_event_id, google_sync_pending) VALUES
            (1, 12, 50, 50, 1, 'Aberta', NOW(), 'pending', 'ev1', 0),
            (2, 12, 50, 50, 1, 'Feita', NOW(), 'done', 'ev2', 0),
            (3, 10, 50, 50, 1, 'De outro', NOW(), 'pending', 'ev3', 0)");
        $this->entrarComo('admin');
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            SchemaTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        $_POST = [];
        $_SESSION = [];
    }

    private function entrarComo(string $papel): void
    {
        $_SESSION['tenant_id'] = 1;
        $_SESSION['user']      = ['id' => 50, 'role' => $papel];
    }

    /** o redirect de verdade da exit; aqui a excecao interrompe do mesmo jeito e leva o destino */
    private function chamar(string $acao, array $params = [], ?Task $tarefas = null): string
    {
        $controller = new class(tasks: $tarefas ?? new Task()) extends ClientController {
            protected function redirect(string $path): void
            {
                throw new \RuntimeException('redirect:' . $path);
            }

            protected function render(string $view, array $data = [], string $layout = 'main'): void
            {
                parent::render($view, $data, 'blank');
            }
        };
        ob_start();
        try {
            $controller->{$acao}($params);
        } catch (\RuntimeException $e) {
            if (!str_starts_with($e->getMessage(), 'redirect:')) {
                throw $e;
            }
            return $e->getMessage();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    private function ativo(int $id): bool
    {
        return (bool) $this->pdo->query("SELECT is_active FROM clients WHERE id = {$id}")->fetchColumn();
    }

    public function testListaTrazSoOsRemovidosDaOrganizacaoEQuemTemOMesmoTelefone(): void
    {
        $removidos = (new Client())->findRemoved();

        $this->assertSame(['Bia Sozinha', 'Caio Sem Fone', 'Rui Repetido'], array_column($removidos, 'name'));
        $this->assertSame([null, null, 'Ana Ativa'], array_column($removidos, 'same_phone_name'));
        $this->assertSame(3, (new Client())->countRemoved());
    }

    public function testTelaMostraOsRemovidosComOBotaoDeRestaurar(): void
    {
        $html = $this->chamar('removed');

        $this->assertStringContainsString('Rui Repetido', $html);
        $this->assertStringContainsString('/clients/11/restore', $html);
        $this->assertStringContainsString('Ana Ativa', $html);
        $this->assertStringNotContainsString('Zeca', $html);
        $this->assertStringNotContainsString('/clients/10/restore', $html);
    }

    /** @return array<string, array{string}> */
    public static function papeisQueRestauram(): array
    {
        return ['admin' => ['admin'], 'vendedor' => ['seller']];
    }

    #[DataProvider('papeisQueRestauram')]
    public function testRestaurarDevolveAFichaEReenviaOLinkAosEventosAbertos(string $papel): void
    {
        $this->entrarComo($papel);

        $this->assertSame('redirect:/clients/12', $this->chamar('restore', ['id' => 12]));

        $this->assertTrue($this->ativo(12));
        $this->assertSame('success', $_SESSION['flash']['type']);
        $marcas = $this->pdo->query('SELECT google_sync_pending AS p, google_changed_fields AS c FROM tasks ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
        $this->assertEquals([[1, Task::GOOGLE_DESCRIPTION], [0, 0], [0, 0]], $marcas);
    }

    public function testLeitorNaoVeAListaNemRestaura(): void
    {
        $this->entrarComo('viewer');

        $this->assertSame('redirect:/dashboard', $this->chamar('removed'));
        $this->assertSame('redirect:/dashboard', $this->chamar('restore', ['id' => 12]));
        $this->assertFalse($this->ativo(12));
    }

    public function testClienteDeOutraOrganizacaoNaoERestaurado(): void
    {
        $this->assertSame('redirect:/clients/removed', $this->chamar('restore', ['id' => 20]));

        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertFalse($this->ativo(20));
    }

    public function testRestaurarQuemJaVoltouNaoMarcaNadaDeNovo(): void
    {
        $this->assertSame('redirect:/clients/removed', $this->chamar('restore', ['id' => 10]));

        $this->assertSame(0, (int) $this->pdo->query('SELECT google_sync_pending FROM tasks WHERE id = 3')->fetchColumn());
    }

    public function testFalhaAoMarcarOReenvioNaoDeixaOClientePelaMetade(): void
    {
        $tarefas = new class extends Task {
            public function markClientDescriptionPending(int $clientId): int
            {
                throw new \PDOException('lock wait timeout simulado');
            }
        };

        try {
            $this->chamar('restore', ['id' => 12], $tarefas);
            $this->fail('a falha da marcacao devia subir');
        } catch (\PDOException) {
        }

        $this->assertFalse($this->ativo(12));
    }

    public function testLinkDaListaApareceSoQuandoHaRemovidoESoParaQuemRestaura(): void
    {
        $this->assertStringContainsString('Removidos (3)', $this->chamar('index'));

        $this->entrarComo('viewer');
        $this->assertStringNotContainsString('Removidos (', $this->chamar('index'));

        $this->entrarComo('admin');
        $this->pdo->exec('UPDATE clients SET is_active = 1');
        $this->assertStringNotContainsString('Removidos (', $this->chamar('index'));
    }

    public function testEmailDeClienteRemovidoDizOndeRestaurar(): void
    {
        $_POST = ['name' => 'Novo', 'pipeline_stage_id' => '1', 'email' => 'repetido@exemplo.teste'];

        $this->assertSame('redirect:/clients/create', $this->chamar('store'));

        $this->assertStringContainsString('Rui Repetido', $_SESSION['flash']['message']);
        $this->assertStringContainsString('Removidos', $_SESSION['flash']['message']);
    }
}
