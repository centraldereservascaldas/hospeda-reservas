# Migração de autenticação para PostgreSQL e Resend

**Estado em 01/12/2026:** implementação de autenticação do PR #132 integrada à `main` e imagem publicada. O deploy para produção foi ignorado pelo gate de corte PostgreSQL; produção ainda não foi migrada para esse fluxo. Importação e reconciliação de identidades, configuração/validação operacional do Resend e remoção dos consumidores Supabase legados permanecem pendentes.

## Objetivo

Remover a dependência do Supabase Auth e concentrar no Laravel/PostgreSQL as contas, sessões, verificação de e-mail e redefinição de senha. Usar o Resend exclusivamente para e-mails transacionais, como confirmação de conta, boas-vindas após confirmação, redefinição de senha e notificações de compra/reserva.

O PR #132 não muda o checkout de reservas existentes descrito no [ADR 0002](adr/0002-checkout-de-reserva-existente-sem-login.md): o acesso pelo código curto da Stays continua sem login nem envio de e-mail. Também não altera gateway de pagamento, fluxo Cielo, regras de comissão ou integração de catálogo/calendário da Stays. O workflow publicou a imagem da mudança, mas não executou deploy de produção.

## Diagnóstico observado no código

- O cliente legado permanece em `src/services/supabase.ts`, mas a sessão da interface e o modal de conta já usam os endpoints de autenticação Laravel. `RecoveryLinkConfirmationPage.tsx` preserva token e e-mail da recuperação em `sessionStorage` até o envio da nova senha.
- Os consumidores principais da sessão na interface usam agora a sessão Laravel por cookie. O código cliente e servidor Supabase permanece para os fluxos Express legados que ainda precisam ser identificados.
- As rotas autenticadas Laravel agora usam sessão first-party, CSRF e o middleware `account.verified`. O middleware Supabase e o cliente servidor continuam no repositório para consumidores legados ainda em auditoria.
- O perfil e permissões operacionais já ficam no PostgreSQL/Laravel: `guest_profiles`, `owner_access`, `users` e `password_reset_tokens` têm migrations Laravel. `owner_access.user_id`, `guest_profiles.id`, `reviewed_by` e outros vínculos existentes usam UUIDs.
- A tabela `users` mantém seu ID numérico. A migration acrescenta `identity_uuid` nullable e único para associar autenticações Laravel aos vínculos UUID existentes sem alterar a chave primária. O backfill/importação continua pendente, e o código recusa autenticar contas sem um UUID válido. A validação sintática não comprova que o UUID foi reconciliado com os registros legados.
- A sincronização de hóspede verifica se um `stays_client_id` já pertence a outro UUID interno. Em caso de colisão, retorna conflito e não altera o cliente na Stays; a reconciliação precisa ocorrer antes de repetir a operação.
- `server.ts` ainda contém integração Supabase Admin e consultas às tabelas antigas de perfis e acesso. A remoção do Supabase do repositório depende de verificar quais endpoints Express ainda são usados.
- Laravel usa configuração SMTP por variáveis de ambiente. A configuração local não confirma entrega nem altera produção. As notificações de conta estão preparadas para fila criptografada e despacho após commit; os testes não enviam e-mail externo.

## Arquitetura implementada no código integrado à `main`

1. Laravel passa a ser a autoridade de identidade: usuário, senha com hash Laravel, estado de e-mail verificado, sessão, tokens de recuperação e autorização.
2. PostgreSQL armazena contas e sessões. A SPA usa autenticação first-party por cookie de sessão e CSRF do Laravel. O fluxo não adicionou Sanctum: o guard de sessão nativo é suficiente para a SPA da mesma aplicação.
3. O frontend deixa de guardar ou enviar access tokens Supabase. As chamadas autenticadas passam a incluir cookies de sessão e proteção CSRF, preservando os contratos JSON existentes em `/api/*` sempre que possível.
4. Resend envia somente comunicações transacionais pelo mailer SMTP do Laravel. Login e redefinição nunca dependem de mensagens de marketing ou listas de audiência.
5. A autorização de proprietário e administrador continua sendo decidida pelo backend. As allowlists administrativas permanecem server-side; não confiar em papel, UUID, e-mail verificado ou status enviados pelo navegador.

