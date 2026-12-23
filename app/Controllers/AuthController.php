<?php
// Gerencia todo o fluxo de login e logout:
//   loginForm() → exibe o formulário
//   login()     → valida credenciais e cria a sessão
//   logout()    → destrói a sessão

namespace App\Controllers;

use Core\Controller;
use Core\Middleware\CsrfMiddleware;
use App\Models\User;

class AuthController extends Controller
{
    // hash de uma senha sorteada e descartada, com o mesmo custo dos hashes de
    // verdade, para o e-mail sem conta demorar o mesmo que a senha errada.
    private const UNKNOWN_USER_HASH = '$2y$12$DquaMZ90ZPmUGW/nVzcmR.vww6CWAN9VGODK3Ntb5I81cKinoOrqq';

    public function __construct(
        private User $users = new User(),
    ) {}

    /**
     * Exibe o formulário de login; redireciona para o dashboard se já autenticado.
     *
     * @return void
     */
    public function loginForm(array $params = []): void
    {
        // Usuário já autenticado? Vai direto ao dashboard
        if (!empty($_SESSION['user']['id'])) {
            $this->redirect('/dashboard');
        }

        $flashError = null;
        if (!empty($_SESSION['flash']) && $_SESSION['flash']['type'] === 'error') {
            $flashError = $_SESSION['flash']['message'];
            unset($_SESSION['flash']);
        }

        $this->render('auth/login', [
            'title' => 'Login — ' . APP_NAME,
            'csrf_token' => CsrfMiddleware::getToken(),
            'timeout' => isset($_GET['timeout']),
            'ended' => isset($_GET['ended']),
            'error' => $flashError,
        ], 'blank');
    }

    /**
     * Fluxo de segurança:
     *   1. Valida campos obrigatórios
     *   2. Busca usuário por e-mail (não revela se o e-mail existe)
     *   3. Verifica senha com password_verify() (timing-safe)
     *   4. Regenera o ID de sessão (previne Session Fixation)
     *   5. Popula $_SESSION['user'] e redireciona
     */
    public function login(array $params = []): void
    {
        $raw   = trim($_POST['email'] ?? '');
        $email = filter_var($raw, FILTER_VALIDATE_EMAIL) ? $raw : '';
        $password = $_POST['password'] ?? '';

        // Validação básica de campos
        if (empty($email) || empty($password)) {
            $this->render('auth/login', [
                'title' => 'Login — ' . APP_NAME,
                'csrf_token' => CsrfMiddleware::getToken(),
                'error' => 'Preencha o e-mail e a senha.',
            ], 'blank');
            return;
        }

        $user = $this->users->findByEmail($email);

        // Sempre chamamos password_verify(), mesmo sem usuário, para evitar
        // que um atacante meça diferenças de tempo de resposta e
        // descubra se um e-mail está ou não cadastrado.
        $passwordValid = password_verify($password, $user['password_hash'] ?? self::UNKNOWN_USER_HASH);

        if (!$user || !$passwordValid) {
            $this->render('auth/login', [
                'title' => 'Login — ' . APP_NAME,
                'csrf_token' => CsrfMiddleware::getToken(),
                'error' => 'E-mail ou senha incorretos.',
            ], 'blank');
            return;
        }

        // --- Sessão segura ---
        // session_regenerate_id(true) cria um NOVO ID de sessão e deleta o antigo.
        // Isso impede ataques de Session Fixation, onde o atacante força
        // o usuário a usar um ID de sessão pré-definido.
        session_regenerate_id(true);

        // Popula a sessão com os dados necessários em toda a aplicação
        $_SESSION['user'] = User::sessionData($user);
        $_SESSION['tenant_id']     = (int) $user['tenant_id'];
        $_SESSION['last_activity'] = time();

        // Redireciona para a URL que o usuário tentou acessar antes do login,
        // ou para o dashboard se não houver URL salva
        $savedRedirect = $_SESSION['redirect_after_login'] ?? '';
        unset($_SESSION['redirect_after_login']);

        // Valida que o redirect é um path interno (começa com APP_URL ou é relativo)
        $redirect = APP_URL . '/dashboard';
        if ($savedRedirect !== '') {
            $appUrlBase = rtrim(APP_URL, '/');
            if (str_starts_with($savedRedirect, $appUrlBase . '/')) {
                $redirect = $savedRedirect;
            } elseif (str_starts_with($savedRedirect, '/') && !str_starts_with($savedRedirect, '//')) {
                $redirect = $appUrlBase . $savedRedirect;
            }
        }

        header('Location: ' . $redirect);
        exit;
    }

    /**
     *   1. Limpa todas as variáveis de sessão
     *   2. Apaga o cookie de sessão do navegador
     *   3. Destrói os dados da sessão no servidor
     */
    public function logout(array $params = []): void
    {
        // Remove todas as variáveis da sessão
        $_SESSION = [];

        // Apaga o cookie de sessão no navegador do usuário
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,  // data no passado = expira imediatamente
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        // Destrói os dados da sessão no servidor
        session_destroy();

        header('Location: ' . APP_URL . '/login');
        exit;
    }
}
