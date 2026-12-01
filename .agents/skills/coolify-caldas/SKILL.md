---
name: coolify-caldas
description: "Gerenciar com segurança a instância Coolify da vps-caldas via MCP, REST API e SSH: projetos, aplicações, bancos, Docker Compose, Traefik, domínios, SSL, GHCR, GitHub App, Cloudflare, deploys, backups e troubleshooting."
metadata:
  version: 2.0
  openclaw:
    category: "infrastructure"
    requires:
      bins:
        - curl
        - ssh
      env:
        - COOLIFY_API_KEY
        - CLOUDFLARE_API_TOKEN
---

# Coolify — API REST (vps-caldas)

## Contexto

Instância própria do Coolify rodando na VPS (`ssh vps-caldas`, `194.163.141.192`), acessível via painel em `https://cy.caldasindica.com`. Toda operação de escrita (criar/deployar/configurar) pode ser feita pela **API REST via curl** ou via MCP Server (`https://cy.caldasindica.com/mcp`). SSH (`vps-caldas`) é usado para operações no host e inspeção de containers Docker direto (`docker ps`, `docker logs`, `docker inspect`).

Credenciais: `COOLIFY_API_KEY` e `COOLIFY_BASE_URL` no `.env` da raiz do projeto.

```bash
KEY="<COOLIFY_API_KEY_FROM_ENV>"
BASE="https://cy.caldasindica.com/api/v1"
curl -s -H "Authorization: Bearer $KEY" "$BASE/<endpoint>"
```

Ambientes conhecidos: **Projeto "caldas_indica"** (`uuid: nqct8tdvlo6kx8zzf1uf2tnt`), environment `production` (`uuid: sd2un9oenntyw11rcnyu47e9`). Servidor localhost (`uuid: 8et2xr43afexu9spzrvfanml`).

---

## 1. Descoberta — sempre antes de criar algo

```bash
# Servidor (localhost, is_coolify_host=true)
curl -s -H "Authorization: Bearer $KEY" "$BASE/servers"

# Projetos e environments
curl -s -H "Authorization: Bearer $KEY" "$BASE/projects"
curl -s -H "Authorization: Bearer $KEY" "$BASE/projects/<project_uuid>"
curl -s -H "Authorization: Bearer $KEY" "$BASE/projects/<project_uuid>/environments"

# Overview geral de recursos
curl -s -H "Authorization: Bearer $KEY" "$BASE/resources"
```

---

## 2. Serviços (docker-compose / templates one-click)

### Via docker-compose.yml customizado

```bash
COMPOSE_B64=$(base64 -i meu-compose.yml)
curl -s -X POST "$BASE/services" \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d "{\"name\":\"meu-servico\",\"project_uuid\":\"nqct8tdvlo6kx8zzf1uf2tnt\",\"environment_name\":\"production\",\"server_uuid\":\"8et2xr43afexu9spzrvfanml\",\"docker_compose_raw\":\"$COMPOSE_B64\",\"instant_deploy\":false}"
```
`docker_compose_raw` **deve ser codificado em base64**.

### Start / restart / stop de serviços

```bash
curl -s -X POST "$BASE/services/<service_uuid>/start"   -H "Authorization: Bearer $KEY"
curl -s -X POST "$BASE/services/<service_uuid>/restart" -H "Authorization: Bearer $KEY"
curl -s -X POST "$BASE/services/<service_uuid>/stop"    -H "Authorization: Bearer $KEY"
```

---

## 3. Applications (deploy direto de repositório Git / Dockerfile / imagem Docker)

| Endpoint | Uso |
|---|---|
| `POST /applications/public` | Repositório git público |
| `POST /applications/private-github-app` | Repo privado via GitHub App conectado |
| `POST /applications/dockerfile` | Dockerfile inline |
| `POST /applications/dockerimage` | Imagem Docker pronta (registry) |

### Start / restart / stop / logs

```bash
curl -s -X POST "$BASE/applications/<uuid>/start"   -H "Authorization: Bearer $KEY"
curl -s -X POST "$BASE/applications/<uuid>/restart" -H "Authorization: Bearer $KEY"
curl -s -X POST "$BASE/applications/<uuid>/stop"    -H "Authorization: Bearer $KEY"
curl -s -H "Authorization: Bearer $KEY" "$BASE/applications/<uuid>/logs"
```

---

## 4. Databases

Endpoints de criação:
```
POST /databases/postgresql
POST /databases/mysql
POST /databases/mariadb
POST /databases/mongodb
POST /databases/redis
POST /databases/clickhouse
```

---

## 5. Env vars

```bash
# Listar envs de um serviço
curl -s -H "Authorization: Bearer $KEY" "$BASE/services/<uuid>/envs"

# Adicionar em lote (bulk)
curl -s -X PATCH "$BASE/services/<uuid>/envs/bulk" \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"data":[{"key":"VAR1","value":"a"},{"key":"VAR2","value":"b"}]}'
```

