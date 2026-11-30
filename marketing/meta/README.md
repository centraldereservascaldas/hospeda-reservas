# Kit de criativos para Meta Ads

Este kit usa o design system da Central de Reservas Caldas Novas: Plus Jakarta Sans, preto suave `#18181b`, laranja `#ea580c`, superfícies brancas translúcidas, bordas arredondadas e sombras leves.

## Como usar

1. Abra um dos SVGs em um editor que aceite SVG.
2. Substitua o bloco `PHOTO_SLOT` por uma foto real do imóvel ou destino anunciado.
3. Mantenha o texto dentro da área segura. Não coloque preço, disponibilidade ou benefício que não esteja confirmado na página do imóvel.
4. Exporte PNG nos tamanhos indicados:
   - `1080x1350`: Feed Instagram/Facebook.
   - `1080x1080`: Feed quadrado e placements flexíveis.
   - `1080x1920`: Stories e Reels.

Os templates são deliberadamente neutros para permitir testes por imóvel, período e categoria sem criar uma promessa comercial que possa ficar desatualizada.

## Mensagens para teste

### A — escolha simples

- Texto principal: `Seu próximo descanso começa em Caldas Novas. Compare hospedagens, veja as datas e reserve direto pelo site.`
- Título: `Encontre sua hospedagem`
- Descrição: `Datas e valores conferidos na hora`
- CTA: `Saiba mais`

### B — intenção de viagem

- Texto principal: `Piscina, parques e dias de descanso em Caldas Novas. Escolha o apartamento que combina com sua viagem.`
- Título: `Planeje sua estadia`
- Descrição: `Veja fotos, datas e condições`
- CTA: `Reservar agora`

### C — família e pet

- Texto principal: `Viaje com quem você ama. Encontre opções para famílias e pets e consulte a disponibilidade das suas datas.`
- Título: `Hospedagens para sua família`
- Descrição: `Consulte as regras de cada imóvel`
- CTA: `Ver opções`

### D — remarketing

- Texto principal: `Ainda pensando na sua viagem? Retome sua busca e confira novamente as datas e o preço final antes de reservar.`
- Título: `Sua viagem está esperando`
- Descrição: `Retome de onde parou`
- CTA: `Continuar`

## Estrutura de campanha

- Campanha: Vendas, otimizada para `Purchase` somente quando a reserva estiver confirmada e o pagamento aprovado.
- Conjunto frio: pessoas interessadas em Caldas Novas, Goiás, parques termais e viagens em família; testar público amplo separado de interesses.
- Remarketing: visitantes de imóvel, início de checkout e checkout abandonado, com janelas separadas de 7 e 30 dias.
- Criativos: testar uma variável por vez: imagem do imóvel, benefício/categoria, ângulo de viagem e CTA.

## URLs e mensuração

Use os parâmetros aceitos pelo site, sem inserir dados pessoais ou valores no endereço:

`https://crcn.caldasindica.com/?utm_source=meta&utm_medium=paid_social&utm_campaign=caldas_hospedagem&utm_content=creative_a`

Para campanhas por imóvel, acrescente `utm_content=lg02j_feed_a` e use a URL pública do imóvel como destino. O site já preserva parâmetros de campanha ao abrir o checkout.

Eventos previstos no funil:

| Etapa | Evento | Regra |
| --- | --- | --- |
| Catálogo | `view_item_list` | Lista real renderizada |
| Imóvel | `view_item` | Imóvel aberto |
| Checkout | `begin_checkout` | Checkout iniciado |
| Pagamento | `add_payment_info` | Pix ou cartão escolhido |
| Venda | `purchase` | Reserva confirmada e pagamento aprovado |

Não otimizar para `purchase` enquanto o Pixel/GTM não tiver sido validado no Events Manager. O evento de venda deve usar o identificador único do pedido para deduplicação.

## Checklist antes de publicar anúncios

- Foto pertence ao imóvel anunciado.
- URL abre o mesmo imóvel, com datas válidas ou seleção clara de datas.
- Preço e disponibilidade aparecem apenas após consulta atualizada.
- CTA e texto correspondem à etapa do funil.
- Consentimento de publicidade está respeitado.
- Pixel e eventos foram testados em modo de teste, sem cobrança real.
