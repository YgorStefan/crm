<?php

namespace App\Controllers;

use Core\Controller;
use Core\Database;
use Core\Middleware\CsrfMiddleware;
use App\Models\Client;
use App\Models\ClientSale;
use App\Models\PipelineStage;
use App\Models\User;
use App\Models\Interaction;
use App\Models\Task;
use Core\Http\ApiResponse;
use App\Services\ClientService;

class ClientController extends Controller
{
    // tamanho de cada coluna de clients: o banco recusa o que passa disso, e o
    // formulario perderia tudo numa tela de erro.
    private const MAX_LENGTHS = [
        'name'               => ['Nome', 150],
        'email'              => ['E-mail', 150],
        'phone'              => ['Telefone', 20],
        'company'            => ['Empresa', 150],
        'cnpj_cpf'           => ['CPF/CNPJ', 20],
        'address'            => ['Endereço', 255],
        'address_number'     => ['Número', 20],
        'address_complement' => ['Complemento', 100],
        'neighborhood'       => ['Bairro', 100],
        'city'               => ['Cidade', 100],
        'state'              => ['UF', 2],
        'zip_code'           => ['CEP', 10],
        'source'             => ['Origem', 80],
        'referido_por'       => ['Indicado por', 150],
    ];

    public function __construct(
        private Client        $clients      = new Client(),
        private PipelineStage $stages       = new PipelineStage(),
        private User          $users        = new User(),
        private Interaction   $interactions = new Interaction(),
        private Task          $tasks        = new Task(),
        private ClientSale    $sales        = new ClientSale(),
        private ClientService $service      = new ClientService(),
    ) {}

    /**
     * Lista clientes com filtros, paginação e ordenação.
     *
     * @param  array  $params  Parâmetros da rota (não utilizados)
     * @return void
     */
    public function index(array $params = []): void
    {
        // Lê os filtros da query string (?search=...&stage_id=...&assigned_to=...&tipo_venda=...)
        $filters = [
            'search'      => $_GET['search'] ?? '',
            'stage_id'    => $_GET['stage_id'] ?? '',
            'assigned_to' => $_GET['assigned_to'] ?? '',
            'tipo_venda'  => $_GET['tipo_venda'] ?? '',
            'sort'        => $_GET['sort'] ?? 'name',
            'dir'         => $_GET['dir'] ?? 'asc',
        ];

        [$page, $limit, $offset] = $this->paginate('clients');

        $overdueIds = $this->service->getOverdueClientIds();
        $totalCount = $this->clients->countAllWithRelations($filters);
        $clients    = $this->clients->findAllWithRelations($filters, $limit, $offset, $overdueIds);
        $totalPages = (int) ceil($totalCount / $limit);

        $stages = $this->stages->findAllOrdered();
        $users = $this->users->findAllActive();
        $canRestore = in_array($_SESSION['user']['role'] ?? '', ['admin', 'seller'], true);

        $pagination = [
            'current_page' => $page,
            'total_pages'  => $totalPages,
            'total_items'  => $totalCount,
            'per_page'     => $limit,
            'base_url'     => '/clients',
            'query_params' => $filters,
        ];

        $this->render('clients/index', [
            'title'      => 'Clientes — ' . APP_NAME,
            'clients'    => $clients,
            'stages'     => $stages,
            'users'      => $users,
            'filters'    => $filters,
            'pagination' => $pagination,
            'removed_count' => $canRestore ? $this->clients->countRemoved() : 0,
            'csrf_token' => CsrfMiddleware::getToken(),
        ]);
    }

    /**
     * Exibe o formulário de cadastro de novo cliente.
     *
     * @param  array  $params  Parâmetros da rota (não utilizados)
     * @return void
     */
    public function create(array $params = []): void
    {
        $this->requireRole(['admin', 'seller']);
        $this->render('clients/create', [
            'title' => 'Novo Cliente — ' . APP_NAME,
            'typed' => $this->takeTyped('/clients/create'),
            'stages' => $this->stages->findAllOrdered(),
            'users' => $this->users->findAllActive(),
            'csrf_token' => CsrfMiddleware::getToken(),
        ]);
    }

