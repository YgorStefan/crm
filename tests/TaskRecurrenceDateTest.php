<?php

declare(strict_types=1);

use App\Models\Task;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/GoogleTestDb.php';

final class TaskRecurrenceDateTest extends TestCase
{
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pdo = GoogleTestDb::setUp();
        $_SESSION['tenant_id'] = 1;
        $this->pdo->exec("INSERT INTO users (id, name, tenant_id, is_active) VALUES (1, 'Ana', 1, 1)");
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            GoogleTestDb::tearDown($this->pdo);
            $this->pdo = null;
        }
        unset($_SESSION['tenant_id']);
    }

    private function molde(string $tipo, string $prazo): int
    {
        $this->pdo->prepare(
            "INSERT INTO tasks (assigned_to, created_by, tenant_id, title, due_date, priority, status, recurrence_type)
             VALUES (1, 1, 1, 'Cobrar parcela', :prazo, 'medium', 'pending', :tipo)"
        )->execute([':prazo' => $prazo, ':tipo' => $tipo]);
        return (int) $this->pdo->lastInsertId();
    }

    private function ocorrencia(int $molde, string $prazo): void
    {
        $this->pdo->prepare(
            "INSERT INTO tasks (assigned_to, created_by, tenant_id, title, due_date, priority, status,
                                recurrence_type, recurrence_parent_id)
             VALUES (1, 1, 1, 'Cobrar parcela', :prazo, 'medium', 'pending', 'none', :molde)"
        )->execute([':prazo' => $prazo, ':molde' => $molde]);
    }

    /** @return list<string> prazos das ocorrencias, em ordem */
    private function gerar(int $molde): array
    {
        (new Task())->materializeRecurring(1, true);
        $stmt = $this->pdo->prepare('SELECT due_date FROM tasks WHERE recurrence_parent_id = :pid ORDER BY due_date');
        $stmt->execute([':pid' => $molde]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** o dia pedido, ou o ultimo do mes quando o mes nao tem esse dia */
    private function noMes(\DateTimeImmutable $primeiroDoMes, int $dia): string
    {
        return $primeiroDoMes->format('Y-m-') . sprintf('%02d', min($dia, (int) $primeiroDoMes->format('t'))) . ' 10:00:00';
    }

    /** @return array<string, array{int}> */
    public static function diasQueFaltamEmAlgumMes(): array
    {
        return ['dia 29' => [29], 'dia 30' => [30], 'dia 31' => [31]];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('diasQueFaltamEmAlgumMes')]
    public function testMensalNoFimDoMesCaiNoUltimoDiaDoMesCurtoEVoltaAoDiaCerto(int $dia): void
    {
        $janeiro = (int) date('Y') - 1 . '-01-' . $dia . ' 10:00:00';

        $prazos = $this->gerar($this->molde('monthly', $janeiro));

        $mes = new \DateTimeImmutable(substr($prazos[0], 0, 7) . '-01');
        $esperado = [];
        foreach ($prazos as $i => $ignorado) {
            $esperado[] = $this->noMes($mes->modify("+{$i} months"), $dia);
        }
        $this->assertGreaterThanOrEqual(11, count($prazos));
        $this->assertSame($esperado, $prazos);
    }

    /**
     * serie com doze ocorrencias seguidas no dia pedido, a ultima no mes que vem,
     * para a geracao so ter que continuar dali.
     *
     * @return array{int, \DateTimeImmutable} molde e primeiro dia do mes da ultima ocorrencia
     */
    private function serieAteOMesQueVem(int $dia, string $prazoDoMolde): array
    {
        $molde  = $this->molde('monthly', $prazoDoMolde);
        $ultimo = new \DateTimeImmutable('first day of next month midnight');
        for ($i = 11; $i >= 0; $i--) {
            $this->ocorrencia($molde, $this->noMes($ultimo->modify("-{$i} months"), $dia));
        }
        return [$molde, $ultimo];
    }

    private function moverUltima(int $molde, string $prazo): void
    {
        $id = $this->pdo->query("SELECT id FROM tasks WHERE recurrence_parent_id = {$molde} ORDER BY due_date DESC LIMIT 1")->fetchColumn();
        $this->pdo->prepare('UPDATE tasks SET due_date = :prazo WHERE id = :id')->execute([':prazo' => $prazo, ':id' => $id]);
    }

    /** @return list<string> as ocorrencias criadas depois das doze que ja existiam */
    private function novas(int $molde): array
    {
        return array_slice($this->gerar($molde), 12);
    }

    public function testRemarcarSoAPrimeiraTarefaNaoMudaODiaDaSerie(): void
    {
        [$doDia10, $ultimo] = $this->serieAteOMesQueVem(10, '2020-12-30 10:00:00');
        [$doDia31]          = $this->serieAteOMesQueVem(31, '2021-01-02 10:00:00');

        $this->assertSame($this->noMes($ultimo->modify('+1 month'), 10), $this->novas($doDia10)[0]);
        $this->assertSame($this->noMes($ultimo->modify('+1 month'), 31), $this->novas($doDia31)[0]);
        $this->assertSame($this->noMes($ultimo->modify('+2 months'), 31), $this->novas($doDia31)[1]);
    }

    /** @return array<string, array{int, string}> dia da serie e quanto a ultima foi movida */
    public static function remarcacoesDaUltima(): array
    {
        return [
            'dia 31 adiada para o mes seguinte'  => [31, '+3 days'],
            'dia 31 adiantada em tres semanas'   => [31, '-21 days'],
            'dia 5 adiada quase um mes'          => [5, '+20 days'],
            'dia 10 adiantada para o mes antes'  => [10, '-13 days'],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('remarcacoesDaUltima')]
    public function testUltimaRemarcadaLevaASerieParaADataNova(int $dia, string $mudanca): void
    {
        // sempre foi assim, e a correcao do fim do mes nao pode mudar: sem guardar o
        // dia original nao da para saber se a pessoa quis mover uma ou a serie.
        [$molde, $ultimo] = $this->serieAteOMesQueVem($dia, '2020-01-' . $dia . ' 10:00:00');
        $movida = (new \DateTimeImmutable($this->noMes($ultimo, $dia)))->modify($mudanca);
        if ((int) $movida->format('j') >= 28) {
            $movida = $movida->modify('-4 days');
        }
        $this->moverUltima($molde, $movida->format('Y-m-d H:i:s'));

        $this->assertSame($movida->modify('+1 month')->format('Y-m-d H:i:s'), $this->novas($molde)[0]);
    }

    public function testAnualDeVinteENoveDeFevereiroFicaEmFevereiro(): void
    {
        // chama a regra direto porque a geracao so olha doze meses a frente, e em
        // alguns dias do ano nenhum fevereiro cabe nessa janela.
        $data = new \DateTime('2024-02-29 10:00:00');
        $prazos = [];
        for ($i = 0; $i < 4; $i++) {
            $data = Task::nextOccurrence($data, 29, 'yearly');
            $prazos[] = $data->format('Y-m-d H:i:s');
        }

        $this->assertSame(
            ['2025-02-28 10:00:00', '2026-02-28 10:00:00', '2027-02-28 10:00:00', '2028-02-29 10:00:00'],
            $prazos
        );
    }

    public function testMensalAteODiaVinteEOitoSegueNoMesmoDia(): void
    {
        $prazos = $this->gerar($this->molde('monthly', (int) date('Y') - 1 . '-01-28 10:00:00'));

        $this->assertSame(['28'], array_values(array_unique(array_map(fn (string $p): string => substr($p, 8, 2), $prazos))));
    }
}
