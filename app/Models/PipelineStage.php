<?php

namespace App\Models;

use Core\Model;

class PipelineStage extends Model
{
    protected string $table = 'pipeline_stages';

    protected bool $isGlobal = false;

    /**
     * Busca stage por ID dentro do tenant correto.
     */
    public function findById(int $id): array|bool
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM pipeline_stages WHERE id = :id AND tenant_id = :tenant_id LIMIT 1"
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $this->currentTenantId()]);
        return $stmt->fetch();
    }

    /**
     * Deleta stage garantindo que pertence ao tenant.
     */
    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare(
            "DELETE FROM pipeline_stages WHERE id = :id AND tenant_id = :tenant_id"
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $this->currentTenantId()]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Retorna todas as etapas ordenadas pela posição (coluna do Kanban).
     */
    public function findAllOrdered(): array
    {
        $t = $this->currentTenantId();
        $stmt = $this->db->prepare(
            "SELECT * FROM pipeline_stages WHERE tenant_id = :t ORDER BY position ASC"
        );
        $stmt->execute([':t' => $t]);
        return $stmt->fetchAll();
    }

    /**
     * Cria uma nova etapa no funil.
     */
    public function create(array $data): int
    {
        $t = $this->currentTenantId();
        // Descobre qual é a maior posição atual para colocar a nova etapa no final
        $maxPos = $this->db->prepare(
            "SELECT COALESCE(MAX(position), 0) FROM pipeline_stages WHERE tenant_id = :t"
        );
        $maxPos->execute([':t' => $t]);
        $pos = (int) $maxPos->fetchColumn();

        $stmt = $this->db->prepare(
            "INSERT INTO pipeline_stages (name, color, position, tenant_id) VALUES (:name, :color, :position, :t)"
        );
        $stmt->execute([
            ':name'     => $data['name'],
            ':color'    => $data['color'] ?? '#6366f1',
            ':position' => $pos + 1,
            ':t'        => $t,
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Retorna etapas ordenadas com contagem de clientes ativos.
     */
    public function findAllOrderedWithClientCount(): array
    {
        $t = $this->currentTenantId();
        $stmt = $this->db->prepare(
            "SELECT ps.id, ps.name, ps.color, ps.position, ps.is_won_stage, ps.tenant_id,
                    COUNT(c.id) AS client_count
             FROM pipeline_stages ps
             LEFT JOIN clients c ON c.pipeline_stage_id = ps.id AND c.tenant_id = :t2 AND c.is_active = 1
             WHERE ps.tenant_id = :t
             GROUP BY ps.id, ps.name, ps.color, ps.position, ps.is_won_stage, ps.tenant_id
             ORDER BY ps.position ASC"
        );
        $stmt->execute([':t' => $t, ':t2' => $t]);
        return $stmt->fetchAll();
    }

    /**
     * Conta os clientes da etapa, separando os removidos, que nao aparecem em
     * tela nenhuma mas tambem impedem o banco de apagar a etapa.
     *
     * @return array{active: int, removed: int}
     */
    public function countClients(int $stageId): array
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(is_active = 1), 0) AS active, COALESCE(SUM(is_active = 0), 0) AS removed
             FROM clients WHERE pipeline_stage_id = :id AND tenant_id = :t"
        );
        $stmt->execute([':id' => $stageId, ':t' => $this->currentTenantId()]);
        $row = $stmt->fetch();
        return ['active' => (int) $row['active'], 'removed' => (int) $row['removed']];
    }

    /**
     * Atualiza o nome e a cor de uma etapa.
     */
    public function update(int $id, array $data): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE pipeline_stages SET name = :name, color = :color WHERE id = :id AND tenant_id = :t"
        );
        $stmt->execute([
            ':name' => $data['name'],
            ':color' => $data['color'],
            ':id'   => $id,
            ':t'    => $this->currentTenantId(),
        ]);
        // zero linhas alteradas tambem e o caso de quem salvou sem mudar nada.
        return $stmt->rowCount() > 0 || $this->findById($id) !== false;
    }

    /**
     * Move a etapa uma posição para cima ou para baixo trocando com a vizinha.
     */
    public function movePosition(int $id, string $direction): bool
    {
        if (!in_array($direction, ['up', 'down'], true)) {
            return false;
        }

        $t = $this->currentTenantId();

        // Busca a etapa atual (escopo ao tenant)
        $stmt = $this->db->prepare(
            "SELECT id, position FROM pipeline_stages WHERE id = :id AND tenant_id = :t"
        );
        $stmt->execute([':id' => $id, ':t' => $t]);
        $current = $stmt->fetch();

        if (!$current) {
            return false;
        }

        $currentPos = (int) $current['position'];

        // a vizinha e a posicao mais proxima, e nao a de numero ao lado, porque
        // apagar uma etapa deixa um buraco na numeracao.
        $stmt = $this->db->prepare(
            $direction === 'up'
                ? "SELECT id, position FROM pipeline_stages WHERE position < :pos AND tenant_id = :t ORDER BY position DESC LIMIT 1"
                : "SELECT id, position FROM pipeline_stages WHERE position > :pos AND tenant_id = :t ORDER BY position ASC LIMIT 1"
        );
        $stmt->execute([':pos' => $currentPos, ':t' => $t]);
        $neighbor = $stmt->fetch();

        if (!$neighbor) {
            return false;
        }
        $neighborPos = (int) $neighbor['position'];

        // Troca as posições dentro de uma transação (escopo ao tenant)
        try {
            $this->db->beginTransaction();

            $up1 = $this->db->prepare(
                "UPDATE pipeline_stages SET position = :new_pos WHERE id = :id AND tenant_id = :t"
            );
            $up1->execute([':new_pos' => $neighborPos, ':id' => $id, ':t' => $t]);

            $up2 = $this->db->prepare(
                "UPDATE pipeline_stages SET position = :old_pos WHERE id = :neighbor_id AND tenant_id = :t"
            );
            $up2->execute([':old_pos' => $currentPos, ':neighbor_id' => $neighbor['id'], ':t' => $t]);

            $this->db->commit();
            return true;
        } catch (\Throwable) {
            $this->db->rollBack();
            return false;
        }
    }

    /**
     * Marca ou desmarca uma etapa como "etapa de venda fechada" (FRAG-03).
     */
    public function setWonStage(int $id, bool $isWon): bool
    {
        $t = $this->currentTenantId();
        try {
            $this->db->beginTransaction();

            if ($isWon) {
                // Limpa todas as etapas do tenant (exclusividade mútua)
                $clear = $this->db->prepare(
                    'UPDATE pipeline_stages SET is_won_stage = 0 WHERE tenant_id = :t'
                );
                $clear->execute([':t' => $t]);
            }

            // Define a etapa alvo
            $set = $this->db->prepare(
                'UPDATE pipeline_stages SET is_won_stage = :is_won WHERE id = :id AND tenant_id = :t'
            );
            $set->execute([':is_won' => $isWon ? 1 : 0, ':id' => $id, ':t' => $t]);

            $this->db->commit();
            return true;
        } catch (\Throwable) {
            $this->db->rollBack();
            return false;
        }
    }
}
