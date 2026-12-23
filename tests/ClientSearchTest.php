<?php

declare(strict_types=1);

use App\Models\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SchemaTestDb.php';

final class ClientSearchTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pdo = SchemaTestDb::setUp();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Outra', 'outra')");
        $this->pdo->exec("INSERT INTO pipeline_stages (id, name, position, tenant_id) VALUES (90, 'De outra', 1, 2)");
        $this->pdo->exec("INSERT INTO clients (id, name, company, phone, cnpj_cpf, pipeline_stage_id, tenant_id, is_active) VALUES
            (10, 'Ana', 'Loja 2000', '41999990000', '11122233344', 1, 1, 1),
            (11, 'Bia', NULL, '4133334444', '55666777000188', 1, 1, 1),
            (12, 'Caio', NULL, '(41) 98888-7777', '222.333.444-55', 1, 1, 1),
            (14, 'Edu', NULL, '4197770000', NULL, 1, 1, 1),
            (15, 'Fabi', NULL, '41977700001', NULL, 1, 1, 1),
            (13, 'Davi', NULL, '41999990000', '11122233344', 1, 1, 0),
            (20, 'Zeca', NULL, '41999990000', '11122233344', 90, 2, 1)");
        $_SESSION['tenant_id'] = 1;
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            SchemaTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        unset($_SESSION['tenant_id']);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function buscas(): array
    {
        return [
            'telefone so com digitos' => ['41999990000', ['Ana']],
            'telefone como aparece no whatsapp' => ['+55 41 99999-0000', ['Ana']],
            'telefone colado com espaco, hifen e marca invisivel de direcao' => ["\u{202A}+55\u{00A0}41\u{00A0}99999\u{2011}0000\u{202C}", ['Ana']],
            'celular como o whatsapp mostra, sem o nono digito' => ['+55 41 9999-0000', ['Ana']],
            'celular sem o nono digito e sem o 55' => ['(41) 9999-0000', ['Ana']],
            'cadastro sem o nono digito, sem trazer quem so comeca igual' => ['(41) 99777-0000', ['Edu']],
            'telefone com o zero do ddd' => ['041 99999-0000', ['Ana']],
            'fixo com 55 e com zero' => ['+55 (041) 3333-4444', ['Bia']],
            'telefone colado com meia-risca' => ["99999\u{2013}0000", ['Ana']],
            'texto com byte invalido nao quebra a busca' => ["41\xFF999", []],
            'telefone com mascara' => ['(41) 99999-0000', ['Ana']],
            'fim do telefone' => ['3333-4444', ['Bia']],
            'telefone gravado com mascara' => ['41988887777', ['Caio']],
            'cpf com pontuacao' => ['111.222.333-44', ['Ana']],
            'cnpj com pontuacao' => ['55.666.777/0001-88', ['Bia']],
            'comeco do cnpj que parece codigo do pais' => ['556667770001', ['Bia']],
            'documento gravado com mascara' => ['22233344455', ['Caio']],
            'numero que tambem esta no nome da empresa' => ['2000', ['Ana']],
            'nome continua valendo' => ['Bia', ['Bia']],
            'numero junto de letra nao e telefone' => ['Loja 4133', []],
            'dois digitos nao trazem todo mundo do ddd' => ['41', []],
            'so pontuacao nao traz todo mundo' => ['(-)', []],
        ];
    }

    /** @param list<string> $nomes */
    #[DataProvider('buscas')]
    public function testBuscaDaListaDeClientes(string $busca, array $nomes): void
    {
        $clients = new Client();

        $this->assertSame($nomes, array_column($clients->findAllWithRelations(['search' => $busca]), 'name'));
        $this->assertSame(count($nomes), $clients->countAllWithRelations(['search' => $busca]));
    }
}
