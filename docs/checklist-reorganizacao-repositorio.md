# Checklist de reorganização do repositório

Base inicial: `6f773c5a1451f0c925d3b79eb15898d6435242d5`. Branch: `codex/organizacao-repositorio-20261203`.

## Andamento registrado

- Commits de trabalho já presentes na linha de reorganização: `ad37524`, `78865c4`, `c9d725e`, `5d77b6d`, `717d371`, `fead8e1`, `debe7e6`, `2fbd989` e `0b4a396`.
- `c2ac950` isolou a seleção de rotas como operação pura e adicionou testes de precedência.
- Etapas recentes: `1a59437` extraiu o mapeamento de resorts para `ImobSysSearchClient`; `72d0f54` adicionou cobertura para deduplicação do cruzamento de resorts; `66a7cb0` incluiu os novos módulos na verificação de formatação.
- A suíte selecionada de integração de resorts manteve 57 testes e 292 asserções antes e depois da extração. O teste ImobSys executou 40 testes e 219 asserções, incluindo a regressão de deduplicação.
- No conjunto mais recente, `npm test` passou com 698 testes; `npm run lint` terminou com um aviso preexistente em `PropertyDetailModal`; `npm run format:check` passou. `npm run build` havia passado antes deste lote de documentação.
- A `main` remota no commit `261c904` foi integrada sem conflitos no merge local `080ee21`. Essa integração alterou a busca Stays e seu teste. Depois do merge, passaram 699 testes frontend, `npm run lint` (com o aviso preexistente em `PropertyDetailModal`), `npm run format:check` e `npm run build` (com aviso de bundle acima de 500 kB).
- `a2e10d2` extraiu os cartões de análise de acesso, com 34 testes focados; `bfdb88c` extraiu os cartões de operações, com 37 testes focados. Esses commits não atualizaram o backend após o merge; o backend não mudou nessa integração.
- `ae1783d` moveu três validadores exclusivos de proprietários do módulo genérico para `ownerDashboardValidation`. Foram reportados 29 testes focados aprovados, além de lint e Prettier direcionados e `tsc` do frontend aprovados. Esses gates são os resultados informados para este commit; não há confirmação de que gates anteriores tenham sido executados novamente após ele.
- Espaço disponível recuperado; `composer install --no-interaction --no-scripts --prefer-dist` foi concluído no `vendor` local. Em execução local isolada com SQLite, a suíte PHPUnit passou com 937 testes e 8.184 asserções, com 5 testes ignorados.
- Quatro testes PostgreSQL já foram reportados separadamente; não os somar aos resultados acima.
- Em um cluster PostgreSQL 18 local e temporário, isolado por socket Unix, `PostgresDepositLeaseConcurrencyTest`, `PostgresPartnerReservationConcurrencyTest` e `PostgresReservationLockConcurrencyTest` passaram: 4 testes e 67 asserções. O servidor temporário foi encerrado. `ExistingReservationConcurrentClaimsTest` permanece ignorado porque exige Linux GitHub Actions.
- Esses resultados validam somente os testes existentes. Não representam paridade completa nem autorizam refatorar pagamentos paralelos.
- O trabalho paralelo de pagamentos que está no checkout original permanece fora desta worktree e deste andamento.
- A comparação via AST dos corpos dos 24 métodos movidos nos cinco clientes frontend em relação ao commit `6f773c5` não encontrou divergências.
- A conferência manual dos endpoints desses cinco clientes com `routes/api.php` encontrou rotas correspondentes e preservação dos grupos de sessão, conta verificada e administração. Isso não comprova paridade completa entre Express e Laravel.
- Há sobreposição com arquivos versionados no checkout original em `package.json` e `tests/singlePageCheckout.test.ts`. As mudanças locais nesses arquivos permanecem fora desta worktree e precisam de reconciliação ao integrar os trabalhos.
- Estes registros não concluem os itens amplos do checklist; cada área depende das evidências e verificações específicas descritas abaixo.

## Mapa confirmado e limites

