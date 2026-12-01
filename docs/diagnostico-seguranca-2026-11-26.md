# Diagnóstico de segurança do Hospeda Reservas

Data da revisão: 26/11/2026  
Commit revisado: `706a2f83a6847f1bfc7c7381c33cdaa3a89b86a4` (`origin/main`)  
Tipo: revisão estática de código, configuração e dependências. Nenhum teste foi executado contra produção.

## Resumo

A revisão encontrou dependências travadas em versões reportadas como vulneráveis, uma API pública de consulta de reservas cuja exposição depende de uma flag de checkout, e uma oportunidade de endurecer o limite de entrada do chat Sofia. O repositório também não define uma Content Security Policy (CSP). Não foi possível confirmar o estado real da produção, as variáveis do Coolify, os cabeçalhos entregues pelo proxy, nem executar a suíte de testes neste ambiente sem instalar dependências.

O código já implementa controles importantes: valida tokens Supabase no backend, limita várias operações de checkout, verifica permissões de proprietário e administrador no servidor, exige assinatura no webhook do Mercado Pago e consulta o estado autoritativo do pagamento no gateway. Os flags de pagamento e checkout aparecem desligados nos valores padrão versionados. Esses valores não comprovam a configuração atual da produção.

## Achados priorizados

### SEC-01. Dependências PHP e JavaScript com advisories pendentes

**Prioridade: P1 para atualizar e retestar.**

`composer audit --locked` reportou advisories nos componentes Symfony e Laravel fixados no `composer.lock`: Laravel `13.35.0`, Symfony HttpFoundation/HttpKernel/Routing/Yaml `8.1.8` e Mailer `8.1.7`. Entre os advisories há casos de geração de URL com host controlado, bypass de regras de caminho, confiança em cabeçalhos encaminhados, DoS de parser YAML e comportamento STARTTLS. As faixas publicadas incluem as versões travadas. O audit classificou explicitamente o advisory Laravel como baixo; vários advisories Symfony não vieram com severidade. Isso confirma versão afetada, não prova que cada caminho vulnerável é alcançável nesta aplicação.

`npm audit --package-lock-only` reportou 8 vulnerabilidades moderadas agregadas no lock JavaScript. O Astro está fixado em `7.4.4`, com advisories até `7.4.6`, incluindo XSS em nomes dinâmicos de tags e leitura de arquivos em configuração específica do adaptador Node. A correção sugerida pelo audit para Astro foi `7.4.13`. Também foram reportados `typescript-eslint` e dependências transitivas `minimatch` afetadas, todas com correção disponível segundo o audit. Astro é usado na geração do blog; a exploração do advisory específico depende do caminho de código afetado.

**Ação:** atualizar lockfiles para versões corrigidas compatíveis, inspecionar o diff de dependências, rodar testes, build e `composer audit`/`npm audit` novamente. Fazer isso antes de ativar checkout com pagamentos reais.

**Evidência:** `composer.lock`, `package-lock.json`, `package.json:39`; resultado de `composer audit --locked --format=json` e `npm audit --json --package-lock-only` em 26/11/2026.

### SEC-02. Consulta de reservas existentes depende somente de código curto

**Prioridade: P2, bloqueador antes de habilitar a função sem validação adicional.**

As rotas de resumo, criação de checkout e recuperação em `routes/api.php:45-49` não exigem sessão Supabase. O resumo em `ExistingReservationCheckoutController::show` consulta um código de cinco caracteres e retorna propriedade, datas, quantidade de hóspedes, total e saldo pendente (`app/Http/Controllers/Api/ExistingReservationCheckoutController.php:57-73, 142-162`). Os limites por IP reduzem enumeração, mas o identificador curto funciona como única prova para consultar esses dados.

A função de checkout existente está desligada por padrão (`config/direct-booking.php:5` e `.env.example`). A configuração real de produção não foi verificada. Portanto, este é um risco condicionado à ativação, não uma confirmação de exposição atual.

**Ação:** antes de habilitar, exigir prova adicional de titularidade antes de revelar dados financeiros e da estadia, por exemplo uma sessão verificada ou desafio por canal previamente cadastrado. Não tratar o código da reserva como segredo de autenticação. Adicionar teste que confirme que dados não são retornados sem essa prova.

