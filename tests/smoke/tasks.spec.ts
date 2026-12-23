import { test, expect, type Page } from '@playwright/test';
import { E2E_ASSIGNEE_NAME, login, setE2eAssigneeActive, waitForScreenScripts } from './helpers';

function nextMonthDate(day: number): string {
    const now = new Date();
    const nextMonth = new Date(now.getFullYear(), now.getMonth() + 1, 1);
    return `${nextMonth.getFullYear()}-${String(nextMonth.getMonth() + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

// as mensagens ficam guardadas e o alert e aceito na hora, porque com ele aberto o
// javascript da pagina para e nenhuma verificacao seguinte consegue rodar.
function collectAlerts(page: Page): string[] {
    const messages: string[] = [];
    page.on('dialog', async (dialog) => {
        messages.push(dialog.message());
        await dialog.accept();
    });
    return messages;
}

async function postFromPage(page: Page, path: string, body: Record<string, string> = {}): Promise<boolean> {
    return page.evaluate(async ({ path, body }) => {
        const appUrl = document.querySelector<HTMLMetaElement>('meta[name="app-url"]')!.content;
        const { ok, data } = await (window as any).CRM.api.post(appUrl + path, body);
        return ok && data?.success === true;
    }, { path, body });
}

// o chamador avanca o calendario um mes antes, o que evita colidir com tarefas de outros specs criadas no mes atual.
async function openNewTaskModalOnDay(page: Page, day = 10): Promise<string> {
    const dateStr = nextMonthDate(day);

    // o centro da celula cai no chip de uma tarefa que ja esteja no dia, e clique em
    // evento abre a edicao em vez de disparar dateClick; a faixa do numero do dia nunca tem evento.
    await page.locator(`.fc-daygrid-day[data-date="${dateStr}"] .fc-daygrid-day-top`).click();

    const modalTask = page.locator('#modalTask');
    const modalConflict = page.locator('#modalDayConflict');
    // Ambos os modais existem sempre no DOM (só um fica visível por vez), então
    // `modalTask.or(modalConflict)` resolveria para 2 elementos e violaria o
    // modo estrito do Playwright. Filtramos por `:visible` para casar só o que
    // está de fato exibido no momento.
    await expect(page.locator('#modalTask:visible, #modalDayConflict:visible')).toBeVisible();

    if (await modalConflict.isVisible()) {
        await page.locator('#btnConflictCreate').click();
    }

    await expect(modalTask).toBeVisible();
    return dateStr;
}

// cria a tarefa pelo servidor e abre a edicao dela no calendario do mes seguinte.
async function openEditOfNewTask(page: Page, day: number): Promise<{ id: string; title: string }> {
    const title = `Tarefa E2E ${Date.now()}`;
    expect(await postFromPage(page, '/tasks/store', {
        title, due_date: `${nextMonthDate(day)}T09:00`, priority: 'medium', description: 'Descrição E2E',
    })).toBe(true);

    await page.reload();
    await expect(page.locator('#fc-calendar')).toBeVisible();
    await page.locator('.fc-next-button').click();
    await page.getByText(title).click();
    await expect(page.locator('#modalTaskTitle')).toHaveText('Editar Tarefa');
    await expect(page.locator('#task_title')).toHaveValue(title);
    return { id: await page.locator('#task_id').inputValue(), title };
}

// clica em salvar e devolve os campos que o modal mandou, sem o token de csrf.
async function saveAndCaptureFields(page: Page, taskId: string): Promise<Record<string, string>> {
    const sent = page.waitForRequest((r) => r.url().endsWith(`/tasks/${taskId}/update`) && r.method() === 'POST');
    const answered = page.waitForResponse((r) => r.url().endsWith(`/tasks/${taskId}/update`) && r.request().method() === 'POST');
    await page.locator('#btnSaveTask').click();
    const fields = Object.fromEntries(new URLSearchParams((await sent).postData() ?? '').entries());
    expect((await answered).ok()).toBeTruthy();
    delete fields._csrf_token;
    return fields;
}

async function readTask(page: Page, taskId: string): Promise<Record<string, string>> {
    return page.evaluate(async (id) => {
        const appUrl = document.querySelector<HTMLMetaElement>('meta[name="app-url"]')!.content;
        return (await fetch(appUrl + '/api/tasks/' + id)).json();
    }, taskId);
}

async function openKanbanClientPage(page: Page): Promise<void> {
    await page.goto('/clients?search=' + encodeURIComponent('Cliente E2E Kanban'));
    await page.getByRole('link', { name: 'Cliente E2E Kanban', exact: true }).first().click();
    await expect(page).toHaveURL(/\/clients\/\d+$/);
    await waitForScreenScripts(page);
}

async function selectE2eAssignee(page: Page, selectId: string): Promise<void> {
    const value = await page.locator(`#${selectId} option`, { hasText: E2E_ASSIGNEE_NAME }).getAttribute('value');
    await page.locator(`#${selectId}`).selectOption(value!);
}

