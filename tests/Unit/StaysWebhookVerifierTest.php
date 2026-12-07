<?php

namespace Tests\Unit;

use App\Services\StaysWebhookVerifier;
use PHPUnit\Framework\TestCase;

class StaysWebhookVerifierTest extends TestCase
{
    public function test_exact_signed_body_preserves_javascript_number_serialization(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $public = openssl_pkey_get_details($key)['key'];
        $body = '{"action":"reservation.modified","_dt":"2026-12-04T12:00:00.000Z","payload":{"_id":"123","amount":1e-7}}';
        $this->assertTrue(openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256));
        $this->assertNotNull((new StaysWebhookVerifier)->verify($body, 'client', base64_encode($signature), 'client', $public));
    }

    public function test_signed_envelope_is_verified_and_tampering_is_rejected(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $public = openssl_pkey_get_details($key)['key'];
        $canonical = '{"action":"reservation.canceled","_dt":"2026-12-04T12:00:00.000Z","payload":{"_id":"123","name":"Caldas / Goiás","total":100.5}}';
        $this->assertTrue(openssl_sign($canonical, $signature, $key, OPENSSL_ALGO_SHA256));
        $verifier = new StaysWebhookVerifier;
        $body = '{ "payload": {"_id":"123", "name":"Caldas / Goiás", "total":100.5}, "_dt":"2026-12-04T12:00:00.000Z", "action":"reservation.canceled" }';

        $this->assertSame('reservation.canceled', $verifier->verify($body, 'client', base64_encode($signature), 'client', $public)['action']);
        $this->assertNull($verifier->verify(str_replace('100.5', '101.5', $body), 'client', base64_encode($signature), 'client', $public));
        $this->assertNull($verifier->verify($body, 'other', base64_encode($signature), 'client', $public));
        $this->assertNull($verifier->verify($body, 'client', 'invalid!', 'client', $public));
        $this->assertNull($verifier->verify($body, 'client', base64_encode($signature), 'client', ''));
        $this->assertNull($verifier->verify('not json', 'client', base64_encode($signature), 'client', $public));
    }
}