### Estratégia de identidade

A implementação preserva a chave numérica atual de `users` e usa `identity_uuid` para mapear o UUID de identidade legado. O processo de importação ainda precisa preencher essa coluna com o UUID legado original e reconciliar os vínculos de `owner_access.user_id`, `guest_profiles.id`, `reviewed_by` e outros registros UUID.

Antes de executar backfill ou importação, conferir em cópia segura do banco de produção os registros, FKs e índices e exercitar migrations em PostgreSQL. Não converter vínculos por e-mail sem regra de identidade e trilha de auditoria.

Não planejar importação de senha por padrão. As senhas existentes permanecem no provedor atual e não devem ser copiadas por extração informal. O caminho inicial recomendado é criar os usuários preservando `identity_uuid`, e-mail, nome e estado de verificação, exigir redefinição de senha com link de uso único e validade limitada, e revogar todas as sessões antigas no corte. O método de exportação dos metadados de conta precisa ser definido e validado sem transportar segredos para o navegador ou logs. Nunca gerar UUID novo para substituir um vínculo legado durante a importação.

### O que a migration de schema faz

A migration `2026_11_30_185404_add_identity_uuid_to_users_table` apenas adiciona uma coluna UUID anulável com índice único a `users`. Ela não importa contas do Supabase, não associa registros existentes e não migra senhas. O campo permanece anulável para permitir uma implantação em etapas; por isso o código de autenticação recusa contas sem UUID sintaticamente válido, em vez de emitir uma sessão com identidade vazia. Isso não substitui a validação de correspondência entre usuários, perfis, permissões e identidades legadas, que segue pendente.

Antes de executar `php artisan migrate` em qualquer ambiente compartilhado, conferir a conexão efetiva, a tabela `users` e todas as migrations pendentes com `php artisan migrate:status`. O comando `migrate` aplica todas as migrations pendentes, não somente a coluna de identidade. Fazer backup recuperável e ensaiar o conjunto pendente em cópia PostgreSQL compatível. O `down()` desta migration remove a coluna e qualquer UUID importado; não usar rollback como recuperação após o backfill.

### Entrega transacional por Resend

