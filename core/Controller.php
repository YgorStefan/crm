<?php
// core/Controller.php — Classe Base para todos os Controllers
// Fornece métodos utilitários usados por todos os controllers:
//   - render()    → carrega uma View com dados
//   - redirect()  → redireciona para outra URL
//   - json()      → retorna resposta JSON (para AJAX)
//   - flash()     → mensagens de sucesso/erro via sessão

namespace Core;

use Core\Http\ApiResponse;

abstract class Controller
{
    /**
     * Renderiza uma View passando variáveis para ela.
     * Usa uma closure para injetar as chaves do array $data como variáveis
     * locais no escopo da view de forma segura (sem extract()).
     * @param  string  $view   Caminho relativo à pasta Views/ (sem .php)
     * @param  array   $data   Dados a serem disponibilizados como variáveis na view
     * @param  string  $layout Layout padrão (usa 'main' se não especificado)
     */
    protected function render(string $view, array $data = [], string $layout = 'main'): void
    {
        // Caminho absoluto do arquivo de view
        $viewFile = VIEW_PATH . DS . str_replace('/', DS, $view) . '.php';

        if (!file_exists($viewFile)) {
            throw new \RuntimeException("View não encontrada: {$viewFile}");
        }

        // Closure segura que injeta variáveis do array $data no escopo da view
        // sem contaminar $this nem usar extract() (que poderia sobrescrever propriedades
        // do Controller via variáveis como $this ou propriedades mágicas).
        $pageScripts = '';
        $renderView = function(string $__viewFile, array $__data) use (&$pageScripts) {
            foreach ($__data as $__k => $__v) { $$__k = $__v; }
            unset($__k, $__v);
            ob_start();
            require $__viewFile;
            return ob_get_clean();
        };
        $content = $renderView($viewFile, $data);

        // o layout roda no escopo deste metodo, e nao no da view, entao so enxerga
        // o que for repassado aqui; o resto do $data fica de fora para nao
        // sobrescrever $content nem $layoutFile.
        $title = $data['title'] ?? null;

        // Carrega o layout que envolve a view (header + sidebar + footer)
        $layoutFile = VIEW_PATH . DS . 'layouts' . DS . $layout . '.php';
        if (file_exists($layoutFile)) {
            require $layoutFile;
        } else {
            // Se não houver layout, exibe a view diretamente
            echo $content;
        }
    }

    /**
     * Redireciona o navegador para outra URL e encerra a execução.
     *
     * @param  string  $path  Caminho relativo a APP_URL (ex.: '/clients', '/login')
     */
    protected function redirect(string $path): void
    {
        if (str_contains($path, '://') || !str_starts_with($path, '/')) {
            $path = '/dashboard';
        }
        header('Location: ' . APP_URL . $path);
        exit;
    }

    /**
     * Retorna uma resposta em formato JSON.
     * Usado pelas rotas que respondem a requisições AJAX (Fetch API).
     *
     * @param  mixed  $data    Dados a serializar (array, objeto, etc.)
     * @param  int    $status  Código HTTP de resposta (200, 201, 400, 422, 500...)
     */
    protected function json(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /**
     * Armazena uma mensagem flash na sessão para exibir na próxima requisição.
     * Ideal para mostrar "Cliente salvo com sucesso!" após um redirect.
     *
     * @param  string  $type     Tipo de alerta: 'success', 'error', 'warning', 'info'
     * @param  string  $message  Texto da mensagem
     */
    protected function flash(string $type, string $message): void
    {
        $_SESSION['flash'] = ['type' => $type, 'message' => $message];
    }

    /**
     * para pagina publica: quem chega sem cookie nao precisa de sessao, e a
     * que o bootstrap abriu sai sem set-cookie, para nao criar uma a toa.
     */
    protected function withoutNewSession(): void
    {
        if (!isset($_COOKIE[session_name()])) {
            session_destroy();
            header_remove('Set-Cookie');
        }
    }

    /**
     * Detecta requisição AJAX (fetch/XHR) pelo header X-Requested-With
     * ou pelo Accept de JSON.
     */
    protected function isAjax(): bool
    {
        return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }

    /**
     * Verifica se o usuário logado tem o papel exigido.
     * Para requisições JSON/AJAX (ou quando $json = true): responde 403
     * com o shape de ApiResponse::error e encerra.
     * Para requisições HTML: redireciona para /dashboard com flash message.
     *
     * @param  string|array  $roles  Role(s) permitidos: 'admin' ou ['admin', 'seller']
     * @param  bool          $json   Força resposta JSON (endpoints só-AJAX)
     */
    protected function requireRole(string|array $roles, bool $json = false): void
    {
        $roles    = (array) $roles;
        $userRole = $_SESSION['user']['role'] ?? '';

        if (!in_array($userRole, $roles, true)) {
            if ($json || $this->isAjax()) {
                $this->json(ApiResponse::error('Acesso negado.'), 403);
            } else {
                $this->flash('error', 'Acesso negado: você não tem permissão para esta ação.');
                $this->redirect('/dashboard');
            }
        }
    }

    /**
     * Retorna valor do $_POST com trim, sempre como string ('' se ausente).
     * Nenhum encoding é aplicado aqui — htmlspecialchars deve ser feito nas
     * views ao exibir, e o PDO com prepared statements protege o banco.
     *
     * @param  string  $key      Nome do campo
     * @param  string  $default  Valor padrão se o campo não existir
     * @return string
     */
    protected function input(string $key, string $default = ''): string
    {
        return trim((string) ($_POST[$key] ?? $default));
    }

    /**
     * Igual a input(), mas com default null: distingue "campo ausente"
     * de "campo vazio". Use para campos opcionais que viram NULL no banco
     * (datas, FKs) ou quando o caller precisa do valor cru.
     *
     * @param  string  $key
     * @param  mixed   $default  Retornado sem trim quando o campo não existe
     * @return mixed
     */
    protected function inputPost(string $key, mixed $default = null): mixed
    {
        return isset($_POST[$key]) ? trim((string) $_POST[$key]) : $default;
    }

    /** Data no formato YYYY-MM-DD que existe no calendário. */
    protected static function isRealDate(string $value): bool
    {
        // o php aceita 31 de fevereiro e o empurra para marco, entao a data so
        // vale quando sai igual ao que entrou.
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Lê página e itens-por-página da query string, validando contra a lista
     * de limites permitidos e persistindo a escolha em sessão por módulo
     * (chave 'per_page_{module}', para a escolha não vazar entre telas).
     *
     * @param  string  $module  Identificador do módulo (ex.: 'clients')
     * @return array{0: int, 1: int, 2: int}  [page, limit, offset]
     */
    protected function paginate(string $module): array
    {
        $allowedLimits = [15, 25, 50, 100];
        $sessionKey    = 'per_page_' . $module;

        $page = max(1, (int) ($_GET['page'] ?? 1));

        if (!empty($_GET['per_page'])) {
            $requestedLimit = (int) $_GET['per_page'];
            if (in_array($requestedLimit, $allowedLimits, true)) {
                $_SESSION[$sessionKey] = $requestedLimit;
            }
        }
        $limit = isset($_SESSION[$sessionKey]) && in_array((int) $_SESSION[$sessionKey], $allowedLimits, true)
            ? (int) $_SESSION[$sessionKey]
            : 25;

        return [$page, $limit, ($page - 1) * $limit];
    }
}
