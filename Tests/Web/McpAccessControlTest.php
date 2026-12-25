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

namespace Plugin\Api44\Tests\Web;

use Eccube\Common\EccubeConfig;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Tests\Web\AbstractWebTestCase;
use League\Bundle\OAuth2ServerBundle\Entity\AccessToken;
use League\Bundle\OAuth2ServerBundle\Entity\Scope;
use League\Bundle\OAuth2ServerBundle\Manager\Doctrine\ClientManager;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope as ScopeValue;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/<admin>/mcp` の access_control (ApiCompilerPass が挿入) が「mcp read scope のどれか 1 つ」 を
 * 要求することを、 実際の Bearer トークンで検証する。
 */
class McpAccessControlTest extends AbstractWebTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // mcp_enabled は既定 OFF で、 OFF の間は認可の結果によらず 404 になる。
        self::getContainer()->get(BaseInfoRepository::class)->get()->setMcpEnabled(true);
        $this->entityManager->flush();
    }

    /**
     * @param string[] $scopes
     */
    #[DataProvider('scopeProvider')]
    public function testAccessRequiresAnyMcpReadScope(array $scopes, int $expectedStatusCode): void
    {
        $this->client->request(
            Request::METHOD_POST,
            '/'.self::getContainer()->getParameter('eccube_admin_route').'/mcp',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->newAccessToken($scopes),
            ],
            content: '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26","clientInfo":{"name":"t","version":"1"},"capabilities":{}}}',
        );

        self::assertSame($expectedStatusCode, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @return array<string, array{string[], int}>
     */
    public static function scopeProvider(): array
    {
        return [
            'product のみ' => [['mcp:product:read'], Response::HTTP_OK],
            'order のみ' => [['mcp:order:read'], Response::HTTP_OK],
            'customer のみ' => [['mcp:customer:read'], Response::HTTP_OK],
            'plugin のみ' => [['mcp:plugin:read'], Response::HTTP_OK],
            // トークンの利用者は admin なので、 ROLE_ADMIN だけでは通らないことの確認を兼ねる。
            'scope なし' => [[], Response::HTTP_FORBIDDEN],
            'mcp 以外の scope のみ' => [['read', 'write'], Response::HTTP_FORBIDDEN],
        ];
    }

    /**
     * @param string[] $scopes
     */
    private function newAccessToken(array $scopes): string
    {
        $identifier = hash('md5', random_bytes(16));

        $client = new Client('', $identifier, hash('sha512', random_bytes(32)));
        $client->setScopes(...array_map(static fn (string $s): ScopeValue => new ScopeValue($s), $scopes));
        self::getContainer()->get(ClientManager::class)->save($client);

        $accessToken = new AccessToken();
        $accessToken->setIdentifier($identifier);
        $accessToken->setClient(self::getContainer()->get(ClientRepositoryInterface::class)->getClientEntity($identifier));
        $accessToken->setExpiryDateTime(new \DateTimeImmutable('+1 day'));
        $accessToken->setUserIdentifier('admin');
        $accessToken->setPrivateKey(new CryptKey(self::getContainer()->get(EccubeConfig::class)->get('kernel.project_dir').'/app/PluginData/Api44/oauth/private.key'));
        foreach ($scopes as $s) {
            $scope = new Scope();
            $scope->setIdentifier($s);
            $accessToken->addScope($scope);
        }
        self::getContainer()->get(AccessTokenRepositoryInterface::class)->persistNewAccessToken($accessToken);

        return $accessToken->toString();
    }
}
