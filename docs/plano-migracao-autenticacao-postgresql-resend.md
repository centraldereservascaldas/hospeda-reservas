# Migração de autenticação para PostgreSQL e Resend

**Estado:** implementação local parcial, ainda não publicada. **Produção não alterada.** **Data:** 30/11/2026.

## Objetivo

Remover a dependência do Supabase Auth e concentrar no Laravel/PostgreSQL as contas, sessões, verificação de e-mail e redefinição de senha. Usar o Resend exclusivamente para e-mails transacionais, como confirmação de conta, boas-vindas após confirmação, redefinição de senha e notificações de compra/reserva.

Esta implementação local não muda o checkout de reservas existentes descrito no [ADR 0002](adr/0002-checkout-de-reserva-existente-sem-login.md): o acesso pelo código curto da Stays continua sem login nem envio de e-mail. Também não altera gateway de pagamento, fluxo Cielo, regras de comissão, integração de catálogo/calendário da Stays ou configuração de produção.

## Diagnóstico observado no código

- O cliente legado permanece em `src/services/supabase.ts`, mas a sessão da interface e o modal de conta já usam os endpoints de autenticação Laravel. `RecoveryLinkConfirmationPage.tsx` preserva token e e-mail da recuperação em `sessionStorage` até o envio da nova senha.
- Os consumidores principais da sessão na interface usam agora a sessão Laravel por cookie. O código cliente e servidor Supabase permanece para os fluxos Express legados que ainda precisam ser identificados.
- As rotas autenticadas Laravel agora usam sessão first-party, CSRF e o middleware `account.verified`. O middleware Supabase e o cliente servidor continuam no repositório para consumidores legados ainda em auditoria.
- O perfil e permissões operacionais já ficam no PostgreSQL/Laravel: `guest_profiles`, `owner_access`, `users` e `password_reset_tokens` têm migrations Laravel. `owner_access.user_id`, `guest_profiles.id`, `reviewed_by` e outros vínculos existentes usam UUIDs.
- A tabela `users` mantém seu ID numérico. A migration local acrescenta `identity_uuid` nullable e único para associar autenticações Laravel aos vínculos UUID existentes sem alterar a chave primária; o backfill/importação continua pendente.
- `server.ts` ainda contém integração Supabase Admin e consultas às tabelas antigas de perfis e acesso. A remoção do Supabase do repositório depende de verificar quais endpoints Express ainda são usados.
- Laravel já usa configuração SMTP por variáveis de ambiente. A configuração local do `.env` não confirma envio real nem altera variáveis de produção; nenhuma aplicação foi implantada nesta tarefa.

## Arquitetura local implementada e alvo de migração

1. Laravel passa a ser a autoridade de identidade: usuário, senha com hash Laravel, estado de e-mail verificado, sessão, tokens de recuperação e autorização.
2. PostgreSQL armazena contas e sessões. A SPA usa autenticação first-party por cookie de sessão e CSRF do Laravel. O fluxo não adicionou Sanctum: o guard de sessão nativo é suficiente para a SPA da mesma aplicação.
3. O frontend deixa de guardar ou enviar access tokens Supabase. As chamadas autenticadas passam a incluir cookies de sessão e proteção CSRF, preservando os contratos JSON existentes em `/api/*` sempre que possível.
4. Resend envia somente comunicações transacionais pelo mailer SMTP do Laravel. Login e redefinição nunca dependem de mensagens de marketing ou listas de audiência.
5. A autorização de proprietário e administrador continua sendo decidida pelo backend. As allowlists administrativas permanecem server-side; não confiar em papel, UUID, e-mail verificado ou status enviados pelo navegador.

### Estratégia de identidade

A implementação preserva a chave numérica atual de `users` e usa `identity_uuid` para mapear o UUID de identidade legado. O processo de importação ainda precisa preencher essa coluna e reconciliar os vínculos de `owner_access.user_id`, `guest_profiles.id`, `reviewed_by` e outros registros UUID.

Antes de executar backfill ou importação, conferir em cópia segura do banco de produção os registros, FKs e índices e exercitar migrations em PostgreSQL. Não converter vínculos por e-mail sem regra de identidade e trilha de auditoria.

