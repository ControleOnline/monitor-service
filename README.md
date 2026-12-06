# monitor-service

Monitor distribuído da Controle Online. Cada instância (`c3po.controleonline.com`, `r2d2.controleonline.com`...)
roda sozinha, em hospedagem diferente, e checa os mesmos serviços: a redundância vem de vários monitores
independentes, não de um servidor único.

- Épica: ControleOnline/app-community#1848.
- Repositório **público** (padrão open source da Controle Online). Nenhum segredo vai para o git.

## Requisitos

- PHP **8.4.1+** (Symfony 8.2, a versão estável mais nova). Na Locaweb, selecione PHP 8.4 ou superior no painel
  da hospedagem; se o plano não oferecer, registrar na issue antes de rebaixar o Symfony.
- MySQL 8 (ou MariaDB compatível).
- Sem workers nem processos longos: tudo roda dentro de requisições HTTP curtas.

## Endpoints

| Rota | Uso |
| --- | --- |
| `GET /health` | Healthcheck no contrato padrão (`status`, `version`, `timestamp`). Não usa o banco. |
| `GET /monitor/run` | Um ciclo do monitor, chamado pelo **cron web** externo. Exige token. |

### Token do `/monitor/run`

Envie `Authorization: Bearer <MONITOR_RUN_TOKEN>` (preferido) ou `?token=<MONITOR_RUN_TOKEN>` (para serviços de
cron web que não aceitam cabeçalho). Sem token válido a resposta é `401`. Token vazio no servidor = sempre `401`.

O ciclo respeita `MONITOR_RUN_MAX_SECONDS` (padrão 20 s), abaixo do limite de execução da hospedagem.

## Configuração

- `.env` (versionado) tem apenas valores padrão, sem segredos.
- No servidor, os valores reais ficam em **`.env.local`** (fora do git e nunca sobrescrito pelo deploy).
  Modelo: [`.env.example`](.env.example).
- `DATABASE_URL`: usuário MySQL do admin (leitura e escrita).
- `DATABASE_READONLY_URL`: usuário **só leitura** (`SELECT`), usado pelo ciclo do monitor.
- `config/clients/`: um arquivo por cliente. Só `example.yaml` é versionado; os reais podem ter segredos.

## Cache em disco

O catálogo lido de bancos fica em `var/monitor/cache` (fora de `var/cache`, então `cache:clear` não o apaga).
Dentro de `MONITOR_CATALOG_TTL` o `/monitor/run` não consulta o banco; se o banco cair, o último valor bom continua
sendo usado e o erro aparece em `sourceErrors` no resumo.

## Desenvolvimento

```bash
composer install
php -d extension=pdo_sqlite vendor/bin/phpunit
symfony serve -d
```

## Build do deploy

A hospedagem pode não ter Composer: o `vendor/` é gerado no runner do GitHub Actions
(`composer install --no-dev --optimize-autoloader --classmap-authoritative`) e enviado por FTP junto com o código.
`.env.local`, `config/clients/*` e `var/` do servidor nunca são sobrescritos. O workflow chega na task #1859.

## Fluxo de branches

`task-N` → PR para `dev` → `rc/X.Y.Z-rc.N` a partir de `master` (com `.release/rc-manifest.json` congelado) →
PR para `master` → tag `vX.Y.Z`. Ruleset "ControleOnline protected integration flow" em `master`, `dev` e `staging`.
