# CRM Empresarial: PHP 8 MVC

Sistema de CRM (Customer Relationship Management) empresarial desenvolvido do zero com **PHP 8 puro**, arquitetura **MVC**, **MariaDB/PDO**, **multi-tenant** e **Tailwind CSS** compilado localmente.

---

## Stack

| Camada | Tecnologia |
|--------|------------|
| Back-end | PHP 8.1+ (POO + MVC, sem framework); produção em 8.3 |
| Banco de dados | MariaDB 11, o motor de produção e do CI |
| Queries | PDO + prepared statements |
| Front-end | HTML5 + **Tailwind CSS v3** (compilado) + JavaScript puro |
| Tema | Claro / **escuro**, com a escolha guardada em `localStorage` |
| Gráficos | Chart.js 4 (CDN) |
| Calendário | FullCalendar 6 (CDN) |
| Planilhas | SheetJS (CDN), que converte XLS e XLSX em CSV no navegador |
| Ícones | SVG inline |
| Multi-tenant | Coluna `tenant_id` + isolamento no Model |
| Hospedagem | VM na Oracle Cloud, Docker com FrankenPHP e PHP 8.3 |

O app não tem dependência de runtime no Composer: `vendor/` serve só às ferramentas de desenvolvimento.

---

## Funcionalidades

### Núcleo CRM
- **Autenticação**: senha com `password_hash` (bcrypt), sessão que expira por falta de uso, limite de tentativas por IP e por conta, e troca de senha obrigatória no primeiro acesso
- **Multi-tenant**: cada usuário pertence a uma organização (`tenant`) e só enxerga os dados dela
- **Clientes**: cadastro com busca, filtros e paginação, endereço preenchido pelo CEP (ViaCEP), CPF ou CNPJ validado (inclusive o CNPJ com letras), data de nascimento, fonte e indicado por; cliente removido pode ser restaurado
- **Pipeline Kanban**: funil de vendas com arrastar e soltar (mouse e toque) e **etapas customizáveis** por tenant (criar, renomear, mover, marcar como venda fechada, excluir)
- **Interações**: linha do tempo de contatos por cliente (ligação, e-mail, reunião, WhatsApp, nota), com edição na própria tela
- **Tarefas / Calendário**: visão por mês, semana e dia, filtros por status e prioridade, tarefas que se repetem (semanal, mensal, anual) e aviso de tarefas atrasadas
- **Google Agenda** (opcional): admin e vendedor conectam a própria conta, as tarefas vão para a agenda principal dela, e o que muda no Google volta para o CRM
- **Cotas de consórcio**: cliente em etapa de venda fechada ganha registro de venda (grupo, cota, tipo, crédito contratado) e ciclo mensal de pagamento

### Prospecção e listas frias
- **Prospecção**: busca de empresas por termo e localidade no Google Places; pede uma chave de API do Google Maps, cadastrada em Configurações
- **Contatos frios**: importação de CSV, XLS ou XLSX (até 5 MB), edição em modal e em lote, exclusão por mês e exportação em CSV
- **Acompanhamento**: estatísticas mensais da lista fria

### Painel admin
- **Administração** em 3 abas (`/admin?tab=...`):
  - **Usuários**: perfis `admin`, `seller` e `viewer`, ativo ou inativo
  - **Organização**: nome do tenant
  - **Ciclo de pagamento**: dia de corte (1 a 28) das cotas
- **Dashboard**: indicadores, gráfico de clientes por etapa do funil, próximas tarefas e atividade recente

### Uso
- **Notificações** consultadas a cada 60 segundos (tarefas atrasadas, tarefas de prioridade alta que vencem em 15 minutos, aniversários do dia), que podem ser dispensadas uma a uma ou todas
- **Select customizado** com ARIA e navegação por teclado
- **Máscaras de campo** reutilizáveis: `data-mask="currency"` (R$) e `data-mask="digits"` (só números)
- **Menu lateral recolhível**, com o estado guardado em `localStorage`
- **CSS e JS com `?v=<filemtime>`**, para o navegador buscar a versão nova sem Ctrl+F5

