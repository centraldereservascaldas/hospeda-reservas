# Checklist de homologação do portal de afiliados

Este checklist acompanha a homologação funcional e a preparação de publicação do portal. Para riscos técnicos, segurança e banco, consulte [checklist-review-afiliados-seguranca-banco.md](checklist-review-afiliados-seguranca-banco.md). Publicação depende da conclusão dos bloqueadores aplicáveis e dos controles operacionais.

## Plano de liberação por etapas

O primeiro objetivo é receber e processar uma notificação real da Stays em produção. A aprovação de comissões e o registro de repasses têm critérios próprios. Todas as etapas abaixo estão pendentes de aceite na versão candidata. Os responsáveis indicados são papéis propostos para a janela de publicação.

| Etapa e responsável | Execução | Evidência para avançar |
| --- | --- | --- |
| 1. Preparar candidato · Engenharia | Comparar a worktree com a main remota atual, separar alterações de parceiros, revisar rotas, migrations e o diff completo da PR. Verificar se o merge dispara o Coolify. | SHA da PR, revisão aprovada, build do frontend e CI verde com PostgreSQL 16 e 17 no mesmo commit. |
| 2. Ensaiar recuperação · Operação | Identificar aplicação e banco de destino, registrar digest saudável, restaurar backup recente em instância isolada e aplicar as migrations candidatas na cópia. Testar a versão anterior contra o esquema migrado. | Data do backup, duração do restore, resultado das migrations e confirmação de que reservas e checkout continuam consultáveis. Incompatibilidade com a imagem anterior exige outro plano de recuperação antes do deploy. |
| 3. Publicar com integrações desligadas · Operação | Manter as três flags abaixo desativadas. Conferir digest implantado, migrations, disponibilidade de checkout, login e catálogo. Verificar a execução do scheduler e do consumidor da fila discovery. | Digest esperado, smoke tests aprovados e execução observável dos processos. |
| 4. Homologar entrada geral · Integrações | Combinar uma janela com a Stays, confirmar conta, chave pública, URL HTTPS final e evento controlado. Configurar a chave no servidor, ativar somente a entrada geral e solicitar entrega e reentrega da mesma mensagem assinada. | Um único registro persistido para as duas entregas, consumidor esperado executado e efeito conferido. Em homologação isolada, assinatura inválida e cliente incorreto devem ser rejeitados sem criar registro. |
| 5. Homologar comissões · Operação financeira | Ativar a sincronização de afiliados após o aceite geral. Antes de ativar, levantar pedidos elegíveis, pois o polling periódico também entra em operação. Conferir uma reserva atribuída pelo painel e executar os cenários abaixo com dados controlados. | Resultado por cenário, responsável e horário. Manter registro de repasses bloqueado enquanto houver divergência financeira. |
| 6. Liberar operação assistida · Administração | Validar permissões, confirmação manual auditada da estadia e registro único de pagamento externo. Designar quem acompanha a primeira janela operacional e quem pode interrompê-la. | Aceite financeiro e técnico registrado, fila estável e responsável disponível antes de habilitar repasses. |

**Preparação local da etapa 1 em 07/12/2026.** A candidata incorpora a main `3402e55` pelo merge `da3503b`. O checkout de parceiros e as mudanças da ImobSys ficaram separados. Com a candidata isolada, passaram 144 dos 145 testes selecionados em PostgreSQL 16.16 e 17.12, com 1.309 asserções por versão. O caso de concorrência de solicitações sobre uma reserva existente exige o serviço Linux do GitHub Actions e foi pulado localmente. O build do frontend e os quatro testes de atribuição passaram. A matriz do workflow de release passa a executar também os 11 arquivos de teste de afiliados, webhook e cache de calendário. A revisão e os resultados do CI da PR devem ser conferidos antes do merge.

### Controles independentes

| Configuração | Efeito operacional |
| --- | --- |
| `STAYS_WEBHOOK_ENABLED` | Habilita a rota geral `POST /api/webhooks/stays` e o processamento periódico da fila geral. Um teste real já pode invalidar caches ou solicitar atualização do catálogo. |
| `STAYS_AFFILIATE_SYNC_ENABLED` | Habilita o fluxo específico de afiliados, incluindo a rota legada, o processamento periódico e o polling. Cadastrar somente a rota geral na Stays para a integração nova. |
| `AFFILIATE_PAYOUTS_ENABLED` | Libera o registro administrativo de pagamento realizado externamente. Manter desligada durante os testes em produção. |

### Casos de aceite que exigem evidência

