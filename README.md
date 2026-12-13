# SwiftlyPark

**SaaS multiempresa para gestão de estacionamentos.** Vagas, check-in/checkout,
cobrança rotativa e mensalista, financeiro, auditoria e governança de acesso, com
isolamento total entre empresas e um modo de suporte auditado para a equipe da
plataforma.

![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-8.0-4479A1?logo=mysql&logoColor=white)
![Docker](https://img.shields.io/badge/Docker-Compose-2496ED?logo=docker&logoColor=white)
![CI](https://github.com/gabrielpovoa/swiftlypark/actions/workflows/ci.yml/badge.svg)

![Modo de suporte ativo no ambiente de um cliente](docs/screenshots/modo-suporte.png)

---

## Sumário

- [Funcionalidades](#funcionalidades)
- [Telas](#telas)
- [Início rápido](#início-rápido)
- [Configuração](#configuração)
- [Arquitetura](#arquitetura)
- [Segurança](#segurança)
- [Fila de jobs e e-mails](#fila-de-jobs-e-e-mails)
- [Tickets de suporte](#tickets-de-suporte)
- [Acesso de suporte ao ambiente do cliente](#acesso-de-suporte-ao-ambiente-do-cliente)
- [Banco de dados e migrations](#banco-de-dados-e-migrations)
- [Testes e CI](#testes-e-ci)
- [Estrutura do projeto](#estrutura-do-projeto)
- [Documentação](#documentação)

---

## Funcionalidades

| Área | O que faz |
| --- | --- |
| **Operação** | Vagas por categoria (carro, moto, caminhão, app), check-in, checkout com cálculo de tarifa e recibo por e-mail. |
| **Cobrança** | Tarifas dinâmicas por empresa, contratos mensalistas (criação, renovação, cancelamento). |
| **Financeiro** | Ledger financeiro, dashboard analítico, exportação CSV, impressão, ajustes e reembolsos. |
| **Multi-tenancy** | Isolamento por `company_id`, troca de empresa (Tenant Switcher), filtros obrigatórios nos repositórios. |
| **Acesso** | RBAC com papéis globais e por empresa, permissões extras por vínculo, governança de usuários. |
| **Auditoria** | Trilha de ações sensíveis por empresa e global, com IP, request id e contexto de suporte. |
| **Plataforma** | Dashboard global para Super-Admin com KPIs consolidados e alertas de segurança. |
| **Suporte** | Tickets persistidos com e-mails via fila; acesso assistido ao ambiente do cliente com motivo, prazo e auditoria. |
| **Conta** | Login com proteção contra força bruta, recuperação de senha por OTP, troca obrigatória de senha. |

### Papéis

| Papel | Escopo | Exemplo de uso |
| --- | --- | --- |
| `super-admin` | Plataforma | Dashboard global, gestão de empresas, suporte a clientes. |
| `admin` | Empresa | Gerencia usuários, cobrança e configurações da própria empresa. |
| `operator` | Empresa | Check-in e checkout. |
| `finance` | Empresa | Financeiro, relatórios e ajustes. |
| `auditor` | Empresa | Consulta da auditoria. |

Um mesmo usuário pode ter papéis diferentes em empresas diferentes. A **empresa
ativa** da sessão define qual papel vale em cada requisição.

---

## Telas

| | |
| --- | --- |
| ![Login](docs/screenshots/login.png) **Login** com CSRF, bloqueio por tentativas e mensagem genérica. | ![Dashboard global](docs/screenshots/dashboard-global.png) **Dashboard global** do Super-Admin com KPIs de todas as empresas. |
| ![Operação](docs/screenshots/operacional.png) **Operação** com check-in rápido por categoria e fluxo do mês. | ![Vagas](docs/screenshots/vagas.png) **Vagas** por categoria, com busca por placa. |
| ![Financeiro](docs/screenshots/financeiro.png) **BI financeiro** com receita rotativa e mensalista, exportação CSV e PDF. | ![Empresas](docs/screenshots/empresas.png) **Diretório de empresas** com vínculos e pendências de acesso. |
| ![Auditoria](docs/screenshots/auditoria.png) **Trilha de auditoria** de quem fez o quê, com filtros. | ![Modo suporte](docs/screenshots/modo-suporte.png) **Modo suporte** com motivo, prazo de expiração e encerramento. |

---

## Início rápido

Pré-requisitos: **Docker** e **Docker Compose**.

```bash
# 1. Configuração
cp .env.example .env
# edite .env: JOB_QUEUE_KEY e, para e-mails, MAIL_* e SUPPORT_TEAM_EMAIL

# 2. Subir os serviços (app, worker, MySQL, phpMyAdmin)
docker compose up -d --build

# 3. Criar/atualizar o schema
docker compose exec app php cli/migrate.php migrate

# 4. Criar o primeiro Super-Admin (a senha temporária vai por e-mail via fila)
docker compose exec app php cli/create-super-admin.php \
  --name="Administrador da Plataforma" \
  --email="admin@example.com"
```

| Serviço | Endereço |
| --- | --- |
| Aplicação | http://localhost:8080 |
| phpMyAdmin | http://localhost:8081 |
| MySQL (host) | `127.0.0.1:3306` (ou `DB_HOST_PORT`), banco `parking` |

> As credenciais `root/root` do `compose.yaml` servem **apenas para
> desenvolvimento local**. Se a porta 3306 já estiver ocupada por um MySQL
> instalado na máquina, defina `DB_HOST_PORT=3307` no `.env`: app e worker usam a
> rede interna do Docker e não dependem dessa porta.

---

## Configuração

Todas as opções estão documentadas em [`.env.example`](.env.example). Variáveis
definidas no ambiente real (compose, CI, orquestrador) têm precedência sobre o
`.env`, e o arquivo é opcional em containers.

| Variável | Para quê |
| --- | --- |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Conexão MySQL. |
| `DB_HOST_PORT` | Porta em que o Docker Compose publica o MySQL no host (padrão 3306). |
| `JOB_QUEUE_KEY` | Chave AES-256-GCM dos payloads da fila (mín. 24 caracteres). **Obrigatória.** |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_*` | SMTP usado pelo worker. |
| `SUPPORT_TEAM_EMAIL` | Caixa que recebe os tickets. |
| `SUPPORT_ACCESS_TTL_MINUTES` | Duração máxima de um acesso de suporte (padrão 60). |
| `SUPPORT_ACCESS_NOTIFY_TENANT` | `true` avisa os admins da empresa quando o suporte entra. |
| `LOGIN_MAX_ATTEMPTS`, `LOGIN_WINDOW_MINUTES`, `LOGIN_LOCK_MINUTES` | Proteção contra força bruta. |
| `APP_FORCE_HTTPS`, `APP_TRUST_PROXY` | Cookie `Secure` e HSTS atrás de HTTPS/proxy. |
| `APP_DEBUG` | Exibe erros PHP (nunca em produção). |

---

## Arquitetura

PHP com MVC próprio, organizado em módulos com camadas
`Domain` / `Application` / `Infrastructure` / `Presentation`. As views usam Blade
(`illuminate/view`) e o Apache aponta para `public/`.

```mermaid
flowchart LR
    B[Navegador] -->|HTTP + CSRF| R[Router]
    R --> M[IdentityMiddleware<br/>TenantMiddleware<br/>AuthorizeMiddleware]
    M --> C[Controllers]
    C --> S[Serviços de aplicação]
    S --> DB[(MySQL)]
    S -->|JobDispatcher| Q[(background_jobs)]
    W[Worker] -->|reserva / retry| Q
    W --> SMTP[SMTP]
```

Uma requisição autenticada passa por:

1. **Router**: valida o token CSRF de toda requisição que altera estado.
2. **IdentityMiddleware**: carrega o usuário, confere se o acesso não foi
   revogado, revalida a sessão de suporte e resolve as permissões.
3. **TenantMiddleware**: define a empresa ativa e bloqueia acesso a empresa
   sem vínculo, gerando alerta de segurança.
4. **AuthorizeMiddleware**: exige a permissão da rota (ex.: `vehicle.checkout`).

Módulos em `app/`: `Parking`, `Billing`, `Finance`, `Companies`, `Identity`,
`Authorization`, `Support` e `Shared` (value objects, fila, SMTP).

---

## Segurança

| Ameaça | Proteção |
| --- | --- |
| **CSRF** | Token por sessão validado no `Router` para todo POST/PUT/PATCH/DELETE (419 se inválido). `public/js/Csrf.js` injeta o token em formulários e `fetch`. Logout só por POST. |
| **SQL injection** | Prepared statements reais (`EMULATE_PREPARES=false`), *stacked queries* desabilitadas e `tests/SqlInjectionGuardTest.php` barrando SQL interpolado ou superglobais em `prepare/query/exec`. |
| **XSS** | Escape no Blade/`htmlspecialchars`; e-mails escapam todo conteúdo do usuário; `nosniff`. |
| **Sessão** | Cookie `HttpOnly` + `SameSite=Lax` (+ `Secure` em HTTPS), modo estrito, ID regenerado no login e na entrada em suporte, token CSRF rotacionado. |
| **Força bruta** | Bloqueio por e-mail+IP após N falhas, mensagem genérica (sem enumeração de e-mails) e verificação de senha com tempo constante. |
| **Clickjacking** | `X-Frame-Options: SAMEORIGIN`. |
| **Vazamento entre empresas** | Filtro obrigatório de `company_id` nos repositórios (*fail-closed*) e auditoria de tentativas de acesso cruzado. |
| **Vazamento de erros** | `display_errors` desligado; falhas de banco vão só para o log. |
| **Dados sensíveis na fila** | Payloads cifrados (AES-256-GCM, autenticado) e apagados quando o job conclui. |
| **Header injection em e-mail** | Nomes e assuntos sem quebras de linha nem caracteres de controle (`SmtpMailerFactory::headerSafe`). |

Checklist de produção: [`docs/operations/security-hardening-go-live.md`](docs/operations/security-hardening-go-live.md).

---

## Fila de jobs e e-mails

**Nenhum e-mail é enviado dentro de uma requisição HTTP.** A aplicação grava um
job em `background_jobs` e o serviço `worker` faz o envio. Se o SMTP estiver
lento ou fora do ar, o usuário não espera e nada se perde.

| Job | Quando |
| --- | --- |
| `mail.password_otp` | Recuperação de senha. |
| `mail.temporary_password` / `mail.reactivation_password` | Criação/reativação de usuário. |
| `mail.account_created` | Boas-vindas a uma nova conta. |
| `mail.checkout_receipt` | Recibo de checkout (um por estadia). |
| `mail.support_ticket.team` / `mail.support_ticket.confirmation` | Novo ticket de suporte. |
| `mail.support_access.notice` | Aviso aos admins da empresa sobre acesso de suporte (opcional). |

**Garantias:**

- **Transacional:** o job é gravado na mesma transação do dado que o originou
  (ticket, checkout, usuário). Se a transação falhar, o e-mail não sai.
- **Idempotente:** jobs com `unique_key` (recibo, ticket) nunca duplicam.
- **Retry com backoff:** 30s, 60s, 120s... até 1h; depois `FAILED`.
- **Falha permanente:** erros que não se resolvem com retry (destinatário
  inválido, payload corrompido) vão direto para `FAILED`.
- **Recuperação:** jobs presos em `PROCESSING` por worker interrompido voltam
  para a fila.

```bash
docker compose logs -f worker                         # acompanhar o worker
docker compose exec app php cli/jobs.php stats        # contagem por status
docker compose exec app php cli/jobs.php failed       # últimos erros
docker compose exec app php cli/jobs.php retry        # reprocessar FAILED (--id=N para um só)
docker compose exec app php cli/jobs.php purge --days=30
```

**Criar um job novo:** registre o handler em
`app/Shared/Application/DefaultJobHandlers.php` e enfileire com
`JobDispatcher::fromConnection($pdo)->dispatch('mail.meu_job', $payload)`.

---

## Tickets de suporte

Em **Contato**, o usuário abre um ticket. O sistema:

1. valida os dados e aplica limite por hora (`SUPPORT_TICKET_HOURLY_LIMIT`);
2. grava o ticket em `support_tickets` com número `TK-AAAAMMDD-XXXXXX`;
3. enfileira o aviso à equipe (com *Reply-To* do solicitante) e a confirmação ao
   solicitante;
4. redireciona (Post/Redirect/Get), então recarregar a página não duplica o
   ticket.

O usuário vê o número na hora e a lista dos seus últimos tickets.

---

## Acesso de suporte ao ambiente do cliente

O Super-Admin pode entrar no ambiente de uma empresa para dar suporte. O acesso
é **justificado, temporário e auditado**:

```mermaid
sequenceDiagram
    actor SA as Super-Admin
    participant App
    participant DB as support_access_sessions
    participant Audit as audit_logs
    SA->>App: escolhe a empresa + motivo (+ ticket)
    App->>DB: cria sessão (expira em N min)
    App->>Audit: IMPERSONATION_STARTED (motivo, ticket)
    loop cada requisição
        App->>DB: sessão ativa, do mesmo usuário e empresa?
    end
    alt expirou / encerrou / logout
        App->>DB: encerra (EXPIRED, MANUAL, LOGOUT...)
        App->>Audit: IMPERSONATION_ENDED
        App-->>SA: volta ao dashboard global
    end
```

- **Motivo obrigatório** (mín. 10 caracteres). O **ticket** é opcional; se
  informado, precisa existir e ser da mesma empresa.
- **Prazo:** expira em `SUPPORT_ACCESS_TTL_MINUTES` (padrão 60 min).
- **Validação no banco a cada requisição:** encerrar a sessão no banco corta o
  acesso imediatamente, mesmo com a sessão PHP aberta.
- **Uma sessão por vez:** entrar em outra empresa encerra a anterior.
- **Perfil simulado:** dentro do suporte, o Super-Admin pode navegar como
  `admin`, `operator` etc. para reproduzir o que o cliente vê.
- **Visibilidade:** banner fixo com empresa, perfil, motivo, ticket, horário de
  expiração e botão **Encerrar suporte**.
- **Transparência opcional:** com `SUPPORT_ACCESS_NOTIFY_TENANT=true`, os admins
  da empresa recebem um e-mail sempre que o suporte entra.

---

## Banco de dados e migrations

Migrations com **Phinx**, executadas só por CLI (nunca durante requisições) e
protegidas contra execução concorrente (`GET_LOCK`).

```bash
docker compose exec app php cli/migrate.php status
docker compose exec app php cli/migrate.php migrate
docker compose exec app php cli/migrate.php rollback
docker compose exec app php cli/migrate.php create AddExampleColumn
```

O primeiro `migrate` cria o schema em um banco vazio ou adota um banco existente
cujo schema já esteja completo. Runbook completo:
[`docs/operations/database-migrations.md`](docs/operations/database-migrations.md).

---

## Testes e CI

```bash
bash tests/ci/run-unit.sh            # unitários, segurança e contratos (sem banco)
bash tests/ci/run-static-analysis.sh # lint PHP/JS, composer audit, segredos versionados
bash tests/ci/run-integration.sh     # MySQL real: migrations, concorrência, fila, suporte
```

A integração exige `DB_*` e `JOB_QUEUE_KEY` apontando para um banco **descartável**.

O `composer.lock` é resolvido para **PHP 8.2** (`config.platform.php` no
`composer.json`), a versão mínima suportada e a usada no CI. Assim, um
`composer update` feito numa máquina com PHP mais novo não trava dependências
que o CI não consegue instalar. E-mails usam **PHPMailer 7**; o
`composer audit` roda no CI e bloqueia dependências com vulnerabilidade conhecida.

O CI (GitHub Actions) roda as três suítes e o build da imagem Docker. O fluxo é
**Git Flow**: `feature/*` → `develop` → `release/*` → `main`
([`docs/operations/ci-cd-gitflow.md`](docs/operations/ci-cd-gitflow.md)).

---

## Estrutura do projeto

```text
swiftlypark/
├── app/
│   ├── Authorization/   # RBAC, resolução de papéis/permissões
│   ├── Billing/         # tarifas e contratos mensalistas
│   ├── Companies/       # empresas e tipos de vaga
│   ├── Context/         # IdentityContext e TenantContext por requisição
│   ├── Controllers/     # controllers transversais (login, perfil, contato, API de tenant)
│   ├── Finance/         # ledger, relatórios, ajustes
│   ├── Identity/        # provisionamento e ciclo de vida de usuários
│   ├── Middleware/      # identidade, tenant, autorização
│   ├── Parking/         # vagas, check-in, checkout
│   ├── Security/        # CSRF, sessão, headers, throttle de login
│   ├── Shared/          # fila de jobs, SMTP, value objects
│   ├── Support/         # tickets e sessões de acesso de suporte
│   └── Views/           # templates Blade
├── cli/                 # worker.php, jobs.php, migrate.php, create-super-admin.php
├── config/              # banco e carregamento de ambiente
├── core/                # Router, Controller base, renderer Blade
├── database/phinx/      # migrations
├── docs/                # arquitetura, specs, operações, histórico de refatorações
├── public/              # index.php, JS e uploads
├── routes/web.php       # rotas e guardas de acesso
└── tests/               # unitários, segurança e integração
```

---

## Documentação

- [`docs/README.md`](docs/README.md): índice geral.
- [`docs/refactors/`](docs/refactors/README.md): histórico de refatorações
  (a mais recente é a
  [REFACTOR-046](docs/refactors/REFACTOR-046-SECURITY-JOBS-SUPPORT-ACCESS.md)).
- [`docs/specs/`](docs/specs/): especificações funcionais e de segurança.
- [`docs/operations/`](docs/operations/): migrations, CI/CD e checklist de produção.

## Licença

Distribuído sob a licença [Apache 2.0](LICENSE).
