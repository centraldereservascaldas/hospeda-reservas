# Mercado Pago QR Code com Orders API

**Atualizado:** 30/11/2026

**Escopo:** anotações da exploração da API de QR Code do Mercado Pago na conta da CRCN. Registra configuração, endpoints, teste real e comportamento observado. Não armazena credenciais nem o código Pix da cobrança.

## Resumo

O Mercado Pago oferece uma API de QR Code separada do fluxo Checkout Transparente/Payments API. Para QR dinâmico, o fluxo observado usa uma loja, um caixa (POS) e uma order QR. A resposta da order contém um Pix copia e cola em `type_response.qr_data`; a imagem do QR deve ser gerada no cliente a partir desse conteúdo.

A documentação do Mercado Pago enquadra esta integração como pagamentos presenciais em um ponto de venda. Ela não confirma que seja um produto online sem tarifa ou que elimine a taxa de processamento. Confirmar elegibilidade, tarifa e condições comerciais com o Mercado Pago antes de usar no checkout do site.

## Recursos cadastrados na conta CRCN

Conta recebedora: CRCN LTDA / CENTRAL DE RESERVAS CALDAS NOVAS, `user_id` `3475970520`.

| Recurso | Identificador | Observação |
| --- | --- | --- |
| Loja | `90702390` | Nome `Central de Reservas Caldas Novas CRCN LTDA`; `external_id` `SiteExternoCRCN`. |
| POS | `141677050` | Nome `SiteExternoCRCN POS 01`; `external_id` `SiteExternoCRCNPOS01`; associado à loja acima; estado retornado `active`. |

O POS foi criado no modo `pdv`. Para a integração de orders, `config.qr.external_pos_id` recebe o `external_id` do POS (`SiteExternoCRCNPOS01`), não o ID numérico atribuído pelo Mercado Pago.

Os IDs e metadados da loja/POS também foram anotados no `.env` local como referência. As chaves `MERCADO_PAGO_QR_*` ainda não estão mapeadas em `config/services.php`, portanto o código da aplicação não as consome automaticamente.

## Endpoints usados

Todas as requisições usam HTTPS e `Authorization: Bearer <ACCESS_TOKEN>`. O Access Token permanece somente no servidor e não deve ser incluído em comandos compartilhados, logs, documentação ou frontend.

| Operação | Método e endpoint | Uso |
| --- | --- | --- |
| Consultar perfil da conta | `GET /users/me` | Conferir a conta vinculada ao token e obter o `user_id`. |
| Listar lojas | `GET /users/{user_id}/stores/search` | Conferir lojas da conta. |
| Criar loja | `POST /users/{user_id}/stores` | Cadastrar nome, `external_id` único e endereço/localização reais. |
| Criar POS | `POST /v2/pos` | Associar caixa a `store_id`, informar `external_id` e modo QR. Exige `X-Idempotency-Key`. |
| Criar cobrança QR | `POST /v1/orders` | Criar order `type: "qr"` e transação de pagamento. Exige `X-Idempotency-Key`. |
| Consultar cobrança | `GET /v1/orders/{order_id}` | Ler estado autoritativo da order e da transação; também recupera `type_response.qr_data`. |

