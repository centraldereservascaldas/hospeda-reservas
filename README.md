# Hospeda Reservas

Aplicação de reservas com frontend React 19, TypeScript, Vite 6 e Tailwind CSS 4; API Laravel 13/PHP 8.3+; banco de dados configurável via Laravel (PostgreSQL no servidor, SQLite local por padrão). A autenticação Laravel/PostgreSQL está em implementação local. A produção ainda usa a autenticação atualmente implantada até que a migração de dados e o corte sejam planejados e publicados. Stays e OpenAI são acessados apenas pelo backend.

## Requisitos

- PHP 8.3+ com extensões PDO SQLite, OpenSSL, Mbstring e Ctype
- Composer 2+
- Node.js 22.23.4+ (Node 24 usado no CI e no container)

## Organização do frontend

- Componentes do domínio de acomodação ficam em `src/components/property/`, incluindo cartão, catálogo, detalhe e suas seções/diálogos.
- Busca e filtros ficam em `src/components/search/`; condomínio e localização em `src/components/condominium/` e `src/components/location/`.
- Reservas/viagens, conta, proprietário e Sofia ficam em `src/components/booking/`, `account/`, `owner/` e `assistant/`.
- O diretório `src/components/` fica para elementos de layout realmente compartilhados, como cabeçalho, rodapé, navegação mobile e o hook de foco de diálogos.
- Imports apontam para os arquivos do domínio; não criar arquivos barrel apenas para reexportar componentes.

## Blog de viagens

O blog Astro fica em `blog/` e é servido em `/blog/` no mesmo domínio do catálogo. Os artigos Markdown ficam em `blog/src/content/posts/`; a coleção valida título, descrição, categoria, intenção de busca e datas. Artigos sem `draft: false` e publicações futuras não entram nas páginas, sitemap ou manifesto. Revise conteúdo e condições antes de publicar; não invente preços, disponibilidade, avaliações ou serviços incluídos.

Cada artigo direciona para uma busca de acomodações pelo campo `intent` (`geral`, `familia`, `pets`, `piscinas` ou `centro`), sem pré-preencher datas nem presumir ocupação. A busca real e as condições da unidade continuam autoritativas. Categorias, paginação e recomendações são geradas a partir dos artigos publicados.

- `npm run blog:dev`: Astro na porta 4321; com Vite e Laravel ativos, acesse `/blog/` pela porta 3000.
- `npm run blog:build`: gera HTML estático em `public/blog/` (ignorado pelo Git).
- `npm run blog:test`: verifica o artefato gerado, os links e a exclusão de rascunhos e publicações futuras.
- `npm run build`: constrói e verifica o blog, depois compila React/Vite, incluindo o blog em `dist/blog/` para a mesma imagem Docker. Não precisa de processo Node no runtime.

`BLOG_SITE_URL` define a origem canônica no build e deve corresponder ao domínio público do `APP_URL` Laravel. O padrão é `https://centraldereservascaldas.com`. O sitemap Laravel incorpora as rotas do manifesto gerado, e o blog também entrega `/blog/sitemap.xml`. Após editar um artigo, é necessário reconstruir e publicar a imagem pelo fluxo de PR/release existente; salvar Markdown não publica produção. A identidade visual e o fluxo de reservas permanecem compartilhados, e o blog não carrega tags de analytics sem consentimento.

## Descoberta de acomodações e empreendimentos

As páginas `/condominios` e `/condominios/{id}/{nome}` usam um snapshot público da Stays, atualizado por `php artisan stays:sync-discovery`. O scheduler já agenda a atualização por hora; mantenha-o ativo e execute a primeira sincronização após publicar. A operação faz apenas GETs na Stays e grava apenas o cache local da aplicação. Não altera anúncios nem cadastros remotos.

