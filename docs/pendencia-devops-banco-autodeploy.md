# Pendência: automação segura de DevOps do banco

**Status:** pendente. Até a automação ser implementada e validada, as operações de banco em produção continuam manuais e seguem o [checklist operacional do Coolify](checklist-implementacao-coolify-hospeda-reservas.md).

## Estado observado

- O workflow `release-image.yml` valida migrations em PostgreSQL 16 e 17 descartáveis no CI e aplica o conjunto completo em um banco PostgreSQL limpo. Isso não executa nem valida migrations no banco de produção.
- O container inicia `docker/run-migrations.sh`, que tenta `php artisan migrate --force` até conseguir e só então libera os processos da aplicação. Portanto, cada nova versão pode tentar alterar o schema durante a inicialização; não há, hoje, um job de migration separado com preflight, backup e aprovação operacional.
- A automação de deploy e o estado atual do banco/Coolify precisam ser conferidos na ref e no ambiente usados em cada publicação. O histórico do checklist não comprova o estado atual.
- O corte para autenticação PostgreSQL continua protegido por gate próprio. O deploy genérico não altera nem habilita esse gate. Esta pendência não autoriza migrar identidades.

## Procedimento manual enquanto a pendência existir

Antes de publicar uma versão que possa alterar o banco:

1. Confirmar projeto, ambiente, aplicação, conexão PostgreSQL e SHA/digest exatos da versão candidata.
2. Conferir migrations incluídas e compatibilidade com a versão atual e a anterior da aplicação. Preferir mudanças aditivas e compatíveis entre versões.
3. Registrar o estado atual das migrations e confirmar backup recente, íntegro e restaurável. Não considerar o backup validado apenas porque foi iniciado.
4. Executar a migration de forma controlada no banco de destino correto e confirmar o resultado antes de direcionar tráfego à versão que depende do novo schema.
5. Verificar `/api/health`, `/api/ready`, aplicação, API, logs recentes e conexão ao banco.
6. Em falha, parar novas tentativas, preservar banco e volume, e avaliar rollback da aplicação por digest. Não restaurar backup automaticamente: isso pode apagar transações posteriores.

Se a versão não contém migrations nem depende de mudança de schema, registrar essa verificação e seguir o fluxo de publicação aplicável, sem inventar uma operação de banco.

## Escopo proposto para a automação

- Separar migrations do startup do servidor e executá-las em um único job controlado, serializado e associado ao SHA/digest da release.
- Fazer preflight do ambiente e do banco de destino, detectar migrations pendentes e bloquear execução quando alvo, estado, backup ou compatibilidade não puderem ser comprovados.
- Exigir backup identificável e evidência de validação de restore em ambiente isolado antes de migrations de produção que alterem dados ou schema.
- Manter deploy condicionado à conclusão da migration e a verificações de prontidão. Usar mudanças de schema compatíveis com a versão ativa e a candidata.
- Definir timeout, lock contra concorrência, logs sem segredos, trilha de auditoria e resultado explícito para cada etapa.
- Preparar rollback da aplicação por imagem imutável e documentar quando um forward-fix é necessário. Restore de banco deve permanecer uma ação separada, manual e com confirmação do alvo e do impacto nos dados posteriores ao backup.
- Validar o fluxo primeiro em staging com backup e restore isolados, falhas simuladas, migration sem mudanças, migration incompatível, deploy interrompido e verificação pós-deploy.
- Tratar o gate de migração da autenticação como decisão independente, com reconciliação de identidades e plano próprio.

## Critérios para encerrar a pendência

- [ ] Estratégia aprovada para remover migrations do startup sem deixar versões concorrentes executarem a mesma migration.
- [ ] Job de migration separado, serializado, protegido por ambiente e ligado ao artefato imutável da release.
- [ ] Backup e restore testados em ambiente isolado, com evidência e retenção definidas.
- [ ] Compatibilidade entre schema, versão atual e candidata validada antes de produção.
- [ ] Falhas de preflight bloqueiam deploy; migrations destrutivas não são executadas automaticamente.
- [ ] Readiness e smoke pós-deploy confirmam aplicação e banco.
- [ ] Rollback de aplicação testado sem restaurar nem apagar dados do banco.
- [ ] Operação manual documentada para indisponibilidade do CI, falha de migration e recuperação.
- [ ] Fluxo validado em staging antes de habilitar em produção.

## Limites

Esta pendência não altera o estado de produção, não habilita gates, não concede acesso adicional e não autoriza migrations, restore, mudança de volume ou corte de autenticação. O checklist operacional continua sendo a referência para cada publicação manual.
