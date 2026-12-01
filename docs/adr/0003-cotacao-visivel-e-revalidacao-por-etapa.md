# ADR 0003: Cotação visível e revalidação por etapa

**Estado:** aceito; implementação em andamento. **Data:** 01/12/2026. **Escopo:** busca, detalhe e checkout de novas reservas com preço consultado na Stays.

## Contexto

Timers de validade podem fazer o preço desaparecer ou disparar novas consultas enquanto a pessoa ainda está na mesma tela. Ao mesmo tempo, uma aba aberta por muito tempo pode mostrar um valor que já mudou ou um período que deixou de estar disponível.

## Decisão

1. A tela mantém o último valor consultado enquanto a acomodação, as datas e a ocupação permanecem as mesmas. A validade técnica continua registrada para uso interno. A passagem do tempo, por si só, não apaga o preço, exibe “cotação expirada” ou dispara uma nova consulta.
2. Ao avançar da home ou da busca para a acomodação com datas e ocupação definidas, o sistema consulta o preço vigente. Alterações que mudam os dados da estadia também iniciam nova consulta. Sem datas definidas, a tela pode exibir uma tarifa de referência identificada como tal.
3. Ao avançar da acomodação para o checkout, inclusive ao abrir ou retomar o checkout por URL, o sistema volta a consultar preço e disponibilidade. O checkout apresenta o total atualizado antes de oferecer a confirmação.
4. Antes de iniciar o pagamento, o servidor revalida preço, moeda e disponibilidade na fonte autorizada para a mesma estadia. Em caso de divergência, apresenta o novo total e exige nova confirmação. Se a consulta falhar ou a estadia estiver indisponível, nenhuma cobrança é iniciada.
5. O cache compartilhado pode reduzir chamadas de descoberta e agrupar requisições simultâneas para a mesma estadia. O último valor exibido e o cache de descoberta não autorizam cobrança.

## Critérios de aceite

- Uma aba antiga continua mostrando o último preço enquanto os dados da estadia não mudam.
- Abrir o detalhe com datas e avançar para o checkout gera uma consulta em cada etapa, sem repetição causada apenas pelo tempo ou pelo foco da aba.
- Com preço alterado, o cliente vê o total atualizado e pode revisá-lo antes de confirmar. Falha de consulta, indisponibilidade ou divergência na validação final impede a cobrança.
- A regra trata novas reservas. Pagamento de saldo de uma reserva existente segue o [ADR 0002](0002-checkout-de-reserva-existente-sem-login.md).
