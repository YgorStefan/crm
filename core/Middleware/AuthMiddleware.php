<?php
// Middleware executado ANTES de qualquer rota protegida.
// Se o usuário não estiver logado, redireciona para /login.

namespace Core\Middleware;

use App\Models\User;

class AuthMiddleware
{
    /**
     * Verifica se existe uma sessão de usuário válida.
     * A sessão é criada em AuthController::login() quando as
     * credenciais são verificadas com password_verify().
     * Se não existir (usuário não logado), redireciona para /login.
     */
    public function handle(): void
    {
        // Inicia a sessão se ainda não foi iniciada
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        // Verifica se a chave 'user' existe na sessão
        // (populada pelo AuthController após login bem-sucedido)
        if (empty($_SESSION['user']['id'])) {
            // Salva apenas o path relativo (sem o prefixo do APP_URL) para
            // evitar duplicação quando AuthController concatenar APP_URL novamente.
            $uri = strtok($_SERVER['REQUEST_URI'], '?');
            $basePath = parse_url(APP_URL, PHP_URL_PATH) ?? '';
            if ($basePath !== '' && str_starts_with($uri, $basePath)) {
                $uri = substr($uri, strlen($basePath));
            }
            $path = '/' . ltrim($uri, '/');
            // Rotas de API não são destino pós-login: fetches de background
            // deslogados (ex.: notifications.js) poisonariam o redirect e o
            // usuário cairia num JSON cru após o próximo login.
            if (!str_starts_with($path, '/api/')) {
                $_SESSION['redirect_after_login'] = $path;
            }

            // Redireciona para a página de login
            $this->redirect(APP_URL . '/login');
            return;
        }

        // Verifica inatividade por timeout
        $timeout = SESSION_LIFETIME;
        if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
            // Sessão expirada: destrói tudo e redireciona
            $this->destroySession();
            $this->redirect(APP_URL . '/login?timeout=1');
            return;
        }

        // o login vale enquanto o usuario existir, estiver ativo e com a mesma
        // senha. sem esta leitura, quem fosse desativado ou rebaixado seguia com o
        // acesso antigo enquanto a aba ficasse aberta, e um admin desativado podia
        // ate se reativar.
        $user = $this->currentUser((int) $_SESSION['user']['id']);
        $mark = (string) ($_SESSION['user']['auth_mark'] ?? '');
        if ($user === null || !hash_equals($user['auth_mark'], $mark)) {
            $this->destroySession();
            $this->redirect(APP_URL . '/login?ended=1');
            return;
        }
        $_SESSION['user'] = $user;

        // Atualiza o timestamp de última atividade
        $_SESSION['last_activity'] = time();

        // Forçar troca de senha se flag ativa
        // Exceção: o próprio /profile/change-password e /logout não são bloqueados
        if (!empty($_SESSION['user']['password_must_change'])) {
            $uri = strtok($_SERVER['REQUEST_URI'], '?');
            $basePath = parse_url(APP_URL, PHP_URL_PATH) ?? '';
            $path = ($basePath !== '' && str_starts_with($uri, $basePath))
                ? substr($uri, strlen($basePath))
                : $uri;
            $allowed = ['/profile/change-password', '/logout'];
            if (!in_array('/' . ltrim($path, '/'), $allowed, true)) {
                $this->redirect(APP_URL . '/profile/change-password');
            }
        }
    }

    /**
     * Dados atuais do usuário da sessão, ou null se ele não existe mais na
     * organização ou está desativado. Método próprio para os testes que não
     * usam banco.
     *
     * @return array{id: int, name: string, email: string, role: string, password_must_change: bool, auth_mark: string}|null
     */
    protected function currentUser(int $id): ?array
    {
        if (!isset($_SESSION['tenant_id'])) {
            return null;
        }
        $user = (new User())->findById($id);
        return is_array($user) && (int) $user['is_active'] === 1 ? User::sessionData($user) : null;
    }

    /**
     * Extraído em método próprio (em vez de header()+exit inline) para
     * permitir testes de integração: em testes, uma subclasse sobrescreve
     * este método para capturar o destino sem encerrar o processo do PHPUnit.
     */
    protected function redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }

    /**
     * Também extraído (mesmo motivo do redirect() acima): em testes, uma
     * subclasse sobrescreve este método para não destruir de fato a sessão
     * real do processo do PHPUnit, que é compartilhada entre os testes.
     */
    protected function destroySession(): void
    {
        session_unset();
        session_destroy();
    }
}