---

## Segurança implementada

| Ameaça | Defesa |
|--------|--------|
| SQL Injection | PDO + prepared statements com parâmetros nomeados, sem emulação |
| XSS | `htmlspecialchars()` com `ENT_QUOTES` nas views, e CSP |
| CSRF | Token de sessão conferido com `hash_equals()` em todo POST, e recusa de POST, PUT, PATCH e DELETE vindos de outro site |
| Session fixation | `session_regenerate_id(true)` no login |
| Sessão de quem perdeu o acesso | O usuário é relido no banco a cada requisição: desativar ou trocar a senha encerra as sessões dele |
| Clickjacking | `X-Frame-Options: DENY` e `frame-ancestors 'none'` |
| Enumeração de usuários | Mensagem genérica no login, com o mesmo tempo de resposta |
| Força bruta no login | `RateLimitMiddleware`: 5 tentativas por minuto por IP e 10 a cada 15 minutos por conta |
| Script injetado | CSP `script-src 'self' 'nonce-…' 'strict-dynamic'`, igual em desenvolvimento e produção |
| Acesso direto a arquivos | Docroot em `public/`; no Apache, `.htaccess` também em `app/`, `core/`, `config/`, `database/` e nos logs |
| Senha padrão esquecida | Flag `password_must_change` no usuário inicial |
| Vazamento entre tenants | Consultas filtradas por `tenant_id` |
| Credenciais de terceiros | Chave do Google Maps e tokens do Google cifrados com AES-256-CBC, com a chave derivada da `APP_KEY` |
| Dado de cliente no log | Erro registrado com classe, código e lugar, sem a mensagem; o log é apagado depois de 90 dias |

---

## Estrutura de pastas

```
crm/
├── app/
│   ├── Controllers/
│   ├── Models/               ← queries PDO
│   ├── Services/             ← Google Places e Google Agenda (Services/Google/)
│   └── Views/                ← templates PHP + Tailwind
├── bin/migrate.php           ← runner de migrations
├── config/
│   ├── app.php               ← carrega o .env e define as constantes
│   ├── routes.php            ← rotas e os middlewares de cada uma
│   └── database.php.example  ← modelo do config/database.php, que não é versionado
├── core/                     ← Router, Controller, Model, Database, ErrorHandler, Logger
│   └── Middleware/           ← Auth, Csrf, Csp, RateLimit
├── database/
│   ├── schema.sql            ← schema completo (consolidado até a migration 022)
│   └── migrations/
├── public/                   ← único diretório público (front controller)
│   └── assets/               ← css/tailwind.css (gerado e versionado) e um JS por tela
├── resources/css/input.css   ← fonte do Tailwind
├── scripts/                  ← build do Tailwind sem Node
├── storage/logs/             ← logs de runtime (não versionado)
├── tests/                    ← PHPUnit; smoke/ tem o E2E (Playwright) e load/ a carga (k6)
├── .github/workflows/        ← ci.yml e deploy.yml
└── router.php                ← roteador para o php -S (desenvolvimento)
```

---

## Instalação

### Pré-requisitos
- **PHP 8.1+** com `pdo_mysql`, `mbstring`, `curl` e `openssl`. As ferramentas de desenvolvimento (PHPUnit 11) pedem 8.2+
- **MariaDB 11**
- **Composer**, para os testes e a análise estática
- **Node.js 20**, para o Tailwind e o Playwright

### Passo a passo

**1. Clone o repositório**
```bash
git clone https://github.com/YgorStefan/crm.git
cd crm
```

**2. Configure o ambiente**
```bash
cp .env.example .env
cp config/database.php.example config/database.php
```
O `config/database.php` só lê o `.env`, mas é obrigatório: sem ele o app não sobe. No `.env`, para desenvolvimento local:
```ini
APP_URL=http://localhost:8000
APP_ENV=development

DB_HOST=localhost
DB_NAME=crm
DB_USER=root
DB_PASS=
```