O sincronizador pagina o inventário, lê detalhes e vocabulários e associa as unidades ao empreendimento por `_idproperty`. Publica apenas campos de conteúdo permitidos, sem proprietário, códigos de acesso, dados de hóspedes ou campos personalizados. Status ativos e categoria `vacationRental` determinam as unidades exibidas. Nome público, descrição com ao menos 150 caracteres, foto HTTPS, cidade e capacidade válida determinam indexação automática; empreendimentos também precisam de unidade associada. Conteúdo incompleto pode ser consultado com `noindex`, fora do sitemap. Essas regras verificam completude, sem prometer posição no Google ou revisar a exatidão editorial do cadastro.

Metadados e HTML dos apartamentos em `/apartamento/{id}` também aproveitam o snapshot. Configurações explícitas em `config/property_metadata.php` têm precedência, inclusive bloqueios editoriais. URLs de empreendimento usam ID estável e redirecionam nomes antigos para o atual. Falhas ou páginas incompletas da API preservam integralmente o último snapshot válido, por até 24 horas desde sua criação; após esse prazo, a descoberta responde 503 até uma sincronização válida. As páginas e o sitemap não disparam consultas à Stays por visita. Preços, disponibilidade e condições da reserva continuam sendo consultados pelo fluxo existente.

## Configuração local

1. `composer install`
2. `cp .env.example .env` e configure as integrações necessárias para o fluxo local. Para conectar o banco da aplicação, configure `DB_CONNECTION` e as variáveis `DB_*` de acordo com o ambiente. O mailer local usa `log` por padrão; para validar envio transacional via Resend, configure o mailer SMTP no ambiente local sem versionar a chave. Mantenha chaves privadas sem prefixo `VITE_`.
3. `php artisan key:generate`
4. Crie o SQLite local: `touch database/database.sqlite`
5. `php artisan migrate`
6. `npm ci`
7. Inicie a API com `composer dev` (porta 8000), o frontend em outro terminal com `npm run dev` (porta 3000), o worker da fila com `composer queue:work` e o scheduler com `composer schedule:work`.

O worker processa reconciliações do gateway e e-mails transacionais; o scheduler executa a recuperação periódica de pré-reservas, pagamentos e notificações. Mantenha os dois processos ativos durante o desenvolvimento do checkout.

O Vite encaminha `/api/*` e `/external/v1/*` para `VITE_API_PROXY_TARGET`. O padrão local é `http://127.0.0.1:8000`.

### Webhook geral da Stays

O endpoint `POST /api/webhooks/stays` é uma entrada comum, desativada por padrão por `STAYS_WEBHOOK_ENABLED=false`. A Stays deve fornecer a chave pública, configurada em `STAYS_WEBHOOK_PUBLIC_KEY_BASE64`, e habilitar o envio para a URL publicada. O cliente e a assinatura são verificados antes do registro. O conteúdo da notificação não é armazenado; `stays_webhook_events` guarda hash, tipo, horário e estado, com deduplicação.

Eventos documentados de reserva, calendário, anúncio e preços enfileiram a invalidação global dos caches de calendário e busca; anúncios também solicitam atualização do catálogo descritivo na fila `discovery`. A descoberta pública continua com sua atualização periódica, preservando o último snapshot válido. A invalidação global cobre IDs curtos e longos, ao custo de novas consultas à Stays. O scheduler processa até 20 eventos por minuto, com tentativas e recuperação de processamento interrompido. Eventos de clientes, cupons e tipos sem consumidor são registrados como ignorados e não alteram dados.

Quando `STAYS_AFFILIATE_SYNC_ENABLED=true`, notificações de reservas vinculadas a afiliados também são encaminhadas à fila própria, que consulta a Stays antes de atualizar o estado de comissões. O endpoint anterior `/api/webhooks/stays/affiliate` continua disponível para compatibilidade. A sincronização não altera diretamente reservas, pagamentos nem dados de hóspedes a partir do payload. A chave, a serialização da assinatura e os eventos habilitados precisam ser homologados com a conta Stays antes da ativação. Definir monitoramento dos eventos `failed`, retenção, capacidade, limites de requisição e operação do scheduler e da fila antes de produção.