---

## 6. Inspeção via SSH

```bash
ssh vps-caldas "docker ps"
ssh vps-caldas "docker logs <container> --tail 100"
ssh vps-caldas "docker inspect <container>"
```

## 7. Guardrails de operação

- Descobrir o estado atual antes de criar, alterar, deployar, parar ou remover.
- Tratar apagar/recriar banco, volume, serviço ou DNS como destrutivo; confirmar impacto, dependências e backup antes de executar.
- Após qualquer escrita, consultar o recurso específico e validar projeto, environment, server, destination, status, container, domínio, volume e logs. HTTP 2xx não prova saúde.
- Nunca imprimir ou versionar secrets. Não incluir credenciais em Dockerfile, Compose, imagem ou logs.
- Produção usa tag GHCR imutável por commit; não usar somente `latest`.
- Banco deve ser privado, persistente, com usuário runtime separado de migration e backup/restauração testados.
- Não considerar concluído sem health check, HTTPS, smoke test e rollback definido.

## 8. MCP, REST e descoberta completa

Use MCP para leitura e inventário quando disponível: infraestrutura, servidores, projetos, environments, applications, databases e services. Use REST para escrita, envs bulk, deploy, start/stop/restart, volumes e backups. SSH serve para Docker e troubleshooting quando API/MCP não bastar.

```bash
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/servers"
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/projects"
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/projects/<project_uuid>/environments"
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/resources"
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/servers/<server_uuid>/destinations"
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/deployments"
```

Depois de criar projeto, confirme o environment `production`. Se uma resposta resumida tiver campos nulos, consulte o recurso específico; não infira que vínculos ou deploy foram aplicados.

## 9. Deploy full-stack, GitHub App e GHCR

Para repositórios privados, prefira GitHub App. Para imagem pronta, use `POST /applications/dockerimage` com GHCR privado e credenciais do registry no Coolify. Web, worker e scheduler devem usar a mesma tag imutável.

Checklist Laravel: PHP 8.5; assets compilados no CI; health endpoint sem secrets; envs somente em runtime; migrations uma vez por release; storage persistente/S3; logs e rollback validados.

```bash
curl -fsS -X POST "$BASE/deploy?uuid=<resource_uuid>" -H "Authorization: Bearer $KEY"
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/deployments/applications/<application_uuid>"
curl -fsS -H "Authorization: Bearer $KEY" "$BASE/deployments/<deployment_uuid>"
```

## 10. Docker Compose e databases

Em services Compose, `docker_compose_raw` deve ser base64. Declare volumes persistentes, rede `coolify` e healthchecks; evite portas públicas, `container_name` fixo e secrets no YAML. Separe web/worker/scheduler quando forem processos distintos.

Para PostgreSQL/Redis, use `is_public=false`, volume próprio, limites, backup e usuário separado. Use `environment_name` e destination conforme o contrato da versão instalada e valide que o recurso realmente criou container. Um status `exited:unhealthy` ou recurso sem vínculo não está pronto: consulte logs e deployment antes de recriar.

Env vars usam `/applications/<uuid>/envs`, `/databases/<uuid>/envs` ou `/services/<uuid>/envs`; bulk via `PATCH .../envs/bulk`. Volumes usam `/storages`; backups usam `/backups`.

## 11. MinIO/S3, Traefik, domínios e Cloudflare

O MinIO existente usa `s3.caldasindica.com` e `minio.caldasindica.com`, com volume persistente. Use bucket exclusivo, credenciais próprias, endpoint S3, path-style quando necessário e caminhos com `tenant_id`. Não guardar uploads importantes no filesystem efêmero.

Traefik atende 80/443, força HTTPS e usa Let's Encrypt. Ordem: aplicação saudável → hostname no Coolify → DNS → SSL → smoke test. DNS não escolhe container.

```text
vps.caldasindica.com       A       <IP da VPS>
gestao.caldasindica.com    CNAME   vps.caldasindica.com
www.cliente.com             CNAME   vps.caldasindica.com
```

```bash
CF_TOKEN=$(sed -n 's/^CLOUDFLARE_API_TOKEN=//p' /Users/murilloalves/Projects/CRCN/.env)
CF_BASE=https://api.cloudflare.com/client/v4
ZONE=$(curl -fsS -H "Authorization: Bearer $CF_TOKEN" "$CF_BASE/zones?name=caldasindica.com" | jq -r '.result[0].id')
curl -fsS -H "Authorization: Bearer $CF_TOKEN" "$CF_BASE/zones/$ZONE/dns_records?name=<hostname>"
```

Antes de alterar DNS, conferir conflito, proxy, TTL e impacto. Depois consultar o registro e testar DNS/HTTPS. O domínio raiz precisa de `www`, ALIAS/ANAME ou proxy compatível.

