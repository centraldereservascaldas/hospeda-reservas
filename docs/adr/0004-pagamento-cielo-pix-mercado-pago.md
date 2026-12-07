# ADR 0004: Cartão Cielo e Pix Mercado Pago QR Orders

**Estado:** proposta, implementação parcial local. **Data:** 02/12/2026. **Escopo:** checkout de reservas novas e pagamento de reservas existentes.

## Contexto

O checkout associa hoje um gateway e uma conta ao pedido. A CRCN quer manter cartão na Cielo e gerar Pix pelo Mercado Pago com o mesmo fluxo QR dinâmico que foi pago no teste de R$ 3. Cada integração tem credenciais, identificadores, notificações e regras de conciliação próprias. Reservas existentes também possuem um recebível e canal financeiro na Stays que devem ser verificados antes de qualquer baixa.

## Decisão proposta

1. O servidor escolhe gateway pelo método: cartão Cielo e Pix Mercado Pago QR Orders. Cada tentativa armazena sua própria conta e seus IDs. Pedido, valor e vínculo da reserva permanecem comuns. Preservar compatibilidade com pedidos e notificações anteriores.
2. O Pix é criado via `POST /v1/orders`, com QR dinâmico, POS, referência única, expiração e idempotência. O servidor devolve somente os dados necessários à apresentação. O cliente mostra QR, copia e cola e estado do pagamento.
3. O webhook Order, autenticado e persistido de forma idempotente, aciona trabalho assíncrono. A consulta à Order confirma status, transação, valor, método, conta e vínculo antes de qualquer baixa. A consulta `GET /v1/payments/{reference_id}` é permitida exclusivamente para obter e validar `date_approved`; criação e confirmação principal permanecem na Orders API. A indisponibilidade ou divergência dessa consulta impede baixa automática quando o horário é necessário.
4. Para a Stays, usar o canal Mercado Pago Pix para o Pix e o canal Cielo para cartão, sujeito à verificação da reserva e do recebível. Preservar descrição e marcador de conciliação, e registrar `CRCN_DIRECT_ORDER:<pedido>:CIELO:<pagamento>` ou `CRCN_DIRECT_ORDER:<pedido>:MERCADO_PAGO:<transação PAY>`. Guardar `ORD`, `PAY` e `reference_id` separadamente no backend quando aplicável.
5. Uma tentativa anterior ambígua ou ativa bloqueia nova cobrança. A baixa é idempotente, validada antes e depois da escrita; pagamento tardio, inconsistência ou incerteza seguem para conferência. Reserva só é confirmada após conferência da Stays.

## Alternativas consideradas

- **Um gateway por pedido:** mantém o desenho atual, mas não oferece os dois métodos solicitados no mesmo checkout.
- **Usar webhook como prova única:** reduz consultas, porém não oferece conferência autoritativa suficiente da cobrança, dos valores e do vínculo.
- **Usar apenas hora de recebimento do webhook:** não comprova quando o pagamento ocorreu, sobretudo com atrasos e retentativas.

## Consequências e pendências

A mudança exige adaptar disponibilidade, identidade de conta, replay, locks, retomada, canal financeiro e testes nos dois fluxos. A API de QR Orders é descrita pelo Mercado Pago como solução presencial. O teste realizado demonstra que uma cobrança foi criada e paga, mas não demonstra isenção de taxa nem elegibilidade comercial para esse uso no site. O uso em produção depende de homologação do horário e dos webhooks, validação do canal Stays e confirmação das condições comerciais.

O plano detalhado e os critérios de aceite estão em [plano de implementação](../plano-implementacao-pix-mercado-pago-orders.md). Este ADR não autoriza ativação ou deploy.