`php artisan stays:webhook-health` apresenta contagens agregadas das filas geral e de afiliados, identifica eventos `failed`, pendentes há pelo menos 20 minutos e processamentos com prazo expirado, e retorna código 1 nesses casos. O scheduler executa a verificação a cada cinco minutos quando alguma integração está habilitada e grava um aviso agregado sem dados da reserva. Isso não verifica se o próprio scheduler ou a fila `discovery` estão ativos; é necessário monitoramento externo e encaminhamento de alertas para a equipe.

### Simulador local de catálogo Stays

Para revisar catálogo, detalhes, calendário e cotação sem depender da API Stays, habilite `STAYS_SIMULATOR_ENABLED=true` apenas no `.env` local. O simulador usa `database/stays-simulator.sqlite`, uma conexão SQLite independente do banco padrão. Crie e carregue essa base com:

```bash
touch database/stays-simulator.sqlite
php artisan migrate --database=stays_simulator --path=database/migrations/stays_simulator --no-interaction
php artisan db:seed --database=stays_simulator --class='Database\Seeders\StaysSimulatorSeeder' --no-interaction
```

A carga inclui três acomodações, 401 dias de disponibilidade e valores inteiramente fictícios, identificados como ambiente simulado na interface. A flag é ignorada fora de `APP_ENV=local` e `APP_ENV=testing`. O simulador não cria reservas nem processa pagamentos. Desligue a flag no `.env` para voltar ao catálogo normal.

O backend Express anterior permanece disponível durante a migração pelo comando `npm run legacy:dev`; o fluxo padrão usa Laravel. Não remova `server.ts` nem as dependências Express até concluir a migração e validar os endpoints restantes.

## Verificação

- Frontend: `npm ci`, `npm run lint`, `npm run format:check`, `npm test`, `npm run build`
- Backend: `php artisan test`, `./vendor/bin/pint --test`, `php artisan route:list --path=api`
- Health check: `GET /api/health`

`npm run lint` executa ESLint em `src/`, `tests/` e na configuração do Vite (incluindo regras de acessibilidade JSX e Hooks), além da verificação de tipos TypeScript. Regras de lint ainda não saneadas no legado são reportadas como avisos para permitir correção progressiva; violações das regras dos Hooks e erros de tipos falham a verificação. `npm test` também verifica contenção de foco, teclado, Escape e retorno do foco em diálogos. O workflow **Frontend quality** executa essas verificações em pushes para `main` e pull requests. Como a formatação Prettier ainda não foi aplicada ao legado, `npm run format:check` cobre o tooling e uma lista progressiva de testes e componentes extraídos; formate arquivos novos ou alterados fora dessa lista com `npx prettier --write caminho/do/arquivo`, sem reformatar o legado em massa.

Use o checklist de novas features e o plano de auditoria em [`docs/frontend-quality-plan.md`](docs/frontend-quality-plan.md); o despacho operacional para subagents está em [`docs/frontend-quality-subagent-plan.md`](docs/frontend-quality-subagent-plan.md).

## Fluxo de branches, CI e publicação

`main` é a referência compartilhada. Para uma mudança, crie uma branch `codex/<tema>` atualizada a partir de `origin/main`, abra uma pull request para `main` e acompanhe os checks nela. Não use uma branch de trabalho antiga nem o ponteiro local de `main` como candidato de publicação: confirme o SHA remoto e a PR no GitHub. A integração é feita pela PR; pushes diretos na `main` não são o fluxo documentado.

