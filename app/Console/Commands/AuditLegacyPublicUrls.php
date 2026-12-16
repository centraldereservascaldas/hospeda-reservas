<?php

namespace App\Console\Commands;

use App\Services\LegacyPublicUrlResolver;
use App\Services\PublicPageRegistry;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AuditLegacyPublicUrls extends Command
{
    protected $signature = 'seo:audit-legacy-urls {file : CSV com a coluna origem} {--origin= : Origem canônica para a simulação}';

    protected $description = 'Avalia URLs públicas antigas contra o catálogo e as páginas locais';

    public function handle(LegacyPublicUrlResolver $urls, PublicPageRegistry $pages): int
    {
        $origin = $this->option('origin');
        if (is_string($origin)) {
            if (rtrim($origin, '/') !== config('legacy_redirects.canonical_origin')) {
                $this->error('A origem deve corresponder ao domínio canônico configurado.');

                return self::FAILURE;
            }
            config(['app.url' => rtrim($origin, '/')]);
        }

        if ($pages->origin() !== config('legacy_redirects.canonical_origin')) {
            $this->error('Configure APP_URL ou informe --origin com a origem canônica.');

            return self::FAILURE;
        }

        $file = (string) $this->argument('file');
        if (! is_file($file) || ! is_readable($file) || ($input = fopen($file, 'r')) === false) {
            $this->error('Arquivo CSV indisponível.');

            return self::FAILURE;
        }

        $header = fgetcsv($input, escape: '');
        $column = is_array($header) ? array_search('origem', array_map(fn ($value) => ltrim((string) $value, "\xEF\xBB\xBF"), $header), true) : false;
        if ($column === false) {
            fclose($input);
            $this->error('O CSV precisa conter a coluna origem.');

            return self::FAILURE;
        }

        $output = fopen('php://output', 'w');
        fputcsv($output, ['linha', 'origem_publica', 'resultado', 'destino'], escape: '');
        $line = 1;
        $unresolved = false;
        while (($row = fgetcsv($input, escape: '')) !== false) {
            $line++;
            $source = parse_url((string) ($row[$column] ?? ''));
            $host = mb_strtolower($source['host'] ?? '');
            $path = $source['path'] ?? '/';
            if (! in_array($source['scheme'] ?? '', ['http', 'https'], true)
                || ! in_array($host, config('legacy_redirects.hosts', []), true)
                || isset($source['user']) || isset($source['pass'])) {
                fputcsv($output, [$line, '', 'origem não identificada', ''], escape: '');
                $unresolved = true;

                continue;
            }

            try {
                $destination = $pages->origin().$urls->destination($path);
                $sourceUrl = $source['scheme'].'://'.$host.$path;
                if ($urls->partnerPath($path) !== null) {
                    $result = '302 navegação';
                } elseif ($destination === $pages->origin().'/s/homes') {
                    $result = $sourceUrl === $destination ? 'manter sem indexação' : '302 navegação';
                } else {
                    $result = $sourceUrl === $destination ? 'manter' : '301 local';
                }
                fputcsv($output, [$line, $sourceUrl, $result, $destination], escape: '');
            } catch (HttpExceptionInterface $exception) {
                $status = $exception->getStatusCode();
                $publicSource = preg_match('~^/(?:pt/(?:apartment|building|apartments|page)(?:/[a-zA-Z0-9_-]{1,200}){1,2}|apartamento/[a-zA-Z0-9_-]{1,80}(?:/[a-zA-Z0-9_-]{1,200})?)/?$~D', $path) === 1
                    ? $source['scheme'].'://'.$host.$path : '';
                fputcsv($output, [$line, $publicSource, $status === 503 ? 'catálogo ou documento indisponível' : 'sem equivalência pública confirmada', ''], escape: '');
                $unresolved = true;
            }
        }
        fclose($input);
        fclose($output);

        return $unresolved ? self::FAILURE : self::SUCCESS;
    }
}