- **Contrato de assinatura.** Conferir uma mensagem assinada pela Stays, preservando seus bytes durante a validação. O verificador aceita o corpo recebido ou o envelope reconstruído em PHP. Incluir acentos e valores decimais no ensaio de compatibilidade quando disponíveis. Registrar horário, ação e resultado, sem copiar o corpo, assinatura, credenciais ou dados do hóspede para o checklist.
- **Processamento.** Testar evento com consumidor e evento sem consumidor. O segundo deve ficar identificado como ignorado. Como o recebimento conserva metadados mínimos, planejar nova entrega pelo provedor ou consulta à API quando o conteúdo original for necessário. Verificar também redelivery após falha transitória e chegada fora de ordem.
- **Base financeira.** Comparar uma reserva com desconto e outra sem desconto com o total da Stays e o `quote_total` gravado. Documentar base em BRL, arredondamento e resultado de 3,5% da base, sem dedução fixa de 6%. Divergência precisa de explicação antes do aceite.
- **Cancelamento e reembolso.** Confirmar cancelamento integral da comissão pendente para reserva cancelada ou reembolso confirmado, inclusive parcial. Uma entrada de débito isolada exige identificação da natureza do lançamento. Para comissão já paga, conferir encaminhamento para revisão e preservação do histórico.
- **Conclusão e repasse.** Verificar que a passagem da data de saída por si só mantém a comissão bloqueada. Conferir reserva e pagamento na Stays, justificativa do administrador, autoria e horário. Simular duas tentativas de registrar o mesmo repasse em ambiente isolado.

### Venda de imóveis próprios e parceiros ImobSys

| Origem | Compra e atribuição | Base da comissão |
| --- | --- | --- |
| Imóvel próprio | Link da acomodação e pedido no checkout de reservas diretas. | `quote_total` em BRL, com a taxa registrada na conversão. |
| ImobSys | Link para a página do imóvel no site, consulta das datas e pedido no checkout interno do parceiro. O servidor vincula a indicação ao pedido pela identificação do imóvel e pelo cookie válido. | 3,5% do total do pedido em BRL, incluindo o acréscimo do cartão. O pedido congela a base em centavos na conversão. Para R$ 1.000,00 de hospedagem e R$ 80,00 de acréscimo, a estimativa é R$ 37,80. |

- [x] Verificação local em PostgreSQL 16.16 e 17.12: 96 testes passaram em cada versão, incluindo os dois checkouts. O ensaio de reversão preservou a venda parceira e os links datados quando o esquema anterior não podia representá-los.
- [ ] Homologar um imóvel próprio e um parceiro com afiliado aprovado. Abrir o link em sessão nova, escolher datas, concluir o checkout de teste e conferir que somente o afiliado responsável vê o pedido.
- [ ] Conferir a venda parceira com Pix e cartão parcelado. Repetir o envio do mesmo pedido e conferir uma única conversão com a base original. Pagamentos pendentes, recusados e cancelados exigem estados distintos de uma venda paga.
- [ ] Conferir os flags do checkout interno, os meios de pagamento e a disponibilidade das ofertas antes da divulgação do inventário parceiro. Um fechamento em site externo carece de comprovação de atribuição.
- [ ] Homologar a evidência de estadia, cancelamento e reembolso da ImobSys antes de liberar aprovação e registro de repasse para essa origem. As operações de conferência da Stays atendem aos imóveis próprios.

### Monitoramento, interrupção e retomada

Operação deve guardar o SHA, digest, janela, responsáveis e evidências sanitizadas em um registro de publicação. Durante a janela, comparar as entregas informadas pela Stays com recebimentos, duplicidades e estados internos. Rodar `php artisan stays:webhook-health` e observar filas, falhas de assinatura e erros do checkout. Configurar alerta externo para ausência do sinal de vida do scheduler e confirmar quem recebe o alerta. O diagnóstico agendado depende do próprio scheduler e uma fila vazia também pode indicar ausência de entregas.

Interromper a etapa diante de erro de assinatura em entrega legítima, efeito duplicado, divergência de comissão ou regressão no checkout. Bloquear primeiro o registro de repasses se houver impacto financeiro. Desativar o consumidor afetado pelas flags acima, aplicar a configuração aos processos e confirmar o estado efetivo. Como a flag geral também desliga a entrada, coordenar a pausa ou reentrega com a Stays e registrar o intervalo afetado. Preservar filas e trilha de auditoria.

Se houver regressão da aplicação, Operação deve reimplantar o digest saudável validado na etapa 2, conferir o checkout e manter as integrações afetadas desligadas. Restaurar o banco de produção exige decisão específica sobre gravações posteriores ao backup. Antes da retomada, conciliar reservas alteradas durante a pausa com a API Stays, verificar itens pendentes ou falhos e repetir o caso que motivou a interrupção.

## Validações locais já executadas