Referências oficiais: [criar loja e POS](https://www.mercadopago.com.br/developers/pt/docs/qr-code/create-store-and-pos), [processar pagamentos com QR](https://www.mercadopago.com.br/developers/pt/docs/qr-code/payment-processing), [referência da API de QR Code](https://www.mercadopago.com.br/developers/pt/reference/in-person-payments/qr-code/overview).

## Formatos observados

### Criar POS

O formato usado para este POS foi:

```json
{
  "name": "SiteExternoCRCN POS 01",
  "store_id": "90702390",
  "external_id": "SiteExternoCRCNPOS01",
  "config": {
    "qr": {
      "operating_mode": "pdv"
    }
  }
}
```

O header `X-Idempotency-Key` é obrigatório. Um valor de `external_id` com underscore foi rejeitado pela API no campo do POS; o identificador alfanumérico `SiteExternoCRCNPOS01` foi aceito. O identificador externo da loja e o do POS têm formatos e limites próprios; validar cada um na documentação.

### Criar order dinâmica

O formato simplificado usado para a cobrança de teste foi:

```json
{
  "type": "qr",
  "total_amount": "3.00",
  "description": "Teste Pix QR CRCN",
  "external_reference": "<REFERENCIA_UNICA_SEM_DADOS_PESSOAIS>",
  "expiration_time": "PT30M",
  "config": {
    "qr": {
      "external_pos_id": "SiteExternoCRCNPOS01",
      "mode": "dynamic"
    }
  },
  "transactions": {
    "payments": [
      { "amount": "3.00" }
    ]
  }
}
```

Enviar `X-Idempotency-Key` exclusivo por criação. Não repetir um POST ambíguo com outra chave ou payload sem antes consultar a order. A documentação indica que o QR dinâmico é único por order. O campo retornado `type_response.qr_data` contém o BR Code Pix copia e cola; o QR visual deve ser renderizado a partir desse valor. O código Pix ativo não é guardado neste documento.

## Verificação e baixa

Na consulta da order de teste, a API respondeu HTTP 200 e informou:

- `status: created` e `status_detail: created` na order.
- `transactions.payments[0].status: created` e `status_detail: ready_to_process` antes do pagamento.
- O conteúdo Pix apareceu no caminho `type_response.qr_data` da resposta de `GET /v1/orders/{order_id}`. Não apareceu nos campos de topo `qr_data` ou dentro de `transactions.payments` na resposta inicial do POST.
- `expiration_time` foi retornado como `PT30M`.

O código deve consultar o status autoritativo na API ou reconciliar uma notificação autenticada, validando ID da order/transação, referência externa, valor e moeda. `created` não é pagamento confirmado. A documentação oficial de status define `processed` + `accredited` como order processada com pagamento creditado; ainda assim, isso descreve o estado reportado pelo Mercado Pago, não é um extrato bancário independente. Para a confirmação financeira/contábil do repasse, conferir também os relatórios/extrato da conta.

O segredo de webhook Mercado Pago não está configurado no `.env` local. Portanto, este teste depende de consulta à API e ainda não exercita notificação automática. A order QR também não foi conectada ao modelo local `DirectBookingPaymentAttempt`; a confirmação obtida na API não fará baixa automática de pedido ou reserva no Hospeda Reservas.

### Critério aprendido para decidir se a cobrança foi paga

Para este fluxo QR, o recurso consultável é a **order**. A documentação da QR API define `GET /v1/orders/{order_id}` como consulta da order e das transações associadas. A documentação de status define `processed` com `status_detail: accredited` como processamento concluído e pagamento acreditado. Assim, para decidir o estado da cobrança, consultar a order e conferir em conjunto:

- `order.status == "processed"` e `order.status_detail == "accredited"`;
- a transação correspondente em `transactions.payments[]` com `status == "processed"` e `status_detail == "accredited"`;
- `paid_amount` igual ao valor esperado, moeda BRL, método Pix, referência externa e POS que pertencem à cobrança local.

No teste, a order trouxe `total_paid_amount: "3.00"`; a transação trouxe `amount: "3.00"`, `paid_amount: "3.00"`, `payment_method.id: "pix"`, `payment_method.type: "bank_transfer"`, `status: "processed"` e `status_detail: "accredited"`. A busca de orders por referência externa retornou a mesma order e os mesmos dados. Portanto, a conclusão técnica sustentada pela API é **“o Mercado Pago registra esta cobrança Pix como paga/acreditada no valor de R$ 3,00”**. Não é correto interpretar apenas a palavra `processed` isoladamente; usar os estados da order e do pagamento junto com valores, moeda e vínculo à cobrança.

O `payment_id` `PAY...` dentro de uma QR Order não foi encontrado em `GET /v1/payments/{payment_id}` (HTTP 404). Isso não contradiz a confirmação: para esta integração, a documentação manda obter as transações pelo endpoint da order. O 404 apenas mostra que aquele ID não está disponível por esse recurso Payments.

Essa confirmação da API é sobre o **estado da cobrança**. Ela não substitui a reconciliação financeira do saldo/repasse, que é uma pergunta diferente e requer conferir extrato ou relatório financeiro da conta. Não afirmar que o dinheiro foi liquidado no banco sem essa verificação adicional.

## Notificações e proxy para várias lojas

Na Orders API, `notification_url` não é aceito no body da criação da order. A configuração documentada é feita no painel **Suas integrações → Webhooks**, escolhendo o evento **Order (Mercado Pago)** e uma URL HTTPS em modo produção. O webhook fica associado à aplicação Mercado Pago, não a uma loja ou POS individual. Assim, orders de várias lojas criadas pela mesma aplicação chegam à mesma URL receptora. A documentação consultada não esclarece se mais de uma URL pode ser cadastrada para o mesmo evento e ambiente; não presumir esse suporte.

A proposta para separar Imobs e SiteExternoCRCN é um receptor/proxy próprio no Hospeda:

1. Receber o evento e validar sua assinatura conforme o formato documentado para Orders. Não reutilizar automaticamente o parser de assinatura do webhook Payments API.
2. Registrar o evento de forma durável e idempotente e responder rapidamente ao Mercado Pago.
3. Usar o ID da order recebida para consultar `GET /v1/orders/{order_id}`. Tratar a API como fonte autoritativa, não o payload do webhook.
4. Conferir conta recebedora, status, referência externa, valor e moeda. Usar `config.qr.external_pos_id` da order (ou, se necessário, consultar o POS para resolver `store_id`) para identificar a loja. Não depender apenas de texto livre fornecido pelo cliente.
5. Para POS/lojas Imobs, encaminhar ao endpoint que a Imobs informar. Para `SiteExternoCRCNPOS01`, persistir a order e conciliar no Hospeda Reservas. Aplicar retentativas controladas, deduplicação e fila de falhas no encaminhamento externo.

O endpoint existente `POST /api/webhooks/mercadopago` aceita somente `type=payment`, valida o formato de assinatura da Payments API e agenda reconciliação de pagamentos. Ele rejeita notificações de Orders QR e não deve ser cadastrado para esse evento até existir um handler compatível. Ainda precisamos confirmar com a Imobs a URL receptora e o contrato/política de autenticação que ela espera, e validar em produção de forma controlada o payload Order e a assinatura recebida.

### Configuração, payload e confirmação de entrega

Para QR Code baseado em Orders, a documentação atual orienta configurar no painel da **aplicação** em Suas integrações → Webhooks → Configurar notificações, aba **Modo de produção**, URL HTTPS e evento **Order (Mercado Pago)**. Ao salvar, o painel gera uma chave secreta exclusiva da aplicação. A documentação descreve eventos `order.processed`, `order.canceled`, `order.refunded` e `order.expired`. Ela não documenta a configuração dessa URL por loja ou POS. Em uma integração de QR para terceiros via OAuth, a orientação é configurar notificações na aplicação integradora.

O webhook é um aviso para acordar o nosso backend, não a prova isolada de pagamento. O corpo inclui `data.id` (ID da order), `data.status`, `data.status_detail`, `data.external_reference`, valor total e transações; a ordem e os campos devem ser confirmados consultando `GET /v1/orders/{id}` com credencial de servidor. Para baixa, exigir status da order e do pagamento `processed`/`accredited` e validar valor, moeda, recebedor esperado, POS e referência contra a cobrança local. Tratar reembolso e cancelamento como mudanças posteriores, sem apagar o histórico.

A documentação QR informa que o endpoint deve responder HTTP 200 ou 201 em até 22 segundos; sem confirmação, há novas tentativas a cada 15 minutos. Recomenda simular a notificação pelo próprio painel, escolhendo URL, evento e `Data ID`. O painel também mostra horário do disparo, status de entrega, ação, ID e corpo, e permite reenviar eventos. Esse horário é o do disparo do webhook, não necessariamente o instante em que o pagador confirmou o Pix.

A autenticação é feita pela assinatura `x-signature`; seguir o manifesto de assinatura da Orders API e validar timestamp/hash em comparação constante, antes de confiar no conteúdo. A validação atual do projeto foi escrita para o tópico `payment` da Payments API, então é necessário um verificador compatível com Order antes de cadastrar a rota de produção. Deduplicar por ID/evento, persistir o recebimento e responder rápido; executar consulta e reconciliação fora do request síncrono.

### Datas: criação da order, pagamento e evento

`GET /v1/orders/{id}` documenta `created_date` e `last_updated_date` em ISO 8601. Esses campos permitem medir o tempo entre criar a cobrança e a última atualização observada. A notificação Order tem seu próprio `date_created`, que marca o evento/notificação, e o painel de Webhooks mostra a data/hora em que o evento foi disparado. O exemplo oficial do payload não inclui um `date_approved` ou timestamp de liquidação dentro de `transactions.payments[]`; não interpretar `date_created` do webhook como horário exato em que a pessoa pagou.

No pagamento real de teste registrado abaixo, a order foi criada em `21:35:02.718Z` (18:35:02.718 em São Paulo) e a consulta já retornava `processed`/`accredited` às `21:38:40.594Z` (18:38:40.594 em São Paulo). Como não havia `date_approved` na resposta observada, o instante exato não ficou disponível nessa consulta. O intervalo entre criação e confirmação pela consulta foi de até 3 min 37,876 s. Para pagamentos futuros, guardar o horário local de criação e o primeiro recebimento autenticado de `order.processed`, além de `last_updated_date` do GET; isso fornece uma medida operacional aproximada, enquanto o horário do painel é o disparo do evento.

### Não confundir versões de QR

O webhook `Order (Mercado Pago)` com `data.id` de order e consulta `/v1/orders/{id}` é o fluxo atual documentado para QR Orders. A documentação geral também lista `topic_merchant_order_wh` e `/merchant_orders/{id}`, mas identifica esse recurso como depreciado para QR. Não misturar `merchant_order`/IPN de integrações antigas, notificação `payment` da Payments API e evento `order` da QR Orders API: são recursos, IDs e validações distintos.

Referências: [notificações para QR Orders](https://www.mercadopago.com.br/developers/pt/docs/qr-code/notifications), [webhooks e recursos por tópico](https://www.mercadopago.com.br/developers/pt/docs/qr-code/additional-content/your-integrations/notifications/webhooks), [criar e consultar Orders API](https://www.mercadopago.com.br/developers/pt/docs/checkout-pro-orders/create-order), [notificações de Orders](https://www.mercadopago.com.br/developers/pt/docs/checkout-api-orders/notifications), [migração para Orders API e remoção de `notification_url`](https://www.mercadopago.com.br/developers/pt/docs/checkout-api-orders/resources/migrate-payments-to-orders).

## Aprendizados e pendências

- O cadastro de loja exige endereço e localização corretos. A loja foi criada usando as coordenadas fornecidas para o ponto CRCN.
- A API de QR dinâmica exige que a order referencie o `external_id` do POS associado à loja.
- O perfil e a order de teste retornaram a localidade comercial no BR Code como `SAO PAULO`, apesar do endereço da loja em Caldas Novas. Validar com o Mercado Pago como a localização/identificação do recebedor é determinada antes de produção.
- O QR Code Orders é documentado para pagamentos presenciais. Confirmar com o Mercado Pago se a conta pode usar essa integração no site e qual tarifa será aplicada.
- Implementar e homologar o cliente Laravel para POS/Orders, persistência de IDs e idempotência, obtenção de `type_response.qr_data`, status/webhook e reconciliação. Não misturar IDs ou eventos da Orders API com a Payments API atual sem decisão de arquitetura.
- Configurar segredo e endpoint de notificações antes de depender de baixa automática. Manter consulta/reconciliação periódica para recuperar notificações perdidas.
- Fazer a confirmação comercial de valor, liquidação, reembolso, expiração e possível tarifa antes de ativar checkout online. A criação bem-sucedida do QR não valida condições comerciais.

## Cobrança criada para teste real

Foi criada uma order de **R$ 3,00** em produção usando a Orders API QR, POS `SiteExternoCRCNPOS01`, modo dinâmico e validade de 30 minutos. O usuário pagou o QR Pix. Uma consulta posterior autenticada confirmou na resposta da order tanto a order quanto a transação como `processed`, com `status_detail: accredited`. Isso confirma que o Mercado Pago reconheceu o pagamento. Não houve baixa local porque esta exploração não está integrada ao fluxo de reservas do Hospeda.

- Order ID: `ORD01M8Q63Y0EKZDSDYD8F2GD41SQ`
- Payment ID: `PAY01M8Q63Y0P5HGXAX34RR85ERP7`
- Referência externa: `CRCNPIXTEST202611302135015EIWC`
- Criada em: `2026-11-30T21:35:02.718Z`
- Validade enviada: 30 minutos, até aproximadamente `2026-11-30T22:05:02Z`.
- Primeira consulta registrada depois do pagamento: `2026-11-30T21:38:40.594Z` (18:38:40.594 em São Paulo), status order `processed` / `accredited`, pagamento `processed` / `accredited`.
- Tempo decorrido entre criação e consulta confirmatória: 3 min 37,876 s. Esse é o limite observado até a confirmação, não o tempo exato que o pagador levou para concluir o Pix.
- Resultado HTTP da consulta: `200`. A busca por `GET /v1/payments/{payment_id}` para o ID `PAY...` da transação Orders não encontrou o recurso (HTTP `404`); para essa integração, consultar a transação pela order em `GET /v1/orders/{order_id}`.
- Reconsulta feita em 30/11/2026: `GET /v1/orders/{order_id}` voltou a retornar `200` com `total_paid_amount: 3.00`; dentro de `transactions.payments[0]`, retornou `amount: 3.00`, `paid_amount: 3.00`, `status: processed`, `status_detail: accredited`, `payment_method.id: pix` e `payment_method.type: bank_transfer`, além de `reference_id` preenchido. Essa combinação de campos é evidência mais completa de que a API registra a cobrança Pix como paga/creditada, segundo a semântica documentada pelo Mercado Pago.
- Segunda consulta independente: `GET /v1/orders` com `external_reference` e intervalo UTC incluindo a criação retornou uma única order (`paging.total: 1`) e os mesmos valores/status. Isso confirma que a order também aparece na busca de conciliação por orders.
- A consulta de `GET /v1/payments/{payment_id}` retornou `404 resource not found`. A documentação QR indica consultar dados e transações pela order; não usar o endpoint Payments para esse ID como critério de reprovação do pagamento.
- **Conclusão da API:** o Mercado Pago registra a cobrança Pix de R$ 3,00 como paga/acreditada, com valor recebido igual ao total, confirmado pela consulta individual e pela busca de orders. A confirmação de lançamento/repasse no extrato permanece separada e ainda não foi feita.
- Webhook não foi configurado nem testado para essa cobrança. A confirmação foi manual, por consulta à API; portanto, esse teste não valida entrega, assinatura, repetição nem baixa automática por notificação.
- A resposta inicial do POST não expôs o Pix nos campos onde inicialmente se esperava; o BR Code apareceu em `type_response.qr_data` na consulta GET. Esse comportamento observado deve ser reconfirmado em homologação antes de codificar dependências rígidas no formato.
- A resposta consultada não forneceu `date_approved` ou instante inequívoco de pagamento. `created_date` da order marca a criação; `last_updated_date` registra atualização da order; `date_created` no webhook é a data do evento/notificação. Não tratar nenhum desses campos como um timestamp garantido do instante em que o cliente confirmou o Pix.

| Marco | UTC | Horário de São Paulo | Interpretação |
| --- | --- | --- | --- |
| Criação da order | `21:35:02.718Z` | 18:35:02.718 | Início da cobrança, fornecido pela resposta da API. |
| Consulta antes do pagamento | Antes da confirmação | Não preservado com precisão | Order `created`; pagamento `created` / `ready_to_process`; Pix disponível para apresentar ao pagador. |
| Consulta confirmatória inicial | `21:38:40.594Z` | 18:38:40.594 | Order e pagamento já estavam `processed` / `accredited`; amounts pagos iguais a R$ 3,00. |
| Reconsulta e busca por referência | `2026-11-30` | Executadas após a consulta inicial | GET individual e busca de orders retornaram o mesmo status e valor pago. |

### Procedimento para repetir a verificação

1. Criar uma referência externa única associada ao pedido/reserva e uma `X-Idempotency-Key` nova para o POST.
2. Guardar no backend o ID da order retornado, POS externo, referência, valor, moeda e instante de criação. Retornar ao frontend apenas os dados necessários para exibir o Pix, mantendo o Access Token no servidor.
3. Para consulta manual ou reconciliação, chamar `GET /v1/orders/{order_id}` e validar `status`, `status_detail`, `transactions.payments[]`, valor, moeda, referência e POS.
4. Tratar como pago somente quando a order e o pagamento correspondente estiverem em estado final de sucesso (`processed` / `accredited`) e os dados coincidirem com a cobrança local. `created`, `action_required`, estado pendente ou apenas o recebimento de um webhook não confirmam pagamento.
5. Em produção, usar webhook Order autenticado para disparar reconciliação e manter uma rotina de consulta para recuperar eventos não entregues. Gravar o horário de criação e o primeiro instante em que o sistema observou a confirmação (`observed_paid_at`), identificando-o como horário observado, não necessariamente o momento exato do Pix.
6. Atualizar ou reembolsar apenas pelo fluxo de gerenciamento da Orders API quando aplicável; preservar o histórico e conciliar reembolso/cancelamento como novos estados.

### O que este teste comprova e o que não comprova

- **Comprovado pela API de cobrança:** foi possível cadastrar a loja e o POS, criar uma order QR dinâmica de R$ 3,00, obter o Pix copia e cola e, depois do pagamento pelo usuário, consultar a order por ID e por busca; ambas retornaram valor pago R$ 3,00, método Pix, `processed` / `accredited`. Esse é o critério documentado pelo Mercado Pago para pagamento creditado.
- **Não verificado financeiramente:** extrato/saldo, tarifa debitada e momento de liquidação/repasse. Para encerrar essa validação financeira, conferir o lançamento no extrato da conta Mercado Pago ou endpoint oficial de relatórios/settlement habilitado para a conta.
- **Não comprovado:** uso online/site permitido para essa conta, isenção de tarifa ou preço inferior ao Checkout, liquidação/repasse, tratamento fiscal, taxa final, comportamento de estorno e elegibilidade comercial. A API aceitar a requisição não responde essas questões.
- **Não exercitado:** configuração do webhook, validação de assinatura Order, retries, idempotência da aplicação local, conciliação com uma reserva, emissão de comprovante e tratamento de expiração/pagamento tardio.
- **Ainda pendente:** homologar o formato completo da resposta QR e do evento real, conferir a localização/identificação do recebedor no BR Code, confirmar tarifas e condições com o Mercado Pago e definir o roteamento entre as lojas/POS antes de uso por clientes.

Não copiar nem reutilizar o QR dinâmico após sua expiração. Se já tiver expirado, consultar o status e criar uma nova order com referência e chave de idempotência próprias somente após garantir que a cobrança antiga não foi paga.
