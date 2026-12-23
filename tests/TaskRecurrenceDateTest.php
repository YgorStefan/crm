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

    /** @return array<string, array{string}> */
    public static function tiposDeSerie(): array
    {
        return ['semanal' => ['weekly'], 'mensal' => ['monthly'], 'anual' => ['yearly']];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('tiposDeSerie')]
    public function testExcluirAUltimaOcorrenciaNaoAFazVoltar(string $tipo): void
    {
        $molde  = $this->molde($tipo, date('Y-m-d 10:00:00', strtotime('-1 day')));
        $prazos = $this->gerar($molde);
        $ultima = (int) $this->pdo->query("SELECT id FROM tasks WHERE recurrence_parent_id = {$molde} ORDER BY due_date DESC LIMIT 1")->fetchColumn();

        $this->assertTrue((new Task())->delete($ultima));
        $this->gerar($molde);

        $visiveis = array_column((new Task())->findForCalendar(1, true), 'due_date');
        $this->assertNotContains(end($prazos), $visiveis);
        $this->assertCount(count($prazos), $visiveis, 'as outras ocorrencias e o molde continuam');
    }

    /** @return list<string> prazos que o calendario mostra depois de gerar, sem o molde */
    private function visiveis(int $molde): array
    {
        $this->gerar($molde);
        $stmt = $this->pdo->prepare("SELECT due_date FROM tasks WHERE recurrence_parent_id = :pid AND status <> 'cancelled' ORDER BY due_date");
        $stmt->execute([':pid' => $molde]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function excluir(int $molde, string $prazo): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM tasks WHERE recurrence_parent_id = :pid AND due_date = :prazo');
        $stmt->execute([':pid' => $molde, ':prazo' => $prazo]);
        $this->assertTrue((new Task())->delete((int) $stmt->fetchColumn()));
    }

    /** @return array<string, array{string, bool}> tipo e se exclui da primeira para a ultima */
    public static function exclusoesEmSequencia(): array
    {
        return [
            'semanal, da primeira para a ultima' => ['weekly', true],
            'semanal, da ultima para a primeira' => ['weekly', false],
            'mensal, da primeira para a ultima'  => ['monthly', true],
            'mensal, da ultima para a primeira'  => ['monthly', false],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('exclusoesEmSequencia')]
    public function testExcluirVariasSeguidasNaoFazNenhumaVoltar(string $tipo, bool $daPrimeira): void
    {
        $molde  = $this->molde($tipo, date('Y-m-d 10:00:00', strtotime('-1 day')));
        $prazos = $this->gerar($molde);
        $restam = $prazos;

        foreach (array_slice($daPrimeira ? $prazos : array_reverse($prazos), 0, 60) as $prazo) {
            $this->excluir($molde, $prazo);
            $restam = array_values(array_diff($restam, [$prazo]));
            $this->assertSame($restam, $this->visiveis($molde));
        }
    }

    public function testExcluirAUltimaComAPrimeiraTarefaRemarcadaNaoMudaODiaDaSerie(): void
    {
        $molde  = $this->molde('yearly', date('Y-m-d 10:00:00', strtotime('-1 day')));
        $prazos = $this->gerar($molde);
        (new Task())->update($molde, ['due_date' => date('Y-m-d 10:00:00', strtotime('+15 days'))]);

        $this->excluir($molde, $prazos[0]);

        $this->assertSame($prazos, $this->gerar($molde), 'a excluida guarda o lugar dela');
        $this->assertSame([], $this->visiveis($molde));
    }

    public function testExcluirAUltimaVencidaDeSerieParadaNaoPulaAProxima(): void
    {
        $molde = $this->molde('monthly', '2020-01-10 10:00:00');
        $this->ocorrencia($molde, '2020-02-10 10:00:00');
        // vencida e remarcada do dia 10 para o 13 antes de a serie parar.
        $this->ocorrencia($molde, '2020-03-13 10:00:00');

        $this->excluir($molde, '2020-03-13 10:00:00');

        $proxima = new \DateTimeImmutable(date('Y-m-13 10:00:00'));
        if ($proxima < new \DateTimeImmutable()) {
            $proxima = $proxima->modify('+1 month');
        }
        $this->assertSame(['2020-02-10 10:00:00', $proxima->format('Y-m-d H:i:s')], array_slice($this->visiveis($molde), 0, 2));
    }

    public function testExcluirATarefaRemarcadaParaOAnoErradoDevolveASerieAoLugar(): void
    {
        $molde  = $this->molde('weekly', date('Y-m-d 10:00:00', strtotime('-1 day')));
        $prazos = $this->gerar($molde);
        $errado = date('Y-m-d 10:00:00', strtotime($prazos[1] . ' +2 years'));
        $this->pdo->prepare('UPDATE tasks SET due_date = :novo WHERE recurrence_parent_id = :pid AND due_date = :prazo')
            ->execute([':novo' => $errado, ':pid' => $molde, ':prazo' => $prazos[1]]);

        $this->excluir($molde, $errado);
        // o tempo passa: sem as quatro ultimas, a serie tem o que gerar ate doze meses a frente.
        $ultimas = array_slice($prazos, -4);
        $this->pdo->exec("DELETE FROM tasks WHERE recurrence_parent_id = {$molde} AND due_date >= '{$ultimas[0]}' AND status <> 'cancelled'");

        $this->assertSame(array_values(array_diff($prazos, [$prazos[1]])), $this->visiveis($molde));
    }

    public function testUltimaExcluidaSaiDaFichaDoCliente(): void
    {
        $this->pdo->exec("INSERT INTO clients (id, name, tenant_id) VALUES (10, 'Cliente Teste', 1)");
        $molde = $this->molde('yearly', date('Y-m-d 10:00:00', strtotime('-1 day')));
        $this->pdo->exec("UPDATE tasks SET client_id = 10 WHERE id = {$molde}");
        $this->gerar($molde);
        $id = (int) $this->pdo->query("SELECT id FROM tasks WHERE recurrence_parent_id = {$molde}")->fetchColumn();
        $this->assertCount(2, (new Task())->findByClient(10));

        (new Task())->delete($id);

        $this->assertSame([$molde], array_column((new Task())->findByClient(10), 'id'));
    }

    public function testExcluirOcorrenciaDoMeioApagaALinhaDeVez(): void
    {
        $molde  = $this->molde('monthly', date('Y-m-d 10:00:00', strtotime('-1 day')));
        $prazos = $this->gerar($molde);
        $id     = (int) $this->pdo->query("SELECT id FROM tasks WHERE recurrence_parent_id = {$molde} ORDER BY due_date LIMIT 1")->fetchColumn();

        $this->assertTrue((new Task())->delete($id));

        $this->assertSame(array_slice($prazos, 1), $this->gerar($molde));
    }

    public function testExcluirAUltimaDeSerieEncerradaApagaALinhaDeVez(): void
    {
        $molde = $this->molde('none', '2026-01-10 10:00:00');
        $this->ocorrencia($molde, '2026-02-10 10:00:00');
        $id = (int) $this->pdo->query("SELECT id FROM tasks WHERE recurrence_parent_id = {$molde}")->fetchColumn();

        $this->assertTrue((new Task())->delete($id));

        $this->assertSame([], $this->gerar($molde));
    }

    public function testExcluirAUltimaOcorrenciaMandaTirarOEventoDoGoogle(): void
    {
        $molde = $this->molde('yearly', date('Y-m-d 10:00:00', strtotime('-1 day')));
        $this->gerar($molde);
        $this->pdo->exec("UPDATE tasks SET google_event_id = 'evtserie1', google_owner_id = 1, google_etag = 'etag-1', google_sync_pending = 0
            WHERE recurrence_parent_id = {$molde}");
        $id = (int) $this->pdo->query("SELECT id FROM tasks WHERE recurrence_parent_id = {$molde}")->fetchColumn();

        (new Task())->delete($id);

        $naFila = (new Task())->pendingForUser(1, 50);
        $this->assertSame(['evtserie1'], array_values(array_filter(array_column($naFila, 'google_event_id'))));
        $this->assertSame('cancelled', $this->pdo->query("SELECT status FROM tasks WHERE id = {$id}")->fetchColumn());
    }
}
