<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TrustedProxyTest extends WebTestCase
{
    public function testOnlyTheConfiguredProxyCanForwardTheClientIpAndScheme(): void
    {
        $client = static::createClient();

        $client->request('GET', '/health', server: [
            'REMOTE_ADDR' => '10.0.0.8',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('203.0.113.9', $client->getRequest()->getClientIp());
        self::assertSame('https', $client->getRequest()->getScheme());

        $client->request('GET', '/health', server: [
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('203.0.113.7', $client->getRequest()->getClientIp());
        self::assertSame('http', $client->getRequest()->getScheme());

        $client->request('GET', '/health', server: [
            'REMOTE_ADDR' => '10.0.0.9',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('10.0.0.9', $client->getRequest()->getClientIp());
        self::assertSame('http', $client->getRequest()->getScheme());
    }
}
