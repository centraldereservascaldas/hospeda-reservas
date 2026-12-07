# Checklist de implementação do portal de afiliados

Este plano transforma as telas do Figma em entregas incrementais no portal `/afiliados`. O escopo cobre a experiência do afiliado em desktop e mobile, os estados de acesso e a nova Escola do Afiliado. A administração interna continua em fluxo separado.

Referências:

- [Protótipo CRCN no Figma](https://www.figma.com/design/GLPRNihDsMju1lPHOz6OJb?node-id=51-47)
- [Checklist de homologação do portal](affiliate-production-checklist.md)
- [Checklist de segurança e banco do programa](checklist-review-afiliados-seguranca-banco.md)
- [Plano de qualidade do frontend](frontend-quality-plan.md)

## Progresso da preparação para produção · 06/12/2026

- [x] `origin/main` até `fa7c658` integrada localmente no commit `f539230`. Alterações adicionais do portal permanecem sem commit; não houve push ou publicação.
- [x] Rotas do portal usam sessão Laravel, autenticação e conta verificada; o frontend usa `apiFetch` e proteção CSRF.
- [x] Escola do Afiliado reintegrada com trilhas pesquisáveis e aulas expansíveis.
- [x] Repasses desabilitados por padrão com `AFFILIATE_PAYOUTS_ENABLED=false`; tentativas bloqueadas são auditadas e a administração informa que a conciliação está em homologação.
- [x] `.env.homologation.example` mantém `CIELO_SANDBOX_ENABLED=false` por padrão.
- [x] `npm run test:affiliate`: 4 testes passaram. Rotas do afiliado foram listadas e `git diff --check` passou.
- [x] Testes PHP focados: 33 testes e 511 assertions passaram após adaptar os testes integrados ao cookie UUID sem criptografia e à sessão Laravel na administração.
- [x] `npm run lint` e `npm run build` passaram após instalar as dependências declaradas. Permanecem avisos de chunk principal acima de 500 kB, fonte Plus Jakarta não resolvida no build estático e dependência ausente no array de um `useEffect` em `PropertyDetailModal.tsx`, fora do portal.
- [ ] Revisar e registrar as alterações restantes do portal, validar a integração em CI e homologação e preparar PR antes da publicação.

## Estado encontrado no código

- [x] Rota `/afiliados` renderiza `AffiliatePortal` em React.
- [x] Laravel autentica cadastro, login, recuperação e sessão por cookie seguro; as APIs do portal usam a sessão verificada compartilhada com o site.
- [x] Laravel fornece estado de acesso, solicitação de afiliação, catálogo de imóveis, resumo do painel e short links.
- [x] O painel já tem visão geral, divulgação, indicações, financeiro e configurações do perfil.
- [x] O painel administra datas, status das indicações e paginação sem expor dados pessoais do hóspede.
- [x] Existe área administrativa protegida para operações do programa. Ela não faz parte das telas de afiliado deste plano.
- [x] A Escola do Afiliado tem uma primeira versão estática no frontend: trilhas pesquisáveis e aulas expansíveis sem persistência de progresso.
- [ ] Revisar e aprovar editorialmente o conteúdo inicial antes de tratá-lo como material oficial publicado.
- [ ] A tela financeira real informa que a integração está em preparação. Não existem endpoints do afiliado para saldo, extrato ou saque.
- [ ] As telas do Figma são protótipos visuais. Ainda não estão ligadas como protótipo interativo nem implementadas integralmente no site.

## Etapa 0 · Fechar contrato visual e de navegação

- [ ] Resolver no Figma os dois acabamentos já identificados: texto sobreposto na entrada desktop e rótulo de demonstração indevido na tela financeira real.
- [ ] Confirmar uma navegação responsiva que corresponda às telas reais. Hoje os destinos aparecem no menu de conta e o CSS reorganiza a navegação para telas estreitas; a barra inferior do Figma é uma proposta de produto.
- [x] Incluir a Escola no menu da conta e adicionar acesso à divulgação a partir da página da Escola.
- [ ] Reutilizar `LogoCRCN`, ícones Lucide, cores e tipografia já existentes. Evitar recriar a marca com texto ou glifos.
- [ ] Definir componentes comuns para cabeçalho, navegação, métricas, filtros, estado de comissão, botão, aviso e estado vazio.
- [ ] Preservar rotas, formato e semântica atuais da API durante a evolução do frontend.

## Etapa 1 · Acesso e estados de autenticação

### Frontend

- [ ] Ajustar a tela de entrar ao Figma, preservando e-mail, senha, envio, erro e estado ocupado.
- [ ] Ajustar o cadastro com nome, e-mail e senha, mantendo o caminho de volta para entrar.
- [ ] Ajustar recuperação de senha e desenhar confirmação de envio sem expor se um e-mail existe na base.
- [x] Representar carregamento, indisponibilidade, ausência de perfil, solicitação pendente, acesso recusado ou suspenso e acesso aprovado. A ação explícita de tentar novamente na indisponibilidade ainda precisa ser conferida.
- [ ] Preservar os dados do formulário em erros recuperáveis e mostrar a mensagem junto da ação relacionada.
- [ ] Revisar rótulos, foco visível, teclado, leitores de tela e fluxo de retorno após menu ou diálogo.

### Backend e autenticação

- [x] Usar a sessão Laravel compartilhada com o site, CSRF e middleware server-side `auth` e `account.verified` nas rotas protegidas.
- [x] Usar `GET /api/affiliate/access` para consultar acesso e `POST /api/affiliate/access` para solicitar afiliação.
- [ ] Só criar ou mudar contratos de API se o estado real não puder ser representado pelo contrato atual.
- [ ] Manter limites de requisição e autorização existentes para novas tentativas ou reenvios.

## Etapa 2 · Visão geral

### Frontend

- [ ] Ajustar hierarquia de métricas, gráfico e atividade recente para desktop e mobile.
- [ ] Manter período e intervalo visíveis. Tratar hoje, ontem, intervalos predefinidos, período completo e intervalo personalizado.
- [ ] Implementar estados de carregamento, gráfico sem cliques, sem indicações, erro e recuperação.
- [ ] Garantir que cliques, reservas, taxa estimada e comissão liberada exibam definições e o mesmo intervalo temporal.
- [ ] Levar “Ver todas” para indicações e “Criar link” para divulgação.
- [ ] Marcar explicitamente qualquer prévia local como fictícia. Não usar valores da prévia como valores reais.

### Backend

- [x] Reutilizar `GET /api/affiliate/dashboard` para cliques, cliques por dia, reservas, comissão liberada, filtros e paginação.
- [ ] Preservar agregação em `America/Sao_Paulo`, limites de validação e isolamento por afiliado.
- [ ] Alterar ou otimizar consultas somente com evidência de divergência de contrato, volume ou desempenho.

## Etapa 3 · Divulgação de imóveis e links

### Frontend

- [ ] Priorizar busca e catálogo; manter nome do imóvel, busca e ação de gerar link fáceis de localizar.
- [ ] Mostrar que preço e disponibilidade são confirmados no site. Não inventar diária, imagem ou comissão específica por imóvel.
- [ ] Completar estados de catálogo carregando, vazio, busca sem resultado, indisponível e erro com nova tentativa.
- [ ] Após gerar link, mostrar o destino, o endereço curto, ação de copiar e confirmação acessível de cópia.
- [ ] Preservar busca, filtros e contexto ao retornar do resultado de link.
- [ ] Validar endereço personalizado, domínio permitido e recuperação depois de uma falha.

### Backend

- [x] Reutilizar `GET /api/affiliate/catalog` para catálogo autorizado e sem imóveis excluídos.
- [x] Reutilizar `POST /api/affiliate/links` para validar o destino público e gerar short link.
- [x] Usar `POST /api/affiliate/links/{listingId}` para criar ou recuperar o link de imóvel; `GET` não cria registro.
- [x] Preservar redirecionamento público `GET /a/{token}`, token opaco e atribuição server-side.
- [ ] Não gerar links para destinos externos, imóveis excluídos ou imóveis inexistentes.
- [x] Migrar frontend e backend para POST; outros clientes que usarem o antigo GET precisam acompanhar a mudança.

## Etapa 4 · Indicações e comissões

### Frontend

- [ ] Ajustar os filtros por imóvel, status e data de entrada da estadia.
- [ ] Exibir critérios aplicados e uma ação para limpá-los.
- [ ] Mostrar estado de carregamento, sem indicações, sem resultado para os filtros, erro, página atual e próxima página.
- [ ] Distinguir visualmente status da reserva e status da comissão; nunca usar cor sem rótulo textual.
- [ ] Mostrar valor somente quando `approved_amount_cents` vier disponível; não revelar nome nem dados do hóspede.
- [ ] Explicar estados pendente, em análise, aprovada, paga e não aprovada com texto consistente com o backend.

### Backend

- [x] Reutilizar `GET /api/affiliate/dashboard` com `listingId`, `commissionStatus`, `from`, `to` e `page`.
- [x] Preservar `hasMore`, ordenação estável, limite de página e dados mínimos da reserva.
- [ ] Alinhar os estados persistidos e apresentados, sobretudo `review` e `rejected`, sem tratar estado de reserva como estado financeiro.
- [ ] Manter os bloqueios de aprovação e a trilha de auditoria conforme o checklist de homologação e de segurança.

## Etapa 5 · Financeiro

### Frontend

- [ ] No portal real, manter estado “Dados financeiros em preparação” até existir contrato financeiro pronto.
- [ ] Mostrar regras previstas como regras previstas, separadas de saldo disponível, comissão aprovada e saque pago.
- [ ] Isolar telas de prévia local e rotular cada saldo, taxa e ação como fictícios. Manter qualquer saque desabilitado na prévia.
- [ ] Quando backend financeiro for aprovado, projetar saldo, extrato e solicitação de saque como estados distintos e mostrar bruto, taxa e líquido antes da confirmação.

### Backend

- [x] A regra aprovada pelo usuário é 3,5% sobre `quote_total`; o calculador server-side e a auditoria guardam taxa, versão e valor em centavos.
- [x] Manter repasses bloqueados por padrão via `AFFILIATE_PAYOUTS_ENABLED=false`; a tentativa bloqueada gera evento de auditoria.
- [ ] Antes de habilitar repasses, concluir as pendências do checklist financeiro: mapear `quote_total` aos valores Stays, validar descontos, cancelamentos e reembolsos, estabelecer evidência de estadia concluída e implementar reconciliação.
- [ ] Não criar endpoints de saldo, extrato, dados de pagamento ou saque até as regras operacionais, privacidade, permissões e reconciliação terem aprovação.
- [ ] Quando aprovados, especificar razão de saldo imutável, idempotência, estados do saque, taxa de R$ 5, mínimo de R$ 150, ciclos quinzenais, auditoria e responsabilidades.

## Etapa 6 · Minha conta

### Frontend

- [ ] Ajustar apresentação do tipo de perfil, nickname e e-mail sem inventar dados ausentes.
- [ ] Mostrar estado ocupado e confirmação após envio de redefinição de senha.
- [ ] Desabilitar a ação de senha quando não há sessão/e-mail ou quando a prévia é local.
- [ ] Manter saída da conta e confirmação de sessão encerrada.

### Backend e identidade

- [x] Reutilizar a sessão Laravel do site e o endpoint de recuperação de senha com resposta genérica, sem expor se o e-mail existe.
- [ ] Não persistir e-mail ou senha no backend do programa de afiliados além das necessidades já cobertas pelo provedor de identidade.

## Etapa 7 · Escola do Afiliado

### Frontend

- [x] Definir o MVP educacional como trilhas e aulas estáticas versionadas junto do frontend, sem progresso por afiliado.
- [x] Implementar a entrada da Escola, busca de trilhas e aulas e expansão do conteúdo da trilha.
- [ ] Criar estados de conteúdo publicado, em planejamento, vazio e conteúdo indisponível.
- [ ] Só mostrar progresso, duração, instrutor, conclusão ou certificado se esses dados e regras existirem.
- [x] Escrever conteúdo inicial sobre criação de links, divulgação responsável, leitura de resultados e comissões.
- [ ] Revisar e aprovar editorialmente o conteúdo e os títulos antes de apresentá-los como cursos oficiais.
- [ ] Manter os títulos atualmente no Figma como proposta até o conteúdo ser aprovado e produzido.

### Backend

- [ ] Para um MVP estático, manter o conteúdo versionado no frontend e não criar API educacional.
- [ ] Se forem necessários publicação remota, administração de aulas ou progresso individual, especificar modelo, permissões e endpoints antes da implementação.
- [ ] Não armazenar dados de consumo educacional sem definir finalidade, retenção e controles de acesso.

## Etapa 8 · Layout, acessibilidade e consistência

- [ ] Usar mobile first e comparar com as pranchetas mobile e desktop do Figma.
- [ ] Revisar larguras de 320, 390, 768 e desktop, zoom de 200%, nomes longos, valores ausentes e datas localizadas.
- [ ] Conferir alvos de toque, navegação por teclado, ordem de leitura, contraste, nomes acessíveis de botões de ícone e foco visível.
- [ ] Conferir preferências de movimento reduzido e não depender de cor ou toast passageiro para comunicar estado.
- [ ] Preservar estado e posição quando a pessoa voltar de indicação, filtro ou geração de link.
- [ ] Rever carregando, sucesso, vazio, sem correspondência, erro, indisponível e recuperação em cada jornada.

## Sequência recomendada de entrega

- [ ] **Lote A, alinhamento:** decidir navegação mobile, resolver pendências do arquivo Figma e fechar os textos de status.
- [ ] **Lote B, frontend existente:** implementar shell responsivo, acesso e polimento da visão geral, links, indicações e conta sem alterar contratos API.
- [ ] **Lote C, financeiro seguro:** manter estado de preparação até os bloqueadores de homologação serem concluídos; depois especificar endpoints e ledger numa mudança separada.
- [ ] **Lote D, Escola do Afiliado:** revisar a primeira versão estática já implementada; adicionar backend apenas se administração/progresso dinâmico forem requisitos.
- [ ] **Lote E, regressão e homologação:** percorrer todas as jornadas, estados, permissões, privacidade e breakpoints; atualizar o checklist de homologação com evidências.

## Critérios de conclusão

- [ ] Cada tela e estado aprovado no Figma tem implementação correspondente ou uma pendência explicitamente aceita.
- [ ] Nenhuma alteração de frontend exige mudança silenciosa do contrato `/api/*`.
- [ ] Alterações Laravel usam Form Requests, Resources e serviços quando aplicáveis, com autorização server-side.
- [ ] Testes focados cobrem os estados alterados no frontend e as regras, permissões e dados alterados no backend.
- [ ] `npm run build`, os testes focados aplicáveis, revisão do diff e checklist completo de qualidade frontend passam antes de concluir a implementação.
- [ ] O checklist de homologação financeira continua como gate independente; checklist visual completo não libera repasses.

## Fora do escopo deste plano

- [ ] Redesenho das telas públicas de hospedagem, checkout, proprietário ou operação administrativa.
- [ ] Publicação, merge ou deploy.
- [ ] Ativação de saldo, saque ou repasse financeiro antes das aprovações e reconciliações exigidas.
