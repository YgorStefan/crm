(function () {
    'use strict';

    class ClientIndexManager {
        constructor() {
            this.#wireFilterReset();
            this.#wireModals();
        }

        #wireFilterReset() {
            const form = document.getElementById('filterForm');
            if (!form) return;
            form.addEventListener('submit', function () {
                let pageInput = this.querySelector('input[name="page"]');
                if (!pageInput) {
                    pageInput = document.createElement('input');
                    pageInput.type = 'hidden';
                    pageInput.name = 'page';
                    this.appendChild(pageInput);
                }
                pageInput.value = '1';
            });
        }

        // Escuta no document porque os modais ficam fora do container data-crm-widget
        #wireModals() {
            this.#wireQuickTaskRecurrence();
            this.#wireQuickTaskSubmit();

            document.addEventListener('click', e => {
                const btn = e.target.closest('[data-action]');
                if (!btn) return;

                if (btn.dataset.action === 'open-quick-interaction') {
                    document.getElementById('qiClientId').value = btn.dataset.clientId;
                    document.getElementById('qiClientName').textContent = btn.dataset.clientName;
                    const now = new Date();
                    const pad = n => String(n).padStart(2, '0');
                    document.getElementById('qiOccurredAt').value = now.getFullYear() + '-' + pad(now.getMonth() + 1)
                        + '-' + pad(now.getDate()) + 'T' + pad(now.getHours()) + ':' + pad(now.getMinutes());
                    document.getElementById('modalQuickInteraction').classList.remove('hidden');
                }

                if (btn.dataset.action === 'open-quick-task') {
                    document.getElementById('qtClientId').value = btn.dataset.clientId;
                    document.getElementById('qtClientName').textContent = btn.dataset.clientName;
                    document.getElementById('qt_title').value = '';
                    document.getElementById('qt_priority').value = 'medium';
                    const tomorrow = new Date();
                    tomorrow.setDate(tomorrow.getDate() + 1);
                    const pad = n => String(n).padStart(2, '0');
                    document.getElementById('qt_due_date').value = tomorrow.getFullYear() + '-' + pad(tomorrow.getMonth() + 1)
                        + '-' + pad(tomorrow.getDate()) + 'T12:00';
                    // Reset recorrência
                    const chk = document.getElementById('qt_recur_enabled');
                    const wrap = document.getElementById('qt_recur_select_wrap');
                    const type = document.getElementById('qt_recurrence_type');
                    const lbl  = document.getElementById('qt_recurrenceBtnLabel');
                    const menu = document.getElementById('qt_recurrenceMenu');
                    if (chk)  chk.checked = false;
                    if (wrap) wrap.classList.add('hidden');
                    if (type) type.value = 'none';
                    if (lbl)  lbl.textContent = 'Semanal';
                    if (menu) menu.classList.add('hidden');
                    this.#setQuickTaskSending(false);
                    document.getElementById('modalQuickTask').classList.remove('hidden');
                }

                if (btn.dataset.action === 'close-modal') {
                    const target = document.getElementById(btn.dataset.target);
                    if (target) target.classList.add('hidden');
                }
            });
        }

        // o salvar espera o envio ao google, e um segundo clique nessa espera criaria a tarefa de novo.
        #wireQuickTaskSubmit() {
            document.querySelector('#modalQuickTask form')?.addEventListener('submit', () => this.#setQuickTaskSending(true));
            // o voltar do navegador pode devolver a pagina como ela saiu, com o botao travado.
            window.addEventListener('pageshow', e => { if (e.persisted) this.#setQuickTaskSending(false); });
        }

        #setQuickTaskSending(sending) {
            const btn = document.querySelector('#modalQuickTask button[type="submit"]');
            if (!btn) return;
            btn.disabled = sending;
            btn.textContent = sending ? 'Salvando...' : 'Salvar';
        }

        #wireQuickTaskRecurrence() {
            const chk  = document.getElementById('qt_recur_enabled');
            const wrap = document.getElementById('qt_recur_select_wrap');
            const type = document.getElementById('qt_recurrence_type');
            const btn  = document.getElementById('qt_recurrenceBtn');
            const lbl  = document.getElementById('qt_recurrenceBtnLabel');
            const menu = document.getElementById('qt_recurrenceMenu');
            if (!chk) return;

            chk.addEventListener('change', () => {
                wrap?.classList.toggle('hidden', !chk.checked);
                if (!chk.checked && type) type.value = 'none';
                if (chk.checked && type && type.value === 'none') { type.value = 'weekly'; if (lbl) lbl.textContent = 'Semanal'; }
            });

            btn?.addEventListener('click', () => menu?.classList.toggle('hidden'));

            menu?.querySelectorAll('.qt-recurrence-opt').forEach(opt => {
                opt.addEventListener('click', () => {
                    if (type) type.value = opt.dataset.value;
                    if (lbl)  lbl.textContent = opt.dataset.label;
                    menu.classList.add('hidden');
                });
            });

            document.addEventListener('click', e => {
                if (menu && !menu.classList.contains('hidden') && !btn?.contains(e.target) && !menu.contains(e.target)) {
                    menu.classList.add('hidden');
                }
            });
        }

        static init() {
            if (!document.querySelector('[data-crm-widget="client-index"]')) return;
            window.CRM = window.CRM || {};
            window.CRM.clientIndex = new ClientIndexManager();
        }
    }

    // Auto-instanciação direta — defer garante DOM pronto (padrão Fase 2)
    ClientIndexManager.init();
})();
