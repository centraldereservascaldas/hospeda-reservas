# Checklist do MVP de mensuração Google

Escopo: instrumentação no código do site Hospeda Reservas. O container GTM publicado e as ações na conta Google Ads são configurações externas e precisam de revisão própria.

## 1. Jornadas e privacidade

- [x] Identificar nova reserva: `/checkout?...`.
- [x] Identificar reserva Stays existente: `/checkout/{código}`.
- [x] Não inicializar tags Google em `/checkout/{código}`, para evitar envio automático do caminho como page location.
- [x] Bloquear tags e eventos no código Stays de 5 caracteres. Permitir a jornada de nova reserva e sua rota própria de retomada com 40 caracteres, para não descartar `purchase` confirmado.
- [x] Aplicar `Referrer-Policy: no-referrer` na rota do código Stays. A referência própria de retomada é distinta do código Stays e o backend exige credencial separada.
- [x] Manter UTMs e click IDs limitados ao consentimento já escolhido e à jornada de nova reserva; não propagar esses dados para URLs de reserva Stays existente.
- [ ] Confirmar no Tag Assistant que nenhuma tag lê `page_location` ou `page_referrer` sensível em carregamento direto, navegação e retorno.

## 2. Eventos no código

- [x] `search` já é enviado pelo formulário.
- [x] `view_item` já é enviado ao abrir imóvel.
- [x] `view_item_list` já é enviado ao exibir catálogo.
- [x] Implementar `select_item` no clique do imóvel, com lista do catálogo.
- [x] Acrescentar posição do imóvel na lista do catálogo, recebida do índice já calculado pelo grid.
- [x] `begin_checkout` da reserva nova recebe `checkout_type`, noites, hóspedes e pets.
- [x] Enviar crianças, bebês e pets em `search` quando a busca tem contagem detalhada; `guests` segue como total de hóspedes.
- [x] Associar `add_payment_info` ao tipo de checkout e ao método escolhido (Pix ou cartão).
- [x] Compra de reserva nova só é considerada após estado confirmado e pagamento aprovado.
- [x] Manter pagamento confirmado de reserva existente separado de `purchase`; exigir método informado pela tentativa aprovada.
- [x] Corrigir o método: ler `payment.attempt.method`, sem presumir cartão quando não houver tentativa/método.
- [x] Deduplicar por hash SHA-256 da referência interna, e não guardar a referência bruta como chave de `localStorage`. O hash é identificador pseudônimo estável, não anonimização; o código Stays curto não é usado nessa geração.
- [x] Instrumentar `checkout_payment_status` somente a partir do status da tentativa confirmado pelo backend, com método e tipo de checkout; sem texto de erro, valor ou dados pessoais. Deduplicar por tentativa/status.

## 3. Contrato de parâmetros

- [x] Compra nova confirmada envia `transaction_id`, `value`, `currency` e `items`; pagamento existente segue evento separado e não deve ser conversão principal sem revisão externa.
- [x] Fixar parâmetros de evento implementados: `checkout_type`, `nights`, `guests`, `pets`, `children`, `infants`, `payment_type`, `payment_attempt_status`, `item_list_name` e `index`. Não criar `traffic_source` manual: usar atribuição padrão GA4/Ads e campos consentidos enviados ao backend na reserva nova.
- [x] Bloquear tags no caminho Stays que contém o código e suprimir o referrer ao sair dessa página. A rota própria de retomada permanece mensurável para conversão; falta conferir se o container usa o caminho completo como `page_location`.
- [x] Não tratar parâmetros de campanha como anônimos; UTMs seguem consentimento de analytics, click IDs seguem consentimento de publicidade.

## 4. GTM, GA4 e Google Ads (fora do código)

- [ ] Comparar o container GTM publicado com os eventos do `dataLayer`; ativar apenas tags aprovadas e evitar tags duplicadas.
- [ ] Configurar parâmetros e consent checks no container publicado.
- [ ] Confirmar qual ação Google Ads é a compra principal e se vem de tag Ads ou importação GA4.
- [ ] Manter compra nova confirmada como candidata a conversão principal; `checkout_payment_status`, etapas intermediárias e pagamentos de reservas existentes como observação até decisão baseada em dados.
- [ ] Decidir se otimização por valor usará valor bruto da reserva ou valor econômico/margem validado.

## 5. Validação final

- [x] Rodar suíte completa, typecheck, lint nos arquivos alterados e build de produção.
- [x] Revisar o diff desta branch e garantir que nenhuma alteração fora do sistema Hospeda Reservas seja incluída.
- [ ] Validar consentimentos aceito/recusado e requests no Tag Assistant.
- [ ] Validar nova reserva e reserva existente em ambiente de teste; conferir DebugView, deduplicação e parâmetros.
- [ ] Revisar a ação de conversão no Google Ads antes de usar lances automatizados.

## Estado desta etapa

Estado revisado em 2026-11-30: eventos base (`search`, `view_item`, `view_item_list`) já existiam. Esta etapa acrescenta seleção com posição no catálogo, detalhamento de busca e checkout, bloqueio do código Stays, proteção de referrer na rota Stays, status autoritativos de pagamento, remoção de atribuição das URLs Stays e deduplicação que não armazena a referência bruta. A referência própria de retomada permanece mensurável para permitir `purchase`. O método de pagamento aprovado vem da tentativa do backend. A suíte completa passou (677 testes), assim como typecheck, lint dos arquivos alterados e build de produção. Permanecem pendentes Tag Assistant/GTM publicado, jornadas reais de teste e configuração de conversão no Google Ads.