- [x] Em 07/12/2026, a suíte focada em afiliados e webhook passou em PostgreSQL 16.16 e 17.12 isolados: 51 testes e 351 assertions em cada versão, incluindo conferência individual e confirmação administrativa da estadia. O workflow de CI e testes de concorrência com volume representativo continuam pendentes.
- [x] Em 07/12/2026, `npm test` passou com 696 testes.
- [x] Em 07/12/2026, a suíte completa Laravel passou com `APP_URL=http://localhost` e limite de memória de 512 MB: 990 testes passaram, 5 foram ignorados e 8.353 assertions foram executadas. Com o ambiente local padrão, houve limite de memória insuficiente e uma expectativa de URL que depende de `localhost`.
- [x] A conferência individual reconhece o enum de pedido reembolsado; o teste de webhook atualizado passou em PostgreSQL 16 e 17 (23 testes, 134 assertions em cada versão).
- [x] Em 06/12/2026, a `origin/main` no commit `fa7c658` foi integrada localmente em `f539230`. Após restaurar as alterações locais, passaram 45 testes PHP focados (319 assertions), `npm run test:affiliate` (4 testes) e `git diff --check`. O webhook e outras alterações locais continuam sem commit; não houve push ou publicação.
- [x] Migração de links para POST: `AffiliateAccessTest` e `AffiliateShortLinkTest` passaram (12 testes, 140 assertions); TypeScript frontend, Pint e `git diff --check` passaram.

- [x] `npm run test:affiliate`: 4 testes passaram nesta rodada.
- [x] Suíte PHP focada, incluindo `AffiliateAccessTest.php`, `AffiliateShortLinkTest.php`, `AffiliateCommissionCalculatorTest.php` e `DirectCheckoutIntegratedJourneyTest.php`: 33 testes e 511 assertions passaram após atualizar os cenários para o cookie UUID sem criptografia e a sessão Laravel.
- [x] `git diff --check` e `php artisan route:list --path=api/affiliate` passaram.
- [x] `npm run lint` e `npm run build` passaram após sincronizar `node_modules` com as dependências já declaradas. Permanecem avisos de chunk acima de 500 kB, fonte da família Plus Jakarta não resolvida no build estático e hook em `PropertyDetailModal.tsx` fora do portal.
- [ ] Executar os gates de CI no commit final, validar migrations e concorrência em PostgreSQL isolado antes da publicação.

Comando rápido para repetir a validação frontend do portal:

```bash
npm run test:affiliate
```

## Funcionalidades entregues

- [x] Cadastro, login e recuperação de senha pelo Laravel; sessão segura compartilhada com o site e solicitação de acesso de afiliado sujeita à aprovação.
- [x] Aprovação, recusa, suspensão e reativação de afiliados.
- [x] Percentual de comissão configurável por afiliado.
- [x] Catálogo de imóveis liberados para divulgação.
- [x] Bloqueio administrativo de imóveis para novos links.
- [x] Link individual com token opaco aleatório gerado no servidor.
- [x] Captura da indicação com validade e escopo por imóvel.
- [x] Indicação armazenada no backend e recuperada pelo cookie no mesmo navegador por sete dias.
- [x] Link curto pode ser aberto em outro dispositivo: o redirecionamento cria uma nova atribuição server-side naquele dispositivo.
- [ ] Recuperação de uma atribuição sem reabrir o link (por login/código) ainda não existe e não faz parte do fluxo atual.
- [x] Vínculo server-side entre checkout, reserva e afiliado.
- [x] Comissão calculada no servidor a 3,5% de `quote_total` BRL, com taxa congelada na conversão e auditoria de cálculo/aprovação. O mapeamento do total Stays e os ajustes por descontos/reembolsos ainda precisam de homologação.
- [x] Registro de repasse permanece desligado por padrão (`AFFILIATE_PAYOUTS_ENABLED=false`); tentativas bloqueadas geram auditoria.
- [x] Isolamento das reservas exibidas para cada afiliado.
- [x] Paginação dos painéis.

## Roadmap de produto baseado no código

O portal usa a autenticação Laravel por sessão e cookie seguro compartilhada com o site. A participação de afiliado é um acesso separado, armazenado em `affiliate_accounts`, com aprovação própria. Os itens abaixo são capacidades ainda não encontradas na implementação atual.

### P0 · Validação reproduzível

- [x] Corrigir `npm run test:affiliate`: o script agora aponta somente para `tests/checkoutAttributionIntegration.test.ts`, existente na branch. O comando cobre quatro testes; o arquivo `affiliateAttribution.test.ts` não existe e não é contado como cobertura executada.

### P1 · Destravar operação financeira segura

- [x] Estados operacionais informados pelo usuário: pré-reserva, reservado, cancelado e bloqueado. Não há estado separado de não comparecimento. O contrato técnico da API usa `reserved`, `booked`, `canceled` e `blocked`; outros valores documentados devem ser tratados sem suposição.
- [x] Leitura de dois pedidos por estado local em 04/12/2026: dois `canceled` retornaram `canceled` na Stays; dois `booked` retornaram `booked`; dois `reserved` retornaram `booked`, mostrando que o estado local pode ficar desatualizado. A consulta ao estado atual da Stays continua necessária.

