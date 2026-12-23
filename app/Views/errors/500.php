<?php
// o erro pode ter acontecido antes do CspMiddleware, entao o nonce pode nao existir;
// a pagina nao le banco nem sessao, que podem ser justamente o que quebrou.
$safeAppUrl = defined('APP_URL') ? htmlspecialchars(APP_URL, ENT_QUOTES, 'UTF-8') : '';
$nonce      = defined('CSP_NONCE') ? ' nonce="' . htmlspecialchars(CSP_NONCE, ENT_QUOTES, 'UTF-8') . '"' : '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Algo deu errado</title>
    <script<?= $nonce ?>>
        (function() {
            var t = localStorage.getItem('theme');
            if (t === 'dark' || (!t && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
    <link rel="stylesheet" href="<?= $safeAppUrl ?>/assets/css/tailwind.css">
</head>
<body class="bg-gray-50 dark:bg-zinc-950 min-h-screen flex items-center justify-center font-sans transition-colors">
    <div class="text-center px-6">
        <div class="flex justify-center mb-6 text-7xl">
            ⚠️
        </div>
        <h1 class="text-2xl font-bold text-gray-800 dark:text-white mb-2">Algo deu errado</h1>
        <p class="text-sm text-gray-500 dark:text-zinc-400 mb-6">
            O erro foi registrado. Use o botão Voltar do navegador e confira se o que você preencheu ficou salvo antes de enviar de novo.
        </p>
        <a href="<?= $safeAppUrl ?>/dashboard"
           class="inline-block bg-indigo-600 hover:bg-indigo-700 text-white font-medium px-6 py-3 rounded-lg transition-colors">
            ↩ Voltar ao Dashboard
        </a>
    </div>
</body>
</html>
