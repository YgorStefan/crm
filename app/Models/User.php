<?php
// Responsável por TODAS as interações com a tabela `users`.
// Herda os métodos genéricos de Core\Model (findById, delete...).

namespace App\Models;

use Core\Model;

class User extends Model
{
    // Define a tabela que este model gerencia
    protected string $table = 'users';

    /**
     * Busca um usuário pelo endereço de e-mail.
     * Usado no processo de login para localizar o registro antes
     * de verificar a senha com password_verify().
     *
     * @param  string       $email
     * @return array|false  Dados do usuário ou false se não encontrado
     */
    public function findByEmail(string $email): array|bool
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM users WHERE email = :email AND is_active = 1 LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        return $stmt->fetch();
    }

    /**
     * O que a sessão guarda do usuário. auth_mark muda junto com a senha, e o
     * AuthMiddleware encerra a sessão em que ela não confere mais.
     *
     * @param  array<string, mixed>  $user  linha completa de users
     * @return array{id: int, name: string, email: string, role: string, password_must_change: bool, auth_mark: string}
     */
    public static function sessionData(array $user): array
    {
        return [
            'id'                   => (int) $user['id'],
            'name'                 => (string) $user['name'],
            'email'                => (string) $user['email'],
            'role'                 => (string) $user['role'],
            // AuthMiddleware usa esta flag para forçar a troca de senha antes de
            // liberar qualquer outra rota.
            'password_must_change' => !empty($user['password_must_change']),
            // resumo do hash, e nao o proprio, que nao precisa ir para o arquivo de sessao.
            'auth_mark'            => hash('sha256', (string) $user['password_hash']),
        ];
    }

    /**
     * Id de quem já usa este e-mail. uq_users_email é UNIQUE global e vale
     * também para o usuário desativado, que o findByEmail() do login não vê.
     */
    public function emailOwnerId(string $email): ?int
    {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Cria um novo usuário no banco de dados.
     * A senha já deve vir com hash aplicado pelo Controller
     * (usando password_hash($senha, PASSWORD_BCRYPT)).
     *
     * @param  array  $data  ['name', 'email', 'password_hash', 'role']
     * @return int    ID do usuário criado
     */
    public function create(array $data): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO users (tenant_id, name, email, password_hash, role)
            VALUES (:tenant_id, :name, :email, :password_hash, :role)
        ");
        $stmt->execute([
            ':tenant_id' => $this->currentTenantId(),
            ':name' => $data['name'],
            ':email' => $data['email'],
            ':password_hash' => $data['password_hash'],
            ':role' => $data['role'] ?? 'seller',
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Atualiza os dados de um usuário existente.
     * O campo password_hash só é atualizado se for enviado no array $data.
     *
     * @param  int    $id
     * @param  array  $data  Campos a atualizar
     * @return bool
     */
    public function update(int $id, array $data): bool
    {
        $fields = ['name', 'email', 'role', 'is_active', 'password_must_change'];
        $setClauses = [];
        $params = [':id' => $id];

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $setClauses[] = "{$field} = :{$field}";
                $params[":{$field}"] = $data[$field];
            }
        }

        // Senha só atualizada se explicitamente fornecida
        if (!empty($data['password_hash'])) {
            $setClauses[] = "password_hash = :password_hash";
            $params[':password_hash'] = $data['password_hash'];
        }

        if (empty($setClauses)) {
            return false;
        }

        $sql = "UPDATE users SET " . implode(', ', $setClauses) . " WHERE id = :id AND tenant_id = :tenant_id";
        $params[':tenant_id'] = $this->currentTenantId();
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /**
     * Retorna todos os usuários ativos (para dropdowns de "responsável").
     *
     * @return array
     */
    public function findAllActive(): array
    {
        $t = $this->currentTenantId();
        $stmt = $this->db->prepare(
            "SELECT id, name, email, role FROM users WHERE is_active = 1 AND tenant_id = :tenant_id ORDER BY name"
        );
        $stmt->execute([':tenant_id' => $t]);
        return $stmt->fetchAll();
    }
}
