<?php
// Variáveis injetadas pelo Controller::render()
$clients    = $clients ?? [];
$csrf_token = $csrf_token ?? '';
?>
<div class="flex items-center gap-3 mb-2">
    <a href="<?= APP_URL ?>/clients" class="inline-flex items-center gap-1.5 text-sm font-medium text-gray-500 hover:text-indigo-600 dark:text-zinc-400 dark:hover:text-indigo-400 bg-gray-100 hover:bg-indigo-50 dark:bg-zinc-800 dark:hover:bg-indigo-900/30 px-3 py-1.5 rounded-lg transition-all">
        ↩ Voltar
    </a>
    <h3 class="text-xl font-bold text-gray-800 dark:text-white">Clientes removidos</h3>
</div>
<p class="text-sm text-gray-500 dark:text-zinc-400 mb-4">Restaurar devolve a ficha com as notas, as interações, as cotas e as tarefas.</p>

<div class="bg-white dark:bg-zinc-900 rounded-xl shadow-sm border border-gray-100 dark:border-zinc-800 overflow-hidden">
    <?php if (empty($clients)): ?>
    <p class="text-center py-16 text-gray-500 dark:text-zinc-400">Nenhum cliente removido.</p>
    <?php else: ?>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 dark:bg-zinc-800/50 border-b border-gray-200 dark:border-zinc-700">
                <tr>
                    <th class="text-left px-4 py-3 font-semibold text-gray-600 dark:text-zinc-400">Nome</th>
                    <th class="text-left px-4 py-3 font-semibold text-gray-600 dark:text-zinc-400 hidden md:table-cell">Contato</th>
                    <th class="text-left px-4 py-3 font-semibold text-gray-600 dark:text-zinc-400 hidden md:table-cell">Etapa</th>
                    <th class="px-4 py-3"><span class="sr-only">Ações</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-zinc-800">
                <?php foreach ($clients as $client): ?>
                <tr>
                    <td class="px-4 py-3">
                        <span class="font-medium text-gray-800 dark:text-white"><?= val($client, 'name') ?></span>
                        <?php if (!empty($client['company'])): ?>
                        <p class="text-xs text-gray-500 dark:text-zinc-400"><?= val($client, 'company') ?></p>
                        <?php endif; ?>
                        <?php if (!empty($client['same_phone_id'])): ?>
                        <p class="text-xs text-yellow-800 dark:text-yellow-300 mt-1">
                            Mesmo telefone de
                            <a href="<?= APP_URL ?>/clients/<?= (int) $client['same_phone_id'] ?>" class="font-medium underline"><?= val($client, 'same_phone_name') ?></a>,
                            que está ativo.
                        </p>
                        <?php endif; ?>
                    </td>
                    <td class="px-4 py-3 text-gray-500 dark:text-zinc-400 hidden md:table-cell">
                        <?php if (!empty($client['email'])): ?>
                        <div><?= val($client, 'email') ?></div>
                        <?php endif; ?>
                        <?php if (!empty($client['phone'])): ?>
                        <div class="text-xs"><?= htmlspecialchars((string) format_phone($client['phone']), ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="px-4 py-3 text-gray-600 dark:text-zinc-400 whitespace-nowrap hidden md:table-cell"><?= val($client, 'stage_name') ?></td>
                    <td class="px-4 py-3 text-right">
                        <form method="POST" action="<?= APP_URL ?>/clients/<?= (int) $client['id'] ?>/restore">
                            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" aria-label="Restaurar <?= val($client, 'name') ?>"
                                class="inline-flex items-center justify-center px-4 h-9 bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg text-sm transition-colors whitespace-nowrap">
                                Restaurar
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
