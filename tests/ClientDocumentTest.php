<?php

declare(strict_types=1);

use App\Controllers\ClientController;
use App\Models\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class ClientDocumentTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        if (!defined('CSP_NONCE')) {
            define('CSP_NONCE', 'nonce-de-teste');
        }
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec("INSERT INTO clients (id, name, cnpj_cpf, pipeline_stage_id, tenant_id) VALUES
            (10, 'Filial com Letras', '00000000E08G12', 1, 1),
            (11, 'Banco Antigo', '00000000000191', 1, 1)");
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

    /** @return array<string, array{string, ?string}> */
    public static function aceitos(): array
    {
        return [
            'cnpj com letras, pontuado e minusculo' => ['12.abc.345/01de-35', '12ABC34501DE35'],
            'cnpj so com numeros' => ['00.000.000/0001-91', '00000000000191'],
            'cpf' => ['111.222.333-96', '11122233396'],
            'vazio' => ['', null],
        ];
    }

    #[DataProvider('aceitos')]
    public function testDocumentoValidoEGravadoSemPontuacao(string $digitado, ?string $gravado): void
    {
        $_POST = ['name' => 'Novo', 'pipeline_stage_id' => '1', 'cnpj_cpf' => $digitado];
        $controller = $this->controller();
        $controller->store();

        $this->assertMatchesRegularExpression('#^/clients/\d+$#', (string) $controller->destino);
        $this->assertSame($gravado, $this->pdo->query('SELECT cnpj_cpf FROM clients ORDER BY id DESC LIMIT 1')->fetchColumn());
    }

    /** @return array<string, array{string}> */
    public static function recusados(): array
    {
        return [
            'cpf com um digito trocado' => ['111.222.333-97'],
            'cnpj com letras que a mascara antiga cortava' => ['0000000008-12'],
            'cnpj com uma letra trocada' => ['12.ABD.345/01DE-35'],
            'letra no digito verificador' => ['12ABC34501DE3A'],
            'todos iguais' => ['111.111.111-11'],
            'cnpj so de zeros' => ['00000000000000'],
            'curto demais' => ['123'],
            'texto' => ['não tem'],
        ];
    }

    #[DataProvider('recusados')]
    public function testDocumentoQueNaoExisteVoltaComAvisoNoCadastroENaEdicao(string $digitado): void
    {
        $_POST = ['name' => 'Novo', 'pipeline_stage_id' => '1', 'cnpj_cpf' => $digitado];
        foreach ([['store', [], '/clients/create'], ['update', ['id' => 10], '/clients/10/edit']] as [$acao, $params, $volta]) {
            $controller = $this->controller();
            $controller->{$acao}($params);

            $this->assertSame($volta, $controller->destino);
            $this->assertStringContainsString('CPF ou CNPJ', $_SESSION['flash']['message']);
            $this->assertSame($digitado, $_SESSION['client_form']['values']['cnpj_cpf']);
        }
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn());
        $this->assertSame('00000000E08G12', $this->pdo->query('SELECT cnpj_cpf FROM clients WHERE id = 10')->fetchColumn());
    }

    public function testFichaMostraOCnpjComLetrasPontuado(): void
    {
        ob_start();
        $this->controller()->show(['id' => 10]);
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('00.000.000/E08G-12', $html);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function buscas(): array
    {
        return [
            'inteiro e pontuado' => ['00.000.000/E08G-12', ['Filial com Letras']],
            'minusculo sem pontuacao' => ['00000000e08g12', ['Filial com Letras']],
            'so um pedaco' => ['E08G', ['Filial com Letras']],
            'pedaco comum aos dois' => ['00.000.000', ['Banco Antigo', 'Filial com Letras']],
            'dois caracteres e pouco' => ['e0', []],
            'nome com numero nao vira documento' => ['Banco 000', []],
        ];
    }

    /** @param list<string> $nomes */
    #[DataProvider('buscas')]
    public function testBuscaPeloCnpjComLetras(string $busca, array $nomes): void
    {
        $this->assertSame($nomes, array_column((new Client())->findAllWithRelations(['search' => $busca]), 'name'));
    }
}
