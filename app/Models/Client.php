<?php

namespace App\Models;

use Core\Model;

class Client extends Model
{
    protected string $table = 'clients';

    // Colunas graváveis via create()/update(). Campo novo de cliente entra
    // aqui (e em bindClientParams se precisar de normalização própria).
    public const COLUMNS = [
        'name', 'email', 'phone', 'company', 'cnpj_cpf',
        'address', 'address_number', 'address_complement',
        'neighborhood', 'city', 'state', 'zip_code',
        'pipeline_stage_id', 'assigned_to', 'deal_value',
        'source', 'notes', 'birth_date', 'referido_por', 'closed_at',
    ];

    /**
     * Normaliza os dados do formulário para os parâmetros PDO.
     * Strings vazias viram NULL; numéricos são convertidos.
     *
     * @param  array  $data  Dados vindos do controller
     * @return array  Parâmetros nomeados (':coluna' => valor)
     */
    private function bindClientParams(array $data): array
    {
        $params = [];
        foreach (self::COLUMNS as $col) {
            $value = $data[$col] ?? null;
            $params[':' . $col] = match ($col) {
                'name'              => $value,
                'pipeline_stage_id' => (int) $value,
                'assigned_to'       => !empty($value) ? (int) $value : null,
                'deal_value'        => !empty($value) ? self::parseMoney((string) $value) : 0,
                default             => $value ?: null,
            };
        }
        return $params;
    }

    /**
     * Monta cláusulas WHERE e parâmetros PDO a partir dos filtros da listagem.
     * Reutilizado por countAllWithRelations e findAllWithRelations.
     *
     * @param  array  $filters  ['stage_id', 'assigned_to', 'search', 'tipo_venda']
     * @return array{sql: string, params: array}
     */
    private function buildClientFilters(array $filters): array
    {
        $sql    = '';
        $params = [];

        if (!empty($filters['stage_id'])) {
            $sql .= " AND c.pipeline_stage_id = :stage_id";
            $params[':stage_id'] = (int) $filters['stage_id'];
        }
        if (!empty($filters['assigned_to'])) {
            $sql .= " AND c.assigned_to = :assigned_to";
            $params[':assigned_to'] = (int) $filters['assigned_to'];
        }
        if (!empty($filters['search'])) {
            $byNumber = '';
            $digits   = self::searchDigits((string) $filters['search']);
            if ($digits !== null) {
                $byNumber = " OR REGEXP_REPLACE(c.phone, '[^0-9]', '') LIKE :search_phone"
                          . " OR REGEXP_REPLACE(c.phone, '[^0-9]', '') = :search_mobile";
                // o cadastro guarda so ddd e numero, sem o 55 do pais nem o zero do ddd. o nono
                // digito falta em parte dos cadastros e em muito celular que o whatsapp mostra,
                // entao vale tambem o numero inteiro na outra forma.
                $phone = (string) preg_replace('/^(?:55)?0?(?=\d{10,11}$)/', '', $digits);
                $params[':search_phone']  = '%' . $phone . '%';
                $params[':search_mobile'] = strlen($phone) === 11
                    ? preg_replace('/^(\d{2})9(\d{8})$/', '$1$2', $phone)
                    : preg_replace('/^(\d{2})([6-9]\d{7})$/', '${1}9$2', $phone);
            }
            // o cnpj novo pode ter letras, entao o pedaco dele vale com pelo menos um
            // numero; sem isso, toda busca por nome olharia tambem o documento.
            $document = normalize_document((string) $filters['search']);
            if (strlen($document) >= 3 && preg_match('/\d/', $document) === 1) {
                $byNumber .= " OR REGEXP_REPLACE(c.cnpj_cpf, '[^0-9A-Za-z]', '') LIKE :search_doc";
                $params[':search_doc'] = '%' . $document . '%';
            }
            $sql .= " AND (c.name LIKE :search1 OR c.company LIKE :search2 OR c.email LIKE :search3{$byNumber})";
            $params[':search1'] = '%' . $filters['search'] . '%';
            $params[':search2'] = '%' . $filters['search'] . '%';
            $params[':search3'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['tipo_venda'])) {
            $sql .= " AND cs.tipo = :tipo_venda";
            $params[':tipo_venda'] = $filters['tipo_venda'];
        }

        return ['sql' => $sql, 'params' => $params];
    }

