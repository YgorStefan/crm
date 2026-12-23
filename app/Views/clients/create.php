<?php
// Variáveis injetadas pelo Controller::render() via extract($data)
$stages     = $stages ?? [];
$users      = $users ?? [];
$csrf_token = $csrf_token ?? '';
// o que foi digitado antes de uma recusa do servidor; vazio no cadastro que esta comecando
$typed      = $typed ?? [];
$typedStage = array_values(array_filter($stages, fn($s) => $s['id'] == ($typed['pipeline_stage_id'] ?? '')));
$assignedTo = $typed['assigned_to'] ?? ($_SESSION['user']['id'] ?? 0);

$_jsV = static fn(string $f): string => is_file(__DIR__ . '/../../../public/assets/js/' . $f)
    ? (string) filemtime(__DIR__ . '/../../../public/assets/js/' . $f) : '0';
$pageScripts = '<script nonce="' . CSP_NONCE . '" defer src="' . APP_URL . '/assets/js/client-form.js?v=' . $_jsV('client-form.js') . '"></script>';
unset($_jsV);
?>
<div class="max-w-4xl mx-auto">
    <div class="flex items-center gap-3 mb-6">
        <a href="<?= APP_URL ?>/clients" class="inline-flex items-center gap-1.5 text-sm font-medium text-gray-500 hover:text-indigo-600 dark:text-zinc-400 dark:hover:text-indigo-400 bg-gray-100 hover:bg-indigo-50 dark:bg-zinc-800 dark:hover:bg-indigo-900/30 px-3 py-1.5 rounded-lg transition-all">
            ↩ Voltar
        </a>
        <h3 class="text-2xl font-bold text-gray-800 dark:text-white">Novo Cliente</h3>
    </div>

    <form method="POST" action="<?= APP_URL ?>/clients/store"
        data-crm-widget="client-form" data-mode="create"
        class="bg-white dark:bg-zinc-900 rounded-xl shadow-sm border border-gray-100 dark:border-zinc-800 overflow-hidden">
        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">

        <!-- Seção: Dados Pessoais -->
        <div class="px-6 py-5 border-b border-gray-100 dark:border-zinc-800">
            <h4 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide mb-4">Dados Pessoais</h4>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">

                <div class="md:col-span-2">
                    <label for="name" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">
                        Nome <span class="text-red-500">*</span>
                    </label>
                    <input type="text" id="name" name="name" value="<?= val($typed, 'name') ?>" required
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="Nome completo ou razão social">
                </div>

                <div>
                    <label for="email" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">E-mail</label>
                    <input type="email" id="email" name="email" value="<?= val($typed, 'email') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="contato@empresa.com">
                </div>

                <div>
                    <label for="phone" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Telefone / WhatsApp</label>
                    <input type="text" id="phone" name="phone" value="<?= val($typed, 'phone') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="(11) 99999-9999">
                </div>

                <div>
                    <label for="company" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Empresa</label>
                    <input type="text" id="company" name="company" value="<?= val($typed, 'company') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="Nome da empresa">
                </div>

                <div>
                    <label for="cnpj_cpf" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">CPF / CNPJ</label>
                    <input type="text" id="cnpj_cpf" name="cnpj_cpf" value="<?= val($typed, 'cnpj_cpf') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="000.000.000-00 ou 00.000.000/0001-00">
                </div>

                <div>
                    <label for="birth_date" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Data de Nascimento</label>
                    <input type="text" name="birth_date" value="<?= date_val($typed, 'birth_date') ?>" id="birth_date" maxlength="10"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="DD/MM/AAAA">
                </div>
            </div>
        </div>

        <!-- Seção: Endereço -->
        <div class="px-6 py-5 border-b border-gray-100 dark:border-zinc-800">
            <h4 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide mb-4">Endereço</h4>
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                <div>
                    <label for="zip_code" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">CEP <span id="cep_status" class="text-xs text-indigo-500 font-normal"></span></label>
                    <input type="text" id="zip_code" name="zip_code" value="<?= val($typed, 'zip_code') ?>" maxlength="10"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="00000-000">
                </div>
                <div class="md:col-span-2">
                    <label for="address" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Logradouro</label>
                    <input type="text" id="address" name="address" value="<?= val($typed, 'address') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="Rua, Av., Travessa...">
                </div>
                <div>
                    <label for="address_number" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Número</label>
                    <input type="text" id="address_number" name="address_number" value="<?= val($typed, 'address_number') ?>" maxlength="20"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="123">
                </div>
                <div class="md:col-span-4">
                    <label for="neighborhood" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Bairro</label>
                    <input type="text" name="neighborhood" value="<?= val($typed, 'neighborhood') ?>" id="neighborhood"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="Bairro">
                </div>
                <div class="md:col-span-4">
                    <label for="address_complement" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Complemento</label>
                    <input type="text" id="address_complement" name="address_complement" value="<?= val($typed, 'address_complement') ?>" maxlength="100"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="Apto 42, Bloco B...">
                </div>
                <div class="md:col-span-3">
                    <label for="city" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Cidade</label>
                    <input type="text" id="city" name="city" value="<?= val($typed, 'city') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="São Paulo">
                </div>
                <div>
                    <label for="state" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">UF</label>
                    <select id="state" name="state"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500">
                        <option value="">—</option>
                        <?php foreach (['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'] as $uf): ?>
                            <option value="<?= $uf ?>" <?= ($typed['state'] ?? '') === $uf ? 'selected' : '' ?>><?= $uf ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- Seção: CRM -->
        <div class="px-6 py-5 border-b border-gray-100 dark:border-zinc-800">
            <h4 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide mb-4">Informações Comerciais</h4>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">

                <div>
                    <label for="pipeline_stage_select" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">
                        Etapa do Funil <span class="text-red-500">*</span>
                    </label>
                    <select name="pipeline_stage_id" id="pipeline_stage_select" required
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500">
                        <?php foreach ($stages as $stage): ?>
                            <option value="<?= $stage['id'] ?>"
                                data-venda-fechada="<?= !empty($stage['is_won_stage']) ? '1' : '0' ?>"
                                <?= ($typed['pipeline_stage_id'] ?? '') == $stage['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($stage['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="closed_at_wrapper" <?= empty($typedStage[0]['is_won_stage']) ? 'style="display:none;"' : '' ?>>
                    <label for="closed_at" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Data de Fechamento</label>
                    <input type="text" name="closed_at" value="<?= date_val($typed, 'closed_at') ?>" id="closed_at" maxlength="10"
                        placeholder="DD/MM/AAAA"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500">
                </div>

                <div>
                    <label for="assigned_to" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Responsável</label>
                    <select id="assigned_to" name="assigned_to"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500">
                        <option value="">Sem responsável</option>
                        <?php foreach ($users as $user): ?>
                            <option value="<?= $user['id'] ?>" <?= $user['id'] == $assignedTo ? 'selected' : '' ?>>
                                <?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="deal_value" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Crédito contratado (R$)</label>
                    <input type="text" id="deal_value" name="deal_value" data-mask="currency"
                        value="<?= ($typed['deal_value'] ?? '') !== '' ? number_format(\App\Models\Client::parseMoney($typed['deal_value']), 2, ',', '.') : '' ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="R$ 0,00">
                </div>

                <div>
                    <label for="source_select" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Origem do Lead</label>
                    <select name="source" id="source_select"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500">
                        <option value="">Desconhecida</option>
                        <?php foreach (['Google Ads', 'Indicação', 'LinkedIn', 'Instagram', 'Site Orgânico', 'Evento', 'Lista fria', 'AVA Pro', 'Amigo/Conhecido', 'Outro'] as $src): ?>
                            <option value="<?= $src ?>" <?= ($typed['source'] ?? '') === $src ? 'selected' : '' ?>><?= $src ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="indicacao_wrapper" <?= ($typed['source'] ?? '') !== 'Indicação' ? 'style="display:none;"' : '' ?> class="md:col-span-2">
                    <label for="referido_por" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Nome de quem indicou</label>
                    <input type="text" name="referido_por" value="<?= val($typed, 'referido_por') ?>" id="referido_por"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="Nome da pessoa que indicou">
                </div>

                <div class="md:col-span-2">
                    <label for="notes" class="block text-sm font-medium text-gray-700 dark:text-zinc-300 mb-1">Nota</label>
                    <textarea id="notes" name="notes" rows="3"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:outline-none dark:border-zinc-700 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-500"
                        placeholder="Observações gerais sobre este cliente..."><?= val($typed, 'notes') ?></textarea>
                </div>
            </div>
        </div>

        <!-- Botões -->
        <div class="px-6 py-4 bg-gray-50 dark:bg-zinc-800/30 dark:border-t dark:border-zinc-800 flex justify-end gap-3">
            <a href="<?= APP_URL ?>/clients"
                class="px-4 py-2 border border-gray-300 dark:border-zinc-700 text-gray-700 dark:text-zinc-200 rounded-lg text-sm hover:bg-gray-100 dark:hover:bg-zinc-800 transition-colors">
                Cancelar
            </a>
            <button type="submit"
                class="px-6 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg text-sm transition-colors">
                Salvar Cliente
            </button>
        </div>
    </form>
</div>