- [x] Regra comercial informada pelo usuário em 04/12/2026: reserva cancelada ou reembolso cancelam integralmente a comissão. A verificação deve consultar a Stays. O usuário esclareceu que não há estado separado para não comparecimento, que é tratado como cancelamento.
- [x] Implementar cancelamento integral de comissões pendentes ou aprovadas, por ação administrativa ou sincronização automática que consulta a Stays e verifica a identidade do pedido: reserva `canceled` ou pedido interno `reembolsado`. A transição persiste `cancelled`, remove valor aprovado, registra auditoria e é idempotente.
- [ ] Homologar a detecção automática de cancelamento e implementar a identificação confiável de reembolsos parciais; diferenciar débito de reembolso. Comissões já pagas são preservadas e geram evento de revisão, sem reversão automática; definir operação financeira específica.
- [x] Preparada consulta administrativa somente de leitura à Stays para comparar a reserva com o pedido e indicar divergências nos pagamentos. Dados ausentes, cancelamento, débito e respostas desconhecidas exigem revisão. A consulta não altera a reserva ou a comissão, não persiste evidências e não autoriza aprovação ou repasse.
- [x] Persistir a situação da reserva e bloquear aprovação/repasse quando a sincronização estiver habilitada e a conferência estiver ausente, vencida, incompatível ou com pagamento não verificado. O portal apresenta a situação mais recente e atualiza enquanto estiver visível.
- [x] Conferência individual administrativa por POST consulta a Stays, atualiza o estado, apresenta pagamento e divergências e reconcilia cancelamento confirmado; repasse habilitado sem sincronização Stays não pode ser registrado.
- [x] Exigir confirmação manual e auditada da conclusão da estadia pelo administrador, após verificação da reserva e pagamento na Stays; alterações no pedido invalidam a confirmação. O pagamento é feito fora do sistema e registrado pelo administrador, conforme decisão do usuário.
- [ ] Homologar a conferência e a confirmação com dados reais, incluindo cancelamentos e reembolsos.
- [ ] Validar operacionalmente a sincronização contínua, reembolsos e capacidade antes de habilitar em produção.
- [ ] Homologar o procedimento operacional para a confirmação manual e auditada da saída do hóspede. A Stays pode oferecer sinais adicionais, mas o usuário definiu a confirmação administrativa como requisito; `booked` e data de saída isoladamente não comprovam a estadia.
- [x] Consulta somente leitura de três reservas canceladas existentes: detalhe e pagamentos retornaram HTTP 200, status `canceled`, valores iguais ao `quote_total` e lista de pagamentos vazia. Não foram identificados casos de reembolso nessa amostra.
- [ ] Corrigir o mapeamento da evidência anterior: no schema, taxas e descontos podem estar em `price.hostingDetails` e `price.extrasDetails`; a ausência de campos diretos `price.fees` e `price.discounts` não comprova ausência de taxas ou descontos.