    /** digitos da busca quando ela e so um numero, com ou sem pontuacao; dois ou menos casariam com quase todo telefone */
    private static function searchDigits(string $search): ?string
    {
        // o numero copiado de outro programa pode trazer espaco e hifen que nao
        // quebram linha e marcas invisiveis de direcao; com byte invalido o
        // preg_replace devolve null, e a busca segue so pelo texto.
        $plain = preg_replace('/[\p{Z}\p{Pd}\p{Cf}]/u', ' ', $search);
        if (preg_match('#^[\d\s()./+]+$#', (string) $plain) !== 1) {
            return null;
        }
        $digits = (string) preg_replace('/\D/', '', $search);
        return strlen($digits) >= 3 ? $digits : null;
    }

    /**
     * Conta o total de clientes ativos que correspondem aos filtros fornecidos.
     * Usa os mesmos JOINs de findAllWithRelations, contando DISTINCT c.id.
     *
     * @param  array  $filters  ['stage_id', 'assigned_to', 'search', 'tipo_venda']
     * @return int
     */
    public function countAllWithRelations(array $filters = []): int
    {
        $sql = "
            SELECT COUNT(DISTINCT c.id)
            FROM clients c
            LEFT JOIN client_sales cs ON cs.client_id = c.id
            WHERE c.is_active = 1
        ";
        $params = [];
        $tenantId = $this->currentTenantId();
        $sql .= " AND c.tenant_id = :tenant_id";
        $params[':tenant_id'] = $tenantId;

        $clauses = $this->buildClientFilters($filters);
        $sql    .= $clauses['sql'];
        $params  = array_merge($params, $clauses['params']);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function findAllWithRelations(array $filters = [], ?int $limit = null, ?int $offset = null, array $overdueClientIds = []): array
    {
        // Query base com JOINs
        $sql = "
            SELECT
                c.*,
                ps.name  AS stage_name,
                ps.color AS stage_color,
                ps.is_won_stage,
                u.name   AS assigned_name,
                MAX(cs.tipo) AS tipo_venda
            FROM clients c
            LEFT JOIN pipeline_stages ps ON ps.id = c.pipeline_stage_id
            LEFT JOIN users u            ON u.id  = c.assigned_to
            LEFT JOIN client_sales cs    ON cs.client_id = c.id
            WHERE c.is_active = 1
        ";
        $params = [];
        $tenantId = $this->currentTenantId();
        $sql .= " AND c.tenant_id = :tenant_id";
        $params[':tenant_id'] = $tenantId;

        $clauses = $this->buildClientFilters($filters);
        $sql    .= $clauses['sql'];
        $params  = array_merge($params, $clauses['params']);

        $sql .= " GROUP BY c.id";
        $allowedSorts = [
            'name'  => 'c.name',
            'stage' => 'ps.name',
            'value' => 'c.deal_value',
        ];
        $sortCol = $allowedSorts[$filters['sort'] ?? ''] ?? 'c.name';
        $sortDir = ($filters['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $sql .= " ORDER BY {$sortCol} {$sortDir}";

        if ($limit !== null) {
            $sql .= " LIMIT :limit OFFSET :offset";
        }

        $stmt = $this->db->prepare($sql);

        // Bind named params primeiro
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }

        if ($limit !== null) {
            $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset ?? 0, \PDO::PARAM_INT);
        }

        $stmt->execute();
        $rows = $stmt->fetchAll();

        $overdueSet = array_flip($overdueClientIds);
        foreach ($rows as &$row) {
            $isWonStage      = !empty($row['is_won_stage']);
            $row['has_overdue'] = $isWonStage && isset($overdueSet[(int) $row['id']]);
        }
        unset($row);

        return $rows;
    }

    /**
     * Busca um cliente com todas as relações (para a tela de detalhes).
     */
    public function findByIdWithRelations(int $id): array|bool
    {
        $stmt = $this->db->prepare("
            SELECT
                c.*,
                ps.name  AS stage_name,
                ps.color AS stage_color,
                ps.is_won_stage,
                u.name   AS assigned_name
            FROM clients c
            LEFT JOIN pipeline_stages ps ON ps.id = c.pipeline_stage_id
            LEFT JOIN users u            ON u.id  = c.assigned_to
            WHERE c.id = :id AND c.is_active = 1 AND c.tenant_id = :tenant_id
            LIMIT 1
        ");
        $stmt->execute([':id' => $id, ':tenant_id' => $this->currentTenantId()]);
        return $stmt->fetch();
    }

    /**
     * Cria um novo cliente no banco.
     *
     * @param  array  $data  Campos do formulário validados
     * @return int    ID do cliente criado
     */
    public function create(array $data): int
    {
        $cols         = implode(', ', self::COLUMNS);
        $placeholders = ':' . implode(', :', self::COLUMNS);

        $stmt = $this->db->prepare("
            INSERT INTO clients (tenant_id, {$cols})
            VALUES (:tenant_id, {$placeholders})
        ");
        $stmt->execute($this->bindClientParams($data) + [
            ':tenant_id' => $this->currentTenantId(),
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Atualiza os dados de um cliente existente.
     */
    public function update(int $id, array $data): bool
    {
        $set = implode(', ', array_map(fn(string $c): string => "{$c} = :{$c}", self::COLUMNS));

        $stmt = $this->db->prepare("
            UPDATE clients SET {$set}
            WHERE id = :id AND tenant_id = :tenant_id
        ");
        $stmt->execute($this->bindClientParams($data) + [
            ':id'        => $id,
            ':tenant_id' => $this->currentTenantId(),
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Soft-delete: marca o cliente como inativo em vez de apagá-lo.
     * Mantém o histórico de interações e tarefas preservado.
     */
    public function softDelete(int $id): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE clients SET is_active = 0 WHERE id = :id AND tenant_id = :tenant_id"
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $this->currentTenantId()]);
        return $stmt->rowCount() > 0;
    }

    public function restore(int $id): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE clients SET is_active = 1 WHERE id = :id AND tenant_id = :tenant_id AND is_active = 0"
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $this->currentTenantId()]);
        return $stmt->rowCount() > 0;
    }

    public function countRemoved(): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM clients WHERE is_active = 0 AND tenant_id = :tenant_id");
        $stmt->execute([':tenant_id' => $this->currentTenantId()]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Clientes removidos, com o ativo que tem o mesmo telefone quando ha um: o
     * cadastro recusa telefone repetido, e restaurar criaria os dois.
     */
    public function findRemoved(): array
    {
        $stmt = $this->db->prepare(
            "SELECT c.id, c.name, c.company, c.email, c.phone, ps.name AS stage_name,
                    a.id AS same_phone_id, a.name AS same_phone_name
             FROM clients c
             LEFT JOIN pipeline_stages ps ON ps.id = c.pipeline_stage_id
             LEFT JOIN clients a ON a.id = (
                 SELECT MIN(o.id) FROM clients o
                 WHERE o.tenant_id = c.tenant_id AND o.is_active = 1 AND o.phone = c.phone
             )
             WHERE c.is_active = 0 AND c.tenant_id = :tenant_id
             ORDER BY c.name, c.id"
        );
        $stmt->execute([':tenant_id' => $this->currentTenantId()]);
        return $stmt->fetchAll();
    }

    /**
     * Atualiza apenas a etapa do funil de um cliente.
     * Chamado via AJAX pelo drag & drop do Kanban.
     */
    public function updateStage(int $clientId, int $stageId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE clients SET pipeline_stage_id = :stage WHERE id = :id AND tenant_id = :tenant_id"
        );
        $stmt->execute([':stage' => $stageId, ':id' => $clientId, ':tenant_id' => $this->currentTenantId()]);
        // zero linhas alteradas tambem e o cliente que ja estava na etapa, movido
        // antes em outra aba.
        return $stmt->rowCount() > 0 || $this->findById($clientId) !== false;
    }

    /**
     * Retorna clientes agrupados por etapa para o Kanban.
     * Estrutura retornada: ['stage_id' => [cliente, cliente, ...], ...]
     */
    public function findGroupedByStage(): array
    {
        $t = $this->currentTenantId();
        $stmt = $this->db->prepare("
            SELECT
                c.id, c.name, c.company, c.deal_value, c.email, c.phone,
                c.pipeline_stage_id,
                u.name AS assigned_name
            FROM clients c
            LEFT JOIN users u ON u.id = c.assigned_to
            WHERE c.is_active = 1
              AND c.tenant_id = :tenant_id
            ORDER BY c.updated_at DESC
        ");
        $stmt->execute([':tenant_id' => $t]);
        $rows = $stmt->fetchAll();

        // Agrupa os clientes por stage_id para montar as colunas do Kanban
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['pipeline_stage_id']][] = $row;
        }
        return $grouped;
    }

    /**
     * Conta clientes por etapa (para o dashboard).
     */
    public function countByStage(): array
    {
        $t = $this->currentTenantId();
        $stmt = $this->db->prepare("
            SELECT ps.name, ps.color, ps.is_won_stage, COUNT(c.id) AS total, COALESCE(SUM(c.deal_value), 0) AS total_value
            FROM pipeline_stages ps
            LEFT JOIN clients c ON c.pipeline_stage_id = ps.id
                AND c.is_active = 1
                AND c.tenant_id = :tenant_id_c
            WHERE ps.tenant_id = :tenant_id_ps
            GROUP BY ps.id, ps.name, ps.color, ps.is_won_stage
            ORDER BY ps.position
        ");
        $stmt->execute([':tenant_id_ps' => $t, ':tenant_id_c' => $t]);
        return $stmt->fetchAll();
    }

    /**
     * Conta clientes por etapa filtrados pelo mês de criação (YYYY-MM).
     * Usado pelo Acompanhamento de Prospecção com histórico mensal.
     */
    public function countByStageAndMonth(string $yearMonth): array
    {
        $t = $this->currentTenantId();
        $stmt = $this->db->prepare("
            SELECT ps.name, ps.color, ps.is_won_stage, COUNT(c.id) AS total, COALESCE(SUM(c.deal_value), 0) AS total_value
            FROM pipeline_stages ps
            LEFT JOIN clients c ON c.pipeline_stage_id = ps.id
                AND c.is_active = 1
                AND c.tenant_id = :tenant_id_c
                AND DATE_FORMAT(c.created_at, '%Y-%m') = :year_month
            WHERE ps.tenant_id = :tenant_id_ps
            GROUP BY ps.id, ps.name, ps.color, ps.is_won_stage
            ORDER BY ps.position
        ");
        $stmt->execute([':tenant_id_c' => $t, ':tenant_id_ps' => $t, ':year_month' => $yearMonth]);
        return $stmt->fetchAll();
    }

    /**
     * Busca cliente ativo pelo telefone (para verificar duplicata).
     */
    public function findByPhone(string $phone): array|bool
    {
        $stmt = $this->db->prepare(
            "SELECT id, name FROM clients WHERE phone = :phone AND is_active = 1 AND tenant_id = :tenant_id LIMIT 1"
        );
        $stmt->execute([':phone' => $phone, ':tenant_id' => $this->currentTenantId()]);
        return $stmt->fetch();
    }

    /**
     * Quem já usa este e-mail. uq_clients_email é UNIQUE global (não por
     * tenant, mesmo padrão de users.email) e vale também para o cliente
     * removido, então os dois casos são conferidos antes do INSERT/UPDATE.
     *
     * @return array{id: int, name: ?string, removed: bool}|null
     *         name null quando o cliente é de outra organização
     */
    public function findEmailOwner(string $email): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT id, name, is_active, tenant_id FROM clients WHERE email = :email LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        return [
            'id'      => (int) $row['id'],
            // o nome so sai para a propria organizacao, porque a mensagem de
            // e-mail repetido mostraria um cliente que nao e dela.
            'name'    => (int) $row['tenant_id'] === $this->currentTenantId() ? (string) $row['name'] : null,
            'removed' => (int) $row['is_active'] === 0,
        ];
    }

    /**
     * Normaliza valor monetário para float.
     * - Com vírgula (BR): "60.000,00" ou "60000,00" → remove pontos, troca vírgula
     * - Sem vírgula (JS pré-processou): "60000.00" ou "60000" → usa direto
     */
    public static function parseMoney(string $value): float
    {
        $value = trim($value);
        if ($value === '') return 0.0;

        if (str_contains($value, ',')) {
            // Formato brasileiro: remove separador de milhar, converte decimal
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        }
        // Sem vírgula: já está em formato neutro (ex: "60000.00" ou "60000")
        return (float) $value;
    }

    /**
     * Atualiza apenas o campo notes do cliente.
     *
     * @param  int     $id
     * @param  string  $notes  Conteúdo das notas (pode ser string vazia)
     * @return bool
     */
    public function updateNotes(int $id, string $notes): bool
    {
        $stmt = $this->db->prepare("
            UPDATE clients SET notes = :notes WHERE id = :id AND tenant_id = :tenant_id
        ");
        return $stmt->execute([
            ':notes'     => $notes,
            ':id'        => $id,
            ':tenant_id' => $this->currentTenantId(),
        ]);
    }

    /**
     * Retorna clientes com aniversário hoje (mesmo dia e mês, qualquer ano).
     *
     * @return array  Array de ['id' => int, 'name' => string]
     */
    public function findBirthdaysToday(): array
    {
        $t = $this->currentTenantId();
        $stmt = $this->db->prepare("
            SELECT id, name
            FROM clients
            WHERE is_active = 1
              AND tenant_id = :tenant_id
              AND birth_date IS NOT NULL
              AND MONTH(birth_date) = MONTH(CURDATE())
              AND DAY(birth_date) = DAY(CURDATE())
        ");
        $stmt->execute([':tenant_id' => $t]);
        return $stmt->fetchAll();
    }

}