    /**
     * Persiste um novo cliente após validação; redireciona para a ficha criada.
     *
     * @param  array  $params  Parâmetros da rota (não utilizados)
     * @return void
     */
    public function store(array $params = []): void
    {
        $this->requireRole(['admin', 'seller']);

        // nome e etapa do funil são obrigatórios
        $name = $this->input('name');
        $stageId = (int) $this->inputPost('pipeline_stage_id');

        if (empty($name) || empty($stageId)) {
            $this->backToForm('/clients/create', 'Nome e Etapa do Funil são obrigatórios.');
            return;
        }

        // Garante que a etapa pertence ao tenant atual antes de gravar a FK
        // (PipelineStage::findById() já é escopado por tenant_id).
        $stage = $this->stages->findById($stageId);
        if (!$stage) {
            $this->backToForm('/clients/create', 'Etapa do funil inválida.');
            return;
        }

        $data = $this->clientDataFromRequest($stageId, $stage);

        $error = self::invalidFieldMessage($data) ?? $this->emailInUseMessage($data['email']);
        if ($error !== null) {
            $this->backToForm('/clients/create', $error);
            return;
        }

        if (!empty($data['phone'])) {
            $existing = $this->clients->findByPhone($data['phone']);
            if ($existing) {
                $this->backToForm('/clients/create', 'Já existe um cliente cadastrado com este telefone: ' . $existing['name'] . '.');
                return;
            }
        }

        $id = $this->clients->create($data);

        $this->flash('success', 'Cliente cadastrado com sucesso!');
        $this->redirect('/clients/' . $id);
    }

    /**
     * Monta o array de dados do cliente a partir do $_POST.
     * Compartilhado por store() e update() — campo novo de cliente entra aqui
     * uma única vez. closed_at só é aceito se a etapa for de venda fechada.
     *
     * @param  int    $stageId  Etapa do funil, já validada pelo caller (pertence ao tenant)
     * @param  array  $stage    Registro da etapa (retornado por PipelineStage::findById())
     * @return array
     */
    private function clientDataFromRequest(int $stageId, array $stage): array
    {
        $isVendaFechada = !empty($stage['is_won_stage']);

        // assigned_to é opcional, mas se enviado precisa apontar para um
        // usuário do tenant atual — caso contrário a FK ficaria válida
        // globalmente porém cross-tenant (User::findById() é escopado).
        $assignedTo = $this->inputPost('assigned_to');
        if (!empty($assignedTo)) {
            $assignedTo = $this->users->findById((int) $assignedTo) ? (int) $assignedTo : null;
        } else {
            $assignedTo = null;
        }

        return [
            'name' => $this->input('name'),
            'email' => $this->input('email'),
            'phone' => $this->input('phone'),
            'company' => $this->input('company'),
            'cnpj_cpf' => normalize_document($this->input('cnpj_cpf')),
            'address' => $this->input('address'),
            'address_number'     => $this->input('address_number'),
            'address_complement' => $this->input('address_complement'),
            'neighborhood' => $this->input('neighborhood'),
            'city' => $this->input('city'),
            'state' => $this->input('state'),
            'zip_code' => $this->input('zip_code'),
            'pipeline_stage_id' => $stageId,
            'assigned_to' => $assignedTo,
            'deal_value' => $this->inputPost('deal_value', '0'),
            'source' => $this->input('source'),
            'notes' => $this->input('notes'),
            'birth_date' => $this->inputPost('birth_date'),
            'referido_por' => $this->input('referido_por'),
            'closed_at' => $isVendaFechada ? ($this->inputPost('closed_at') ?: null) : null,
        ];
    }

    /** volta ao formulario com o aviso e com o que foi digitado, que a tela mostra uma vez so */
    private function backToForm(string $path, string $message): void
    {
        $this->flash('error', $message);
        // campo mandado como lista nao vem do formulario, e a tela so sabe mostrar texto.
        $values = array_filter(array_intersect_key($_POST, array_flip(Client::COLUMNS)), 'is_string');
        $_SESSION['client_form'] = ['path' => $path, 'values' => $values];
        $this->redirect($path);
    }

    /** @return array<string, string> o que foi digitado neste formulario antes da recusa, ou vazio */
    private function takeTyped(string $path): array
    {
        $kept = $_SESSION['client_form'] ?? null;
        unset($_SESSION['client_form']);
        return ($kept['path'] ?? null) === $path ? $kept['values'] : [];
    }

    /** @param array<string, mixed> $data saida do clientDataFromRequest */
    private static function invalidFieldMessage(array $data): ?string
    {
        foreach (self::MAX_LENGTHS as $field => [$label, $max]) {
            if (mb_strlen((string) ($data[$field] ?? '')) > $max) {
                return "{$label} deve ter no máximo {$max} caracteres.";
            }
        }
        $document = (string) ($data['cnpj_cpf'] ?? '');
        if ($document !== '' && !is_valid_document($document)) {
            return 'CPF ou CNPJ inválido. Confira o número digitado.';
        }
        // deal_value e DECIMAL(12,2) e notes e TEXT, que o banco mede em bytes.
        if (abs(Client::parseMoney((string) ($data['deal_value'] ?? ''))) > 9999999999.99) {
            return 'Crédito contratado acima do valor máximo.';
        }
        if (strlen((string) ($data['notes'] ?? '')) > 65535) {
            return 'A nota é longa demais.';
        }
        foreach (['birth_date' => 'Data de nascimento', 'closed_at' => 'Data de fechamento'] as $field => $label) {
            $value = (string) ($data[$field] ?? '');
            if ($value !== '' && !self::isRealDate($value)) {
                return "{$label} inválida.";
            }
        }
        return null;
    }

