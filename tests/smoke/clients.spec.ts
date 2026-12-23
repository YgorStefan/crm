import { test, expect, type Page } from '@playwright/test';
import { answerDialogs, login, waitForScreenScripts } from './helpers';

async function createClient(page: Page): Promise<{ id: string; name: string }> {
    const name = `Cliente E2E ${Date.now()}`;
    await page.goto('/clients/create');
    await page.locator('input[name="name"]').fill(name);
    await page.locator('input[name="email"]').fill(`${Date.now()}@e2e-clients.local`);
    await page.locator('input[name="phone"]').fill(`119${String(Date.now()).slice(-8)}`);
    await page.locator('select[name="pipeline_stage_id"]').selectOption({ index: 0 });
    await page.getByRole('button', { name: 'Salvar Cliente' }).click();
    await expect(page).toHaveURL(/\/clients\/\d+$/);
    return { id: page.url().split('/').pop()!, name };
}

async function kanbanClientUrl(page: Page): Promise<string> {
    await page.goto('/clients?search=' + encodeURIComponent('Cliente E2E Kanban'));
    return (await page.getByRole('link', { name: 'Cliente E2E Kanban', exact: true }).first().getAttribute('href'))!;
}

test.describe('Clientes', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('cria um cliente e o encontra no detalhe e na listagem', async ({ page }) => {
        const uniqueName = `Cliente E2E ${Date.now()}`;
        // Telefone também precisa ser único: ClientController::store() rejeita
        // duplicados (ver "Já existe um cliente cadastrado com este telefone").
        const uniquePhone = `119${String(Date.now()).slice(-8)}`;

        await page.goto('/clients/create');
        await page.locator('input[name="name"]').fill(uniqueName);
        await page.locator('input[name="email"]').fill(`${Date.now()}@e2e-clients.local`);
        await page.locator('input[name="phone"]').fill(uniquePhone);
        await page.locator('select[name="pipeline_stage_id"]').selectOption({ index: 0 });
        await page.getByRole('button', { name: 'Salvar Cliente' }).click();

        // store() redireciona direto para /clients/{id} em caso de sucesso.
        await expect(page).toHaveURL(/\/clients\/\d+$/);
        await expect(page.getByRole('heading', { name: uniqueName })).toBeVisible();

        // a listagem pagina de 25 em 25 por nome, entao sem a busca o cliente novo cai na pagina 2 quando o banco ja tem sobras de outras rodadas.
        await page.goto('/clients?search=' + encodeURIComponent(uniqueName));
        await expect(page.getByRole('link', { name: uniqueName, exact: true })).toBeVisible();
    });

    test('a busca do cep preenche a uf no valor e no rótulo exibido do select', async ({ page }) => {
        let viaCepCalls = 0;
        // o fetch sai do localhost para outra origem, entao a resposta falsa precisa do cabecalho de cors.
        await page.route('https://viacep.com.br/ws/**', async (route) => {
            viaCepCalls++;
            await route.fulfill({
                status: 200,
                headers: { 'Access-Control-Allow-Origin': '*' },
                json: { cep: '80010-000', logradouro: 'Praça Tiradentes', bairro: 'Centro', localidade: 'Curitiba', uf: 'PR' },
            });
        });

        await page.goto('/clients/create');
        await page.locator('#zip_code').fill('80010000');

        await expect(page.locator('input[name="city"]')).toHaveValue('Curitiba');
        await expect(page.locator('#state')).toHaveValue('PR');
        await expect(page.locator('.cs-wrapper:has(#state) .cs-label')).toHaveText('PR');
        expect(viaCepCalls).toBe(1);
    });

    test('lista de clientes carrega com a tabela de resultados', async ({ page }) => {
        await page.goto('/clients');
        await expect(page.locator('table')).toBeVisible();
    });

    test('remover interação pede confirmação: cancelar mantém e aceitar remove', async ({ page }) => {
        const description = `Interação E2E ${Date.now()}`;
        const clientUrl = await kanbanClientUrl(page);
        await page.goto(clientUrl);
        await page.locator('form[action$="/interactions/store"] textarea[name="description"]').fill(description);
        await page.getByRole('button', { name: 'Salvar Interação' }).click();
        await expect(page.getByText('Interação registrada com sucesso!')).toBeVisible();

        const dialogs = answerDialogs(page, [false, true]);
        const row = page.locator('[data-interaction-id]', { hasText: description });
        // o goto espera o load, entao o clique so acontece com os scripts da tela ligados.
        await page.goto(clientUrl);
        await row.locator('.inter-delete-btn').click();
        await expect.poll(() => dialogs).toEqual(['Remover esta interação?']);
        await page.goto(clientUrl);
        await expect(row).toHaveCount(1);

        await row.locator('.inter-delete-btn').click();
        await expect(page.getByText('Interação removida.')).toBeVisible();
        await expect(row).toHaveCount(0);
        expect(dialogs).toEqual(['Remover esta interação?', 'Remover esta interação?']);
    });

    test('remover cliente pede confirmação: cancelar mantém e aceitar remove', async ({ page }) => {
        const client = await createClient(page);
        const dialogs = answerDialogs(page, [false, true]);

        await page.goto(`/clients/${client.id}/edit`);
        await page.getByRole('button', { name: 'Remover Cliente' }).click();
        await expect.poll(() => dialogs).toEqual(['Tem certeza que deseja remover este cliente?']);
        await page.goto('/clients?search=' + encodeURIComponent(client.name));
        await expect(page.getByRole('link', { name: client.name, exact: true })).not.toHaveCount(0);

        await page.goto(`/clients/${client.id}/edit`);
        await page.getByRole('button', { name: 'Remover Cliente' }).click();
        await expect(page.getByText('Cliente removido com sucesso.')).toBeVisible();
        await page.goto('/clients?search=' + encodeURIComponent(client.name));
        await expect(page.getByRole('link', { name: client.name, exact: true })).toHaveCount(0);
        expect(dialogs).toHaveLength(2);
    });

    test('a nota se escreve, se edita e se apaga direto na ficha', async ({ page }) => {
        const client = await createClient(page);
        const dialogs = answerDialogs(page, [true]);
        const card = page.locator('#notes-card');
        const add = card.getByRole('button', { name: 'Adicionar nota' });
        await page.goto(`/clients/${client.id}`);
        await expect(card.getByTitle('Editar Nota')).toBeHidden();

        await add.click();
        await card.locator('textarea').fill('   ');
        await card.getByRole('button', { name: 'Salvar' }).click();
        await expect(add).toBeVisible();

        await add.click();
        await card.locator('textarea').fill('rascunho');
        await card.getByRole('button', { name: 'Cancelar' }).click();
        await expect(add).toBeVisible();
        await expect(card).not.toContainText('rascunho');

        await add.click();
        await expect(card.locator('textarea')).toHaveValue('');
        await card.locator('textarea').fill('Prefere contato à tarde');
        await card.getByRole('button', { name: 'Salvar' }).click();
        await expect(card.locator('#notes-text')).toHaveText('Prefere contato à tarde');
        await expect(add).toBeHidden();

        await page.reload();
        await expect(card.locator('#notes-text')).toHaveText('Prefere contato à tarde');
        await card.getByTitle('Editar Nota').click();
        await card.locator('textarea').fill('Prefere contato cedo');
        await card.getByRole('button', { name: 'Salvar' }).click();
        await expect(card.locator('#notes-text')).toHaveText('Prefere contato cedo');

        await card.getByTitle('Excluir Nota').click();
        await expect(add).toBeVisible();
        await expect(card.getByTitle('Editar Nota')).toBeHidden();
        expect(dialogs).toEqual(['Excluir a nota deste cliente?']);
        await page.reload();
        await expect(add).toBeVisible();
    });

    test('cadastro recusado volta preenchido, e a máscara segue valendo', async ({ page }) => {
        const existing = await createClient(page);
        await page.goto(`/clients/${existing.id}/edit`);
        const phone = await page.locator('input[name="phone"]').inputValue();

        await page.goto('/clients/create');
        await page.locator('input[name="name"]').fill('Cliente E2E Repetido');
        await page.locator('input[name="phone"]').fill(phone);
        await page.locator('input[name="birth_date"]').fill('29022000');
        await page.locator('input[name="deal_value"]').fill('123456');
        await page.locator('textarea[name="notes"]').fill('Texto que não pode se perder');
        await page.getByRole('button', { name: 'Salvar Cliente' }).click();

        await expect(page.locator('#flashMsg')).toContainText('Já existe um cliente cadastrado com este telefone');
        await expect(page.locator('input[name="name"]')).toHaveValue('Cliente E2E Repetido');
        await expect(page.locator('input[name="birth_date"]')).toHaveValue('29/02/2000');
        await expect(page.locator('input[name="deal_value"]')).toHaveValue(/1\.234,56$/);
        await expect(page.locator('textarea[name="notes"]')).toHaveValue('Texto que não pode se perder');

        await page.locator('input[name="phone"]').fill(`119${String(Date.now()).slice(-8)}`);
        await page.getByRole('button', { name: 'Salvar Cliente' }).click();
        await expect(page).toHaveURL(/\/clients\/\d+$/);
        await expect(page.locator('main')).toContainText('1.234,56');
    });

    test('cnpj com letras se digita, se grava, aparece na ficha e se busca', async ({ page }) => {
        const doc = page.locator('input[name="cnpj_cpf"]');
        const name = `Cliente E2E Letras ${Date.now()}`;
        await page.goto('/clients/create');

        for (const [typed, shown] of [
            ['11122233396', '111.222.333-96'],
            ['12abc34501de35', '12.ABC.345/01DE-35'],
            ['12.ABC.345/01DE-35', '12.ABC.345/01DE-35'],
            ['00000000000191', '00.000.000/0001-91'],
            ['12ABC34501DEX3Y59', '12.ABC.345/01DE-35'],
        ]) {
            await doc.fill('');
            await doc.pressSequentially(typed);
            await expect(doc).toHaveValue(shown);
        }

        for (const [pasted, shown] of [
            ['CPF: 111.222.333-96', '111.222.333-96'],
            ['cnpj 12.abc.345/01de-35', '12.ABC.345/01DE-35'],
            ['CPF12345000188', 'CP.F12.345/0001-88'],
        ]) {
            await doc.fill(pasted);
            await expect(doc).toHaveValue(shown);
        }

        await page.locator('input[name="name"]').fill(name);
        await doc.fill('12.ABC.345/01DE-36');
        await page.getByRole('button', { name: 'Salvar Cliente' }).click();
        await expect(page.locator('#flashMsg')).toContainText('CPF ou CNPJ inválido');
        await expect(page.locator('input[name="name"]')).toHaveValue(name);
        await expect(doc).toHaveValue('12.ABC.345/01DE-36');

        await doc.fill('12.ABC.345/01DE-35');
        await page.getByRole('button', { name: 'Salvar Cliente' }).click();
        await expect(page).toHaveURL(/\/clients\/\d+$/);
        await expect(page.locator('main')).toContainText('12.ABC.345/01DE-35');

        await page.getByRole('link', { name: /Editar/ }).first().click();
        await page.waitForLoadState('load');
        await page.getByRole('button', { name: 'Salvar Alterações' }).click();
        await expect(page.locator('main')).toContainText('12.ABC.345/01DE-35');

        await page.goto('/clients?search=' + encodeURIComponent('01de-35'));
        await expect(page.getByRole('link', { name, exact: true })).toBeVisible();
    });

    test('cliente removido volta pela lista de removidos', async ({ page }) => {
        const client = await createClient(page);
        answerDialogs(page, [true]);
        await page.goto(`/clients/${client.id}/edit`);
        await page.getByRole('button', { name: 'Remover Cliente' }).click();
        await expect(page.getByText('Cliente removido com sucesso.')).toBeVisible();

        await page.getByRole('link', { name: /^Removidos \(\d+\)$/ }).click();
        await expect(page).toHaveURL(/\/clients\/removed$/);
        await page.getByRole('button', { name: `Restaurar ${client.name}` }).click();

        await expect(page).toHaveURL(new RegExp(`/clients/${client.id}$`));
        await expect(page.getByText('Cliente restaurado com sucesso.')).toBeVisible();
        await page.goto('/clients/removed');
        await expect(page.getByText(client.name)).toHaveCount(0);
    });

    test('o x do aviso fecha a mensagem na hora', async ({ page }) => {
        // com o relogio parado o aviso nao some sozinho depois de 5s, entao so o clique no x pode tira-lo.
        await page.clock.install();
        await page.clock.pauseAt(Date.now() + 1000);
        await createClient(page);
        await expect(page.locator('#flashMsg')).toContainText('Cliente cadastrado com sucesso!');
        await waitForScreenScripts(page);

        await page.locator('#flashMsg button').click();

        await expect(page.locator('#flashMsg')).toHaveCount(0);
    });
});

test.describe('Clientes / interação rápida da lista', () => {
    // sem fixar o fuso, um ci em utc passaria com o codigo antigo, porque ali o
    // horario de toISOString coincide com o horario local.
    test.use({ timezoneId: 'America/Sao_Paulo' });

    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('a interação rápida abre com a data e a hora locais do navegador', async ({ page }) => {
        // 22:30 em -03:00 ja e o dia seguinte em utc, entao o erro aparece na data e na hora.
        await page.clock.setFixedTime(new Date('2026-11-13T22:30:00-03:00'));
        await page.goto('/clients?search=' + encodeURIComponent('Cliente E2E Kanban'));

        await page.locator('[data-action="open-quick-interaction"]').first().click();

        await expect(page.locator('#modalQuickInteraction')).toBeVisible();
        await expect(page.locator('#qiOccurredAt')).toHaveValue('2026-11-13T22:30');
    });
});
