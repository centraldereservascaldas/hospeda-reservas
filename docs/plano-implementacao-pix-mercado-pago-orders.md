# Plano de implementação: cartão Cielo e Pix Mercado Pago QR Orders

**Atualizado:** 02/12/2026
**Estado:** implementação implantada em produção com Pix QR Orders desativado; validação real do fluxo de pagamento e baixa ainda pendente.
**Decisão associada:** [ADR 0004](adr/0004-pagamento-cielo-pix-mercado-pago.md).
**Pesquisa e teste real:** [QR Orders API](mercado-pago-qr-code-orders-api.md).

## Objetivo

Oferecer cartão pela Cielo e Pix pelo Mercado Pago no mesmo checkout, para reservas novas e existentes. O Pix usa QR dinâmico da QR Orders API, como no teste real de R$ 3. O servidor cria a cobrança, recebe notificações e concilia com a Stays. O checkout exibe QR, copia e cola e situação da cobrança.

## Estado verificado

- O checkout escolhe o gateway conforme o método e guarda a identidade do gateway/conta na tentativa. A order pode ter um provedor original distinto da tentativa Pix; os testes cobrem essa separação. O cartão continua roteado pela Cielo e o QR Pix, quando habilitado, pelo Mercado Pago QR Orders.
- Para reservas existentes, o checkout registra método, parcelamento, provedor financeiro e recebível no snapshot. Os testes simulados cobrem saldo, identidade, canal e lock. A baixa real com canal Mercado Pago Pix na Stays ainda não foi executada; um recebível existente associado a outro canal não deve ser presumido alterável.
- O adapter QR, webhook, consulta do horário, roteamento por método e interface estão implantados. A migration foi aplicada em produção. O teste `test_cielo_card_order_routes_pix_to_qr_orders_and_confirms_new_reservation_in_simulated_stays` percorre checkout, pré-reserva, QR Orders, webhook assinado, reconciliação real do serviço, consulta de `date_approved`, lançamento no canal Mercado Pago Pix e confirmação da reserva usando HTTP simulado. O teste `test_qr_webhook_job_reaches_existing_reservation_settlement_once` percorre a baixa de recebível existente e confirma que reentregar o job não repete o PATCH. Isso prova apenas os cenários simulados. O smoke HTTP de produção enviou payload vazio e recebeu `400 invalid_notification`; não validou assinatura real, entrega do Mercado Pago ou gravação na Stays.
- O teste real de R$ 3 gerou order QR dinâmica e a consulta mostrou pagamento acreditado. Uma consulta posterior ao pagamento numérico `reference_id` retornou `date_approved`, compatível com valor, moeda, conta e referência. A disponibilidade dessa consulta para todas as QR Orders ainda deve ser homologada.
- O canal Stays `Mercado Pago Pix`, ID `6b108858d48a3a8029777fb6`, foi consultado anteriormente e estava ativo. A configuração desse ID no Coolify e a compatibilidade de baixa real ainda precisam ser verificadas antes de habilitar o Pix.
- Investigação do contrato Stays: `PATCH /booking/reservations/{reserveId}/payments/{paymentId}` não lista `_idpaymentProvider` entre os campos editáveis; `PATCH /finance/accounting-transactions/{id}` documenta `bankAccountId`, `paid` e `payment.paymentDate`. Os serviços de conciliação e auditoria comparam as visões Stays, mas só foram validados com respostas simuladas para o gateway Mercado Pago QR Orders. O contrato não garante que mudar a transação contábil altere o canal e o estado do pagamento da reserva. A baixa real deve ser validada antes da ativação comercial.
- A API QR é documentada como solução de pagamentos presenciais. O teste não confirmou a tarifa nem a elegibilidade para venda de hospedagem online. Confirmar condições com o Mercado Pago antes de habilitar.

## Fluxo previsto

```text
Reserva nova: preço e disponibilidade → pré-reserva Stays ┐
Reserva existente: identificar reserva e conferir saldo ──┤
                                                         ▼
                         Escolha do cliente → tentativa persistida
                           ├─ cartão → Cielo → conciliação Cielo
                           └─ Pix → QR Orders → webhook → GET order
                                                    ↓
                         consulta horário via GET payment/reference_id
                                                    ↓
                              valida cobrança e baixa na Stays
```

