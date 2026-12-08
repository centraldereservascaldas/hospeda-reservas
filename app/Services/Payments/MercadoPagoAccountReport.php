<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class MercadoPagoAccountReport
{
    private const COLUMNS = [
        'SOURCE_ID', 'EXTERNAL_REFERENCE', 'TRANSACTION_TYPE', 'TRANSACTION_AMOUNT', 'TRANSACTION_CURRENCY',
        'TRANSACTION_DATE', 'FEE_AMOUNT', 'SETTLEMENT_NET_AMOUNT', 'SETTLEMENT_CURRENCY', 'SETTLEMENT_DATE',
    ];

    /** @return array{state: string, report?: array<string, mixed>, movements?: list<array<string, string>>} */
    public function latest(): array
    {
        $token = config('services.mercadopago_site_pix.access_token') ?: config('services.mercadopago.access_token');
        if (! is_string($token) || trim($token) === '') {
            return ['state' => 'unconfigured'];
        }

        return Cache::remember('hospeda-money-report:'.hash('sha256', $token), now()->addMinutes(5), fn (): array => $this->read($token));
    }

    /** @return array{state: string, report?: array<string, mixed>, movements?: list<array<string, string>>} */
    private function read(string $token): array
    {
        try {
            $request = $this->request($token);
            $search = $request->acceptJson()->get('search', ['format' => 'CSV', 'currency_id' => 'BRL', 'limit' => 10]);
            if (! $search->successful() || ! is_array($search->json('results'))) {
                return ['state' => 'unavailable'];
            }
            $report = collect($search->json('results'))->first(fn (mixed $item): bool => is_array($item)
                && ($item['status'] ?? null) === 'processed' && is_string($item['file_name'] ?? null)
                && preg_match('/^[A-Za-z0-9_-]{1,150}\.csv$/Di', $item['file_name']) === 1);
            if ($report === null) {
                return ['state' => 'empty'];
            }
            $response = $this->request($token)->get(rawurlencode($report['file_name']));
            if (! $response->successful() || strlen($response->body()) > 5_000_000) {
                return ['state' => 'unavailable'];
            }
            $movements = $this->parse($response->body());
            if ($movements === null) {
                return ['state' => 'unsupported'];
            }

            return [
                'state' => 'ready',
                'report' => ['from' => $report['begin_date'] ?? null, 'to' => $report['end_date'] ?? null, 'generatedAt' => $report['date_created'] ?? null],
                'movements' => $movements,
            ];
        } catch (ConnectionException) {
            return ['state' => 'unavailable'];
        }
    }

    private function request(string $token): PendingRequest
    {
        return Http::baseUrl('https://api.mercadopago.com/v1/account/settlement_report')
            ->withoutRedirecting()->withToken($token)->connectTimeout(3)->timeout(8);
    }

    /** @return list<array<string, string>>|null */
    private function parse(string $contents): ?array
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            return null;
        }

        try {
            fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents);
            rewind($stream);
            $head = fgets($stream) ?: '';
            $separator = str_contains($head, ';') ? ';' : ',';
            rewind($stream);
            $header = fgetcsv($stream, separator: $separator, escape: '');
            if ($header === false || array_diff(['TRANSACTION_TYPE', 'SETTLEMENT_NET_AMOUNT', 'SETTLEMENT_CURRENCY'], $header) !== []) {
                return null;
            }
            $indices = array_intersect_key(array_flip($header), array_flip(self::COLUMNS));
            $rows = [];
            while (($fields = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
                $row = [];
                foreach ($indices as $name => $index) {
                    $row[$name] = mb_substr(trim((string) ($fields[$index] ?? '')), 0, 100);
                }
                if (($row['TRANSACTION_TYPE'] ?? '') !== '') {
                    $rows[] = $row;
                }
                if (count($rows) > 10000) {
                    return null;
                }
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }
}
