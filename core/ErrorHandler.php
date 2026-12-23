<?php

declare(strict_types=1);

namespace Core;

use Core\Http\ApiResponse;

/**
 * Resposta e registro do erro que ninguém tratou. Sem isto a produção, que
 * esconde os erros, devolvia uma página 500 em branco e nenhuma linha no log.
 */
final class ErrorHandler
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    // coluna que falta, tabela que falta e banco fora do ar: a mensagem so traz nome
    // de coluna, de tabela ou de servidor, e e ela que diz qual migration nao rodou.
    private const SAFE_DRIVER_CODES = [1054, 1146, 2002];

    // devolvida no estouro de memoria, senao nao sobra espaco nem para montar a resposta.
    // @phpstan-ignore property.onlyWritten (ela so existe para ocupar e devolver memoria)
    private ?string $reserve = null;

    public function __construct(private Logger $logger = new Logger())
    {
    }

    public function register(): void
    {
        $this->reserve = str_repeat(' ', 262144);
        set_exception_handler($this->handleException(...));
        register_shutdown_function($this->handleShutdown(...));
    }

    /**
     * o que vai para o log sobre um erro. a mensagem fica fora porque pode trazer
     * dado de cliente (o valor de um campo repetido no banco) ou token; a classe,
     * o codigo e o lugar bastam, menos nos erros de SAFE_DRIVER_CODES.
     *
     * @return array{exception:class-string, code:int|string, at:string, driver_code?:int|string, message?:string}
     */
    public static function describe(\Throwable $e): array
    {
        $context = ['exception' => $e::class, 'code' => $e->getCode(), 'at' => self::place($e->getFile(), $e->getLine())];
        if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
            $context['driver_code'] = $e->errorInfo[1];
            if (in_array((int) $e->errorInfo[1], self::SAFE_DRIVER_CODES, true)) {
                $context['message'] = $e->getMessage();
            }
        }
        return $context;
    }

    public function handleException(\Throwable $e): void
    {
        $this->report(self::describe($e));
    }

    public function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error === null || ($error['type'] & self::FATAL) === 0) {
            return;
        }
        $this->reserve = null;

        $context = ['fatal' => $error['type'], 'at' => self::place($error['file'], $error['line'])];
        if (!str_starts_with($error['message'], 'Uncaught')) {
            $context['message'] = $error['message'];
        }
        $this->report($context);
    }

    /** @param array<string, mixed> $context */
    private function report(array $context): void
    {
        $path = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
        $this->logger->error('[ErrorHandler] ' . ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . $path, $context + [
            'user_id' => (int) ($_SESSION['user']['id'] ?? 0),
        ]);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        // com parte da tela ja enviada nao da mais para trocar a resposta.
        if (headers_sent()) {
            return;
        }

        http_response_code(500);
        if (self::wantsJson($path)) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(ApiResponse::error('Erro inesperado no servidor. Tente de novo em instantes.'), JSON_UNESCAPED_UNICODE);
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        require VIEW_PATH . DS . 'errors' . DS . '500.php';
    }

    private static function wantsJson(string $path): bool
    {
        return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || str_contains($path, '/api/');
    }

    private static function place(string $file, int $line): string
    {
        return str_replace([ROOT_PATH . DS, '\\'], ['', '/'], $file) . ':' . $line;
    }
}