| Variável | Para que serve |
|---|---|
| `APP_URL` | URL base, sem barra no final: links, assets e redirects saem dela |
| `APP_NAME` | Nome mostrado nas telas |
| `APP_ENV` | `development` mostra o erro na tela; qualquer outro valor, ou a falta dela, vale como produção |
| `APP_CONTACT_EMAIL` | E-mail de contato da página `/privacidade` (opcional) |
| `APP_KEY` | Cifra a chave do Google Maps e os tokens do Google. O comando que gera está no `.env.example`. Trocar a chave torna ilegível o que já foi salvo |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | Cliente OAuth do Google Agenda; vazias, a integração fica desligada |
| `SESSION_NAME`, `SESSION_LIFETIME` | Nome do cookie e duração da sessão sem uso, em segundos |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_CHARSET` | Conexão com o banco |

**3. Crie o banco**
```bash
mysql -u root -p -e "CREATE DATABASE crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p crm < database/schema.sql
php bin/migrate.php --baseline
```
O `schema.sql` já traz tudo, e o `--baseline` registra as migrations existentes como aplicadas, sem rodá-las. É uma vez por banco. Daí em diante:
```bash
php bin/migrate.php             # aplica as pendentes
php bin/migrate.php --status    # mostra aplicadas e pendentes
```

**4. Compile o CSS**

O `public/assets/css/tailwind.css` é versionado, então só é preciso recompilar ao mudar classe em view ou JS, ou o `resources/css/input.css`:
```bash
npm ci
npm run build          # build legível, o que vai para o repositório
npm run watch          # recompila ao salvar
```
Sem Node, com o binário standalone:
```bash
php scripts/setup_tailwind.php   # baixa o binário para .bin/
php scripts/build_css.php
```

**5. Suba o servidor e acesse `http://localhost:8000`**
```bash
php -S localhost:8000 -t public router.php
```

**Login inicial (vem do `schema.sql`):** `admin@crm.local` / `Admin@1234`. O sistema pede a troca da senha no primeiro acesso.

---

## Testes e CI

### 1. Unitário e integração (PHPUnit)

```bash
composer install
DB_HOST=127.0.0.1 DB_PORT=3306 DB_USER=root DB_PASS= composer test
```

Os testes de integração criam e usam um banco descartável (`crm_test`, ou o nome em `DB_TEST_NAME`). As credenciais vêm do ambiente, não do `.env`. Sem banco acessível eles são **pulados**, então confira o resumo antes de chamar a suíte de verde; no CI, teste pulado derruba o job.

### 2. E2E (Playwright)

Specs em `tests/smoke/` cobrindo login e troca de senha obrigatória, clientes, funil (mouse e toque real de tablet), tarefas e calendário, Google Agenda, contatos frios, prospecção, notificações e painel admin.

```bash
npm ci
npx playwright install --with-deps chromium
npm run test:e2e
```

O Playwright sobe o servidor sozinho, ou reaproveita o que já estiver na porta 8000. `E2E_PORT` e `E2E_DB_NAME` trocam a porta e o banco.

Antes de cada execução, `tests/smoke/seed.php` garante, no banco apontado pelo `.env`:
- `admin@crm.local` com a senha inicial e a troca obrigatória ligada;
- `e2e.seller@crm.local` / `E2eSeller@1234`, com papel de admin e sem troca obrigatória, usado pelos demais specs;
- um cliente fixo ("Cliente E2E Kanban") na 1ª etapa do funil.

> Use um banco só de teste: o seed redefine a senha do `admin@crm.local`, e os specs deixam registros para trás. Os do funil pedem banco recriado a cada rodada.

### 3. Carga (k6)

```bash
php tests/smoke/seed.php   # garante o usuário de teste
k6 run tests/load/k6-smoke.js
```