// o seed garante admin@crm.local ativo no tenant, entao sempre existe um colega na lista do select.
async function loggedUserAndColega(page: Page, selectId = 'task_assigned_to') {
    const loggedUserId = (await page.locator('meta[name="user-id"]').getAttribute('content'))!;
    const read = async (selector: string) => {
        const option = page.locator(selector).first();
        return { id: (await option.getAttribute('value'))!, name: (await option.textContent())!.trim() };
    };
    return {
        me: await read(`#${selectId} option[value="${loggedUserId}"]`),
        colega: await read(`#${selectId} option:not([value="${loggedUserId}"])`),
    };
}

const DELETE_SERIES_QUESTION =
    'Esta é a primeira tarefa da série, e excluí-la apaga também as outras, inclusive as concluídas. Excluir a série inteira?';

test.describe('Tarefas / Calendário', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
        await page.goto('/tasks');
        await expect(page.locator('#fc-calendar')).toBeVisible();
    });

    test('cria uma tarefa a partir do calendário e a conclui', async ({ page }) => {
        const taskTitle = `Tarefa E2E ${Date.now()}`;

        await page.locator('.fc-next-button').click();
        await openNewTaskModalOnDay(page);
        await expect(page.locator('#modalTaskTitle')).toHaveText('Nova Tarefa');

        await page.locator('#task_title').fill(taskTitle);
        await page.locator('#task_priority').selectOption('high');

        const storePromise = page.waitForResponse(
            (resp) => resp.url().includes('/tasks/store') && resp.request().method() === 'POST',
        );
        await page.locator('#btnSaveTask').click();
        const storeResponse = await storePromise;
        expect(storeResponse.ok()).toBeTruthy();

        await expect(page.locator('#modalTask')).toBeHidden();
        await expect(page.getByText(taskTitle)).toBeVisible();

        // Reabre a tarefa recém-criada pelo evento no calendário e marca como concluída.
        await page.getByText(taskTitle).click();
        await expect(page.locator('#modalTask')).toBeVisible();
        await expect(page.locator('#task_title')).toHaveValue(taskTitle);

        const updatePromise = page.waitForResponse(
            (resp) => /\/tasks\/\d+\/update/.test(resp.url()) && resp.request().method() === 'POST',
        );
        await page.locator('#btnToggleDone').click();
        const updateResponse = await updatePromise;
        expect(updateResponse.ok()).toBeTruthy();

        await expect(page.locator('#modalTask')).toBeHidden();
    });


    test('na visão Mês, clicar no dia abre a nova tarefa às 08:00 daquele dia', async ({ page }) => {
        await page.locator('.fc-next-button').click();
        const dateStr = await openNewTaskModalOnDay(page, 15);

        await expect(page.locator('#modalTaskTitle')).toHaveText('Nova Tarefa');
        await expect(page.locator('#task_due_date')).toHaveValue(`${dateStr}T08:00`);
    });

    test('na visão Dia, clicar num horário abre a nova tarefa com a data e a hora do horário', async ({ page }) => {
        await page.getByRole('button', { name: 'Dia', exact: true }).click();
        await expect(page.locator('.fc-timeGridDay-view')).toBeVisible();
        await page.locator('.fc-next-button').click();
        const day = await page.locator('.fc-timegrid-col[data-date]').first().getAttribute('data-date');

        await page.locator('.fc-timegrid-slot-lane[data-time="14:30:00"]').click();
        await expect(page.locator('#modalTask:visible, #modalDayConflict:visible')).toBeVisible();
        if (await page.locator('#modalDayConflict').isVisible()) {
            await page.locator('#btnConflictCreate').click();
        }

        await expect(page.locator('#modalTaskTitle')).toHaveText('Nova Tarefa');
        await expect(page.locator('#task_due_date')).toHaveValue(`${day}T14:30`);
    });

    test('nova tarefa volta o responsável para o usuário logado depois de editar a de um colega', async ({ page }) => {
        const taskTitle = `Tarefa E2E ${Date.now()}`;
        const { me, colega } = await loggedUserAndColega(page);

        await page.locator('.fc-next-button').click();
        await openNewTaskModalOnDay(page, 12);
        await page.locator('#task_title').fill(taskTitle);
        await page.locator('#task_assigned_to').selectOption(colega.id);
        const storePromise = page.waitForResponse(
            (resp) => resp.url().includes('/tasks/store') && resp.request().method() === 'POST',
        );
        await page.locator('#btnSaveTask').click();
        expect((await storePromise).ok()).toBeTruthy();
        await expect(page.locator('#modalTask')).toBeHidden();

        // recarrega para o select voltar ao estado inicial, assim so a edicao (e nao a criacao acima) pode sujar o responsavel de novo
        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();

        await page.getByText(taskTitle).click();
        await expect(page.locator('#modalTaskTitle')).toHaveText('Editar Tarefa');
        await expect(page.locator('#task_assigned_to')).toHaveValue(colega.id);
        await page.locator('#modalTask button[data-action="close-modal"]').first().click();
        await expect(page.locator('#modalTask')).toBeHidden();

        await openNewTaskModalOnDay(page, 14);
        await expect(page.locator('#modalTaskTitle')).toHaveText('Nova Tarefa');
        await expect(page.locator('#task_assigned_to')).toHaveValue(me.id);
    });

    test('nova tarefa volta o responsável escolhido à mão sem salvar, no valor e no rótulo exibido', async ({ page }) => {
        const { me, colega } = await loggedUserAndColega(page);
        const assignee = '.cs-wrapper:has(#task_assigned_to)';

        await page.locator('.fc-next-button').click();
        await openNewTaskModalOnDay(page, 12);
        await page.locator(`${assignee} .cs-trigger`).click();
        await page.locator(`${assignee} .cs-option[data-value="${colega.id}"]`).click();
        await expect(page.locator(`${assignee} .cs-label`)).toHaveText(colega.name);
        await page.locator('#modalTask button[data-action="close-modal"]').first().click();
        await expect(page.locator('#modalTask')).toBeHidden();

        await openNewTaskModalOnDay(page, 14);
        await expect(page.locator('#task_assigned_to')).toHaveValue(me.id);
        await expect(page.locator(`${assignee} .cs-label`)).toHaveText(me.name);
    });

    test('nova tarefa volta a prioridade escolhida sem salvar para a padrão, no rótulo exibido', async ({ page }) => {
        const priority = '.cs-wrapper:has(#task_priority)';

        await page.locator('.fc-next-button').click();
        await openNewTaskModalOnDay(page, 12);
        await page.locator(`${priority} .cs-trigger`).click();
        await page.locator(`${priority} .cs-option[data-value="high"]`).click();
        await expect(page.locator(`${priority} .cs-label`)).toHaveText('Alta');
        await page.locator('#modalTask button[data-action="close-modal"]').first().click();
        await expect(page.locator('#modalTask')).toBeHidden();

        await openNewTaskModalOnDay(page, 14);
        await expect(page.locator('#task_priority')).toHaveValue('medium');
        await expect(page.locator(`${priority} .cs-label`)).toHaveText('Média');
    });

    test('a edição da tarefa de um colega mostra o nome dele e a prioridade da tarefa no rótulo exibido', async ({ page }) => {
        const taskTitle = `Tarefa E2E ${Date.now()}`;
        const { colega } = await loggedUserAndColega(page);
        const assignee = '.cs-wrapper:has(#task_assigned_to)';
        const priority = '.cs-wrapper:has(#task_priority)';

        await page.locator('.fc-next-button').click();
        await openNewTaskModalOnDay(page, 16);
        await page.locator('#task_title').fill(taskTitle);
        await page.locator('#task_priority').selectOption('low');
        await page.locator('#task_assigned_to').selectOption(colega.id);
        const storePromise = page.waitForResponse(
            (resp) => resp.url().includes('/tasks/store') && resp.request().method() === 'POST',
        );
        await page.locator('#btnSaveTask').click();
        expect((await storePromise).ok()).toBeTruthy();
        await expect(page.locator('#modalTask')).toBeHidden();

        // recarrega para os rotulos voltarem ao padrao da pagina, assim so a abertura da edicao pode troca-los
        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();

        await page.getByText(taskTitle).click();
        await expect(page.locator('#modalTaskTitle')).toHaveText('Editar Tarefa');
        await expect(page.locator(`${assignee} .cs-label`)).toHaveText(colega.name);
        await expect(page.locator(`${priority} .cs-label`)).toHaveText('Baixa');
    });

    test('nova tarefa continua aberta com aviso de erro quando a sessão caiu antes de salvar', async ({ page }) => {
        await page.locator('.fc-next-button').click();
        await openNewTaskModalOnDay(page, 18);
        await page.locator('#task_title').fill(`Tarefa E2E ${Date.now()}`);
        await page.context().clearCookies();
        const alerts = collectAlerts(page);

        const storePromise = page.waitForResponse(
            (resp) => resp.url().includes('/tasks/store') && resp.request().method() === 'POST',
        );
        await page.locator('#btnSaveTask').click();
        await storePromise;

        await expect.poll(() => alerts).toEqual(['Erro ao salvar tarefa. Verifique os campos e tente novamente.']);
        await expect(page.locator('#modalTask')).toBeVisible();
    });

    test('a edição continua aberta com aviso de erro quando a tarefa foi removida antes de salvar', async ({ page }) => {
        const taskTitle = `Tarefa E2E ${Date.now()}`;
        expect(await postFromPage(page, '/tasks/store', { title: taskTitle, due_date: `${nextMonthDate(20)}T09:00` })).toBe(true);

        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();
        await page.getByText(taskTitle).click();
        await expect(page.locator('#modalTaskTitle')).toHaveText('Editar Tarefa');

        const taskId = await page.locator('#task_id').inputValue();
        expect(await postFromPage(page, `/tasks/${taskId}/delete`)).toBe(true);
        const alerts = collectAlerts(page);

        const updatePromise = page.waitForResponse(
            (resp) => resp.url().includes(`/tasks/${taskId}/update`) && resp.request().method() === 'POST',
        );
        await page.locator('#btnSaveTask').click();
        await updatePromise;

        await expect.poll(() => alerts).toEqual(['Tarefa não encontrada.']);
        await expect(page.locator('#modalTask')).toBeVisible();
    });

    test('abrir uma tarefa que outra pessoa já excluiu avisa e a tira da tela', async ({ page }) => {
        const title = `Tarefa E2E ${Date.now()}`;
        expect(await postFromPage(page, '/tasks/store', { title, due_date: `${nextMonthDate(19)}T09:00` })).toBe(true);
        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();
        await page.getByText(title).click();
        await expect(page.locator('#task_title')).toHaveValue(title);
        const taskId = await page.locator('#task_id').inputValue();
        await page.locator('#modalTask button[data-action="close-modal"]').first().click();
        expect(await postFromPage(page, `/tasks/${taskId}/delete`)).toBe(true);
        const alerts = collectAlerts(page);

        await page.getByText(title).click();

        await expect.poll(() => alerts).toEqual(['Tarefa não encontrada.']);
        await expect(page.getByText(title)).toHaveCount(0);
        await expect(page.locator('#modalTask')).toBeHidden();
    });

    test('a edição que muda só a prioridade manda só a prioridade', async ({ page }) => {
        const task = await openEditOfNewTask(page, 24);

        await page.locator('#task_priority').selectOption('high');
        expect(await saveAndCaptureFields(page, task.id)).toEqual({ priority: 'high' });

        await expect(page.locator('#modalTask')).toBeHidden();
        const saved = await readTask(page, task.id);
        expect(saved.priority).toBe('high');
        expect(saved.title).toBe(task.title);
        expect(saved.due_date).toBe(`${nextMonthDate(24)} 09:00:00`);
        expect(saved.description).toBe('Descrição E2E');
    });

    test('a edição que muda só o prazo manda só o prazo', async ({ page }) => {
        const task = await openEditOfNewTask(page, 26);

        await page.locator('#task_due_date').fill(`${nextMonthDate(27)}T14:30`);
        expect(await saveAndCaptureFields(page, task.id)).toEqual({ due_date: `${nextMonthDate(27)}T14:30` });

        await expect(page.locator('#modalTask')).toBeHidden();
        const saved = await readTask(page, task.id);
        expect(saved.due_date).toBe(`${nextMonthDate(27)} 14:30:00`);
        expect(saved.priority).toBe('medium');
        expect(saved.description).toBe('Descrição E2E');
    });

    test('a edição sem mudança manda o pedido sem campos e fecha o modal como antes', async ({ page }) => {
        const task = await openEditOfNewTask(page, 28);

        expect(await saveAndCaptureFields(page, task.id)).toEqual({});

        await expect(page.locator('#modalTask')).toBeHidden();
        expect((await readTask(page, task.id)).due_date).toBe(`${nextMonthDate(28)} 09:00:00`);
    });

    test('clicar duas vezes em salvar cria uma tarefa só, e o botão volta a funcionar', async ({ page }) => {
        const taskTitle = `Tarefa E2E ${Date.now()}`;
        let stores = 0;
        // com o google conectado o salvar espera o envio, e e nessa espera que vem o segundo clique.
        await page.route('**/tasks/store', async (route) => {
            stores++;
            await new Promise((resolve) => setTimeout(resolve, 700));
            await route.continue();
        });
        const alerts = collectAlerts(page);

        await page.locator('.fc-next-button').click();
        await openNewTaskModalOnDay(page, 11);
        await page.locator('#task_title').fill(taskTitle);
        await page.locator('#btnSaveTask').dblclick();

        await expect(page.locator('#modalTask')).toBeHidden();
        await expect(page.getByText(taskTitle)).toHaveCount(1);
        expect(stores).toBe(1);
        expect(alerts).toEqual([]);

        await openNewTaskModalOnDay(page, 13);
        await expect(page.locator('#btnSaveTask')).toBeEnabled();
        await expect(page.locator('#btnSaveTask')).toHaveText('Salvar');
    });

    test('excluir a primeira tarefa da série avisa que leva as outras e tira todas da tela', async ({ page }) => {
        const title = `Série E2E ${Date.now()}`;
        expect(await postFromPage(page, '/tasks/store', {
            title, due_date: `${nextMonthDate(2)}T09:00`, recurrence_type: 'weekly',
        })).toBe(true);
        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();
        const occurrences = page.getByText(title);
        await expect.poll(() => occurrences.count()).toBeGreaterThan(3);
        const alerts = collectAlerts(page);

        await page.locator(`.fc-daygrid-day[data-date="${nextMonthDate(2)}"]`).getByText(title).click();
        await expect(page.locator('#modalTaskTitle')).toHaveText('Editar Tarefa');
        // a tela nao pode depender de recarregar o calendario, que com o google lento leva segundos.
        await page.route('**/api/tasks/calendar**', (route) => route.abort());
        await page.locator('#btnDeleteTask').click();

        await expect(occurrences).toHaveCount(0);
        expect(alerts).toEqual([DELETE_SERIES_QUESTION]);
    });

    test('excluir a primeira tarefa de uma série já cancelada avisa que leva as concluídas', async ({ page }) => {
        const title = `Série E2E ${Date.now()}`;
        expect(await postFromPage(page, '/tasks/store', {
            title, due_date: `${nextMonthDate(4)}T09:00`, recurrence_type: 'weekly',
        })).toBe(true);
        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();
        const occurrences = page.getByText(title);
        const onDay = (day: number) => page.locator(`.fc-daygrid-day[data-date="${nextMonthDate(day)}"]`).getByText(title);
        const alerts = collectAlerts(page);

        await onDay(11).click();
        await expect(page.locator('#modalTaskTitle')).toHaveText('Editar Tarefa');
        await page.locator('#btnToggleDone').click();
        await expect(page.locator('#modalTask')).toBeHidden();
        await onDay(4).click();
        await expect(page.locator('#task_due_date')).toHaveValue(`${nextMonthDate(4)}T09:00`);
        await page.locator('#btnCancelRecurrence').click();
        await expect(occurrences).toHaveCount(2);

        await onDay(4).click();
        await expect(page.locator('#modalTask')).toBeVisible();
        await page.locator('#btnDeleteTask').click();

        await expect(occurrences).toHaveCount(0);
        expect(alerts.slice(1)).toEqual([DELETE_SERIES_QUESTION]);
    });

    test('a resposta de um salvamento não fecha nem trava a tarefa aberta depois dele', async ({ page }) => {
        const [first, second] = [`Tarefa E2E A ${Date.now()}`, `Tarefa E2E B ${Date.now()}`];
        for (const [title, day] of [[first, 5], [second, 6]] as const) {
            expect(await postFromPage(page, '/tasks/store', { title, due_date: `${nextMonthDate(day)}T09:00` })).toBe(true);
        }
        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();
        let release = () => {};
        const held = new Promise<void>((resolve) => { release = resolve; });
        await page.route('**/tasks/*/update', async (route) => {
            await held;
            await route.continue();
        }, { times: 1 });

        await page.getByText(first).click();
        await expect(page.locator('#task_title')).toHaveValue(first);
        await page.locator('#task_title').fill(`${first} mudada`);
        await page.locator('#btnSaveTask').click();
        await expect(page.locator('#btnSaveTask')).toHaveText('Salvando...');
        await page.locator('#modalTask button[data-action="close-modal"]').first().click();
        await page.getByText(second).click();
        await expect(page.locator('#task_title')).toHaveValue(second);
        await expect(page.locator('#btnSaveTask')).toBeEnabled();
        await page.locator('#task_title').fill(`${second} mudada`);

        const answered = page.waitForResponse((r) => /\/tasks\/\d+\/update$/.test(r.url()));
        release();
        await answered;
        await expect(page.getByText(`${first} mudada`)).toBeVisible();
        await expect(page.locator('#modalTask')).toBeVisible();

        await page.locator('#btnSaveTask').click();
        await expect(page.locator('#modalTask')).toBeHidden();
        await expect(page.getByText(`${second} mudada`)).toBeVisible();
    });

    test('excluir uma ocorrência da série não fala da série inteira e deixa as outras', async ({ page }) => {
        const title = `Série E2E ${Date.now()}`;
        expect(await postFromPage(page, '/tasks/store', {
            title, due_date: `${nextMonthDate(3)}T09:00`, recurrence_type: 'weekly',
        })).toBe(true);
        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();
        const occurrences = page.getByText(title);
        await expect.poll(() => occurrences.count()).toBeGreaterThan(3);
        const before = await occurrences.count();
        const alerts = collectAlerts(page);

        await page.locator(`.fc-daygrid-day[data-date="${nextMonthDate(10)}"]`).getByText(title).click();
        await expect(page.locator('#modalTaskTitle')).toHaveText('Editar Tarefa');
        await page.locator('#btnDeleteTask').click();

        await expect(occurrences).toHaveCount(before - 1);
        expect(alerts).toEqual(['Excluir esta tarefa permanentemente?']);
    });

    test('nova tarefa mostra a mensagem do servidor quando o responsável foi desativado depois de a tela abrir', async ({ page }) => {
        await setE2eAssigneeActive(true);
        try {
            await page.reload();
            await expect(page.locator('#fc-calendar')).toBeVisible();
            await page.locator('.fc-next-button').click();
            await openNewTaskModalOnDay(page, 22);
            await page.locator('#task_title').fill(`Tarefa E2E ${Date.now()}`);
            await selectE2eAssignee(page, 'task_assigned_to');
            await setE2eAssigneeActive(false);
            const alerts = collectAlerts(page);

            const storePromise = page.waitForResponse(
                (resp) => resp.url().includes('/tasks/store') && resp.request().method() === 'POST',
            );
            await page.locator('#btnSaveTask').click();
            await storePromise;

            await expect.poll(() => alerts).toEqual(['Responsável inválido.']);
            await expect(page.locator('#modalTask')).toBeVisible();
        } finally {
            await setE2eAssigneeActive(false);
        }
    });
});