- `src/main.tsx` monta `App`; `App` delega a seleção de rota a `utils/appRoute` e compõe `MarketplaceApp`.
- A área marketplace usa `MainContentRouter` e `AppOverlayLayer`; `CheckoutEntry` carrega `SinglePageCheckout`.
- `CheckoutModal` continua fornecendo tipos e aparece em testes e no catálogo visual. `StaysCheckoutModal` também permanece usado por testes e pelo catálogo visual; ambos são mantidos.
- `routes/api.php` e `routes/web.php` do Laravel preservam aliases `/external/v1` enquanto `server.ts` Express permanece durante a transição de autenticação e API.
- O Vite encaminha `/api` e `/external/v1` por proxy. O blog Astro gera `public/blog/routes.json`, consumido por `SearchDiscoveryController`.
- Os arquivos JSON de `integrations/imobsys` são lidos por `ImobSysSearchClient`; o submódulo `integrations/api-do-diogo` segue registrado.
- O Docker supervisiona Apache, migrations, queue, scheduler e discovery.
- O crosswalk ImobSys aplica critérios e normalização diferentes na listagem e na correspondência; não unificar esses caminhos sem evidências que sustentem a equivalência.
- Pagamentos têm transações, locks, chaves idempotentes e dispatches `afterCommit` em caminhos específicos; isso não é uniforme em todo dispatch de recuperação/requeue. O trabalho local paralelo de pagamentos foi excluído deste registro.
- Os commits `345a0ec` (remoção do adapter inativo) e `2f13645` (organização de categorias) foram registrados. Após a remoção, passaram 698 testes; para categorias, passaram 49 testes focados. A branch remota existe no commit `2f13645`.
- Na inspeção estática de imports no estado `fd6947a`, `ParkTicketSelector.tsx` e `SearchDateCalendar.tsx` não tinham imports rastreados em `src/tests`. Ambos continuam citados pelo catálogo visual `DesignSystemPage` e por documentação de produto; foram mantidos até revisão de produto. `src/services/supabase.ts` também não tinha imports rastreados, mas foi mantido devido à transição de autenticação exigida pelo README e por `AGENTS.md`.
- No estado `fd6947a`, `npm test` passou com 698 testes; lint e typecheck passaram com aviso preexistente em `PropertyDetailModal`; o build passou com aviso de bundle acima de 500 kB. A busca em `src/tests` e `package.json` confirmou ausência dos símbolos removidos `mockProperties`, `INITIAL_RESERVATIONS`, `staysApi` e tipos exclusivos.
- Este mapa registra limites confirmados e evidências locais; não afirma validação de produção nem conclui tarefas gerais do checklist.

### Revisão estática de empacotamento e integrações no HEAD `7004441`

- Os arquivos `integrations/imobsys/condominium-crosswalk.json` e `integrations/imobsys/observed-property-catalog.json` estão versionados e são lidos por `app/Services/ImobSysSearchClient.php`. As regras de `.dockerignore` não os excluem: ignoram `integrations/imobsys/data/`, mas não esses arquivos na raiz da integração.
- O build frontend local gerou `dist/blog/routes.json`. O `Dockerfile` copia o contexto para a etapa frontend e copia o conteúdo de `dist/` para `public/` na imagem runtime. Docker não estava disponível para construir ou inspecionar a imagem; portanto, isso não valida o conteúdo final da imagem nem o comportamento do build no container.
- `integrations/api-do-diogo` está registrado como gitlink no commit `fdfc4ba` e não estava inicializado nesta worktree. Uma busca literal pelo caminho nos arquivos rastreados encontrou uma referência documental à especificação OpenAPI em `docs/checklist-revisao-imobsys.md`. Essa busca não prova ausência de dependência indireta, nem substitui a inspeção e validação do submódulo inicializado.
- Estas verificações são evidências estáticas e locais. Não concluem os itens amplos de inventário, integração ou entrega do checklist.

### Testes locais da integração ImobSys no HEAD `89fe648`

- O coordenador executou em `integrations/imobsys`: `node --test tests/integration-bundle.test.mjs tests/condominium-reconciliation.test.mjs tests/accommodation-search.test.mjs`. Resultado: 19 testes aprovados e nenhuma falha.
- São testes locais com fixtures. Eles não comprovam o conteúdo da imagem Docker nem a disponibilidade ou o comportamento do submódulo.

## Regras de execução

- [ ] Confirmar worktree, branch, estado Git e alterações concorrentes antes de cada etapa.
- [ ] Preservar contratos públicos, dados, autenticação, acessibilidade e comportamento de navegação.
- [ ] Delimitar responsável, arquivos, consumidores, invariantes e validação antes de cada mudança.
- [ ] Usar subagentes Luna exclusivamente para implementar código; coordenador revisa e integra.
- [ ] Executar verificações proporcionais e revisar diff antes de cada commit coerente.
- [ ] Manter registro de falhas preexistentes, decisões, pendências e validações.
- [ ] Não acessar serviços reais, dados de clientes ou produção durante verificações locais.

## Inventário e linha de base

- [ ] Mapear pontos de entrada React, Astro, Laravel e Express e seus limites de execução.
- [ ] Mapear rotas, contratos de API, consumidores, configuração e caminhos fixos de integração.
- [ ] Inspecionar scripts de build e testes e seus efeitos antes de executá-los.
- [ ] Registrar baseline local segura e falhas existentes para cada área trabalhada.
- [ ] Conferir trabalho paralelo e compatibilidade da base antes de alterar checkout e pagamentos.

## Frontend e navegação