Não planejar importação de senha por padrão. As senhas existentes permanecem no provedor atual e não devem ser copiadas por extração informal. O caminho inicial recomendado é criar os usuários preservando `identity_uuid`, e-mail, nome e estado de verificação, exigir redefinição de senha com link de uso único e validade limitada, e revogar todas as sessões antigas no corte. O método de exportação dos metadados de conta precisa ser definido e validado sem transportar segredos para o navegador ou logs.

## Estado da implementação local

- Implementados endpoints Laravel para registro, login, sessão atual, logout, reenvio de confirmação, verificação assinada, solicitação e redefinição de senha.
- Implementadas sessões via cookie, proteção CSRF, limitação de tentativas e notificações transacionais Laravel compatíveis com o mailer SMTP configurado para Resend.
- Migrados os consumidores principais de sessão da interface e removidos bearer tokens dos serviços e telas administrativas revisados.
- Rotas protegidas usam sessão autenticada e e-mail verificado; fluxos de checkout público e retomada por token continuam separados.
- Criada coluna nullable `identity_uuid` única para compatibilidade com vínculos UUID preexistentes. Ainda não existe processo de importação/backfill, logo usuários já existentes não passam automaticamente a poder entrar com esta implementação.
- O cliente Supabase, suas variáveis e partes da integração Express continuam presentes. A produção não foi migrada.

## Sequência de trabalho

### Etapa 1: inventário e desenho detalhado (concluída parcialmente)

- Mapear todos os consumidores de sessão no React, Laravel e Express, inclusive fluxos de proprietário, reservas, checkout retomado e operações administrativas.
- Inventariar endpoints protegidos, middleware, autorização por e-mail, IDs UUID, tabelas, FKs e dependências do perfil Supabase.
- Conferir no PostgreSQL de teste migrations e constraints que afetam `users`, `sessions`, `guest_profiles`, `owner_access` e `reviewed_by`.
- Definir o formato final de sessão, CSRF, domínios stateful local/produção, limites de login/reset, duração e revogação de sessão, política de verificação de e-mail e mensagens transacionais.
- Confirmar que o mailer SMTP do Resend estará efetivo no ambiente de validação antes de testar envio real.

### Etapa 2: backend Laravel compatível (implementado localmente; requer revisão e validação PostgreSQL)

- Implementados endpoints Laravel para registro, login, sessão atual, logout, verificação de e-mail, reenvio de verificação, solicitação de redefinição e gravação da nova senha.
- Aplicar validação, respostas que não revelem se um e-mail está cadastrado, throttling por IP/identidade e tokens seguros, de uso único e expirados.
- Proteger contas usando verificação de e-mail e regeneração de sessão após login. Invalidar sessões conforme política em logout, redefinição de senha e alterações sensíveis.
- Adaptar o middleware atual para a sessão interna, mantendo os dados disponíveis em `VerifiedGuest` e sem mudar a autorização dos controladores.
- Resolver a leitura de e-mails de `owner_access` com a tabela interna de usuários, substituindo a chamada `getAdminUser` ao Supabase Admin.
- Preservar endpoints e formatos de resposta usados pelo checkout, conta, proprietário e reservas enquanto o frontend é migrado.

### Etapa 3: interface e e-mails (implementada parcialmente; auditar todos os consumidores)

- Migrar o modal de conta, estado global de sessão, callback de verificação/recuperação e ações de conta para os endpoints Laravel.
- Remover bearer tokens Supabase de `crcnBackendApi` e das props de checkout; usar credenciais por cookie e CSRF nos endpoints autenticados.
- Manter login, cadastro, sair, confirmação de e-mail, recuperação de senha, dados de conta, reservas, checkout autenticado, área de proprietário e administração.
- Enviar boas-vindas somente após confirmação da conta. Redefinição deve usar resposta genérica e link temporário. E-mails de compra/reserva continuam transacionais e ligados aos estados já validados do pedido e do pagamento.
- Manter o checkout pelo código curto de reserva Stays sem exigir conta e sem adicionar envio de e-mail, conforme ADR 0002.

### Etapa 4: importação e corte (pendente; não executar sem plano e autorização de publicação)

