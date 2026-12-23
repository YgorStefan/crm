<?php
// roda num processo proprio porque o erro fatal e o tratador encerram o php, o
// que levaria o phpunit junto. as opcoes imitam a producao: nada na tela.
[, $logDir, $falha] = $argv;

ini_set('display_errors', '0');
error_reporting(0);

define('DS', DIRECTORY_SEPARATOR);
define('ROOT_PATH', dirname(__DIR__, 2));
define('VIEW_PATH', ROOT_PATH . DS . 'app' . DS . 'Views');
define('APP_URL', 'http://localhost/crm/public');
require ROOT_PATH . '/core/Logger.php';
require ROOT_PATH . '/core/Http/ApiResponse.php';
require ROOT_PATH . '/core/ErrorHandler.php';

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI']    = $falha === 'ajax' ? '/api/tasks/7?token=segredo-da-url' : '/clients/store?token=segredo-da-url';
$_SESSION = ['user' => ['id' => 42]];

(new Core\ErrorHandler(new Core\Logger($logDir)))->register();
// depois do register, porque o status do erro fatal so sai na finalizacao dele.
register_shutdown_function(static function (): void {
    echo "\n[status=" . http_response_code() . ']';
});

if ($falha === 'fatal') {
    ini_set('memory_limit', '8M');
    $lixo = [];
    while (true) {
        $lixo[] = str_repeat('x', 1_000_000);
    }
}
if ($falha === 'no-meio-da-tela') {
    ob_start();
    echo 'pedaco da tela que quebrou';
}
throw new RuntimeException('segredo-da-excecao', 7);