- [x] **Referência de comissão para o MVP:** 3,5% do valor total da reserva; custos operacionais são apurados separadamente pela empresa. Usar como base inicial de modelagem e medição, sem comunicar renda garantida.
- [ ] Fechar o mapeamento do “valor total da reserva” para os campos reais da Stays: diárias, taxa de limpeza, descontos, taxas, pagamento recebido e estornos. A conversa indicou o total da reserva como referência, mas o campo/fórmula exatos e os ajustes por reembolso ainda precisam ser confirmados.
- [ ] Tratar a comunicação de “25% a 40% do que a administradora ganha” como possível forma de apresentar a proposta comercial, não como segunda regra do motor de comissão. Só publicar essa equivalência depois de conferir com dados reais da Stays e aprovação Comercial/Financeiro/Jurídico.
- [x] Calcular a comissão no servidor usando `quote_total`, moeda BRL, arredondamento half-up e a taxa em basis points congelada na conversão. O padrão para novas aprovações é 3,5%; eventos de aprovação guardam versão da fórmula, taxa e valor calculado. O valor enviado pelo navegador é ignorado.
- [ ] Validar o mapeamento do `quote_total` para o valor total esperado da Stays e comprovar como identificar descontos, cancelamentos e reembolsos na integração. A regra financeira já está definida no plano de liberação abaixo.
- [ ] Integrar a Stays ao banco local: reconciliar por ID externo da reserva status, datas, valores, pagamentos, cancelamentos e reembolsos. A Stays é fonte dos dados operacionais; o banco local mantém atribuição, snapshot da regra/cálculo, eventos de auditoria, saldo e pedidos/repasses.
- [x] Identificar o contrato público de notificações da Stays: ações `reservation.created`, `reservation.modified`, `reservation.canceled`, `reservation.deleted` e `reservation.reactivated`; envelope `action`, `_dt`, `payload`; headers `x-stays-client-id` e `x-stays-signature`; assinatura SHA-256 validada com chave pública fornecida pela Stays; confirmação JSON `succeed: true`. A documentação informa três tentativas. Fonte: https://stays.net/external-api/#webhook-notifications.
- [x] Preparar entrada geral `POST /api/webhooks/stays` com armazenamento mínimo deduplicado e fila persistente para invalidação de caches de calendário e busca; eventos de anúncio solicitam atualização do catálogo. Reservas de afiliados seguem para a fila específica quando habilitada. Eventos sem consumidor são registrados como ignorados. O processamento geral fica desabilitado por padrão (`STAYS_WEBHOOK_ENABLED=false`).
- [x] Verificação local: 62 testes focados e 308 assertions em SQLite; 59 testes e 298 assertions em cada PostgreSQL 16 e 17 antes da inclusão de um caso adicional de flag desativada.
- [x] Preparar diagnóstico de filas pelo comando `stays:webhook-health` e aviso agregado no log a cada cinco minutos para falhas, atrasos e processamentos expirados, sem incluir dados pessoais.
- [ ] Integrar os avisos ao monitoramento externo, detectar scheduler e worker parados e definir responsáveis e procedimentos para filas atrasadas; o aviso em log sozinho não notifica a equipe.
- [ ] Homologar mensagens reais, operação do scheduler e da fila `discovery`, capacidade, alertas e retenção; implementar consumidores adicionais somente após confirmar contratos e efeitos. O webhook geral não sincroniza automaticamente todos os dados de reservas, clientes ou financeiro.
- [x] Implementar `POST /api/webhooks/stays/affiliate` com verificação de assinatura, cliente, envelope e identificação da reserva. O recebimento registra metadados mínimos e hash para deduplicação, sem guardar o conteúdo da notificação; eventos de outras áreas e reservas sem vínculo com afiliado são registrados como ignorados. Se o vínculo surgir depois, a checagem periódica o encontra. A confirmação `succeed: true` é enviada após persistir o registro.
- [ ] Solicitar à Stays ativação do webhook e chave pública da conta; confirmar com amostras assinadas o formato exato dos bytes e da serialização `JSON.stringify`, inclusive números e Unicode. O verificador PHP precisa de validação de interoperabilidade antes do uso real.
- [x] Processar eventos de reservas em lote e consultar novamente a Stays antes de atualizar o estado do portal. O fluxo mantém controle de versão para impedir que uma consulta antiga sobrescreva uma notificação mais recente; falhas são reexecutadas com backoff, limite de dez tentativas e registro de erro.
- [x] Adicionar checagem periódica das reservas conhecidas como recuperação de notificações perdidas: até 20 pedidos a cada dez minutos, com processamento de até cinco eventos por minuto. O estado local é isolado do checkout; reservas não identificadas, respostas indisponíveis e estados desconhecidos ficam em revisão.
- [ ] Homologar capacidade para o volume real, monitorar filas e eventos `failed`, definir retenção dos registros e alertas; a fila pode atrasar além dos vinte minutos de validade se a carga exceder a capacidade. Não tratar listagem por datas como feed de alterações, pois não há filtro `updated_at` documentado.
- [x] Com a sincronização habilitada, a aprovação e o repasse exigem confirmação com no máximo vinte minutos, reserva `booked`, valores e pagamentos compatíveis e versão atual do pedido. Cancelamentos confirmados são aplicados às comissões pendentes ou aprovadas com auditoria de sistema; pagamentos já realizados permanecem em revisão. Reativações de reserva após cancelamento são registradas para revisão sem restaurar a comissão automaticamente.
- [ ] Homologar ponta a ponta com mensagens reais assinadas da Stays e caso controlado de reembolso parcial; a integração fica desativada por padrão com `STAYS_AFFILIATE_SYNC_ENABLED=false`, e a chave pública é configurada em `STAYS_WEBHOOK_PUBLIC_KEY_BASE64` no servidor, sem versionar valores reais.
- [ ] Confirmar na resposta real da conta Stays como `price._f_total`, `price.hostingDetails`, `fees`, `discounts` e pagamentos (`pending`/`completed`) correspondem ao total comercial da reserva. O schema ajuda a localizar os dados, mas não esclarece sozinho a inclusão de limpeza nem confirma recebimento líquido da empresa.
- [ ] Homologar a confirmação manual da estadia com evidência informada pelo administrador, data de saída passada e reserva e pagamento verificados; não inferir checkout apenas da data.
- [ ] **Calendário proposto:** fechar cada mês civil completo (primeiro ao último dia, incluindo meses com 28, 29 ou 31 dias) e repassar até o quinto dia útil do mês seguinte. Confirmar responsáveis, feriados/calendário, conciliação e tratamento de valores em disputa antes de ativar.
- [x] **Regra de saque definida:** saque mínimo de R$ 150 por solicitação; solicitação feita pelo afiliado; repasses processados em ciclos quinzenais; taxa fixa de R$ 5 por saque. Exibir antes do pedido o valor bruto solicitado, a taxa e o líquido previsto. O ciclo quinzenal substitui as alternativas mensal e semanal discutidas anteriormente.
- [ ] Definir calendário operacional dos ciclos quinzenais (datas fixas, corte, fins de semana/feriados), prazo de análise, responsável pelo processamento e procedimento para pedido incompleto ou rejeitado.
- [ ] Definir tratamento de saldo inferior a R$ 150 no encerramento da conta e se a taxa de R$ 5 é descontada do saldo ou adicionada ao pedido, registrando bruto, taxa e líquido no histórico.
- [ ] Definir estados e transições persistidos de comissão e saque, inclusive reversão de pagamentos já registrados. A regra aprovada cancela integralmente a comissão em cancelamento ou reembolso; os sinais confiáveis e o tratamento de repasse já pago ainda precisam ser definidos.
- [ ] Validar a operação de sincronização Stays ↔ banco local em homologação com criação, alteração, cancelamento, reembolso e retry, assegurando idempotência e trilha de divergências. Não duplicar ou sobrescrever o histórico financeiro já registrado localmente.
- [ ] Definir cadastro financeiro do afiliado e documentos necessários (nome/dados completos, endereço, e-mail e dados para pagamento), finalidade, acesso restrito, retenção, exclusão e fornecedor de armazenamento antes de coletar documentos sensíveis.
- [ ] Decidir separação de funções para aprovação e pagamento, atualmente acessíveis ao mesmo papel administrativo.

