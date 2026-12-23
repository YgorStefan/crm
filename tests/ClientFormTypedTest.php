<?php

declare(strict_types=1);

use App\Controllers\ClientController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class ClientFormTypedTest extends TestCase
{
    private const DIGITADO = [
        'name'              => 'Cliente "Novo" & Filhos',
        'email'             => 'repetido@exemplo.teste',
        'phone'             => '41999990000',
        'company'           => 'Loja <b>',
        'cnpj_cpf'          => '11122233396',
        'birth_date'        => '2000-02-29',
        'zip_code'          => '80010000',
        'address'           => 'Rua Um',
        'address_number'    => '10',
        'neighborhood'      => 'Centro',
        'address_complement' => 'Sala 2',
        'city'              => 'Curitiba',
        'state'             => 'PR',
        'pipeline_stage_id' => '5',
        'closed_at'         => '2026-12-01',
        'assigned_to'       => '',
        'deal_value'        => '1234.56',
        'source'            => 'Indicação',
        'referido_por'      => 'Rui',
        'notes'             => "linha 1\nlinha 2",
    ];

    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        if (!defined('CSP_NONCE')) {
            define('CSP_NONCE', 'nonce-de-teste');
        }
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec("INSERT INTO users (id, name, email, password_hash, role, tenant_id) VALUES (50, 'Pessoa Logada', 'logada@exemplo.teste', 'x', 'admin', 1)");
        $this->pdo->exec("INSERT INTO clients (id, name, email, phone, birth_date, deal_value, pipeline_stage_id, tenant_id) VALUES
            (10, 'Ana', 'ana@exemplo.teste', '41988887777', '1990-05-20', 500, 1, 1),
            (11, 'Bia', 'repetido@exemplo.teste', '41977776666', NULL, 0, 1, 1)");
        $_SESSION['tenant_id'] = 1;
        $_SESSION['user']      = ['id' => 50, 'role' => 'admin'];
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

    private function controller(): ClientController
    {
        return new class extends ClientController {
            public ?string $destino = null;

            protected function redirect(string $path): void
            {
                $this->destino = $path;
            }

            protected function render(string $view, array $data = [], string $layout = 'main'): void
            {
                parent::render($view, $data, 'blank');
            }
        };
    }

    /** @return array<string, string> valor que cada campo mostra ao abrir a tela */
    private function camposDaTela(string $acao, array $params = []): array
    {
        ob_start();
        try {
            $this->controller()->{$acao}($params);
        } finally {
            $html = (string) ob_get_clean();
        }
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $xpath  = new \DOMXPath($dom);
        $campos = [];
        foreach ($xpath->query('//form[@data-crm-widget="client-form"]//*[@name]') as $el) {
            $campos[$el->getAttribute('name')] = match ($el->nodeName) {
                'textarea' => $el->textContent,
                'select'   => $xpath->evaluate('string(.//option[@selected]/@value)', $el),
                default    => $el->getAttribute('value'),
            };
        }
        foreach (['closed_at_wrapper', 'indicacao_wrapper'] as $id) {
            $campos[$id] = str_contains($xpath->evaluate("string(//*[@id='{$id}']/@style)"), 'none') ? 'escondido' : 'visivel';
        }
        unset($campos['_csrf_token']);
        return $campos;
    }

    /** @return array<string, string> */
    private static function comoATelaMostra(): array
    {
        return [
            'birth_date' => '29/02/2000',
            'closed_at'  => '01/12/2026',
            'deal_value' => '1.234,56',
            'closed_at_wrapper' => 'visivel',
            'indicacao_wrapper' => 'visivel',
        ] + self::DIGITADO;
    }

    public function testCadastroRecusadoVoltaComTudoQueFoiDigitado(): void
    {
        $_POST = self::DIGITADO;
        $controller = $this->controller();
        $controller->store();
        $this->assertSame('/clients/create', $controller->destino);

        $this->assertEquals(self::comoATelaMostra(), $this->camposDaTela('create'));
    }

    public function testEdicaoRecusadaVoltaComTudoQueFoiDigitado(): void
    {
        $_POST = self::DIGITADO;
        $controller = $this->controller();
        $controller->update(['id' => 10]);
        $this->assertSame('/clients/10/edit', $controller->destino);

        $this->assertEquals(self::comoATelaMostra(), $this->camposDaTela('edit', ['id' => 10]));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function recusas(): array
    {
        return [
            'sem nome'           => [['name' => '']],
            'sem etapa'          => [['pipeline_stage_id' => '']],
            'etapa inexistente'  => [['pipeline_stage_id' => '999']],
            'data que nao existe' => [['birth_date' => '2000-02-31']],
            'valor maior que a coluna' => [['deal_value' => '10000000000.00']],
            'nota maior que a coluna' => [['notes' => str_repeat('ã', 32768)]],
            'telefone repetido'  => [['phone' => '41977776666']],
        ];
    }

    /** @param array<string, string> $campos */
    #[DataProvider('recusas')]
    public function testTodaRecusaDoCadastroGuardaODigitado(array $campos): void
    {
        // com o e-mail livre, cada caso so pode ser recusado pelo proprio motivo.
        $_POST = $campos + ['email' => 'novo@exemplo.teste'] + self::DIGITADO;
        $this->controller()->store();

        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertSame('Rua Um', $this->camposDaTela('create')['address']);
    }

    public function testDataForaDoFormatoVoltaComoFoiDigitada(): void
    {
        $_POST = ['birth_date' => '31/12/2000'] + self::DIGITADO;
        $this->controller()->store();

        $this->assertSame('31/12/2000', $this->camposDaTela('create')['birth_date']);
    }

    public function testODigitadoApareceUmaVezSo(): void
    {
        $_POST = self::DIGITADO;
        $this->controller()->store();
        $this->camposDaTela('create');

        $campos = $this->camposDaTela('create');
        $this->assertSame('', $campos['name']);
        $this->assertSame('50', $campos['assigned_to']);
        $this->assertSame('escondido', $campos['closed_at_wrapper']);
    }

    public function testODigitadoDeUmClienteNaoApareceEmOutro(): void
    {
        $_POST = self::DIGITADO;
        $this->controller()->update(['id' => 10]);

        $campos = $this->camposDaTela('edit', ['id' => 11]);
        $this->assertSame('Bia', $campos['name']);
        $this->assertSame('Ana', $this->camposDaTela('edit', ['id' => 10])['name']);
    }

    public function testEtapaRecusadaNaEdicaoVoltaParaAEtapaGravada(): void
    {
        $this->pdo->exec('UPDATE clients SET pipeline_stage_id = 4 WHERE id = 10');
        foreach (['999', ''] as $etapa) {
            $_POST = ['pipeline_stage_id' => $etapa] + self::DIGITADO;
            $this->controller()->update(['id' => 10]);

            $campos = $this->camposDaTela('edit', ['id' => 10]);
            $this->assertSame('4', $campos['pipeline_stage_id']);
            $this->assertSame('Rua Um', $campos['address']);
        }
    }

    public function testEdicaoSemErroMostraOQueEstaGravado(): void
    {
        $campos = $this->camposDaTela('edit', ['id' => 10]);

        $this->assertSame('Ana', $campos['name']);
        $this->assertSame('20/05/1990', $campos['birth_date']);
        $this->assertSame('500,00', $campos['deal_value']);
    }

    public function testCampoEnviadoComoListaNaoQuebraATela(): void
    {
        $_POST = ['name' => '', 'notes' => ['a']] + self::DIGITADO;
        $this->controller()->store();

        $this->assertSame('', $this->camposDaTela('create')['notes']);
    }
}
