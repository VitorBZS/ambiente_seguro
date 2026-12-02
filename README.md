# Ambiente Seguro — Simulador Educacional de Monitoramento Ambiental e Boletins (IA + RAG)

> **AVISO IMPORTANTE:** Aplicação **pública de finalidade exclusivamente educacional**. Os dados, cenários, classificações e boletins são **simulados**. Este sistema **não é oficial da Defesa Civil** e **não emite alertas reais** (nenhum envio por SMS, WhatsApp, e-mail de alerta, sirene ou canal externo).

---

## 1. Pré-requisitos
- PHP 8+ (ex.: `D:\XAMPP\php\php.exe`) com extensões `pdo_mysql`, `pdo_sqlite`, `curl`, `mbstring`, `openssl`.
- MariaDB (`mysqld.exe`).
- Node.js 18+ e npm (`node`, `npm`) para broker/worker MQTT em ambiente controlado.

---

## 2. Configuração de Ambiente (`.env`)
Copie o arquivo de exemplo para `.env` e defina valores próprios (nunca versione `.env`):
```powershell
Copy-Item .env.example .env
```

Variáveis principais:
- **Banco de Dados:** `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`.
- **Aplicação & Segurança HTTP/HTTPS:**
  - `APP_URL` (ex.: `https://seu-dominio.edu.br`)
  - `TRUSTED_PROXIES` (lista separada por vírgula de IPs de proxy reverso confiáveis para `X-Forwarded-Proto` / `X-Forwarded-For`)
  - `FORCE_HTTPS_COOKIES` (`true` em produção HTTPS)
  - `CORS_ALLOWED_ORIGINS` (origens explicitamente permitidas, separadas por vírgula; vazio = apenas mesma origem)
  - `MAX_REQUEST_BODY_BYTES` (limite do corpo HTTP JSON, padrão `65536`)
- **E-mail SMTP (Cadastro Público e Recuperação de Senha):**
  - `MAIL_HOST`, `MAIL_PORT`, `MAIL_USER`, `MAIL_PASS`, `MAIL_FROM`, `MAIL_FROM_NAME`, `MAIL_ENCRYPTION` (`tls`, `ssl` ou `none`).
  - Se `MAIL_HOST` ou `MAIL_FROM` não estiverem configurados, cadastro público e recuperação de senha retornam HTTP `503` (não simulam envio).
- **IA & RAG:**
  - `AI_API_KEY` (`dummy_mock_key` ativa resumo educativo determinístico; chave real é enviada via header `x-goog-api-key`)
  - `AI_MODEL`, `AI_TIMEOUT_SECONDS`, `AI_MAX_OUTPUT_TOKENS`, `AI_TEMPERATURE`
  - `AI_QUOTA_HOURLY_USER`, `AI_QUOTA_DAILY_USER`, `AI_QUOTA_HOURLY_GLOBAL`, `AI_QUOTA_DAILY_GLOBAL`
  - `RAG_MIN_SCORE` (padrão `0.15`)

---

## 3. Fluxo Educacional, Isolamento e Expiração
1. **Cadastro e Autenticação:** Qualquer pessoa pode se cadastrar com e-mail e senha (`POST /api/v1/auth/register`), confirmar o e-mail por link de uso único e expirável (`GET /api/v1/auth/verify-email`) e acessar o simulador.
2. **Simulador e Execuções (`run_id`):** O simulador está sempre habilitado no menu principal para todos os usuários autenticados (não depende de `SIMULATOR_ENABLED` nem de papel administrativo) e pode ser usado só com REST, sem broker MQTT. Cada submissão gera um `run_id` único associado ao `owner_id` da sessão autenticada.
3. **Motor Determinístico (`RiskEngine`):** Avalia as dimensões usando horários observados (`timestamp`), thresholds demonstrativos e marca ausência/obsolescência como `INDETERMINATE` (nunca `NORMAL`). A IA não altera scores ou classificações.
4. **RAG e Geração de Boletim Simulado:** O `RAGService` consulta apenas fontes e chunks com `status = 'approved'` (nunca `draft_for_human_review`, `pending` ou `excluded`). Sem suporte aprovado, a geração informa explicitamente *"Sem suporte documental aprovado encontrado"*.
5. **Aceite, Recusa e Expiração (24h):**
   - **Aceitar:** publica o alerta simulado apenas na seção **Alertas** da própria conta.
   - **Visibilidade vs. Remoção Física:** alertas aceitos deixam de aparecer nas listagens após **24 horas contadas da criação** (`expires_at > NOW()`). A remoção física no banco é executada apenas via rotina de manutenção (`php database/cleanup_expired.php`), não em toda requisição HTTP.
   - **Recusar:** encerra o fluxo e apaga fisicamente o boletim, a avaliação (`risk_assessments`) e a telemetria associada ao `run_id` daquela execução.

---

## 4. Banco de desenvolvimento e Migrations (Windows/XAMPP)

> **ATENÇÃO:** nunca aponte `DB_NAME` para o banco legado `ambiente_seguro`. Use um banco de
> desenvolvimento **novo e vazio** (ex.: `ambiente_seguro_dev_v2`). O `database/migrate.php`
> exige `DB_NAME` explícito e **aborta** se detectar schema legado/incompatível ou estado
> parcial, sem tentar "consertar" automaticamente.