### P1 · Experiência, privacidade e comunicação do programa

- [ ] O portal pode mostrar que houve uma reserva, datas, imóvel e situação da comissão, sem nome ou outros dados do hóspede. Manter a decisão de não revelar a identidade do titular ao afiliado.
- [ ] Revisar a UX/UI do portal inteiro: hierarquia visual, resumo financeiro, nomes e explicações dos status, navegação entre catálogo/links/reservas/saldo/saques, estados vazios e de erro, responsividade e acessibilidade.
- [ ] Definir o painel do afiliado em blocos claros: visão geral (saldo disponível, pendente e já pago), reservas/comissões por reserva, histórico de saques (solicitado, em análise, programado, pago ou rejeitado, conforme processo aprovado), taxa e líquido de cada pedido, dados de pagamento e ajuda/termos.
- [ ] Exibir separadamente status da reserva, status da comissão e status do saque. Não chamar uma comissão de paga quando ela apenas foi aprovada ou entrou no saldo disponível.
- [ ] Dar acesso individual ao afiliado para acompanhar suas indicações e comissões. Não distribuir credenciais compartilhadas; cada pessoa deve criar/usar sua própria conta autenticada.
- [ ] Criar estratégia de divulgação e presença em redes sociais, com regras de uso da marca, conteúdo permitido e divulgação transparente de links de afiliado.
- [ ] Preparar termos e copy apenas depois de aprovar percentual, base de cálculo, prazo, critérios de confirmação, cancelamentos e repasse. Não apresentar como garantida renda ou comissão ainda em discussão.
- [ ] Rever com advogado a política de cancelamento e reembolso do hóspede para locação por temporada, inclusive a aplicação do direito de arrependimento em contratação online e reservas próximas da data de entrada. A conversa contém hipóteses conflitantes; não converter a transcrição em orientação jurídica nem em regra do sistema.

### P1 · Especificar e construir aquisição de afiliados

- [ ] Especificar e criar página pública de recrutamento com proposta de valor, funcionamento, critérios, benefícios e cadastro.
- [ ] Criar copy comercial persuasiva sem renda garantida ou ganhos típicos não demonstrados. Só comunicar regra e exemplos financeiros depois da aprovação comercial, financeira e jurídica.
- [ ] Alinhar texto público, contrato, painel e cálculo do sistema para apresentarem a mesma base, condições e prazos.

### P2 · Campanhas, UTMs e links

- [ ] Permitir criar campanhas nomeadas e gerar múltiplos links por campanha. Hoje o portal gera um link ativo por afiliado/imóvel.
- [ ] Permitir link para páginas elegíveis do site, além da página de imóvel do catálogo. Validar destinos no servidor para impedir open redirect e preservar atribuição.
- [ ] Associar UTMs/campanha ao link e salvar esses dados na atribuição/conversão. O checkout já coleta atribuição de marketing geral, mas não há vínculo de campanha controlado pelo afiliado.
- [ ] Exibir métricas por campanha: cliques válidos, conversões e status/valor de comissão, com definição de bot, deduplicação, retenção e privacidade antes de usar os números para pagamento.

### Futuro · Preço com acréscimo definido pelo afiliado (over/markup)

- [ ] Manter fora do escopo atual. Avaliar posteriormente um modo opcional em que afiliados aprovados definem um acréscimo para links, campanhas ou imóveis específicos. Não confundir com a comissão padrão do programa nem com o modelo `overprice` do contrato entre administradora e proprietário na Stays.
- [ ] Antes de implementar, decidir modelo de remuneração (substitui ou acumula com comissão), base elegível, formatos fixo/percentual, limites administrativos, precedência entre regra por imóvel/campanha/padrão do afiliado, estabilidade de links existentes e tratamento de cancelamentos, reembolsos e chargebacks.
- [ ] Exigir cálculo server-side sobre cotação atual da Stays, apresentação clara do preço total ao hóspede e conciliação separada entre preço-base, acréscimo, valor cobrado e repasse ao afiliado.
- [ ] Validar modelo comercial, contratual, contábil e jurídico antes de ativar. O checkout atual exige correspondência com o preço cotado pela Stays e não suporta acréscimo de afiliado.