test.describe('Tarefas / modal da tela do cliente', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('nova tarefa reaberta sem salvar volta o responsável e a prioridade, no valor e no rótulo exibido', async ({ page }) => {
        await openKanbanClientPage(page);

        const { me, colega } = await loggedUserAndColega(page, 'newTask_assigned_to');
        const assignee = '.cs-wrapper:has(#newTask_assigned_to)';
        const priority = '.cs-wrapper:has(#newTask_priority)';

        await page.locator('#btn-open-new-task').click();
        await expect(page.locator('#newTaskModal')).toBeVisible();
        await page.locator(`${assignee} .cs-trigger`).click();
        await page.locator(`${assignee} .cs-option[data-value="${colega.id}"]`).click();
        await page.locator(`${priority} .cs-trigger`).click();
        await page.locator(`${priority} .cs-option[data-value="high"]`).click();
        await expect(page.locator(`${assignee} .cs-label`)).toHaveText(colega.name);
        await expect(page.locator(`${priority} .cs-label`)).toHaveText('Alta');
        await page.locator('#newTaskCancel').click();
        await expect(page.locator('#newTaskModal')).toBeHidden();

        await page.locator('#btn-open-new-task').click();
        await expect(page.locator('#newTask_assigned_to')).toHaveValue(me.id);
        await expect(page.locator(`${assignee} .cs-label`)).toHaveText(me.name);
        await expect(page.locator('#newTask_priority')).toHaveValue('medium');
        await expect(page.locator(`${priority} .cs-label`)).toHaveText('Média');
    });

    test('nova tarefa mostra a mensagem do servidor quando o responsável foi desativado depois de a tela abrir', async ({ page }) => {
        await setE2eAssigneeActive(true);
        try {
            await openKanbanClientPage(page);
            await page.locator('#btn-open-new-task').click();
            await expect(page.locator('#newTaskModal')).toBeVisible();
            await page.locator('#newTask_title').fill(`Tarefa E2E ${Date.now()}`);
            await selectE2eAssignee(page, 'newTask_assigned_to');
            await setE2eAssigneeActive(false);

            const storePromise = page.waitForResponse(
                (resp) => resp.url().includes('/tasks/store') && resp.request().method() === 'POST',
            );
            await page.locator('#newTaskSave').click();
            await storePromise;

            await expect(page.locator('#crm-toast-container')).toContainText('Responsável inválido.');
            await expect(page.locator('#newTaskModal')).toBeVisible();
        } finally {
            await setE2eAssigneeActive(false);
        }
    });
});