    private function emailInUseMessage(string $email, ?int $exceptId = null): ?string
    {
        $owner = $email !== '' ? $this->clients->findEmailOwner($email) : null;
        if ($owner === null || $owner['id'] === $exceptId) {
            return null;
        }
        if ($owner['name'] === null) {
            return 'Este e-mail já está em uso. Use outro ou deixe o campo em branco.';
        }
        return $owner['removed']
            ? "Este e-mail é de um cliente removido: {$owner['name']}. Restaure o cadastro em Clientes, no link Removidos, ou use outro e-mail."
            : "Já existe um cliente cadastrado com este e-mail: {$owner['name']}.";
    }

    /**
     * Exibe a ficha completa de um cliente com interações, tarefas e vendas.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id')
     * @return void
     */
    public function show(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $client = $this->clients->findByIdWithRelations($id);

        if (!$client) {
            $this->flash('error', 'Cliente não encontrado.');
            $this->redirect('/clients');
        }

        $sales = $this->service->getSalesWithPaymentStatus($id);

        $this->render('clients/show', [
            'title' => $client['name'] . ' — ' . APP_NAME,
            'client' => $client,
            'interactions' => $this->interactions->findByClient($id),
            'tasks' => $this->tasks->findByClient($id),
            'stages' => $this->stages->findAllOrdered(),
            'users' => $this->users->findAllActive(),
            'csrf_token' => CsrfMiddleware::getToken(),
            'sales' => $sales,
        ]);
    }

    /**
     * Exibe o formulário de edição de um cliente existente.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id')
     * @return void
     */
    public function edit(array $params = []): void
    {
        $this->requireRole(['admin', 'seller']);
        $id = (int) ($params['id'] ?? 0);
        $client = $this->clients->findById($id);

        if (!$client) {
            $this->flash('error', 'Cliente não encontrado.');
            $this->redirect('/clients');
        }

        $this->render('clients/edit', [
            'title' => 'Editar Cliente — ' . APP_NAME,
            'client' => $client,
            'typed' => $this->takeTyped('/clients/' . $id . '/edit'),
            'stages' => $this->stages->findAllOrdered(),
            'users' => $this->users->findAllActive(),
            'csrf_token' => CsrfMiddleware::getToken(),
        ]);
    }

    /**
     * Atualiza os dados de um cliente após validação.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id')
     * @return void
     */
    public function update(array $params = []): void
    {
        $this->requireRole(['admin', 'seller']);

        $id = (int) ($params['id'] ?? 0);
        $name = $this->input('name');

        if (empty($name)) {
            $this->backToForm('/clients/' . $id . '/edit', 'O nome do cliente é obrigatório.');
            return;
        }

        $client = $this->clients->findById($id);
        if (!$client) {
            $this->redirect('/clients');
            return;
        }

        $stageId = (int) $this->inputPost('pipeline_stage_id');
        $stage = $this->stages->findById($stageId);
        if (!$stage) {
            $this->backToForm('/clients/' . $id . '/edit', 'Etapa do funil inválida.');
            return;
        }

        $data = $this->clientDataFromRequest($stageId, $stage);

        $error = self::invalidFieldMessage($data) ?? $this->emailInUseMessage($data['email'], $id);
        if ($error !== null) {
            $this->backToForm('/clients/' . $id . '/edit', $error);
            return;
        }

        $this->clients->update($id, $data);

        $this->flash('success', 'Cliente atualizado com sucesso!');
        $this->redirect('/clients/' . $id);
    }