### 4.1 Criar o banco de desenvolvimento novo
```powershell
D:\XAMPP\mysql\bin\mysql.exe -u root -e "CREATE DATABASE ambiente_seguro_dev_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

### 4.2 Configurar o `.env`
```powershell
Copy-Item .env.example .env
```
No `.env`, defina `DB_NAME=ambiente_seguro_dev_v2` (ou outro banco novo). **Não** aponte para `ambiente_seguro`.

### 4.3 Executar as migrations no banco novo
```powershell
$env:DB_NAME = "ambiente_seguro_dev_v2"
D:\XAMPP\php\php.exe database/migrate.php
```
O script:
- informa qual banco será alterado;
- executa um **preflight** (rejeita banco legado/incompatível/parcial **antes** de aplicar DDL);
- aplica `schema.sql` (idempotente), as migrations versionadas `v2` e `v3` (registradas em `schema_migrations`) e o `seed.sql`;
- nunca executa `DROP DATABASE`, `DROP TABLE` ou `TRUNCATE`; nunca altera o banco legado.

Repetir o comando é seguro (idempotente): migrations já aplicadas são detectadas e não reexecutadas.

### 4.4 Limpeza periódica
```powershell
D:\XAMPP\php\php.exe database/cleanup_expired.php
```

### 4.5 Diagnóstico do erro de chave estrangeira (`errno: 150`)
O erro `Can't create table 'ambiente_seguro.stations' ... errno: 150` ocorria porque o `schema.sql`
(atual) define `cities.id`/`sectors.id`/`stations.sector_id` como `VARCHAR(50)`, enquanto o banco
**legado** `ambiente_seguro` tinha essas colunas como `INT UNSIGNED`. Aplicar o schema atual sobre o
banco legado gera uma FK incompatível. A solução é migrar em um **banco novo** (seção 4.1), não no legado.

---

## 5. Execução local, cadastro e login por e-mail

### 5.1 Iniciar a aplicação
```powershell
D:\XAMPP\php\php.exe -S 127.0.0.1:8000 -t public public/index.php
```
Acesse `http://127.0.0.1:8000/` (redireciona para `login.html`).

### 5.2 Cadastro, verificação de e-mail e login
1. Abra **Criar conta**, informe **e-mail** e **senha** (mínimo 8 caracteres) e envie.
2. Se o serviço de e-mail estiver configurado (seção 5.3), você receberá um link de confirmação
   que abre `verify.html` (página neutra — o token **não** é exibido na interface nem devolvido pela API).
3. Abra o link para confirmar o e-mail; a conta passa a permitir login.
4. Faça **login com e-mail e senha**. O campo `username` do banco é apenas um identificador interno e
   **nunca** é aceito nem solicitado como forma de login.
5. **Recuperar senha:** informe o e-mail; a resposta é sempre neutra (exista ou não a conta). Se houver
   conta ativa, um link com token de uso único e expirável é enviado para definir a nova senha.

Regras aplicadas no fluxo de autenticação: e-mail normalizado/validado; senha com `password_hash` +
`password_verify`; conta precisa estar **ativa** e com e-mail **verificado**; proteção **CSRF**;
renovação do ID de sessão após autenticar; cookies seguros em HTTPS; rate limiting em cadastro, login,
verificação e recuperação; tokens armazenados apenas como **hash SHA-256**, de uso único e com expiração.

### 5.3 Configuração de e-mail em desenvolvimento
No `.env`, preencha `MAIL_HOST`, `MAIL_PORT`, `MAIL_USER`, `MAIL_PASS`, `MAIL_FROM`, `MAIL_FROM_NAME`,
`MAIL_ENCRYPTION`. Sem isso, cadastro e recuperação retornam HTTP `503` e **não** simulam envio.
Para testar sem e-mail real, use um *mail catcher* local (ex.: MailHog/Mailpit) apontando `MAIL_HOST`/`MAIL_PORT`
para ele. Nunca versione segredos nem exponha tokens pela API pública.

---

## 6. Testes (exclusivamente em banco de teste)

> Execute os testes que usam MySQL (`test_migrations`, `test_rbac_and_auth_flow`,
> `test_fase6_dashboard`) **em sequência**, pois eles compartilham o banco de teste. Nunca execute
> migrations/testes contra o banco legado `ambiente_seguro`.

```powershell
# Migrations: instalação em banco vazio, reexecução idempotente, preflight de banco
# legado/incompatível e estado parcial (cria bancos novos 'ambiente_seguro_test_mig_<timestamp>')
$env:DB_NAME = "ambiente_seguro_dev_v2"
D:\XAMPP\php\php.exe tests/test_migrations.php

# Autenticação por e-mail (SQLite em memória, sem banco real)
D:\XAMPP\php\php.exe tests/test_auth_email_flow.php

# Especificação v1.0 e segurança/RAG (SQLite em memória)
D:\XAMPP\php\php.exe tests/test_v1_spec.php
D:\XAMPP\php\php.exe tests/test_security_and_rag.php

# Login por e-mail/CSRF/RBAC e dashboard HTTP em banco MySQL isolado 'ambiente_seguro_test'
D:\XAMPP\php\php.exe tests/test_rbac_and_auth_flow.php
D:\XAMPP\php\php.exe tests/test_fase6_dashboard.php
```
Os testes de migração **criam** bancos de teste e **não** os removem automaticamente (nenhum comando
destrutivo é executado); remova-os manualmente se desejar. Nenhum teste toca em bancos legado/produção.

> **Testes legados (não fazem parte da suíte atual):** `tests/test_fase3.php` e `tests/test_fase5.php`
> foram escritos para os contratos **pré-v1.0** de telemetria e de boletins (payload achatado sem
> proprietário, `assessment.risk_level`/`score_final`, `BulletinService::publish()`), substituídos pelo
> envelope v1.0 coberto por `test_v1_spec.php` e `test_security_and_rag.php`. Mantidos apenas como
> histórico; não são executados pela suíte atual.