### P2 · Evoluir a experiência do afiliado

- [ ] Avaliar recuperação de atribuição entre dispositivos por login ou código. Hoje abrir o short link em outro dispositivo cria uma nova atribuição nesse dispositivo; não recupera uma atribuição anterior sem reabrir o link.
- [ ] Adicionar dados financeiros e envio/validação de documentos apenas após definir requisitos jurídicos, privacidade, armazenamento, retenção, acesso e fornecedor apropriado. Não armazenar documentos sensíveis sem controles definidos.
- [ ] Publicar termos do programa, regras de divulgação, elegibilidade, cancelamento, uso de marca, privacidade e encerramento de conta após revisão jurídica.

### P3 · API para afiliados

- [ ] Especificar operações permitidas, autenticação, autorização por conta, escopos, rate limits, revogação de credenciais, logs, versão e documentação.
- [ ] Implementar API somente após estabilizar contratos de campanhas, links e métricas, para evitar expor endpoints provisórios.

### Dependências de homologação e escala

- [x] Template `.env.homologation.example` mantém `CIELO_SANDBOX_ENABLED=false` e `AFFILIATE_PAYOUTS_ENABLED=false` por padrão.
- [ ] Conferir as flags `DIRECT_BOOKING_*`, segredos e credenciais no ambiente isolado de homologação antes de ativar um teste autorizado.
- [ ] Garantir que segredos preenchidos no template sejam cadastrados somente no gerenciador de segredos da homologação e nunca gravados no arquivo versionado.
- [ ] Validar migrations, constraints, índices e concorrência em PostgreSQL isolado; confirmar impacto antes de aplicar em banco compartilhado.
- [ ] Definir retenção/agregação de cliques, filtragem de bots/prefetch e base legal do cookie de sete dias.
- [x] Criação de short link por imóvel usa `POST /api/affiliate/links/{listingId}` no frontend e backend; `GET` não cria registro.

## Configuração de homologação

- [ ] Configurar `OWNER_ADMIN_EMAILS` com uma conta administrativa de teste.
- [ ] Configurar `STAYS_BASE_URL`, `STAYS_CLIENT_ID` e `STAYS_CLIENT_SECRET` no backend de teste.
- [ ] Manter `STAYS_SIMULATOR_ENABLED=false` quando a homologação usar a Stays sandbox.
- [ ] Configurar `CIELO_DIRECT_ENVIRONMENT=sandbox` e, se o fluxo Cielo for usado, `CIELO_SANDBOX_ENABLED=true`.
- [ ] Configurar `CIELO_SANDBOX_MERCHANT_ID` e `CIELO_SANDBOX_MERCHANT_KEY` somente no backend de teste.
- [ ] Configurar `APP_URL`, domínio, cookies seguros e URLs de confirmação de e-mail para o domínio de homologação.
- [ ] Executar as migrations de afiliados no banco de teste.
- [ ] Confirmar que `APP_KEY` do teste é diferente da produção.
- [ ] Confirmar CORS, cookies e HTTPS no domínio de teste.

Um modelo sem credenciais está em `.env.homologation.example`. Ele deve ser preenchido apenas no ambiente de homologação; não copie valores reais para o Git.

## Roteiro ponta a ponta

1. Criar uma conta de afiliado usando um e-mail de teste.
2. Solicitar acesso e aprovar pelo painel administrativo.
3. Definir uma comissão de teste, por exemplo 10%.
4. Liberar um imóvel de teste e gerar o link.
5. Abrir o link em um navegador de teste.
6. Confirmar a captura da indicação e a validade do token opaco, inclusive abrindo o mesmo link em outro dispositivo.
7. Criar uma reserva de teste no checkout sandbox.
8. Confirmar que a reserva aparece somente para o afiliado correto.
9. Confirmar que a comissão nasce como `pending`.
10. Tentar aprovar antes de pagamento confirmado; deve ser recusado.
11. Confirmar o pagamento sandbox e a reserva confirmada.
12. Confirmar que a aprovação permanece bloqueada até existir evidência registrada de checkout concluído e valor reconciliado. O valor continua manual e isso é bloqueador financeiro.
13. Registrar o repasse com uma referência de teste.
14. Repetir o fluxo com retry/idempotência e confirmar que não duplica comissão.
15. Cancelar uma reserva de teste e validar a regra de comissão.

## Bloqueadores atuais

