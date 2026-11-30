# ADR 0003 — Mensuração do checkout de reserva existente

**Estado:** proposta para revisão. **Data:** 30/11/2026. **Escopo:** Google Analytics 4, Google Tag Manager e Google Ads no caminho `/checkout/{codigoStays}`. **Relacionado:** [ADR 0002](0002-checkout-de-reserva-existente-sem-login.md).

## Contexto

O código Stays identifica uma reserva existente e permite consultar ou iniciar pagamento. Ele não é um segredo de autenticação tradicional, mas a posse do código habilita acesso a uma operação de reserva. O valor aparece no segmento de caminho da URL. A retomada do checkout próprio usa uma referência interna de 40 caracteres e exige uma credencial separada para consultar ou pagar. Essa referência permite que o evento `purchase` continue mensurável, mas pode aparecer no `page_location` do Google; sua exposição deve ser conferida no container. Tags Google também podem coletar `page_referrer`; o recurso de redaction do GA4 não deve ser presumido como proteção para segmentos de caminho.

É preciso distinguir esta jornada de uma nova reserva iniciada em `/checkout?...`, sem expor identificadores da reserva e sem contabilizar pagamento de saldo como aquisição de nova reserva.

## Decisão proposta

1. Não enviar o código Stays bruto à camada Google, nem em URL, evento, parâmetro customizado, título de página ou referenciador.
2. Não substituir o código por hash determinístico no Google. Hash estável continua permitindo correlação de uma mesma reserva ao longo do tempo e não equivale a anonimização.
3. Manter Google tags e eventos desligados em `/checkout/{codigoStays}`. Aplicar política `no-referrer` nessa página para não encaminhar o código em uma navegação subsequente. A referência própria de retomada é distinta do código Stays e a mensuração de nova reserva deve continuar habilitada nela.
4. Não emitir `purchase` de nova reserva para pagamento de reserva existente. Caso se aprove mensuração agregada dessa atividade, usar evento separado, sem código, com valor/método apenas após confirmação autoritativa e com deduplicação adequada.
5. Se houver necessidade futura de medir a jornada do código Stays no Google, preferir `page_location` sanitizado com rota genérica (por exemplo `/checkout/reserva-existente`) e parâmetros de evento não identificadores. O código Stays fica apenas no estado funcional local necessário ao checkout e não deve ser incluído em `dataLayer`.
6. A decisão de habilitar tags ou eventos nessa rota exige revisar consentimento, configuração do container publicado e comportamento de page views/referrers. Até essa validação, métricas próprias agregadas e sem código são a alternativa a avaliar.

7. Não propagar UTMs ou click IDs para a URL do código Stays. A captura de atribuição continua disponível, sob consentimento, para a criação de novas reservas.
8. A deduplicação de compra usa `transaction_id` estável derivado por SHA-256 da referência interna. O código curto Stays não é usado; o hash continua sendo pseudônimo e não deve ser descrito como anonimização.

## Alternativas

| Alternativa                                         | Avaliação                                                                                                 |
| --------------------------------------------------- | --------------------------------------------------------------------------------------------------------- |
| Enviar URL bruta                                    | Rejeitada: expõe código funcional em dados de navegação e ferramentas terceiras.                          |
| Enviar hash determinístico do código Stays          | Rejeitada por padrão: pseudonimiza, mas permite vínculo consistente da mesma reserva. Não é anonimização. |
| Suprimir tags na rota                               | Recomendada como estado seguro atual até existir sanitização comprovada de URL/referrer em todas as tags. |
| Enviar rota genérica sanitizada e eventos agregados | Preferida para uma futura medição Google, após revisão do container e consentimento.                      |

## Consequências

- Google Ads/GA4 não terão métricas de visitas ao caminho com código Stays enquanto tags estiverem suprimidas.
- Relatórios de aquisição ficam mais limpos: pagamentos de saldo não se misturam com compras novas.
- A implementação precisa testar carregamento direto, navegação SPA, recarga, retorno de pagamento, `page_location`, `page_referrer`, títulos e event payloads. Deve-se confirmar se o identificador interno de retomada pode aparecer no `page_location` e, se não for aceitável, sanitizá-lo sem perder o evento de compra.
- A decisão não afirma que o código seja segredo absoluto; aplica minimização porque ele participa de uma URL que dá acesso funcional.

## Critérios para aceitar esta ADR

- Confirmar que o código Stays concede acesso funcional ao resumo/checkout conforme ADR 0002.
- Revisar a política de consentimento e o escopo de medição desejado com a pessoa responsável.
- Verificar no Tag Assistant que nenhum URL bruto ou código aparece em requests, page views, referenciadores ou eventos.
- Verificar separação entre `purchase` de nova reserva e evento agregado de pagamento existente.
- Conferir se a referência própria de retomada aparece em `page_location`; ela não é o código Stays nem credencial, mas é um identificador pseudônimo.
- Só então alterar o estado desta ADR para aceita e habilitar o desenho aprovado.

## Implementação preparada nesta branch

- O carregador de tags e o emissor de eventos ignoram o código Stays de 5 caracteres; `/checkout?...` e a referência própria de retomada continuam elegíveis conforme consentimento.
- `Referrer-Policy: no-referrer` é aplicada ao carregar a rota do código Stays.
- As URLs de reserva existente deixam de receber atribuição de campanha.
- Pagamento existente só pode produzir `existing_reservation_payment` com método vindo da tentativa aprovada. O evento não usa o código Stays.
- Essa implementação é uma proteção em código ainda pendente de verificação com o container GTM publicado. A ADR segue proposta até a revisão indicada acima.