### SEC-03. Entrada do chat Sofia não limita o número de mensagens de histórico

**Prioridade: P2.**

`app/Http/Controllers/Api/SofiaController.php:16` valida `history` como array e limita o tamanho de cada mensagem a 1.200 caracteres, mas não limita o número de elementos nem o tamanho total do corpo. O código só reduz o histórico aos últimos dez turnos depois da validação (`:22`). O endpoint é público (`routes/api.php:74`) e, quando a resposta local não resolve a pergunta, pode fazer uma chamada paga à OpenAI (`SofiaController.php:37-46`). Há um limite de 20 chamadas por IP a cada 10 minutos, mas ele é verificado depois da validação do corpo (`:17-21`), e não impõe limite agregado para tráfego distribuído.

**Ação:** limitar o array de histórico a dez turnos na validação, impor um tamanho máximo do corpo no proxy/web server e aplicar o rate limit antes de processar payloads caros. Considerar também um limite agregado de custo ou tráfego para o serviço.

### SEC-04. Falta Content Security Policy no servidor web

**Prioridade: P3, endurecimento recomendado.**

`public/.htaccess:43-49` configura `nosniff`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy` e HSTS, mas não define CSP. Não encontrei `Content-Security-Policy` em outras configurações versionadas durante a busca. Uma CSP bem planejada reduz o impacto de certas falhas de injeção no navegador. Como o site integra recursos externos de pagamento e medição, a política precisa ser construída e validada com esses domínios antes de ser aplicada em modo de bloqueio.

**Ação:** inventariar scripts, frames e conexões externas usados na produção, iniciar com `Content-Security-Policy-Report-Only`, analisar violações e depois aplicar a política compatível com checkout, Supabase, Cielo, Mercado Pago e consentimento de medição.

## Controles positivos observados

- `VerifySupabaseGuest` valida o bearer token consultando Supabase Auth e exige e-mail confirmado antes de ações de conta.
- Acesso de proprietário depende de vínculo aprovado; administração usa listas de e-mails no backend e middleware próprio.
- Operações principais de checkout têm rate limits, e tokens de retomada são enviados em headers, armazenados cifrados no modelo e servidos com `Cache-Control: no-store`.
- Webhook Mercado Pago valida HMAC. A reconciliação consulta o pagamento no gateway em vez de confiar no estado declarado pelo navegador ou na notificação.
- Webhook Cielo em produção exige segredo configurado; cobranças reais dependem de várias flags de autorização.
- `.env.example` separa chaves públicas `VITE_*` de segredos server-side e configura `APP_DEBUG=false` no container de produção.
- O workflow de release concede `contents: read` por padrão e `packages: write` apenas ao job de publicação, depois dos gates de qualidade.

## Escopo e limitações

- Revisados os fluxos e arquivos de API, autenticação, checkout, pagamentos, proprietários/admin, configuração do container, headers, workflows, lockfiles e usos de armazenamento no navegador.
- O Graphify foi atualizado dentro da worktree temporária para mapear chamadas e componentes. Ele ajuda a navegar relações, mas não determina se uma vulnerabilidade é explorável.
- Os audits de dependências consultaram advisories remotos em 26/11/2026 e foram executados sobre os lockfiles, sem instalação ou atualização dos pacotes.
- `node_modules/` e `vendor/` não estavam presentes na worktree, por isso os testes, lint, build e verificações de runtime não foram executados.
- Não foi feito teste dinâmico, fuzzing, pentest, varredura de produção, inspeção de segredos em todo o histórico Git, nem revisão do ambiente Coolify/Supabase. Nenhuma credencial ou dado real foi acessado.
- A análise cobre o commit remoto indicado. A `main` da pasta de trabalho original estava sete commits atrás antes do fetch e não foi alterada.

## Próxima sequência recomendada

1. Corrigir e retestar as dependências apontadas por `composer audit` e `npm audit`.
2. Definir a prova de titularidade necessária para checkout de reserva existente antes de ligar a flag correspondente.
3. Restringir corpo e histórico do endpoint Sofia e rever limites de tráfego/custo.
4. Projetar e testar CSP em `Report-Only` no staging.
5. Em uma revisão separada, validar configuração e headers de staging, executar testes existentes e fazer testes dinâmicos autorizados com dados sintéticos.
