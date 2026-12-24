# Fase 1 — Redução de CPU e Memória RAM em Produção

Data: 2026-12-24

## Causa raiz identificada nos picos de 63% de CPU
1. **Loop infinito sem pausa em `docker/run-discovery.sh`**: quando a fila `discovery` estava vazia, `queue:work --once --stop-when-empty` saía imediatamente com código `0` (ignorando `--sleep=3`), e `case "$status" in 0) ;;` não possuía `sleep`, reiniciando o boot completo do Laravel várias vezes por segundo, 24h/dia.
2. **Ausência de configuração de OPcache e `php artisan optimize`**: cada requisição HTTP e cada tarefa agendada recompilava arquivos do framework a partir do disco.
3. **Apache `mpm_prefork` sem limites explícitos** e `queue:work` sem `--memory` / `--max-jobs`.
4. **Excesso de comandos de recuperação rodando a cada 1 minuto** em `routes/console.php`.

## Alterações aplicadas
- `docker/run-discovery.sh`: adicionado `sleep 5` no status `0` e trocado `--once` por `--stop-when-empty --max-jobs=25` (mantendo o `timeout 50s` de proteção).
- `docker/php-production.ini`: habilitado OPcache para web (`enable=1`, `enable_cli=0`, `memory_consumption=128`, `validate_timestamps=0`), `realpath_cache_size=4096K`, `memory_limit=256M`, `expose_php=Off`.
- `docker/apache-mpm.conf`: limitado `mpm_prefork` (`StartServers 2`, `MinSpareServers 2`, `MaxSpareServers 5`, `MaxRequestWorkers 25`, `MaxConnectionsPerChild 1000`).
- `Dockerfile`: copiadas as configurações `docker/php-production.ini` e `docker/apache-mpm.conf` para a imagem de runtime.
- `docker/run-migrations.sh`: adicionado `php artisan optimize` após `migrate --force` (com as variáveis de ambiente de runtime carregadas) e antes de liberar Apache/queue/scheduler/discovery.
- `docker/run-queue.sh`: adicionados `--memory=128 --max-jobs=500`.
- `routes/console.php`: rotinas de fallback/recuperação (`direct-booking:recover-reservations`, `direct-booking:recover-confirmation-emails`, `partner-checkout:recover-sandbox`, `WarmStaysOffers`) movidas de `everyMinute()` para `everyFiveMinutes()`, preservando webhooks e alertas de vendas em `everyMinute()`.