Por padrão é uma carga leve (5 VUs por 20 segundos) contra `http://localhost:8000`, em `/dashboard`, `/clients`, `/api/dashboard/stats`, `/pipeline` e `/pipeline/move`. `BASE_URL`, `CRM_EMAIL`, `CRM_PASSWORD`, `VUS` e `DURATION` mudam o alvo e a carga (`k6 run -e VUS=20 ...`).

### 4. Análise estática (PHPStan)

```bash
composer analyse
```

Nível 5 sobre `app/Controllers`, `app/Models`, `app/Services`, `core/`, `bin/`, `database/`, `scripts/` e `router.php`. `app/Views` fica de fora de propósito: são templates cujas variáveis vêm de quem os inclui, o que só geraria ruído.

> O `--memory-limit=1G` do script não é enfeite: com os 128M padrão do PHP a análise **aborta no meio e reporta zero erro**, com cara de aprovada.

Como o autoloader PSR-4 é próprio (`core/bootstrap.php`) e as constantes globais nascem de `define()`, existe o `phpstan-constants.php`, que serve **só para a análise** e nunca é carregado pela aplicação.

#### Dívida técnica parkeada em 26/07/2026

Quando a análise entrou no projeto, estes 13 achados já existiam. Ficam em `phpstan-baseline.neon` para não travar o CI, mas **código novo é cobrado no nível cheio**. Consertou algum? `composer analyse:baseline` encolhe o baseline junto.

| Onde | O quê |
|---|---|
| `database/migrations/001_migrate_tenant_initial.php` | 7 condições que nunca executam |
| `scripts/setup_tailwind.php` | 3 comparações impossíveis entre hashes |
| `core/Router.php` | `$params` é escrita e nunca lida |
| `bin/migrate.php` | `=== ''` contra texto que nunca é vazio |
| `database/smoke/bootstrap.php` | `@var` sem nome de variável |

> Formatação (`composer format`, Pint) está instalada mas **não adotada**: reescreveria quase todos os arquivos PHP do projeto, então só entra como commit próprio.

### CI (GitHub Actions)

O `ci.yml` roda a cada PR e push na `main`, com PHP 8.2, Node 20 e MariaDB 11, nesta ordem: PHPStan, build do CSS, import do `schema.sql`, PHPUnit, Playwright (com o relatório publicado como artefato) e k6. Qualquer etapa que falhe derruba o pipeline.

---

## Deploy

A `main` é protegida: só entra por pull request com o CI verde. O merge publica em produção: o `deploy.yml` entra por SSH numa VM da Oracle Cloud e reconstrói a imagem do app (Docker, FrankenPHP, PHP 8.3). O Dockerfile e as variáveis de ambiente de produção ficam num repositório de infraestrutura à parte, privado. Variável nova do `.env` precisa ser cadastrada lá, e só vale quando o container é recriado.

**Migration não roda sozinha no deploy.** Migration nova é aplicada à mão na VM (`php bin/migrate.php`), antes do merge do código que depende dela.

### Reproduzir um erro de produção

Com `APP_ENV=production` no `.env` local, o erro deixa de aparecer na tela: o usuário vê a página 500, e a classe, o código e o lugar do erro vão para `storage/logs/`.

---

## Convenções de código

- **Idioma**: comentários e telas em **pt-BR**; variáveis, classes e métodos em **camelCase, em inglês**
- **Sem framework**: Router, Controller, Model e Middleware escritos do zero
- **Sem bundler de JS**: cada tela tem o seu arquivo em `public/assets/js/`
- **CSP**: todo `<script>` e `<style>` leva `nonce="<?= CSP_NONCE ?>"`, e atributo `on*` não funciona
- **Atributos `data-*`** como ganchos de comportamento (`data-crm-widget`, `data-mask`, `data-tooltip`, `data-no-custom`)

---

## Licença

ISC, livre para uso educativo e comercial.