O webhook acorda o backend; a consulta autoritativa confirma o estado. O horário de chegada do webhook e `last_updated_date` da order não representam necessariamente o horário do pagamento. O endpoint `/v1/payments/{reference_id}` foi autorizado apenas para consulta do horário, nunca para criar o Pix.

## Etapas

### 1. Identidade de cada tentativa e roteamento

1. Manter o pedido ligado à reserva e ao valor congelado. Na tentativa, registrar método, gateway, identidade da conta, idempotência, valor e IDs próprios do gateway. Preservar a leitura de pedidos e tentativas anteriores.
2. Definir política de roteamento no backend: `card` para a Cielo configurada; `pix` para QR Orders somente com a flag específica ligada e requisitos completos. Expor disponibilidade por método sem retornar segredos. Pedidos já criados e webhooks anteriores continuam vinculados à identidade gravada na tentativa.
3. Ajustar criação, retomada, replay e reconciliação para verificar o gateway e a conta da tentativa, sem confiar em parâmetros do navegador. A seleção só pode mudar após tentativa anterior ser comprovadamente encerrada; locks e checagem de pagamento ativo impedem cobranças concorrentes.
4. Revisar serviços Cielo, QR, operações administrativas e recuperação para evitar comparar a conta do Pix com a conta Cielo do pedido ou encaminhar um ID ao gateway errado.

### 2. Reservas novas e existentes

1. Novas: revalidar preço e disponibilidade, criar e conferir pré-reserva, então permitir iniciar a tentativa escolhida. Mostrar mensagem clara em conflito; se a escrita na Stays for ambígua, não repetir automaticamente nem cobrar.
2. Existentes: preservar identidade, saldo, contrato, plano, lock por reserva e ciclo. Determinar método e canal antes de congelar o snapshot, e garantir que o valor ainda corresponda ao saldo.
3. Investigar e testar separadamente recebível pendente associado a outro canal e criação de recebível após captura. A mudança do canal financeiro só pode ocorrer por operação da API Stays documentada, validada e reconciliada; caso contrário impedir cobrança e encaminhar para conferência. Não alterar retroativamente lançamentos.
4. Revisar interface e retomada para oferecer cartão e Pix ao mesmo tempo, preservar parcelamento Cielo, exibir QR e copia e cola, expiração, espera e erros acessíveis, sem criar cobranças em duplicidade.

### 3. Webhook e horário

1. Publicar rota POST `/webhook/mercado-pago-crcn` em HTTPS e configurar evento Order na aplicação correta somente durante implantação autorizada. Verificar assinatura conforme especificação, aplicação, conta, tipo e ID da order. Persistir evento idempotente e responder 200 ou 201 rapidamente; processar em fila.
2. Consultar `GET /v1/orders/{id}` e conferir order/transação, estados `processed`/`accredited`, valores pagos, BRL, método Pix, recebedor, POS e referência externa. Validar campos efetivamente retornados; não substituir um campo ausente por um valor esperado para fazer a verificação passar.
3. Para horário, consultar `GET /v1/payments/{reference_id}` com credenciais da mesma conta. Confirmar ID, conta, referência, método, moeda, valor, status aprovado/acreditado e `date_approved` válido. Falha, ausência, inconsistência ou horário fora dos prazos exige reconciliação e impede baixa automática. Não atribuir ao pagamento a data do webhook, última atualização ou hora atual.
4. Garantir processamento idempotente, retentativas limitadas e recuperação de falhas após persistência ou despacho. Cobrir notificações repetidas, fora de ordem, não entregues, falha de fila, pagamento tardio, cancelamento, expiração e reembolso. Reconsultas periódicas são contingência, não o caminho principal.

### 4. Registro e conciliação na Stays