test.describe('Tarefas / tarefa rápida da lista de clientes', () => {
    // sem fixar o fuso, um ci em utc passaria com o codigo antigo, porque ali o
    // horario de toISOString coincide com o horario local.
    test.use({ timezoneId: 'America/Sao_Paulo' });

    test.beforeEach(async ({ page }) => {
        await login(page);
        await page.goto('/clients?search=' + encodeURIComponent('Cliente E2E Kanban'));
    });

    test('a tarefa rápida reaberta volta o título e a prioridade ao estado inicial, no valor e no rótulo exibido', async ({ page }) => {
        const openQuickTask = page.locator('[data-action="open-quick-task"]').first();
        const priority = '.cs-wrapper:has(#qt_priority)';

        await openQuickTask.click();
        await expect(page.locator('#modalQuickTask')).toBeVisible();
        await page.locator('#qt_title').fill('Tarefa E2E rascunho');
        await page.locator(`${priority} .cs-trigger`).click();
        await page.locator(`${priority} .cs-option[data-value="high"]`).click();
        await expect(page.locator(`${priority} .cs-label`)).toHaveText('Alta');
        await page.locator('#modalQuickTask button[data-action="close-modal"]').first().click();
        await expect(page.locator('#modalQuickTask')).toBeHidden();

        await openQuickTask.click();
        await expect(page.locator('#modalQuickTask')).toBeVisible();
        await expect(page.locator('#qt_title')).toHaveValue('');
        await expect(page.locator('#qt_priority')).toHaveValue('medium');
        await expect(page.locator(`${priority} .cs-label`)).toHaveText('Média');
    });

    test('clicar de novo em salvar enquanto a tarefa rápida é enviada não manda outra', async ({ page }) => {
        const taskTitle = `Tarefa E2E ${Date.now()}`;
        let stores = 0;
        // com o google conectado o salvar espera o envio, e e nessa espera que vem o segundo clique.
        await page.route('**/tasks/store', async (route) => {
            stores++;
            await new Promise((resolve) => setTimeout(resolve, 1000));
            // o pedido trocado pelo segundo clique ja foi cancelado pelo navegador.
            await route.continue().catch(() => undefined);
        });
        await page.locator('[data-action="open-quick-task"]').first().click();
        await page.locator('#qt_title').fill(taskTitle);
        // pelo mouse, porque o locator espera a navegacao pendente terminar e o segundo clique nao sairia no meio dela.
        const box = (await page.locator('#modalQuickTask button[type="submit"]').boundingBox())!;
        const clickSave = () => page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);

        await clickSave();
        await expect.poll(() => stores).toBe(1);
        await clickSave();

        await expect(page).toHaveURL(/\/clients\/\d+$/);
        await expect(page.getByText(taskTitle)).toHaveCount(1);
        expect(stores).toBe(1);
    });

    test('a tarefa rápida abre com o prazo de amanhã ao meio-dia no fuso do navegador', async ({ page }) => {
        const tomorrow = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit',
        }).format(new Date(Date.now() + 24 * 60 * 60 * 1000));

        await page.locator('[data-action="open-quick-task"]').first().click();
        await expect(page.locator('#modalQuickTask')).toBeVisible();
        await expect(page.locator('#qt_due_date')).toHaveValue(`${tomorrow}T12:00`);
    });
});

