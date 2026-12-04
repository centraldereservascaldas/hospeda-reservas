# Checklist de reorganização do repositório

Base inicial: `6f773c5a1451f0c925d3b79eb15898d6435242d5`. Branch: `codex/organizacao-repositorio-20261203`.

## Regras de execução

- [ ] Confirmar worktree, branch, estado Git e alterações concorrentes antes de cada etapa.
- [ ] Preservar contratos públicos, dados, autenticação, acessibilidade e comportamento de navegação.
- [ ] Delimitar responsável, arquivos, consumidores, invariantes e validação antes de cada mudança.
- [ ] Usar subagentes Luna exclusivamente para implementar código; coordenador revisa e integra.
- [ ] Executar verificações proporcionais e revisar diff antes de cada commit coerente.
- [ ] Manter registro de falhas preexistentes, decisões, pendências e validações.
- [ ] Não acessar serviços reais, dados de clientes ou produção durante verificações locais.

## Inventário e linha de base

- [ ] Mapear pontos de entrada React, Astro, Laravel e Express e seus limites de execução.
- [ ] Mapear rotas, contratos de API, consumidores, configuração e caminhos fixos de integração.
- [ ] Inspecionar scripts de build e testes e seus efeitos antes de executá-los.
- [ ] Registrar baseline local segura e falhas existentes para cada área trabalhada.
- [ ] Conferir trabalho paralelo e compatibilidade da base antes de alterar checkout e pagamentos.

## Frontend e navegação

- [ ] Mapear estado, `pushState`, `replaceState`, `popstate`, metadados e propriedade de cada transição.
- [ ] Preservar voltar e avançar, query, hash, foco, diálogos e recuperação de checkout.
- [ ] Identificar responsabilidades coesas em App, roteador, overlays, hooks e serviços.
- [ ] Organizar uma jornada por vez, migrando consumidores e removendo caminhos substituídos.
- [ ] Revisar carregamento, erro, vazio, sucesso, teclado e acessibilidade nas jornadas alteradas.
- [ ] Preservar build Astro, manifesto do blog, sitemap e publicação de conteúdo.

## Backend e integração

- [ ] Mapear contratos Laravel e Express e preservar compatibilidade ainda necessária.
- [ ] Mapear limites de transação, ordem de bloqueios, idempotência, jobs e reconciliação.
- [ ] Antes de alterar pagamentos, estabelecer validação representativa de concorrência PostgreSQL e falhas de fila.
- [ ] Preservar dados históricos, credenciais, autorização e contratos de provedores.
- [ ] Manter arquivos de integração e submódulos acessíveis aos consumidores existentes.

## Convergência e entrega

- [ ] Verificar imports, exports, testes, fixtures, flags e documentação após cada movimento.
- [ ] Atualizar descoberta de testes e listas de formatação quando caminhos mudarem.
- [ ] Remover código substituído somente após verificar consumidores e compatibilidade.
- [ ] Executar gates locais aplicáveis ao conjunto final e revisar segurança e ciclos de vida.
- [ ] Revisar histórico, diff acumulado e estado da branch; registrar limitações.
- [ ] Fazer push da branch autorizada após validação; não fazer merge ou deploy.