Pull requests executam qualidade de frontend, qualidade do backend, migrations em PostgreSQL 16 e 17 descartáveis, smoke do container e o workflow de imagem de release em modo de validação. O job PostgreSQL agora aplica também o conjunto completo de migrations em um banco limpo. Em push na `main`, o workflow [`release-image.yml`](.github/workflows/release-image.yml) publica no GHCR após os gates e aciona o Coolify quando `PRODUCTION_DEPLOY_ENABLED` é `true`. Esse deploy atualiza a imagem, monitora o Coolify e verifica `/api/health`, `/api/ready` e a página inicial. O gate `PRODUCTION_AUTH_POSTGRESQL_CUTOVER_ENABLED` continua separado e não é alterado pelo deploy comum. A execução em PR não publica nem implanta. Migrations de produção ainda são executadas pelo container durante a inicialização, então backup prévio automatizado e job de migration isolado continuam pendentes.

Há um segundo fluxo de produção na branch remota `origin/codex/hospeda-production`: o `publish-image.yml` nela versionado publica a imagem no GHCR e, em seguida, aciona o deploy no Coolify via API, acompanhando o estado até a aplicação ficar saudável. Push nessa branch pode iniciar publicação e deploy automaticamente; confirme o SHA e o workflow dessa ref antes de qualquer alteração. A cópia local não rastreada de `publish-image.yml` pode diferir da versão remota e não é fonte confiável para descrever ou executar o fluxo. CI verde em PR, isoladamente, não significa que houve publicação ou deploy.

O estado atual do Coolify e do banco precisa ser confirmado no ambiente: verifique aplicação, projeto, ambiente, origem da imagem, estratégia de atualização, digest, variáveis privadas, PostgreSQL persistente, migrations, health checks e caminho de rollback. O histórico em [`checklist-implementacao-coolify-hospeda-reservas.md`](docs/checklist-implementacao-coolify-hospeda-reservas.md) registra deploy e restore datados, mas não prova a configuração ou saúde de hoje. Use `/api/health` para saúde do processo e `/api/ready` para prontidão, inclusive disponibilidade do banco. Preserve o volume de dados ao trocar ou reverter uma imagem.

## Como a equipe usa as skills do Codex

Leia [`AGENTS.md`](AGENTS.md) antes de trabalhar. As instruções reutilizáveis do repositório ficam em `.agents/skills/` e a skill de operação Stays fica em `.codex/skills/stays-api/`. Abra o `SKILL.md` pertinente antes de começar; ele define quando usar o fluxo e aponta regras e referências complementares. As skills guiam a execução, mas não substituem os contratos e evidências do código e da documentação. Não trate uma skill como autorização para publicar, mudar produção ou operar dados externos.

Antes de qualquer modificação de produto, fluxo ou integração, devs e agentes devem ler os ADRs aplicáveis em `docs/adr/` e usá-los como guia obrigatório. Em particular, o checkout de reservas Stays existentes deve permanecer ativado para acesso pelo código curto, sem login ou envio de e-mail, exclusivamente enquanto a reserva estiver `reserved`, com saldo e pagamentos validados no backend. Não desligar essa jornada nem reintroduzir autenticação para ela em alterações futuras; qualquer mudança exige atualizar o ADR correspondente e obter decisão explícita do responsável pelo produto. Isso não liga por si só vendas novas nem cobranças reais globais.

| Necessidade                                             | Skill inicial                                                                                            |
| ------------------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| Entender arquitetura e localizar fluxos no código       | [hospeda-reservas](.agents/skills/hospeda-reservas/SKILL.md)                                             |
| Investigar e planejar sem editar                        | `analisar` quando disponível no ambiente Codex                                                           |
| Implementar uma mudança aprovada                        | [implementar](.agents/skills/implementar/SKILL.md)                                                       |
| Alterar, revisar ou refatorar backend Laravel           | [laravel-best-practices](.agents/skills/laravel-best-practices/SKILL.md)                                 |
| Planejar ou revisar testes Laravel                      | [testing-best-practices](.agents/skills/testing-best-practices/SKILL.md)                                 |
| Trabalhar em estilos Tailwind e componentes responsivos | [tailwindcss-development](.agents/skills/tailwindcss-development/SKILL.md)                               |
| Investigar ou publicar este sistema no Coolify          | [hospeda-deploy](.agents/skills/hospeda-deploy/SKILL.md)                                                 |
| Consultar ou operar a API Stays                         | [stays-api](.codex/skills/stays-api/SKILL.md)                                                            |
| Registrar convenções Laravel                            | [infer-conventions](.agents/skills/infer-conventions/SKILL.md), somente quando solicitado explicitamente |

