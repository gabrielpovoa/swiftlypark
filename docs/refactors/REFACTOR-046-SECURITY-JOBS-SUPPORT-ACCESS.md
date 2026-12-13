# REFACTOR-046 — Segurança, fila de jobs e acesso de suporte

## Controle

- Branch: `feature/security-jobs-support-access`
- Base: `develop`
- Data: 13/12/2026
- Estado: implementado; aguardando revisão/PR para `develop`

## Objetivo

Tornar a plataforma mais confiável e segura:

1. CSRF aplicado a toda requisição que altera estado, sem depender de cada controller;
2. reforço contra SQL injection e vazamento de erros de banco;
3. nenhum e-mail enviado de forma síncrona dentro de uma requisição HTTP;
4. ticket de suporte persistido e entregue pela fila;
5. acesso de suporte ao ambiente do cliente com motivo, prazo e trilha completa.

## Segurança

- `App\Security\Csrf`: um token por sessão, aceito em `csrf_token` (form) ou
  `X-CSRF-Token` (fetch). O `Core\Router` rejeita com **419** qualquer
  POST/PUT/PATCH/DELETE sem token válido, antes de chegar ao controller.
- `public/js/Csrf.js` injeta o token em todo formulário POST (inclusive
  `form.submit()` e formulários dinâmicos) e em `fetch`/axios da mesma origem.
- Os oito tokens CSRF próprios dos controllers (`login_csrf`, `admin_csrf`,
  `finance_csrf`...) foram unificados no token central.
- Rotas que antes não tinham CSRF passaram a ter: check-in, criação de vagas,
  perfil, foto, senha, ticket, troca de empresa e modo suporte.
- Logout virou `POST /login/logout`; `GET` só redireciona.
- `App\Security\SessionManager`: cookie `HttpOnly`, `SameSite=Lax`, `Secure`
  em HTTPS (`APP_FORCE_HTTPS`/`APP_TRUST_PROXY`), `use_strict_mode`.
- `App\Security\SecurityHeaders`: `X-Frame-Options`, `nosniff`,
  `Referrer-Policy`, `Permissions-Policy`, HSTS em HTTPS.
- Login: mensagem genérica (sem enumeração de e-mail), `password_verify`
  sempre executado (tempo constante), throttle por e-mail+IP
  (`App\Security\LoginThrottle`, tabela `login_attempts`) e rotação do token CSRF.
- `display_errors` desligado fora de `APP_DEBUG`.

### SQL injection

O acesso a dados já usava prepared statements. Foi reforçado:

- `Config\Database`: `ATTR_EMULATE_PREPARES=false` mantido e
  `MYSQL_ATTR_MULTI_STATEMENTS=false` (bloqueia stacked queries); erro de
  conexão vai só para o log (antes `die()` exibia host/usuário).
- `tests/SqlInjectionGuardTest.php`: análise por tokens que falha se SQL for
  montado com interpolação de variável ou se `$_GET/$_POST/...` aparecer no
  argumento de `prepare/query/exec`.

## Fila de jobs

- `JobRegistry` + `DefaultJobHandlers`: novo job = registrar handler; o worker
  não muda.
- `JobDispatcher`: cifra o payload e grava o job; usando a mesma conexão da
  transação, o job só existe se a transação confirmar (outbox).
- Idempotência por `unique_key` (`ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)`):
  recibo de checkout e e-mails de ticket nunca duplicam.
- `PermanentJobFailure`: erro que não se resolve com retry vai direto a `FAILED`.
- Backoff exponencial 30s → 1h; jobs presos em `PROCESSING` são recuperados.
- `cli/worker.php`: `--once`, `--queue`, `--max-jobs`, `--max-runtime`,
  `--sleep`, SIGTERM gracioso (quando `pcntl` existir), log com timestamp.
- `cli/jobs.php`: `stats`, `failed`, `retry`, `recover`, `purge`.
- `SmtpMailerFactory`: configuração SMTP única (antes copiada em 4 lugares),
  com timeout e proteção contra header injection.
- E-mail de boas-vindas (`NotificationService`) saiu do SMTP síncrono para a
  fila — a criação de usuário travava até 300s com SMTP lento.

## Tickets de suporte

- Tabela `support_tickets`; número `TK-AAAAMMDD-XXXXXX`.
- `OpenSupportTicket`: valida, limita (`SUPPORT_TICKET_HOURLY_LIMIT`), grava e
  enfileira aviso à equipe (`SUPPORT_TEAM_EMAIL`, com Reply-To) e confirmação
  ao solicitante, na mesma transação.
- Post/Redirect/Get evita ticket duplicado ao recarregar.
- A página lista os últimos tickets do usuário.

## Acesso de suporte ao ambiente do cliente

- Tabela `support_access_sessions`; serviço `SupportAccessService`.
- Vale para empresas das quais o Super-Admin **não** é membro; na própria
  empresa (ex.: SwiftlyPark) a troca é normal, sem motivo nem sessão de suporte.
- Entrar no ambiente de uma empresa exige **motivo** (≥ 10 caracteres);
  ticket é opcional e, se informado, deve existir e ser da mesma empresa.
- Prazo: `SUPPORT_ACCESS_TTL_MINUTES` (padrão 60).
- A sessão é revalidada no banco a cada requisição (`IdentityMiddleware`);
  expirada, revogada ou inexistente → contexto limpo, redirecionamento ao
  dashboard global com aviso.
- Uma sessão aberta por Super-Admin; encerramentos registrados como
  `MANUAL`, `EXPIRED`, `REPLACED`, `LOGOUT` ou `REVOKED`.
- Auditoria com motivo, ticket, prazo e duração.
- `SUPPORT_ACCESS_NOTIFY_TENANT=true` avisa por e-mail os admins da empresa.
- Banner mostra motivo, ticket, horário de expiração e botão "Encerrar suporte".

## Dependências

`composer audit` apontava vulnerabilidades. Atualizado dentro das faixas do
`composer.json` (só lock): `phpoffice/phpspreadsheet` 5.9 → 5.12 (XXE/DoS),
`symfony/*` 7.4.26, `nesbot/carbon` 3.15.2.

`phpmailer/phpmailer` foi migrado para `^7.4` (7.5.0) na branch
`feature/phpmailer-7`, eliminando os advisories restantes. Todos os mailers
foram validados enviando para um servidor SMTP local (autenticação, UTF-8,
Reply-To e bloqueio de header injection).

## Migrations

- `20261213000100_create_login_attempts`
- `20261213000200_add_background_job_reliability`
- `20261213000300_create_support_tickets`
- `20261213000400_create_support_access_sessions`

Todas reversíveis; testadas em banco vazio, rollback e reaplicação.

## Testes

- Novos: `CsrfProtectionTest`, `SqlInjectionGuardTest`, `SupportModuleTest`,
  `tests/Integration/SupportAndSecurityIntegrationTest.php`.
- Atualizados: `BackgroundJobQueueTest`, `ReliableEmailDeliveryTest`,
  `BladeSmallViewFoldersTest`, `GovernanceUserManagementTest`.

```bash
bash tests/ci/run-unit.sh
bash tests/ci/run-integration.sh   # requer MySQL
```

## Implantação

1. `php cli/migrate.php migrate`
2. Definir `SUPPORT_TEAM_EMAIL` (e, se desejado, `SUPPORT_ACCESS_*`).
3. Reiniciar o `worker`.
4. Sessões de suporte abertas antes do deploy são encerradas na primeira
   requisição: o Super-Admin precisa entrar de novo informando o motivo.
