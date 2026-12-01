<?php

namespace Tests\Feature;

use Tests\TestCase;

/** EA-1 O-04. */
class SecurityTxtTest extends TestCase
{
    public function test_security_txt_follows_rfc_9116(): void
    {
        $response = $this->get('/.well-known/security.txt')->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $body = $response->getContent();
        $this->assertMatchesRegularExpression('/^Contact: mailto:\S+@\S+$/m', $body);
        $this->assertMatchesRegularExpression('/^Expires: \d{4}-\d{2}-\d{2}T/m', $body);
        $this->assertStringContainsString('Canonical: '.url('/.well-known/security.txt'), $body);
        $this->assertNull($response->headers->get('Set-Cookie'), 'a public page sets no cookie');
    }
}
