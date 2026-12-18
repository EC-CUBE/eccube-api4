<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Plugin\Api44\Tests\Service;

use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Service\DcrConnection;

/**
 * 管理画面でリダイレクト URI のホストを省略せずに出せることを担保する (#202)。
 */
final class DcrConnectionTest extends TestCase
{
    /**
     * @param array{host: string, rest: string, full: string} $expected
     */
    #[DataProvider('redirectUriProvider')]
    public function testGetRedirectUriParts(string $uri, array $expected): void
    {
        $this->assertSame([$expected], $this->createConnection([$uri])->getRedirectUriParts());
    }

    /**
     * @return array<string, array{string, array{host: string, rest: string, full: string}}>
     */
    public static function redirectUriProvider(): array
    {
        return [
            'https はスキームを省く' => [
                'https://claude.ai/api/mcp/auth_callback',
                ['host' => 'claude.ai', 'rest' => '/api/mcp/auth_callback', 'full' => 'https://claude.ai/api/mcp/auth_callback'],
            ],
            'パスでホストを装っても、 ホストは本当のホストになる' => [
                'https://evil.example/claude.ai/api/mcp/auth_callback',
                ['host' => 'evil.example', 'rest' => '/claude.ai/api/mcp/auth_callback', 'full' => 'https://evil.example/claude.ai/api/mcp/auth_callback'],
            ],
            'http はスキームを残し、 ポートもホストに含める' => [
                'http://127.0.0.1:33418/callback',
                ['host' => 'http://127.0.0.1:33418', 'rest' => '/callback', 'full' => 'http://127.0.0.1:33418/callback'],
            ],
            // /register は https と loopback 宛ての http しか受け付けないため、 現状 DCR では入らない。 他の経路で入った場合の備え
            'カスタムスキームを残す' => [
                'cursor://anysphere.cursor-mcp/oauth/callback',
                ['host' => 'cursor://anysphere.cursor-mcp', 'rest' => '/oauth/callback', 'full' => 'cursor://anysphere.cursor-mcp/oauth/callback'],
            ],
            'クエリはそれ以降に含める' => [
                'https://example.com/cb?a=1&b=2',
                ['host' => 'example.com', 'rest' => '/cb?a=1&b=2', 'full' => 'https://example.com/cb?a=1&b=2'],
            ],
            'パスが無ければそれ以降は空' => [
                'https://example.com',
                ['host' => 'example.com', 'rest' => '', 'full' => 'https://example.com'],
            ],
        ];
    }

    public function testGetRedirectUriPartsKeepsAllUris(): void
    {
        $parts = $this->createConnection(['https://claude.ai/a', 'https://example.com/b'])->getRedirectUriParts();

        $this->assertSame(['claude.ai', 'example.com'], array_column($parts, 'host'));
    }

    /**
     * @param list<string> $uris
     */
    private function createConnection(array $uris): DcrConnection
    {
        $client = new Client('DCR:Claude', 'dcr-connection-test', null);
        $client->setRedirectUris(...array_map(static fn (string $uri): RedirectUri => new RedirectUri($uri), $uris));

        return new DcrConnection(new DcrClient(), $client, null, null, null);
    }
}
