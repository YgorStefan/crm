<?php

declare(strict_types=1);

use App\Controllers\TaskController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/GoogleTestDb.php';

final class TaskAccessTest extends TestCase
{
    private const DONA    = 1;
    private const COLEGA  = 2;
    private const CRIADOR = 3;

    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pdo = GoogleTestDb::setUp();
        $this->pdo->exec("INSERT INTO users (id, name, tenant_id) VALUES (1, 'Dona', 1), (2, 'Colega', 1), (3, 'Criador', 1)");
        $this->pdo->exec("INSERT INTO tasks (id, assigned_to, created_by, tenant_id, title, due_date, priority, status)
            VALUES (100, 1, 3, 1, 'Visita', '2030-01-10 10:00:00', 'medium', 'pending')");
        $_SESSION['tenant_id'] = 1;
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            GoogleTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        $_POST = [];
        unset($_SESSION['tenant_id'], $_SESSION['user'], $_SESSION['flash'], $_SERVER['HTTP_X_REQUESTED_WITH']);
    }

    /** o json de verdade da exit, e aqui ele so guarda a primeira resposta */
    private function controller(string $papel, int $usuario): TaskController
    {
        $_SESSION['user'] = ['id' => $usuario, 'role' => $papel];
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        return new class extends TaskController {
            public ?int $status = null;

            protected function json(mixed $data, int $status = 200): void
            {
                $this->status ??= $status;
            }
        };
    }

    /** @return array<string, array{string, int, int}> papel, usuario, status da leitura */
    public static function leitores(): array
    {
        return [
            'admin le qualquer uma'             => ['admin', self::COLEGA, 200],
            'vendedor le a propria'             => ['seller', self::DONA, 200],
            'vendedor le a que criou'           => ['seller', self::CRIADOR, 200],
            'vendedor nao le a de colega'       => ['seller', self::COLEGA, 403],
            'leitor le a propria'               => ['viewer', self::DONA, 200],
            'leitor nao le a de colega'         => ['viewer', self::COLEGA, 403],
            'papel desconhecido nao le a alheia' => ['', self::COLEGA, 403],
        ];
    }

    #[DataProvider('leitores')]
    public function testLeituraDaTarefa(string $papel, int $usuario, int $status): void
    {
        $controller = $this->controller($papel, $usuario);

        $controller->getTask(['id' => 100]);

        $this->assertSame($status, $controller->status);
    }

    /** @return array<string, array{string, int, int}> papel, usuario, status da edicao */
    public static function editores(): array
    {
        return [
            'admin edita qualquer uma'           => ['admin', self::COLEGA, 200],
            'vendedor edita a propria'           => ['seller', self::DONA, 200],
            'vendedor nao edita a de colega'     => ['seller', self::COLEGA, 403],
            'leitor nao edita nem a propria'     => ['viewer', self::DONA, 403],
            'papel desconhecido nao edita nada'  => ['', self::DONA, 403],
        ];
    }

    #[DataProvider('editores')]
    public function testEdicaoDaTarefa(string $papel, int $usuario, int $status): void
    {
        $controller = $this->controller($papel, $usuario);
        $_POST = ['priority' => 'high'];

        $controller->update(['id' => 100]);

        $this->assertSame($status, $controller->status);
        $prioridade = $this->pdo->query('SELECT priority FROM tasks WHERE id = 100')->fetchColumn();
        $this->assertSame($status === 200 ? 'high' : 'medium', $prioridade);
    }
}