- [ ] Mapear estado, `pushState`, `replaceState`, `popstate`, metadados e propriedade de cada transição.
- [ ] Preservar voltar e avançar, query, hash, foco, diálogos e recuperação de checkout.
- [ ] Identificar responsabilidades coesas em App, roteador, overlays, hooks e serviços.
- [ ] Organizar uma jornada por vez, migrando consumidores e removendo caminhos substituídos.
- [ ] Revisar carregamento, erro, vazio, sucesso, teclado e acessibilidade nas jornadas alteradas.
- [ ] Preservar build Astro, manifesto do blog, sitemap e publicação de conteúdo.

### Navegação: evidências locais no HEAD `c676c49`

- `App` escuta `popstate` para atualizar o pathname e selecionar a rota; `MarketplaceApp` também observa `popstate` para restaurar filtros da URL e controlar a entrada de checkout.
- `useSearchUrlSync` sincroniza filtros com `replaceState`, preservando o hash atual.
- `useAccommodationRouting` gerencia entrada de detalhe com `pushState`, atualização/substituição da rota e retorno via `back`; registra a identificação do controle que tinha foco e restaura o scroll ao voltar ao catálogo por `restoreScroll`. `MarketplaceApp` restaura o foco nesse retorno.
- `useAppOverlayActions` cria uma entrada de histórico e um draft para iniciar checkout; no fechamento sem entrada própria, usa `replaceState` e emite `popstate` para sincronizar a interface.
- `usePageMetadata` observa `popstate` e o evento interno de navegação para atualizar metadados.
- `tests/accommodationRouting.test.ts`, `tests/searchUrlState.test.ts` e `tests/pageMetadataHook.test.ts` cobrem exemplos dessas responsabilidades. Essa cobertura não comprova todas as jornadas, combinações de navegação ou validação visual completa.
- Gates registrados para este HEAD: `npm test` passou com 698/698 testes; lint e typecheck passaram com aviso preexistente em `PropertyDetailModal`; `npm run format:check` passou; `npm run build` passou com quatro testes do blog e aviso de chunk acima de 500 kB.
- No mesmo HEAD, `php artisan test --compact` reportou 938 testes: 933 passaram, 5 foram ignorados, com 8.191 asserções.
- Estes registros são evidências parciais e não concluem os itens amplos de navegação nem afirmam teste visual completo.

### Verificações do coordenador no HEAD `ef2e8c3`

- `npm run lint` e `npx tsc --noEmit` passaram, com o aviso conhecido em `PropertyDetailModal`.
- `npm run format:check` passou.
- `npm run build` passou e executou os quatro testes do blog; o build emitiu o alerta de bundle acima de 500 kB.
- A primeira execução de `npm test` falhou em `singlePageCheckout` enquanto o build também estava em execução. A saída truncada não permite identificar com precisão a causa. Uma execução isolada de `singlePageCheckout` passou com 17/17 testes; depois, `npm test` repetido sem build paralelo passou com 698/698 testes. Esses resultados não determinam a causa da falha inicial nem a classificam como resolvida.
- Permanecem sem conclusão neste registro: revisão visual, verificação PostgreSQL em Linux e checkout paralelo. Os resultados locais acima não substituem essas verificações.

### Smoke visual offline no HEAD `fb3e809`

- Em Chromium local, na viewport de 375 × 812, com chamadas externas e `/api` bloqueadas, a página e os filtros não apresentaram overflow horizontal.
- O foco inicial ficou em “Fechar filtros”; ao pressionar Escape, o foco retornou a “Abrir filtros”.
- Um aviso fixo de sessão indisponível cobriu o botão de filtros até ser fechado.
- Esta é uma amostra de falha offline. Não valida busca, dados reais, checkout nem a jornada integral, e não conclui os itens amplos deste checklist.
- O servidor local e o navegador foram encerrados após a verificação.

### Smoke visual com fixture no HEAD `286a256`

- No Chromium local, na viewport de 375 × 812, a rota `/api/accommodations` interceptada retornou `STAYS_NET_APARTMENTS[0]`; as demais chamadas externas e de API foram bloqueadas.
- Abrir o cartão levou a `/apartamento/JQ08G`. O diálogo observado tinha `role="dialog"`, `aria-modal="true"` e associação a `property-detail-title`.
- Não foi observado overflow horizontal. Ao pressionar Escape, a navegação voltou a `/` e o foco retornou ao botão do cartão.
- Esta evidência não valida o nome do foco inicial, cotação, disponibilidade, imagens ou checkout, nem conclui os itens amplos de navegação.
- O servidor local e o navegador foram encerrados após a verificação.

## Backend e integração

- [ ] Mapear contratos Laravel e Express e preservar compatibilidade ainda necessária.
- [ ] Mapear limites de transação, ordem de bloqueios, idempotência, jobs e reconciliação.
- [ ] Antes de alterar pagamentos, estabelecer validação representativa de concorrência PostgreSQL e falhas de fila.
- [ ] Preservar dados históricos, credenciais, autorização e contratos de provedores.
- [ ] Manter arquivos de integração e submódulos acessíveis aos consumidores existentes.