O mailer local permanece em `log`. Em produção, usar `MAIL_MAILER=smtp`, `MAIL_SCHEME=smtps`, `MAIL_HOST=smtp.resend.com`, `MAIL_PORT=465`, `MAIL_USERNAME=resend` e a API key em `MAIL_PASSWORD`. Essa é a configuração [SMTP publicada pela Resend](https://resend.com/docs/send-with-smtp). Criar uma chave com permissão de envio restrita ao domínio remetente quando disponível, e injetá-la pelo secret store do Coolify, nunca gravá-la em arquivos versionados ou logs. `MAIL_FROM_ADDRESS` precisa estar no domínio verificado. O `.env.example` não contém credenciais reais; o protocolo SMTP, remetente, DNS de autenticação e envio controlado ainda precisam ser validados no ambiente.

As notificações de conta usam a fila `database` e o worker padrão já presente na imagem. Produção precisa de `QUEUE_CONNECTION=database`, migrations de `jobs`/`failed_jobs`, worker ativo e monitoramento/reprocessamento de falhas. Há limite SMTP de 20 segundos, timeout da notificação de 50 segundos, retentativas espaçadas e falha terminal registrada em `failed_jobs`. As notificações aguardam o commit e seus payloads ficam criptografados com `APP_KEY`; todas as réplicas precisam compartilhar a mesma chave estável. O driver de sessão `database` requer `sessions`; configure também `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true` atrás de HTTPS e mantenha o cookie host-only (`SESSION_DOMAIN` vazio) quando SPA e API usam o mesmo host.

## Estado da implementação no código

- Implementados endpoints Laravel para registro, login, sessão atual, logout, reenvio de confirmação, verificação assinada, solicitação e redefinição de senha.
- Implementadas sessões via cookie, proteção CSRF, limitação de tentativas e notificações transacionais Laravel. As notificações de autenticação são enfileiradas após commit e criptografadas no payload da fila; falhas ao solicitar reset mantêm resposta genérica para não expor a existência da conta.
- Ao redefinir senha, sessões Laravel persistidas no driver database são revogadas. A proteção exige `SESSION_DRIVER=database` e tabela de sessões disponível.
- Migrados os consumidores principais de sessão da interface e removidos bearer tokens dos serviços e telas administrativas revisados.
- Rotas protegidas usam sessão autenticada e e-mail verificado; fluxos de checkout público e retomada por token continuam separados.
- Criada coluna nullable `identity_uuid` única para compatibilidade com vínculos UUID preexistentes. Ainda não existe processo de importação/backfill; contas sem UUID válido são recusadas com `identity_migration_required` e não recebem sessão. A correspondência do UUID com os vínculos legados segue sem validação automatizada.
- A sincronização Stays falha com conflito explícito quando o cliente encontrado já está associado a outro UUID em `guest_profiles`, sem alterar o registro na Stays.
- O cliente Supabase, suas variáveis e partes da integração Express continuam presentes. O corte de produção não ocorreu; a imagem publicada do PR #132 não foi implantada porque o gate de corte PostgreSQL estava desligado.

## Sequência de trabalho

### Etapa 1: inventário e desenho detalhado (concluída parcialmente)

- Mapear todos os consumidores de sessão no React, Laravel e Express, inclusive fluxos de proprietário, reservas, checkout retomado e operações administrativas.
- Inventariar endpoints protegidos, middleware, autorização por e-mail, IDs UUID, tabelas, FKs e dependências do perfil Supabase.
- Conferir no PostgreSQL de teste migrations e constraints que afetam `users`, `sessions`, `guest_profiles`, `owner_access` e `reviewed_by`.
- Definir o formato final de sessão, CSRF, domínios stateful local/produção, limites de login/reset, duração e revogação de sessão, política de verificação de e-mail e mensagens transacionais.
- Confirmar que o SMTP do Resend, o worker, as retentativas e a fila de falhas estarão efetivos no ambiente de validação antes de testar envio controlado.

### Etapa 2: backend Laravel compatível (integrado à `main`; validação operacional ainda necessária)

- Implementados endpoints Laravel para registro, login, sessão atual, logout, verificação de e-mail, reenvio de verificação, solicitação de redefinição e gravação da nova senha.
- Aplicar validação, respostas que não revelem se um e-mail está cadastrado, throttling por IP/identidade e tokens seguros, de uso único e expirados.
- Proteger contas usando verificação de e-mail e regeneração de sessão após login. Invalidar sessões conforme política em logout, redefinição de senha e alterações sensíveis.
- Adaptar o middleware atual para a sessão interna, mantendo os dados disponíveis em `VerifiedGuest` e sem mudar a autorização dos controladores.
- Resolver a leitura de e-mails de `owner_access` com a tabela interna de usuários, substituindo a chamada `getAdminUser` ao Supabase Admin.
- Preservar endpoints e formatos de resposta usados pelo checkout, conta, proprietário e reservas enquanto o frontend é migrado.

### Etapa 3: interface e e-mails (integrada parcialmente; auditar todos os consumidores)

- Migrar o modal de conta, estado global de sessão, callback de verificação/recuperação e ações de conta para os endpoints Laravel.
- Remover bearer tokens Supabase de `crcnBackendApi` e das props de checkout; usar credenciais por cookie e CSRF nos endpoints autenticados.
- Manter login, cadastro, sair, confirmação de e-mail, recuperação de senha, dados de conta, reservas, checkout autenticado, área de proprietário e administração.
- Enviar boas-vindas somente após confirmação da conta. Redefinição deve usar resposta genérica e link temporário. E-mails de compra/reserva continuam transacionais e ligados aos estados já validados do pedido e do pagamento.
- Manter o checkout pelo código curto de reserva Stays sem exigir conta e sem adicionar envio de e-mail, conforme ADR 0002.

### Etapa 4: importação e corte (pendente; não executar sem plano e autorização de publicação)

- Fazer backup recuperável e obter inventário de produção antes de migrar dados. Conferir destino, schema e todas as migrations pendentes. Não operar o banco de produção nesta etapa local.
- Importar UUID, e-mail normalizado, nome e estado de verificação para PostgreSQL. Associar perfis e permissões existentes sem alterar aprovação de proprietário ou identificadores Stays.
- Gerar fluxo seguro de redefinição para usuários importados; invalidar sessões Supabase após o corte. Nunca enviar listas de usuários, tokens ou hashes para arquivos versionados.
- O workflow de `main` exige `PRODUCTION_AUTH_POSTGRESQL_CUTOVER_ENABLED=true` além do gate geral de produção. Manter esse gate ausente/desligado até importar e reconciliar identidades, validar a entrega de e-mail, confirmar backup recuperável e aprovar rollback. Submeter a mudança à revisão e aos gates normais; só então habilitar o corte.
- Após confirmar que nenhum cliente ou endpoint ativo depende do Supabase, remover variáveis `VITE_SUPABASE_*`, segredos de servidor, dependência JS, cliente, middleware e integração Express. Arquivar migrations antigas somente após confirmar que não são usadas por outro projeto.

## Riscos e proteções

- **Perda de acesso:** importação incompleta ou reset não entregue pode impedir usuários de entrar. Mitigar com contagem reconciliada por UUID/e-mail, comunicação transacional, monitoramento de entrega e procedimento de suporte.
- **Associação incorreta de conta:** e-mail sozinho não deve substituir UUID sem validação. Usar `identity_uuid` para reconciliar contas legadas com as permissões internas.
- **Identidade sem backfill:** a migration deixa a coluna anulável; autenticação, sessão e rotas protegidas agora recusam contas sem UUID válido. Não remover essa proteção até reconciliar contas e perfis existentes.
- **Colisão de perfil Stays:** se o cliente localizado já estiver associado a outro UUID, a sincronização retorna conflito sem executar alteração no PMS. Resolver o vínculo no PostgreSQL antes de tentar novamente.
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
5. Configurar sessão compartilhada/durável, `SESSION_ENCRYPT=true`, cookies `Secure` sobre HTTPS, chave `APP_KEY` estável e fila database com worker/monitoramento. O `.env.example` usa sessões database e mailer `log`; produção precisa de SMTP Resend e remetente verificado validados antes de liberar cadastro/recuperação.
6. Identificar endpoints Express ativos e substituir ou preservar a integração Supabase conforme o uso antes de retirar chaves em produção.

## Registro da revisão de 01/12/2026

O PR #132 foi integrado à `main`. Seu workflow publicou a imagem, mas pulou o deploy porque `PRODUCTION_AUTH_POSTGRESQL_CUTOVER_ENABLED` não estava habilitado. Portanto, produção não foi migrada por esse PR e continua no mecanismo presente na versão efetivamente implantada. O código integrado ainda não importa usuários Supabase nem faz backfill de `identity_uuid`; não há comprovação de entrega SMTP pelo Resend em produção. Antes de um corte, completar as pendências, testar em ambiente compatível e seguir o checklist operacional do Coolify. Esta revisão documental não altera banco, Coolify, produção, gateway de pagamento ou serviços externos.