test.describe('Tarefas / conflito do dia no calendário', () => {
    // em utc a tarefa das 22h continua no mesmo dia, e o teste passaria com o codigo antigo.
    test.use({ timezoneId: 'America/Sao_Paulo' });

    test.beforeEach(async ({ page }) => {
        await login(page);
        await page.goto('/tasks');
        await expect(page.locator('#fc-calendar')).toBeVisible();
    });

    test('a tarefa das 22h conta como conflito no próprio dia e não no seguinte', async ({ page }) => {
        const taskTitle = `Tarefa E2E ${Date.now()}`;
        const day = nextMonthDate(25);
        const nextDay = nextMonthDate(26);
        expect(await postFromPage(page, '/tasks/store', { title: taskTitle, due_date: `${day}T22:00` })).toBe(true);

        await page.reload();
        await expect(page.locator('#fc-calendar')).toBeVisible();
        await page.locator('.fc-next-button').click();
        await expect(page.getByText(taskTitle)).toBeVisible();

        await page.locator(`.fc-daygrid-day[data-date="${day}"] .fc-daygrid-day-top`).click();
        await expect(page.locator('#modalDayConflict')).toBeVisible();
        await expect(page.locator('#conflictEventsList')).toContainText(taskTitle);
        // o modal de conflito nao tem botao de fechar, ele fecha pelo clique no fundo.
        await page.locator('#modalDayConflict').click({ position: { x: 5, y: 5 } });
        await expect(page.locator('#modalDayConflict')).toBeHidden();

        // outra tarefa do banco no dia seguinte tambem abre o conflito, entao o que importa e esta nao aparecer nele.
        await page.locator(`.fc-daygrid-day[data-date="${nextDay}"] .fc-daygrid-day-top`).click();
        await expect(page.locator('#modalTask:visible, #modalDayConflict:visible')).toBeVisible();
        if (await page.locator('#modalDayConflict').isVisible()) {
            await expect(page.locator('#conflictEventsList')).not.toContainText(taskTitle);
        }
    });
});