### Custódia de pagamentos: evidências estáticas desta revisão

- `ExistingReservationPaymentLock::synchronized()` serializa decisões por ID canônico da reserva Stays em uma transação: cria a linha com `insertOrIgnore`, bloqueia-a com `lockForUpdate` e chama o callback. O próprio serviço documenta que o callback deve fazer somente mudanças no banco, que o lock isolado não torna a cobrança segura e que tentativas pendentes e reconciliações também precisam ser verificadas. Isso é uma fronteira local, não prova de exclusão de pagamentos externos/manuais.
- Nos webhooks de Mercado Pago, QR Orders e Cielo, o código valida assinatura/configuração quando aplicável, persiste evento e agenda a reconciliação na mesma transação com `afterCommit`; os controllers também rejeitam conexão `sync`/inexistente. O webhook Cielo encaminha ainda notificações de parceiros. No caminho de duplicata/requeue do Mercado Pago, o job é despachado depois da transação que atualiza o registro e sem chamada explícita a `afterCommit`. `RecoverPartnerCheckouts` chama `afterCommit()` no dispatch de `CompletePartnerCheckout`, mas nesse ponto do comando não há transação ativa envolvendo esse dispatch e a atualização seguinte de `recovery_requested_at`; portanto essa chamada não torna essas duas operações atômicas. Não inferir atomicidade somente pela presença do método `afterCommit`.
- Os jobs `ReconcileMercadoPagoPayment`, `ReconcileMercadoPagoQrOrder` e `ReconcileCieloPaymentWebhook` declaram `tries = 5` para tentativas do job na fila e também impõem um limite persistido separado de 10 `reconciliation_attempts`; esses contadores não são equivalentes. `ReconcilePartnerPaymentNotification` declara `tries = 5`, mas não usa a constante de limite 10 desses três jobs. Os jobs usam backoff e registram falhas/retries; nos fluxos de pagamentos existentes, reconciliação consulta o provedor e a confirmação subsequente com Stays pode exigir novas tentativas. Essa inspeção de código não comprova worker ativo, recuperação após falha de processo, entrega efetiva de filas nem resultado ponta a ponta.
- Serviços de domínio dependem diretamente de Form Requests HTTP: `DirectCheckoutService::createOrder(StoreCheckoutRequest $request)` lê `$request->validated()`, e `DirectCheckoutPaymentService::createAttempt(...)`, `CieloCheckoutPaymentService::createAttempt(...)` e `replayExistingAttempt(...)` recebem `StoreCheckoutPaymentRequest` e também leem dados validados. Ao reorganizar esses serviços, mapear essa dependência e seus consumidores; uma extração para dados tipados independentes de HTTP exige preservar validação, normalização, regras condicionais e mensagens/contratos da API.
- Há testes nomeados para algumas destas partes, entre eles `ExistingReservationPaymentLockTest`, `PostgresDepositLeaseConcurrencyTest`, `PostgresPartnerReservationConcurrencyTest`, `PostgresReservationLockConcurrencyTest`, `MercadoPagoWebhookControllerTest`, `CieloWebhookTest`, `MercadoPagoQrWebhookTest`, `Jobs/ReconcileMercadoPagoPaymentTest` e `PartnerPaymentReconciliationServiceTest`. Os resultados históricos listados no andamento acima cobrem somente os testes citados e configurações locais indicadas; não substituem matriz atual de gateways, concorrência PostgreSQL e falhas/reentrega de fila.
- Permanecem pendentes: mapa completo de ordem de locks e limites transacionais entre pedido/tentativa/webhook/ações Stays; comprovação representativa de concorrência PostgreSQL para cada caminho de cobrança e reconciliação; comportamento sob commit seguido de queda antes do dispatch/ack; reentrega, worker indisponível e limite de tentativas em cada gateway; e validação operacional/ponta a ponta. Não considerar pagamentos liberados por este registro nem generalizar os testes existentes como paridade de produção.

## Convergência e entrega

- [ ] Verificar imports, exports, testes, fixtures, flags e documentação após cada movimento.
- [x] Atualizar descoberta de testes e listas de formatação quando caminhos mudarem. Nenhum teste mudou de diretório; os sete novos módulos foram incluídos na lista de formatação em `66a7cb0`.
- [ ] Remover código substituído somente após verificar consumidores e compatibilidade.
- [ ] Executar gates locais aplicáveis ao conjunto final e revisar segurança e ciclos de vida.
- [ ] Revisar histórico, diff acumulado e estado da branch; registrar limitações.
- [ ] Fazer push da branch autorizada após validação; não fazer merge ou deploy.