`deploying-to-cloud` trata Laravel Cloud. Hospeda Reservas usa Coolify; para esse sistema, siga `hospeda-deploy` e revalide o checklist operacional.

## Documentação para entender arquitetura e fluxos reais

- [Fluxo de checkout e Stays](docs/stays-checkout-flow.md): comportamento e integrações atuais da jornada, com limites do que foi verificado.
- [Especificação do checkout e pagamentos](docs/especificacao-checkout-pagamentos-proprios.md): estado de implementação, fontes de verdade, estados e pendências de validação ponta a ponta.
- [ADR 0001](docs/adr/0001-checkout-proprio-e-informacoes-em-camadas.md): decisões de produto/arquitetura e questões comerciais/jurídicas em aberto.
- [ADR 0002](docs/adr/0002-checkout-de-reserva-existente-sem-login.md): acesso e pagamento de reserva Stays existente pelo código curto, válido somente no estado `reserved`.
- [ADR 0003](docs/adr/0003-cotacao-visivel-e-revalidacao-por-etapa.md): preço visível durante a etapa e revalidação de novas reservas nas transições e antes do pagamento.
- [PRD](docs/prd-vendas-diretas.md), [MVP](docs/mvp-vendas-diretas.md) e [roadmap](docs/roadmap-vendas-diretas.md): objetivo, escopo e entregas planejadas; são planos, não evidência de operação habilitada.
- [Checklist operacional Coolify](docs/checklist-implementacao-coolify-hospeda-reservas.md): fatos históricos e lista de revalidação para deploy.
- [Pendência de automação DevOps do banco](docs/pendencia-devops-banco-autodeploy.md): plano para migrations e operações de banco automatizadas com segurança; até concluir, usar o checklist manual.
- [Plano de qualidade do frontend](docs/frontend-quality-plan.md): critérios de acessibilidade, interação e revisão visual.

## Banco de dados e autenticação

O banco principal da aplicação é o PostgreSQL configurado no servidor por `DB_CONNECTION=pgsql` e pelas variáveis `DB_*`. Laravel é responsável por reservas, pagamentos, dados de hóspedes, permissões de proprietário e demais dados próprios. Em desenvolvimento local, o padrão do `.env.example` é SQLite; o CI também usa bancos isolados para testes.

Supabase continua integrado somente à autenticação de contas: o frontend usa `VITE_SUPABASE_URL` e `VITE_SUPABASE_ANON_KEY` para login, cadastro e recuperação de senha, e o backend valida os tokens recebidos. Os perfis e vínculos da aplicação são persistidos no banco Laravel, sem armazenar as tabelas da aplicação no Supabase. `SUPABASE_SERVICE_ROLE_KEY`, quando necessária a operações administrativas legadas, além das credenciais Stays e da chave OpenAI, são exclusivamente server-side.

Portanto, PostgreSQL e Supabase têm funções distintas neste projeto: PostgreSQL é o banco de dados da aplicação; Supabase Auth é o serviço de identidade. A menção a Supabase não deve ser interpretada como uso do banco Supabase para reservas ou demais dados operacionais.

### Autenticação e banco de dados

O banco de dados da aplicação é PostgreSQL no servidor, configurado por `DB_CONNECTION=pgsql` e pelas variáveis `DB_*`. Em desenvolvimento e testes, o padrão é SQLite. Não há Supabase como banco de dados operacional.