## 12. Health checks e troubleshooting

```bash
ssh vps-caldas "docker ps -a"
ssh vps-caldas "docker stats --no-stream"
ssh vps-caldas "docker logs <container> --tail 100"
ssh vps-caldas "docker inspect <container>"
```

- sem container: conferir payload, destination, environment, server e deployment;
- `unhealthy`: conferir comando, porta, variáveis e logs;
- 404/502: domínio, porta, router Traefik e container;
- HTTPS: DNS, proxy Cloudflare, challenge HTTP e hostname;
- migration: conexão, schema, role e conexão administrativa;
- fila: Redis, worker e `after_commit`;
- storage: endpoint, bucket, path-style e permissões;
- pressão: `free -h`, `df -h`, `docker stats`, volumes e limites.

Após corrigir, repetir health check, logs e transação funcional mínima. Rollback deve trocar a imagem por tag anterior sem apagar banco/volumes; migrations seguem expand-contract.

## 13. Deploy pela API em automações

Para workflows que precisam acionar uma aplicação existente, use a API REST oficial do Coolify em vez de automatizar cliques no painel. Confirme a versão instalada e a configuração atual antes de escolher endpoint, UUID e opções.

```bash
curl --fail-with-body --silent --show-error --request POST \
  "$BASE/deploy?uuid=<application_uuid>&force=false&cancel_previous=queued" \
  --header "Authorization: Bearer $KEY" \
  --header "Accept: application/json"
```

- Use `force=false` para manter o cache normal. `force=true` reconstrói sem cache; use apenas quando necessário. Confirme que `cancel_previous=queued` é suportado pela versão ativa antes de incluí-lo.
- A resposta fornece `deployment_uuid`. Não considere o deploy concluído só porque o `POST` retornou sucesso.
- Para acompanhar o estado, consulte `GET $BASE/deployments/applications/<application_uuid>?take=20`, selecione o mesmo `deployment_uuid`, aguarde `status=finished` e compare `commit` com o SHA esperado. Trate falha, cancelamento e timeout como erro. Essa leitura exige permissão `read`.
- Depois do estado final, confirme health check público e interno, domínio, estado do container, volume persistente e fluxo crítico afetado. Lembre que deploys com nome de container fixo podem causar uma breve indisponibilidade durante a substituição.

### Token e GitHub Actions

- Crie um token no time que contém a aplicação. Restrinja o acesso ao recurso específico. Use `deploy` para iniciar publicações e acrescente `read` somente quando for preciso consultar o estado e SHA; evite `write`, `delete`, `read:sensitive` e `root` para o pipeline.
- Defina expiração e rotação. Antes de criar uma nova credencial, obtenha confirmação explícita. Antes de copiar o valor para GitHub ou outro serviço, confirme especificamente qual segredo será enviado e para qual repositório/secret. Nunca peça ao usuário para enviar o token pelo chat.
- Armazene o token em GitHub Actions Secrets, não no workflow, Git, URL, linha de comando ou log. Dê acesso ao secret apenas ao job de deploy. Jobs de PR devem rodar testes sem receber a credencial.
- Evite `pull_request_target` para fazer checkout ou executar código de pull request com secrets. Dispare deploy somente em um evento confiável, como push em `main`, e confira se `main` está protegida: se não estiver, pushes diretos também podem publicar.
- Verifique se o plano do GitHub permite secrets de environment e branch protection em repositórios privados. Se não permitir, documente o limite e os caminhos alternativos; não suponha que o workflow bloqueia push direto.
- Confira API Access e allowlist de IPs. Em 27/11/2026, a instância `cy.caldasindica.com` estava com API Access habilitado e allowlist vazia; revalide. Runners hospedados do GitHub não têm IP de saída único, então não permita faixas amplas sem avaliar o impacto.

### Referência histórica: API DO DIOGO

Em 27/11/2026, a aplicação `API DO DIOGO` foi observada no projeto `CRCN Hospeda Reservas`, ambiente `production`, UUID `semlbdwchkrnmbrjte02mpqc`, usando `murilloimparavel/api-do-diogo`, branch `main`, Dockerfile `/Dockerfile` e porta interna `8013`. O volume `semlbdwchkrnmbrjte02mpqc-api-do-diogo-data-v2` estava montado em `/app/data`; o health check interno era `/api/health` e o público `https://api-do-diogo.caldasindica.com/health/live`. Esses valores localizam o recurso, mas não substituem uma inspeção atual antes de publicar.

Fontes oficiais: [API tokens](https://coolify.io/docs/core/security/credentials/api-tokens), [deploy webhooks](https://coolify.io/docs/core/automation/deploy-webhooks), [endpoint de deploy](https://coolify.io/docs/api/endpoints/deployments/deploy-by-tag-or-uuid).