- Confirmar valor, moeda, identidade, estado da reserva, prazo e unicidade da tentativa aprovada antes de qualquer escrita.
- Registrar na descrição, mantendo a descrição anterior e o marcador de deduplicação:
  - `CRCN_DIRECT_ORDER:<id-do-pedido>:CIELO:<id-do-pagamento-Cielo>`;
  - `CRCN_DIRECT_ORDER:<id-do-pedido>:MERCADO_PAGO:<id-da-transação-Mercado-Pago>`.
- Para QR, guardar separadamente ID `ORD...`, ID `PAY...` e `reference_id` quando disponível; identificar explicitamente qual deles é salvo na Stays. A referência acima usa `PAY...`. A order continua disponível no backend para consulta.
- Consultar o lançamento antes e depois da escrita, comparar valor, provedor, status e referência, armazenar o ID da Stays e não repetir escrita ambígua. Preservar reconhecimento de marcadores antigos. A confirmação da reserva só ocorre após verificação bem-sucedida da baixa.

### 5. Testes e homologação

- Testes automatizados de método/gateway, contas distintas, pedidos antigos, replay e concorrência, para reserva nova e existente; validar que cartão nunca chama Mercado Pago e Pix nunca inicia cobrança Cielo.
- Testes de webhook HTTP e assinatura, duplicidade, evento sem tentativa, retentativa, exceções e ordem dos estados; usar respostas simuladas, sem credenciais reais.
- Teste integrado com banco e HTTP simulados: checkout de reserva nova → QR → webhook assinado → job → GET order → GET horário → validações → POST Stays → confirmação; e webhook de reserva existente → mesmo reconciliador → PATCH/readback Stays. Ambos percorrem o reconciliador real e comprovam uma única escrita após reentrega do job. Os testes de componentes cobrem falha/divergência e resultado ambíguo; ampliar alguns desses casos até o percurso completo. Isso não substitui a validação real Stays.
- Validar QR/copia e cola e retomada no navegador para novas e existentes, incluindo acessibilidade e erros. Executar os testes pertinentes, build, lint, Pint e revisão do diff. Investigar a falha de teste de ciclo observada anteriormente antes de publicar.
- Em ambiente autorizado, validar evento real e assinatura, horário, recebível Stays, tarifa, expiração e recuperação. Planejar migration compatível, backup e rollback; confirmar recurso e versão antes de deploy. Nunca criar cobrança real durante testes automatizados.

## Sequência até push, deploy e validação em produção

