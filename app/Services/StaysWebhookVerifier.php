<?php

namespace App\Services;

use JsonException;
use stdClass;

class StaysWebhookVerifier
{
    /** @return array{action: string, timestamp: string, payload: stdClass}|null */
    public function verify(string $body, ?string $clientId, ?string $signature, string $expectedClientId, string $publicKey): ?array
    {
        if (strlen($body) > 262144 || $body === '' || $expectedClientId === '' || $publicKey === ''
            || ! is_string($clientId) || ! hash_equals($expectedClientId, $clientId)
            || ! is_string($signature) || strlen($signature) > 8192) {
            return null;
        }
        $signatureBytes = base64_decode($signature, true);
        if (! is_string($signatureBytes) || $signatureBytes === '') {
            return null;
        }
        try {
            $message = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            if (! $message instanceof stdClass || ! is_string($message->action ?? null)
                || ! is_string($message->_dt ?? null) || ! ($message->payload ?? null) instanceof stdClass) {
                return null;
            }
            $canonical = json_encode((object) [
                'action' => $message->action, '_dt' => $message->_dt, 'payload' => $message->payload,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        } catch (JsonException) {
            return null;
        }
        $key = openssl_pkey_get_public($publicKey);
        if ($key === false || (openssl_verify($body, $signatureBytes, $key, OPENSSL_ALGO_SHA256) !== 1
            && openssl_verify($canonical, $signatureBytes, $key, OPENSSL_ALGO_SHA256) !== 1)) {
            return null;
        }

        return ['action' => $message->action, 'timestamp' => $message->_dt, 'payload' => $message->payload];
    }
}
