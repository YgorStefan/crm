import { test, expect, type Page } from '@playwright/test';
import { login } from './helpers';

type Alert = { key: string; type: string; message: string; priority?: string };

const overdue = (id: number): Alert => ({
    key: `task_overdue_${id}`, type: 'task', message: `Tarefa atrasada: Visita ${id} (venceu 01/12 10:00)`, priority: 'medium',
});
const urgent: Alert = { key: 'task_900', type: 'task', message: 'Tarefa urgente em 10 min: Ligar', priority: 'high' };
const birthday: Alert = { key: 'birthday_5', type: 'birthday', message: 'Aniversário de Ana hoje!' };

test.describe('Avisos no canto da tela', () => {
    let alerts: Alert[] = [];

    const toasts = (page: Page) => page.locator('#crm-toast-container > div');

    // a contagem so vale depois que a resposta dos avisos chegou e a tela a usou.
    async function open(page: Page, path = '/clients'): Promise<void> {
        const answered = page.waitForResponse('**/api/tasks/upcoming');
        await page.goto(path);
        await (await answered).finished();
        await expect(page.locator('#notifList > div')).toHaveCount(Math.max(alerts.length, 1));
    }

    test.beforeEach(async ({ page }) => {
        alerts = [];
        await page.route('**/api/tasks/upcoming', (route) => route.fulfill({ json: alerts }));
        await login(page);
    });

    test('várias atrasadas viram um aviso só, uma vez por dia, e o sino continua com todas', async ({ page }) => {
        alerts = [1, 2, 3, 4, 5, 6, 7].map(overdue);

        await open(page);
        await expect(toasts(page)).toHaveCount(1);
        await expect(toasts(page)).toContainText('7 tarefas atrasadas, veja no sino');

        await open(page, '/tasks');
        await expect(toasts(page)).toHaveCount(0);
        await expect(page.locator('#notifBadge')).toHaveText('7');
    });

    test('a que atrasa durante o dia avisa sozinha, com o nome dela', async ({ page }) => {
        alerts = [overdue(1), overdue(2)];
        await open(page);
        alerts = [overdue(1), overdue(2), overdue(3)];

        await open(page);

        await expect(toasts(page)).toHaveCount(1);
        await expect(toasts(page)).toContainText('Tarefa atrasada: Visita 3');
    });

    test('a tarefa urgente avisa em toda página, uma vez em cada', async ({ page }) => {
        alerts = [urgent];
        for (const path of ['/clients', '/tasks']) {
            await open(page, path);
            await expect(toasts(page)).toHaveCount(1);
            await expect(toasts(page)).toContainText('Tarefa urgente em 10 min');
        }
    });

    test('no dia seguinte a atrasada e o aniversário avisam de novo, até na aba que ficou aberta', async ({ page }) => {
        await page.clock.install({ time: new Date('2026-12-22T14:00:00') });
        alerts = [overdue(1), birthday];
        await open(page);
        await expect(toasts(page)).toHaveCount(2);

        await page.clock.runFor(5 * 60 * 1000);
        await expect(toasts(page)).toHaveCount(0);

        await page.clock.setSystemTime(new Date('2026-12-23T08:00:00'));
        let answered = false;
        page.on('response', (response) => { answered ||= response.url().endsWith('/api/tasks/upcoming'); });
        // de 5 em 5 segundos, porque o aviso some 8 segundos depois de aparecer.
        for (let i = 0; i < 13 && !answered; i++) await page.clock.runFor(5000);
        await expect(toasts(page)).toHaveCount(2);
    });

    test('aba escondida não gasta o aviso do dia: ele aparece quando a pessoa volta', async ({ page }) => {
        await page.addInitScript(() => {
            Object.defineProperty(document, 'visibilityState', { get: () => (window as any).visivel ?? 'hidden' });
        });
        alerts = [overdue(1), urgent];
        await open(page);
        await expect(toasts(page)).toHaveCount(0);

        await page.evaluate(() => {
            (window as any).visivel = 'visible';
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await expect(toasts(page)).toHaveCount(2);
    });

    test('a remarcada que atrasa de novo no mesmo dia avisa de novo', async ({ page }) => {
        alerts = [overdue(1), overdue(2)];
        await open(page);
        alerts = [overdue(2)];
        await open(page);
        await expect(toasts(page)).toHaveCount(0);
        alerts = [overdue(1), overdue(2)];

        await open(page);

        await expect(toasts(page)).toHaveCount(1);
        await expect(toasts(page)).toContainText('Visita 1');
    });

    test('outra pessoa no mesmo navegador recebe o próprio aviso', async ({ page }) => {
        alerts = [overdue(1)];
        await open(page);
        await expect(toasts(page)).toHaveCount(1);
        await page.route('**/clients', async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace(/(<meta name="user-id" content=")[^"]*/, '$1999999');
            await route.fulfill({ response, body });
        });

        await open(page);

        await expect(toasts(page)).toHaveCount(1);
    });

    test('a dispensada no sino não conta no aviso', async ({ page }) => {
        alerts = [1, 2, 3].map(overdue);
        await page.evaluate(() => localStorage.setItem('crm.notif_dismissed', JSON.stringify(['task_overdue_1'])));

        const answered = page.waitForResponse('**/api/tasks/upcoming');
        await page.goto('/clients');
        await answered;

        await expect(toasts(page)).toHaveCount(1);
        await expect(toasts(page)).toContainText('2 tarefas atrasadas, veja no sino');
    });
});
