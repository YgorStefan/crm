<?php

declare(strict_types=1);

use App\Controllers\ClientController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class ClientNotesCardTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        if (!defined('CSP_NONCE')) {
            define('CSP_NONCE', 'nonce-de-teste');
        }
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec("INSERT INTO clients (id, name, notes, pipeline_stage_id, tenant_id) VALUES
            (10, 'Sem Nota', NULL, 1, 1), (11, 'Com Nota', 'Liga <cedo>', 1, 1)");
        $_SESSION['tenant_id'] = 1;
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            SchemaTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        $_SESSION = [];
    }

    /** @return array<string, array{string, int, bool, bool}> papel, cliente, cartao aparece, botao de adicionar existe */
    public static function casos(): array
    {
        return [
            'admin sem nota'    => ['admin', 10, true, true],
            'vendedor sem nota' => ['seller', 10, true, true],
            'leitor sem nota'   => ['viewer', 10, false, false],
            'leitor com nota'   => ['viewer', 11, true, false],
        ];
    }

    #[DataProvider('casos')]
    public function testCartaoDeNota(string $papel, int $cliente, bool $cartao, bool $adicionar): void
    {
        $_SESSION['user'] = ['id' => 1, 'role' => $papel];
        $controller = new class extends ClientController {
            protected function render(string $view, array $data = [], string $layout = 'main'): void
            {
                parent::render($view, $data, 'blank');
            }
        };
        ob_start();
        $controller->show(['id' => $cliente]);
        $html = (string) ob_get_clean();

        $this->assertSame($cartao, str_contains($html, 'id="notes-card"'));
        $this->assertSame($adicionar, str_contains($html, 'Adicionar nota'));
        $this->assertSame($cliente === 11, str_contains($html, 'Liga &lt;cedo&gt;'));
    }
}