- Fazer backup recuperável e obter inventário de produção antes de migrar dados. Não operar o banco de produção nesta etapa local.
- Importar UUID, e-mail normalizado, nome e estado de verificação para PostgreSQL. Associar perfis e permissões existentes sem alterar aprovação de proprietário ou identificadores Stays.
- Gerar fluxo seguro de redefinição para usuários importados; invalidar sessões Supabase após o corte. Nunca enviar listas de usuários, tokens ou hashes para arquivos versionados.
- Submeter a mudança à revisão e aos gates normais. Deploy só após plano de migração, backup, compatibilidade e rollback aprovados separadamente.
- Após confirmar que nenhum cliente ou endpoint ativo depende do Supabase, remover variáveis `VITE_SUPABASE_*`, segredos de servidor, dependência JS, cliente, middleware e integração Express. Arquivar migrations antigas somente após confirmar que não são usadas por outro projeto.

## Riscos e proteções

- **Perda de acesso:** importação incompleta ou reset não entregue pode impedir usuários de entrar. Mitigar com contagem reconciliada por UUID/e-mail, comunicação transacional, monitoramento de entrega e procedimento de suporte.
- **Associação incorreta de conta:** e-mail sozinho não deve substituir UUID sem validação. Usar `identity_uuid` para reconciliar contas legadas com as permissões internas.
- **Bloqueio de proprietário/admin:** manter `owner_access`, status, associação com proprietário Stays, allowlists, revisores e trilha de auditoria.
- **CSRF/cookies:** configurar HTTPS, cookies `Secure`, `HttpOnly`, `SameSite`, proteção CSRF, domínios stateful e proxy local. Não armazenar bearer/session token em `localStorage`.
- **Abuso de autenticação:** limitar login, cadastro, reset e reenvio; respostas de recuperação não devem confirmar existência de e-mail; invalidar token após uso e limitar tentativas.
- **Falha de e-mail:** não considerar reset solicitado como entregue sem registrar resultado. Monitorar falhas da fila e da Resend. Não acionar e-mail de compra antes de pedido/pagamento atingirem o estado correspondente.
- **Dependência ainda ativa:** remover chaves Supabase somente depois de o backend, frontend, testes, Express legado e rotas implantadas não dependerem delas.
- **Checkout existente:** não condicionar `/checkout/{codigoStays}` a login; não mudar fluxo Stays ou gateway nesta migração.

## Critérios para aprovar a implementação

- Login, registro, confirmação, logout, sessão atual e recuperação de senha funcionam via Laravel/PostgreSQL, e os tokens de recuperação são expirados, de uso único e não revelam existência de conta.
- Usuários migrados mantêm UUID e vínculo com perfil de hóspede, permissões/aprovações de proprietário e referências administrativas, ou têm mapeamento auditável aprovado.
- A redefinição chega pelo remetente verificado da Resend, e os e-mails transacionais de compra/reserva só são enviados nos estados previstos.
- Todas as rotas antes protegidas pelo middleware Supabase continuam protegidas e negam acesso a sessão ausente, expirada, não verificada ou sem autorização.
- A SPA local via Vite e a aplicação de mesma origem em produção passam verificações de cookie, CSRF, sessão e expiração.
- Fluxos de reserva existente por código curto, checkout de visitante, pagamentos, autorização de proprietário e administração mantêm seus contratos e regras atuais.
- Nenhum fluxo ativo usa cliente, URL, chave pública, service role, tabela remota ou token Supabase depois do corte; variáveis e dependências antigas só são removidas após essa prova.
- Testes de feature para autenticação, controle de acesso, migração PostgreSQL, rate limits, CSRF e fluxos de conta passam; a revisão do diff confirma ausência de credenciais e mudanças no gateway.

## Pendências antes de produção

1. Auditar o fluxo de login e callbacks local via Vite e a implantação mesma origem, incluindo cookies e CSRF.
2. Examinar cópia segura do PostgreSQL de produção, constraints e contas antes de definir backfill de `identity_uuid`; não associar identidades apenas por e-mail sem regra e auditoria.
3. Definir importação das contas e a política de redefinição obrigatória de senha, preservando `identity_uuid`, permissões e vínculos sem exportar hashes indevidamente.
4. Confirmar a Resend SMTP na aplicação local e a entrega das mensagens sem enviar e-mails de teste a usuários reais.
5. Identificar endpoints Express ativos e substituir ou preservar a integração Supabase conforme o uso antes de retirar chaves em produção.

## Revisão local

A implementação é local e parcial. Foram alterados migrations, controllers, requests, middleware, rotas, notificações, interface e testes. Não foram alterados usuários, sessões, Coolify, produção, gateway de pagamento ou serviços externos; não houve deploy ou envio real de e-mail.
