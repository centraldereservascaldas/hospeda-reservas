# Mercado Pago QR Code com Orders API

**Atualizado:** 30/11/2026

**Escopo:** anotações da exploração da API de QR Code do Mercado Pago na conta da CRCN. Este documento registra recursos criados e comportamento observado, sem armazenar credenciais ou o código Pix de uma cobrança ativa.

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

O código deve considerar pagamento concluído somente após consultar o status autoritativo na API ou processar uma notificação autenticada, validando ID da order/transação, referência externa, valor e moeda. O status inicial `created` não é pagamento confirmado.

O teste real de R$ 3 foi conciliado manualmente por consultas à API. Ele não exercitou a entrega do webhook. A integração local que agora implementa o webhook e liga a QR Order ao modelo `DirectBookingPaymentAttempt` ainda precisa ser publicada e validada com uma notificação real; até lá, o teste de R$ 3 não comprova o fluxo automático.

## Notificações e proxy para várias lojas

Na Orders API, `notification_url` não é aceito no body da criação da order. A configuração documentada é feita no painel **Suas integrações → Webhooks**, escolhendo o evento **Order (Mercado Pago)** e uma URL HTTPS em modo produção. O webhook fica associado à aplicação Mercado Pago, não a uma loja ou POS individual. Assim, orders de várias lojas criadas pela mesma aplicação chegam à mesma URL receptora. A documentação consultada não esclarece se mais de uma URL pode ser cadastrada para o mesmo evento e ambiente; não presumir esse suporte.

A proposta para separar Imobs e SiteExternoCRCN é um receptor/proxy próprio no Hospeda:

1. Receber o evento e validar sua assinatura conforme o formato documentado para Orders. A implementação local tem handler separado para `type=order`, `data.type=qr`, `application_id`, `user_id` e ID `ORD...`; a chave QR Orders é passada explicitamente ao validador HMAC. O endpoint e assinatura ainda precisam ser confirmados com entrega real em produção.
2. Registrar o evento de forma durável e idempotente e responder rapidamente ao Mercado Pago.
3. Usar o ID da order recebida para consultar `GET /v1/orders/{order_id}`. A implementação local valida conta/POS, referência externa, total, moeda BRL, método Pix, estados da order/transação e valor pago. Tratar a API como fonte autoritativa, não o payload do webhook.
4. Conferir conta recebedora, status, referência externa, valor e moeda. Usar `config.qr.external_pos_id` da order (ou, se necessário, consultar o POS para resolver `store_id`) para identificar a loja. Não depender apenas de texto livre fornecido pelo cliente.
5. Para POS/lojas Imobs, encaminhar ao endpoint que a Imobs informar. Para `SiteExternoCRCNPOS01`, persistir a order e conciliar no Hospeda Reservas. Aplicar retentativas controladas, deduplicação e fila de falhas no encaminhamento externo.

O endpoint existente `POST /api/webhooks/mercadopago` continua reservado a `type=payment` e não deve receber Orders QR. A implementação local adiciona `POST /webhook/mercado-pago-crcn` como rota principal e `POST /api/webhooks/mercadopago-site-pix-orders` como alias. O handler persiste eventos idempotentes e agenda `ReconcileMercadoPagoQrOrder`; o job busca a Order, consulta `/v1/payments/{reference_id}` somente para validar `date_approved` e então chama a confirmação/baixa da Stays. Os testes automatizados cobrem assinatura, conciliação e baixa na Stays simulada para reservas novas e existentes. Ainda falta publicar a rota, configurar o webhook da aplicação e validar payload, assinatura, canal, tarifa e baixa em produção. A URL receptora e política de encaminhamento para Imobs continuam pendentes de confirmação com a Imobs.

Referências: [notificações QR Code](https://www.mercadopago.com.br/developers/pt/docs/qr-code/notifications), [migração para Orders API e remoção de `notification_url`](https://www.mercadopago.com.br/developers/pt/docs/checkout-api-orders/resources/migrate-payments-to-orders).

## Aprendizados e pendências

- O cadastro de loja exige endereço e localização corretos. A loja foi criada usando as coordenadas fornecidas para o ponto CRCN.
- A API de QR dinâmica exige que a order referencie o `external_id` do POS associado à loja.
- O perfil e a order de teste retornaram a localidade comercial no BR Code como `SAO PAULO`, apesar do endereço da loja em Caldas Novas. Validar com o Mercado Pago como a localização/identificação do recebedor é determinada antes de produção.
- O QR Code Orders é documentado para pagamentos presenciais. Confirmar com o Mercado Pago se a conta pode usar essa integração no site e qual tarifa será aplicada.
- A implementação local separa IDs `ORD...`, `PAY...` e `reference_id`, persiste o identificador da Order, retorna `type_response.qr_data` ao checkout e mantém a Payments API atual separada. Está feature-gated e permanece desativada até confirmar elegibilidade comercial e concluir a validação em produção.
- Configurar o segredo e o endpoint de notificações no painel antes de depender da baixa automática. Manter consulta/reconciliação periódica como contingência para notificações perdidas.
- Fazer a confirmação comercial de valor, liquidação, reembolso, expiração e possível tarifa antes de ativar checkout online. A criação bem-sucedida do QR não valida condições comerciais.

## Cobrança criada para teste real

Foi criada uma order de **R$ 3,00** em produção e o usuário realizou o pagamento. A consulta posterior à API confirmou a order e o pagamento como `processed`, com `status_detail: accredited`. Essa confirmação está no Mercado Pago; não foi lançada automaticamente em uma reserva local.

- Order ID: `ORD01M8Q63Y0EKZDSDYD8F2GD41SQ`
- Payment ID: `PAY01M8Q63Y0P5HGXAX34RR85ERP7`
- Referência externa: `CRCNPIXTEST202611302135015EIWC`
- Criada em: `2026-11-30T21:35:02.718Z`
- Validade enviada: 30 minutos, até aproximadamente `2026-11-30T22:05:02Z`.
- Última consulta registrada: order `processed` / `accredited`; pagamento `processed` / `accredited`.

Não copiar nem reutilizar o QR dinâmico após sua expiração. Se já tiver expirado, consultar o status e criar uma nova order com referência e chave de idempotência próprias somente após garantir que a cobrança antiga não foi paga.