    /**
     * Remove um cliente via soft delete.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id')
     * @return void
     */
    public function destroy(array $params = []): void
    {
        $this->requireRole(['admin', 'seller']);

        $id = (int) ($params['id'] ?? 0);
        $client = $this->clients->findById($id);
        if (!$client) {
            $this->redirect('/clients');
            return;
        }
        // arquivar e marcar o reenvio vao juntos: arquivado sem a marca, o evento
        // ficaria com o link para uma ficha que nao existe, e repetir a acao nao
        // marcaria, porque o cliente ja estaria inativo.
        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            if ($this->clients->softDelete($id)) {
                $this->tasks->markClientDescriptionPending($id);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $this->flash('success', 'Cliente removido com sucesso.');
        $this->redirect('/clients');
    }

    /** Lista os clientes removidos, para restaurar. */
    public function removed(array $params = []): void
    {
        $this->requireRole(['admin', 'seller']);

        $this->render('clients/removed', [
            'title'      => 'Clientes removidos, ' . APP_NAME,
            'clients'    => $this->clients->findRemoved(),
            'csrf_token' => CsrfMiddleware::getToken(),
        ]);
    }

    /** Devolve um cliente removido à lista de ativos. */
    public function restore(array $params = []): void
    {
        $this->requireRole(['admin', 'seller']);

        $id = (int) ($params['id'] ?? 0);
        // juntos pelo mesmo motivo do destroy: restaurado sem a marca, o evento do
        // google ficaria sem o link da ficha, e nao haveria como repetir a acao.
        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $restored = $this->clients->restore($id);
            if ($restored) {
                $this->tasks->markClientDescriptionPending($id);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        if (!$restored) {
            $this->flash('error', 'Este cliente não está mais na lista de removidos.');
            $this->redirect('/clients/removed');
            return;
        }
        $this->flash('success', 'Cliente restaurado com sucesso.');
        $this->redirect('/clients/' . $id);
    }

    /**
     * Registra uma nova cota de consórcio para o cliente via AJAX.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id')
     * @return void
     */
    public function storeSale(array $params = []): void
    {
        $this->requireRole(['admin', 'seller'], json: true);

        $clientId = (int) ($params['id'] ?? 0);
        if (!$clientId || !$this->clients->findById($clientId)) {
            $this->json(ApiResponse::error('Cliente inválido.'), 400);
            return;
        }

        $tipo        = $this->inputPost('tipo');
        $tiposValidos = ['Imóvel', 'Veículo', 'Serviço'];
        if (!in_array($tipo, $tiposValidos, true)) {
            $this->json(ApiResponse::error('Tipo de consórcio inválido.'), 422);
            return;
        }

        $data = [
            'grupo'               => $this->input('grupo'),
            'cota'                => $this->input('cota'),
            'tipo'                => $tipo,
            'credito_contratado'  => $this->inputPost('credito_contratado', '0'),
        ];

        $saleId = $this->sales->create($clientId, $data);

        $this->json(ApiResponse::success([
            'sale' => [
                'id'                 => $saleId,
                'grupo'              => $data['grupo'],
                'cota'               => $data['cota'],
                'tipo'               => $data['tipo'],
                'credito_contratado' => $data['credito_contratado'],
            ],
        ], token: true));
    }

    /**
     * Remove uma cota de consórcio do cliente via AJAX.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id' e 'sale_id')
     * @return void
     */
    public function destroySale(array $params = []): void
    {
        $this->requireRole(['admin', 'seller'], json: true);

        $clientId = (int) ($params['id'] ?? 0);
        $saleId   = (int) ($params['sale_id'] ?? 0);

        if (!$clientId || !$saleId) {
            $this->json(ApiResponse::error('Parâmetros inválidos.'), 400);
            return;
        }

        $deleted = $this->sales->deleteBySaleAndClient($saleId, $clientId);

        if (!$deleted) {
            $this->json(ApiResponse::error('Cota não encontrada.'), 404);
            return;
        }

        $this->json(ApiResponse::success([], token: true));
    }

    /**
     * Marca uma cota como paga (atualiza paid_at para NOW()) via AJAX.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id' e 'sale_id')
     * @return void
     */
    public function markSalePaid(array $params = []): void
    {
        $this->requireRole(['admin', 'seller'], json: true);

        $clientId = (int) ($params['id'] ?? 0);
        $saleId   = (int) ($params['sale_id'] ?? 0);

        if (!$clientId || !$saleId) {
            $this->json(ApiResponse::error('Parâmetros inválidos.'), 400);
            return;
        }

        $updated = $this->sales->updatePaidAt($saleId, $clientId);

        if (!$updated) {
            $this->json(ApiResponse::error('Cota não encontrada.'), 404);
            return;
        }

        $paidFormatted = null;
        $sales = $this->service->getSalesWithPaymentStatus($clientId);
        foreach ($sales as $s) {
            if ((int) $s['id'] === $saleId) {
                $paidFormatted = $s['paid_at_formatted'];
                break;
            }
        }

        $this->json(ApiResponse::success([
            'paid_at_formatted' => $paidFormatted,
        ], token: true));
    }

    /**
     * Atualiza o campo de notas livres do cliente via AJAX.
     *
     * @param  array  $params  Parâmetros da rota (requer 'id')
     * @return void
     */
    public function updateNotes(array $params = []): void
    {
        $this->requireRole(['admin', 'seller'], json: true);

        $id = (int) ($params['id'] ?? 0);
        if (!$id) {
            $this->json(ApiResponse::error('Cliente inválido.'), 400);
            return;
        }

        $notes = $_POST['notes'] ?? '';
        $ok    = $this->clients->updateNotes($id, $notes);

        $this->json(ApiResponse::success(['ok' => $ok], token: true));
    }
}