- [x] PostgreSQL 18.4 isolado com servidor em `Brazil/East`: conexão Laravel fixada em UTC, 34 testes focados e 517 assertions passaram, incluindo o limite de sete dias da atribuição. Relatórios diários continuam em `America/Sao_Paulo`.
- [x] PostgreSQL 16.16 e 17.12 isolados, com servidor em `America/Sao_Paulo`: suíte focada de afiliados passou em cada versão (34 testes, 517 assertions); `GatewayProviderMigrationTest` passou em cada versão (2 testes, 12 assertions).
- [ ] Executar o workflow PostgreSQL 16 e 17 no commit de integração e validar concorrência e índices com volume representativo.
- [x] Inspecionar o PostgreSQL usado pela aplicação `hospeda-reservas-production` em modo somente leitura: PostgreSQL 16.15, sessão UTC, zero migrations de afiliados; as tabelas de contas, atribuições, cliques, conversões e eventos de comissão não existem nesse banco. O SQLite local também não possui registros nessas tabelas.
- [ ] Identificar e inspecionar outros bancos compartilhados de homologação ou históricos que possam ter recebido a branch de afiliados; não foram identificados nesta verificação. Não alterar timestamps sem evidência da origem e do fuso de gravação.
- [x] Backup de produção de 04/12/2026 00h00 (Brasília): Coolify registrou sucesso; cópia restaurada em PostgreSQL 16 isolado com 28 tabelas públicas, 42 migrations e 41 pedidos. `pg_restore` 18 gerou SQL, removida somente a configuração `transaction_timeout` incompatível com PostgreSQL 16; restauração com `ON_ERROR_STOP` em transação. O banco temporário e a cópia foram apagados após a verificação.
- [ ] Antes de migrations de produção, confirmar backup recente e restaurável para a data da publicação, retenção, localização e plano operacional de recuperação.
- [ ] Integração e publicação: a `origin/main` foi integrada localmente em 06/12/2026; a candidata atualizada em 07/12 está descrita na etapa 1 e depende da revisão e dos gates da PR. A última verificação de `PRODUCTION_DEPLOY_ENABLED` indicou `true`; reconferir antes de publicar, pois push na `main` pode acionar deploy.

- [x] Testes Laravel focados executados localmente em 04/12/2026: 33 testes e 511 assertions passaram.
- [ ] Repetir os testes e migrations no commit final de publicação e executar os gates de CI.
- [ ] Ainda não há ambiente Stays/Cielo sandbox confirmado para esta homologação. A autenticação do afiliado usa sessão Laravel, não um projeto Supabase separado.
- [x] Regra aprovada e cálculo server-side: 3,5% sobre `quote_total`, BRL, arredondamento em centavos e taxa congelada por conversão.
- [ ] Validar em homologação o mapeamento de `quote_total` para os valores reais da Stays e o tratamento de descontos, cancelamentos, reembolso parcial/total e estorno antes de liberar repasses. Em 04/12/2026, consultas somente leitura de três pedidos existentes retornaram HTTP 200 para detalhe e pagamentos, com `price._f_total` igual ao `quote_total` nos três. `hostingDetails` estava presente; `fees` e `discounts` não estavam presentes diretamente em `price` nessa amostra. Isso não demonstra regras de limpeza, descontos, cancelamentos ou reembolsos.
- [ ] O administrador confirma a estadia com justificativa auditada, sem depender da transição automática do pedido para `concluido`. Homologar o procedimento, a detecção de cancelamento e reembolso e o tratamento de pagamentos anteriores antes do repasse.
- [x] Repasses não são automáticos e o registro manual fica bloqueado por padrão até homologação (`AFFILIATE_PAYOUTS_ENABLED=false`).

## Segurança antes do go-live

- [ ] Ativar 2FA para administradores.
- [ ] Revisar e limitar os e-mails administrativos.
- [ ] Conferir logs sem tokens, assinaturas ou dados de pagamento.
- [ ] Testar expiração, adulteração e reutilização de links.
- [ ] Testar duplicidade de checkout, webhook e retry.
- [ ] Validar retenção e exclusão de dados conforme LGPD.

## Publicação controlada

- [ ] Confirmar novo backup recuperável e procedimento de recuperação para a janela do deploy; o restore isolado de 04/12 foi validado apenas para o arquivo daquela data.
- [ ] Migrations revisadas e ensaiadas no banco de teste.
- [ ] Build identificado por commit/digest.
- [ ] Ensaiar o rollback descrito neste plano e registrar digest, duração e resultado dos smoke tests.
- [ ] Health check do backend e frontend após deploy.
- [ ] Smoke test de login, catálogo, link, checkout e painel administrativo.
- [ ] Monitorar erros e reservas por pelo menos uma janela operacional antes de liberar todos os afiliados.

Não executar pagamentos reais durante a homologação e não aplicar migrations diretamente na produção sem backup e aprovação explícita.

Atualizado em 07/12/2026. A integração com `origin/main` foi registrada em commits locais; a publicação depende dos critérios de aceite da etapa 1 e do ensaio de recuperação. As verificações deste checklist não constituem autorização de produção.
