<?php

declare(strict_types=1);

use App\Controllers\PipelineController;
use App\Models\PipelineStage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/GoogleTestDb.php';

final class PipelineStageTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pdo = GoogleTestDb::setUp();
        $this->pdo->exec('DROP TABLE IF EXISTS pipeline_stages');
        $this->pdo->exec('CREATE TABLE pipeline_stages (
            id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT, name VARCHAR(80) NOT NULL, color VARCHAR(7) NOT NULL,
            position TINYINT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL,
            is_won_stage TINYINT(1) NOT NULL DEFAULT 0
        ) ENGINE=InnoDB');
        // a restricao entra porque e ela que recusa o delete da etapa com cliente arquivado.
        $this->pdo->exec('ALTER TABLE clients
            ADD pipeline_stage_id INT UNSIGNED NULL,
            ADD CONSTRAINT fk_client_stage FOREIGN KEY (pipeline_stage_id) REFERENCES pipeline_stages(id)
                ON UPDATE CASCADE ON DELETE RESTRICT');
        // a posicao 2 falta porque a etapa que estava nela foi apagada.
        $this->pdo->exec("INSERT INTO pipeline_stages (id, name, color, position, tenant_id) VALUES
            (1, 'Prospeccao', '#111111', 1, 1), (3, 'Proposta', '#333333', 3, 1), (4, 'Ganho', '#444444', 4, 1),
            (9, 'De outra organizacao', '#999999', 2, 2)");

        $_SESSION['tenant_id'] = 1;
        $_SESSION['user']      = ['id' => 1, 'role' => 'admin'];
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            GoogleTestDb::tearDown($this->pdo);
            $this->pdo->exec('DROP TABLE IF EXISTS pipeline_stages');
            $this->pdo = null;
        }
        $_POST = [];
        unset($_SESSION['tenant_id'], $_SESSION['user'], $_SESSION['flash']);
    }

    /** o json e o redirect de verdade dao exit, e aqui eles so guardam a resposta */
    private function controller(): PipelineController
    {
        return new class extends PipelineController {
            public mixed $resposta = null;
            public int $status = 0;

            protected function json(mixed $data, int $status = 200): void
            {
                $this->resposta = $data;
                $this->status   = $status;
            }

            protected function redirect(string $path): void
            {
                $this->resposta = $path;
            }
        };
    }

    /** @return list<int> */
    private function ordem(): array
    {
        return array_map(
            'intval',
            $this->pdo->query('SELECT id FROM pipeline_stages WHERE tenant_id = 1 ORDER BY position')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    public function testEtapaSobeMesmoComBuracoNaNumeracao(): void
    {
        $this->assertTrue((new PipelineStage())->movePosition(3, 'up'));

        $this->assertSame([3, 1, 4], $this->ordem());
    }

    public function testEtapaDesceMesmoComBuracoNaNumeracao(): void
    {
        $this->assertTrue((new PipelineStage())->movePosition(1, 'down'));

        $this->assertSame([3, 1, 4], $this->ordem());
    }

    public function testPrimeiraEtapaNaoSobeNemTrocaComADeOutraOrganizacao(): void
    {
        $this->assertFalse((new PipelineStage())->movePosition(1, 'up'));
        $this->assertFalse((new PipelineStage())->movePosition(4, 'down'));

        $this->assertSame([1, 3, 4], $this->ordem());
        $this->assertSame(2, (int) $this->pdo->query('SELECT position FROM pipeline_stages WHERE id = 9')->fetchColumn());
    }

    public function testSalvarEtapaSemMudarNadaRespondeSucesso(): void
    {
        $_POST = ['name' => 'Proposta', 'color' => '#333333'];
        $controller = $this->controller();

        $controller->updateStage(['id' => 3]);

        $this->assertTrue($controller->resposta['success']);
    }

    public function testSalvarEtapaDeOutraOrganizacaoRespondeQueNaoAchou(): void
    {
        $_POST = ['name' => 'Tomada', 'color' => '#333333'];
        $controller = $this->controller();

        $controller->updateStage(['id' => 9]);

        $this->assertFalse($controller->resposta['success']);
        $this->assertSame(404, $controller->status);
        $this->assertSame('De outra organizacao', $this->pdo->query('SELECT name FROM pipeline_stages WHERE id = 9')->fetchColumn());
    }

    public function testEtapaSoComClienteRemovidoAvisaEmVezDeQuebrar(): void
    {
        $this->pdo->exec("INSERT INTO clients (id, name, tenant_id, is_active, pipeline_stage_id) VALUES (10, 'Removido', 1, 0, 3)");
        $controller = $this->controller();

        $controller->destroyStage(['id' => 3]);

        $this->assertSame('/pipeline/stages', $controller->resposta);
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringContainsString('removidos', $_SESSION['flash']['message']);
        $this->assertSame([1, 3, 4], $this->ordem());
    }

    public function testMoverClienteParaAEtapaEmQueEleJaEstaRespondeSucesso(): void
    {
        $this->pdo->exec("INSERT INTO clients (id, name, tenant_id, is_active, pipeline_stage_id) VALUES (10, 'Ativo', 1, 1, 3)");

        $this->assertTrue((new App\Models\Client())->updateStage(10, 3));
    }

    public function testMoverClienteDeOutraOrganizacaoRespondeFalha(): void
    {
        $this->pdo->exec("INSERT INTO clients (id, name, tenant_id, is_active, pipeline_stage_id) VALUES (20, 'Alheio', 2, 1, 9)");

        $this->assertFalse((new App\Models\Client())->updateStage(20, 3));
        $this->assertSame(9, (int) $this->pdo->query('SELECT pipeline_stage_id FROM clients WHERE id = 20')->fetchColumn());
    }

    public function testEtapaVaziaSaiDoFunil(): void
    {
        $this->controller()->destroyStage(['id' => 3]);

        $this->assertSame('success', $_SESSION['flash']['type']);
        $this->assertSame([1, 4], $this->ordem());
    }
}