1. **Preparação:** revisar a branch e o diff completo, separar as alterações desta integração das alterações preexistentes, conferir ADR, dependências e migrations. Preservar arquivos não relacionados e segredos locais.
2. **Implementação:** código implementado na branch `codex/mercado-pago-qr-orders-20261202`, reutilizando checkout, pré-reserva, locks, conciliação Cielo, filas e confirmação Stays. Mantida a flag de Pix desativada por padrão. Não foram criadas nem alteradas reservas reais na Stays durante desenvolvimento; jornadas foram exercitadas com serviços simulados. A seleção por método, tentativas por gateway e canais Stays estão cobertos por testes locais.
3. **Verificação local:** a suíte completa passou com 926 testes (921 aprovados, 5 ignorados), cobrindo a jornada integrada de checkout/pré-reserva, Pix QR em reservas novas e existentes, Cielo, webhook, reconciliação, ciclos, replay e roteamento. Build frontend, testes UI relacionados, lint, Pint e `git diff --check` passaram. Build reportou alertas de fonte não resolvida em build-time e chunks grandes, sem falha de compilação; lint reportou um aviso em `PropertyDetailModal.tsx`. Testes locais não equivalem à homologação real.
4. **Revisão para publicação:** branch criada a partir de `origin/main` em `ed7f49c`; PR [#147](https://github.com/centraldereservascaldas/hospeda-reservas/pull/147) mesclada em 02/12/2026. Os checks do head `6cd6715` passaram (frontend, backend, smoke e migrations PostgreSQL 16/17). A varredura do diff não encontrou padrões de credenciais. `PRODUCTION_DEPLOY_ENABLED=true` foi confirmado nas variáveis do repositório.
5. **Banco e rollback:** revalidados em 02/12/2026: Coolify identifica a aplicação `hospeda-reservas-production` (`7pgw9mcr2vjt5red5pswmvi6`) no projeto/ambiente de produção e o PostgreSQL dedicado `crcn-hospeda-reservas-postgres` (`9bn7a32xssdvsi56wa3om1vv`), ambos saudáveis. O serviço executa a imagem tag `3f99346be990585dd7dd47a05669a3856d444765`, igual ao `origin/main` verificado; há imagens de releases anteriores no host. O backup diário está habilitado, local (`save_s3=false`), com 14 execuções recentes `success`; o arquivo de 02/12 tem 591424 bytes e passou em `pg_restore --list` via container PostgreSQL 16, sem copiar, exibir ou restaurar os dados. Isso confirma que o arquivo é legível como dump customizado, mas não substitui ensaio de restauração. A migration adiciona colunas nullable e índice/unique para IDs de order, tornando o rollback de aplicação compatível com o schema expandido; não reverter schema automaticamente.
6. **Commit, push e CI:** concluído. PR #147 integrou o merge commit `689e2162a5abaaf60d52e0a5537aad9706976bfc`. O workflow [Release image, execução 46988691551](https://github.com/centraldereservascaldas/hospeda-reservas/actions/runs/46988691551) passou nos gates, publicou a imagem imutável e concluiu o deploy.
7. **Deploy:** concluído em 02/12/2026. A aplicação correta (`hospeda-reservas-production`) está saudável com tag SHA `689e2162a5abaaf60d52e0a5537aad9706976bfc` e digest `sha256:2ccf449ee7389f280f7206c30e73cc31471ce58e0cc7356d44e5715090bf7a9c`. `/`, `/api/health` e `/api/ready` responderam HTTP 200; migration `2026_12_02_201208_add_gateway_order_id_to_direct_booking_payment_tables` consta como `Ran`; os processos Apache, migrations, queue, scheduler e discovery estavam `RUNNING`. A chamada POST vazia ao webhook foi rejeitada antes de persistência com `400 invalid_notification`, confirmando que a rota está publicada. `services.mercadopago_site_pix.enabled=false` e `direct-booking.payment_provider=cielo` foram confirmados dentro do container. Nenhuma cobrança nem baixa Stays foi executada no deploy.
8. **Webhook e configuração:** rota POST HTTPS publicada em `/webhook/mercado-pago-crcn`. A chamada inválida de smoke não verifica assinatura válida nem prova entrega real do Mercado Pago. Ainda não se confirmou, neste ciclo, a notificação Order assinada em produção nem a reconciliação real. Manter a flag Pix desativada até validar conta, POS, segredo, canal Stays, condições comerciais e fluxo real.
9. **Validação em produção:** pendente e será conduzida com o usuário. Antes de ativar ou efetuar a cobrança, combinar o caso/valor controlado, confirmar elegibilidade comercial e tarifa, e identificar a reserva sem alterar registros de hóspedes por engano. Validar cartão Cielo e Pix QR Orders, notificação assinada, horário, IDs `ORD...`/`PAY...`, canal correto, lançamento único e baixa na Stays; observar falhas e retentativas. Não habilitar o Pix nem iniciar cobrança real sem coordenação do usuário.
10. **Encerramento:** pendente da validação real descrita acima. Registrar evidências sem dados pessoais ou segredos, comparar SHA/digest e manter plano de desativação do Pix. Considerar concluído somente depois de validar os dois fluxos e sua baixa na Stays.

## Critérios de aceite

- Ambos os métodos são oferecidos no mesmo checkout, com gateway e conta próprios da tentativa e sem regressão dos pedidos legados.
- Uma cobrança Pix segue o fluxo do teste real de QR Orders e não utiliza Payments API para criação.
- Webhook válido dispara conciliação e baixa uma única vez; falhas, atrasos e divergências não geram baixa indevida nem cobrança duplicada.
- O pagamento aparece na Stays com canal e referência corretos; reserva nova e existente são verificadas separadamente.
- Cliente vê QR, copia e cola e estado de pagamento; reserva só é apresentada como confirmada depois da confirmação da Stays.
- A integração permanece desativada até homologação técnica, confirmação das condições comerciais e implantação autorizada.