test.describe('Tarefas / aviso de atrasadas', () => {
    // sem fixar o fuso, um ci em utc passaria com o codigo antigo, porque ali o dia de
    // toISOString coincide com o dia local.
    test.use({ timezoneId: 'America/Sao_Paulo' });

    test.beforeEach(async ({ page }) => {
        await login(page);
        await page.goto('/tasks');
        await expect(page.locator('#fc-calendar')).toBeVisible();
        // o aviso so existe quando ha tarefa vencida, e o seed apaga as "Tarefa E2E" na proxima rodada.
        const past = new Date(Date.now() - 3 * 24 * 60 * 60 * 1000);
        const pad = (n: number) => String(n).padStart(2, '0');
        const dueDate = `${past.getFullYear()}-${pad(past.getMonth() + 1)}-${pad(past.getDate())}T10:00`;
        expect(await postFromPage(page, '/tasks/store', { title: `Tarefa E2E ${Date.now()}`, due_date: dueDate })).toBe(true);
    });

    test('dispensar o aviso as 22h30 vale ate o fim do dia local', async ({ page }) => {
        // 22:30 em -03:00 ja e o dia seguinte em utc, entao a chave que o codigo antigo guarda ja
        // e a do dia seguinte e o aviso nao volta na virada do dia local.
        await page.clock.setFixedTime(new Date('2026-11-13T22:30:00-03:00'));
        await page.goto('/tasks');
        await expect(page.locator('#overdueBanner')).toBeVisible();
        await page.locator('#overdueDismiss').click();
        await expect(page.locator('#overdueBanner')).toBeHidden();

        await page.clock.setFixedTime(new Date('2026-11-13T23:30:00-03:00'));
        await page.reload();
        await expect(page.locator('#overdueBanner')).toBeHidden();

        await page.clock.setFixedTime(new Date('2026-11-14T00:30:00-03:00'));
        await page.reload();
        await expect(page.locator('#overdueBanner')).toBeVisible();
    });
});
