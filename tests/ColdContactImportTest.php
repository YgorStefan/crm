<?php

declare(strict_types=1);

use App\Controllers\ColdContactController;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class ColdContactImportTest extends TestCase
{
    private ?\PDO $pdo = null;
    /** @var list<string> */
    private array $arquivos = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        $_SESSION['tenant_id'] = 1;
        $_SESSION['user']      = ['id' => 1, 'role' => 'admin'];
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            SchemaTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        foreach ($this->arquivos as $arquivo) {
            unlink($arquivo);
        }
        $_POST = [];
        $_FILES = [];
        unset($_SESSION['tenant_id'], $_SESSION['user'], $_SESSION['flash']);
    }

    /** @param array<string, string> $campos */
    private function importar(string $csv, array $campos = []): void
    {
        $arquivo = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($arquivo, $csv);
        $this->arquivos[] = $arquivo;
        $_POST  = $campos + ['tipo_lista' => 'Lista Teste'];
        $_FILES = ['csv_file' => ['error' => UPLOAD_ERR_OK, 'name' => 'lista.csv', 'size' => strlen($csv), 'tmp_name' => $arquivo]];

        // o arquivo do teste nao veio de um upload http, e o redirect de verdade da exit.
        $controller = new class extends ColdContactController {
            protected function isHttpUpload(string $path): bool
            {
                return is_file($path);
            }

            protected function redirect(string $path): void
            {
            }
        };
        $controller->import();
    }

    /** @return list<string> */
    private function nomes(): array
    {
        return $this->pdo->query('SELECT name FROM cold_contacts ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testLinhaQueNaoCabeNoBancoEIgnoradaSemPerderOResto(): void
    {
        $this->importar("Nome;Telefone\nAna;41999990000\nRui;41 99999-0000 / 41 98888-0000\n" . str_repeat('x', 151) . ";41999990002\nEva;41999990003\n");

        $this->assertSame(['Ana', 'Eva'], $this->nomes());
        $this->assertSame('success', $_SESSION['flash']['type']);
        $this->assertStringContainsString('2 contato(s) importado(s)', $_SESSION['flash']['message']);
        $this->assertStringContainsString('2 com telefone ou nome longo demais', $_SESSION['flash']['message']);
    }

    public function testAspaSemFecharCancelaAImportacaoEmVezDeEngolirAsLinhasSeguintes(): void
    {
        $linhas = '';
        for ($i = 0; $i < 30; $i++) {
            $linhas .= "Loja {$i};4199999" . sprintf('%04d', $i) . "\n";
        }

        $this->importar("Nome;Telefone\nAna;41999990000\n\"Nina Modas;41999990001\n{$linhas}Bar \"do Ze\";41999990009\n");

        $this->assertSame([], $this->nomes());
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringContainsString('Nina Modas', $_SESSION['flash']['message']);
    }

    /** @return array<string, array{string}> */
    public static function aspasAbertas(): array
    {
        return [
            'unica aspa do arquivo'         => ["Ana;41999990000\n\"Nina Modas;41999990001\nLoja 1;41999990002\nLoja 2;41999990003\n"],
            'outra aspa poucas linhas depois' => ["Ana;41999990000\n\"Nina Modas;41999990001\nLoja 1;41999990002\nBar \"do Ze\";41999990003\n"],
            'aspa na ultima linha'          => ["Ana;41999990000\n\"Nina Modas;41999990001"],
            'caractere de controle antes da aspa' => ["Ana;41999990000\n\f\"Nina Modas;41999990001\nLoja 1;41999990002\n"],
            'telefone fora do padrao'        => ["Ana;41999990000\n\"Nina Modas;41/99999-0000\nLoja 1;Tel 41 99999-0001\n"],
            'aspa numa coluna que nao importa' => ["Ana;41999990000;\"obs Nina Modas\nLoja 1;41999990002;x\nLoja 2;41999990003;y\n"],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('aspasAbertas')]
    public function testQualquerAspaAbertaCancelaAImportacao(string $linhas): void
    {
        $this->importar("Nome;Telefone\n" . $linhas);

        $this->assertSame([], $this->nomes());
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringContainsString('Nina Modas', $_SESSION['flash']['message']);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function arquivosCorretos(): array
    {
        return [
            'separador, quebra de linha e polegada no nome' => [
                "Nome;Telefone\n\"Silva; Maria\";41999990000\n\"Loja\nCentro\";41999990001\nTV 42\" Show;41999990002\n",
                ['Silva; Maria', "Loja\nCentro", 'TV 42" Show'],
            ],
            'aspa escapada e espaco antes da aspa' => [
                "Nome;Telefone\n\"Bar \"\"do Ze\"\"\";41999990000\n \"Eva\" ;41999990001\n\"Lia\" Modas;41999990002",
                ['Bar "do Ze"', 'Eva', 'Lia Modas'],
            ],
            'planilha com telefone, cep e valor numa celula de duas linhas' => [
                "Nome,Telefone,Obs\r\nAna,41999990000,\"Ligar de novo, 41 99999-0003\nfalar com a Maria\"\r\n"
                . "Rui,41999990001,\"Rua XV, 100\nCentro, 80020-310\"\r\n\"Bia\nfilial, 41 3222-0000\",41999990002,\"carta, 150.000,00\n\"\r\n",
                ['Ana', 'Rui', "Bia\nfilial, 41 3222-0000"],
            ],
            'fim de linha do excel para mac' => ["Nome;Telefone\rAna;41999990000\rEva;41999990001\r", ['Ana', 'Eva']],
            'cabecalho em duas linhas' => ["\"Nome\ncompleto\",Telefone\n\"Silva; Ana\",41999990000\nEva,41999990001\n", ['Silva; Ana', 'Eva']],
            'barra antes da aspa que fecha' => ["Nome;Telefone\n\"Loja C:\\\";41999990000\nEva;41999990001\n", ['Loja C:\\', 'Eva']],
        ];
    }

    /** @param list<string> $nomes */
    #[PHPUnit\Framework\Attributes\DataProvider('arquivosCorretos')]
    public function testArquivoComAspasBemUsadasEntraInteiro(string $csv, array $nomes): void
    {
        $this->importar($csv);

        $this->assertSame($nomes, $this->nomes());
        $this->assertSame('success', $_SESSION['flash']['type']);
    }

    public function testNomeAcentuadoNoTamanhoDaColunaEntra(): void
    {
        $nome = str_repeat('ã', 150);

        $this->importar("Nome;Telefone\n{$nome};41999990000\n");

        $this->assertSame([$nome], $this->nomes());
    }

    public function testListaComNomeMaiorQueAColunaAvisaEmVezDeQuebrar(): void
    {
        $this->importar("Nome;Telefone\nAna;41999990000\n", ['tipo_lista' => str_repeat('l', 101)]);

        $this->assertSame([], $this->nomes());
        $this->assertSame('error', $_SESSION['flash']['type']);
    }

    public function testDataDaMensagemQueNaoExisteAvisaEmVezDeQuebrar(): void
    {
        $this->importar("Nome;Telefone\nAna;41999990000\n", ['data_mensagem' => '2026-02-31']);

        $this->assertSame([], $this->nomes());
        $this->assertSame('error', $_SESSION['flash']['type']);
        $this->assertStringContainsString('Data', $_SESSION['flash']['message']);
    }

    public function testArquivoAcimaDoLimiteDoServidorDizQueEGrandeDemais(): void
    {
        $_POST  = ['tipo_lista' => 'Lista Teste'];
        $_FILES = ['csv_file' => ['error' => UPLOAD_ERR_INI_SIZE, 'name' => 'lista.csv', 'size' => 0, 'tmp_name' => '']];
        $controller = new class extends ColdContactController {
            protected function redirect(string $path): void
            {
            }
        };

        $controller->import();

        $this->assertStringContainsString('Limite de 5 MB', $_SESSION['flash']['message']);
    }
}