A autenticação local está sendo migrada para Laravel com sessões protegidas por cookie, usuários e tokens de recuperação no banco da aplicação. Os e-mails de confirmação, boas-vindas e redefinição usam notificações Laravel enfileiradas e criptografadas na fila. Para entregá-los, o ambiente precisa de worker ativo e SMTP do Resend configurado no secret store, com remetente de domínio verificado. O `.env.example` mantém o mailer de log como padrão para evitar envios externos acidentais. A produção ainda não foi cortada para esta autenticação.

A produção ainda não foi migrada: continua sujeita à versão de autenticação que está implantada. O código legado do Supabase também permanece no repositório enquanto os consumidores do Express e a migração das identidades e vínculos não forem auditados. Não remova as variáveis nem credenciais de produção antes de concluir essa etapa. Veja o [plano de migração de autenticação](docs/plano-migracao-autenticacao-postgresql-resend.md) para o estado, limites e passos restantes.

A API mantém os contratos consumidos em `src/services/crcnBackendApi.ts` e os aliases `/external/v1` usados pela interface de integração. Reservas e disponibilidade permanecem autoritativas na Stays. O redirecionamento para o checkout hospedado Stays foi desativado. A implementação local inclui criação idempotente de pedido, pré-reserva `reserved`, retomada protegida, tentativa de pagamento Mercado Pago e reconciliação; ela ainda não foi validada ponta a ponta. As flags `DIRECT_BOOKING_ENABLED`, `DIRECT_BOOKING_PAYMENTS_ENABLED` e `DIRECT_BOOKING_CONFIRMATION_ENABLED` permanecem desligadas, assim como `DIRECT_BOOKING_LIVE_PAYMENTS_ENABLED`. Em `APP_ENV=production`, essa autorização separada é obrigatória para iniciar cobranças reais. O catálogo também não tem condições comerciais aprovadas; por isso a interface mantém a compra desabilitada e a API não inicia pedido ou cobrança. A proposta de compra como visitante não depende de sessão autenticada.

O checkout de uma reserva existente abre diretamente por `/checkout/{codigoStays}`, sem login e sem envio de e-mail. O sistema exibe o link para reservas `reserved`; depois de uma entrada conciliada, o endereço já compartilhado pode continuar a cobrança somente do saldo confirmado pela Stays. Para reserva sem pagamento anterior, são oferecidas quitação integral e entrada Pix de 50%. Cada pagamento soma o valor recebido sem alterar o total original. Consulte o [ADR 0002](docs/adr/0002-checkout-de-reserva-existente-sem-login.md). As flags de cobrança e pagamentos reais continuam independentes.

## Checkout próprio em implementação

A jornada de venda direta e o sistema de pagamento estão detalhados na [especificação do checkout](docs/especificacao-checkout-pagamentos-proprios.md), com [decisão de arquitetura](docs/adr/0001-checkout-proprio-e-informacoes-em-camadas.md) e [ordem de execução](docs/roadmap-vendas-diretas.md). Mercado Pago com Pix e cartão é a primeira integração planejada; a CRCN recebe o valor integral e registra reserva/pagamento na Stays. A integração e a interface ainda não foram validadas ponta a ponta nem habilitadas para compra.

Para pagamentos de reservas existentes sem conta, consulte também a [decisão do checkout pelo código Stays](docs/adr/0002-checkout-de-reserva-existente-sem-login.md). Ela não habilita a venda de novas reservas nem substitui a validação operacional da Cielo.

A rota `/checkout/{referenciaPublica}` já retoma o pedido, exigindo `X-Checkout-Resume-Token`; a credencial fica guardada no navegador que iniciou a compra e não deve ser enviada em query string. O alias `/reservar/{listingId}` abre o anúncio e pré-preenche datas e hóspedes pelos parâmetros permitidos, sem criar pedido; a cotação e a compra continuam dependendo de validação no servidor e de condições aprovadas. Dados pessoais, tokens, segredos e valor final não devem ser colocados na query string.

## Skills e instruções locais

As skills Laravel e de testes estão em `.agents/skills/`. Leia `AGENTS.md` antes de alterar este sistema.
