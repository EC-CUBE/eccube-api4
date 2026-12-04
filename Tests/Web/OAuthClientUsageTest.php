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

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\BaseInfo;
use Eccube\Tests\Web\AbstractWebTestCase;
use League\Bundle\OAuth2ServerBundle\Entity\AccessToken;
use League\Bundle\OAuth2ServerBundle\Entity\Scope;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Repository\DcrClientRepository;
use Plugin\Api44\Repository\McpTokenRepository;
use Plugin\Api44\Service\McpTokenService;

/**
 * アクセストークンで認証されたときに DCR クライアントと手動発行の MCP トークンの最終利用日時を記録することを担保する (#202)。
 */
class OAuthClientUsageTest extends AbstractWebTestCase
{
    public function testLastUsedDateIsRecordedOnBearerAuthentication(): void
    {
        $identifier = $this->createDcrClient('read');

        $this->client->request('POST', $this->generateUrl('api'), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->newAccessToken($identifier, 'read'),
        ], (string) json_encode(['query' => '{ product(id:1) { id } }']));
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->entityManager->clear();
        $record = static::getContainer()->get(DcrClientRepository::class)->findOneBy(['clientIdentifier' => $identifier]);
        $this->assertNotNull($record->getLastUsedDate());
        $this->assertEqualsWithDelta(time(), $record->getLastUsedDate()->getTimestamp(), 60);
    }

    public function testLastUsedDateIsRecordedOnMcpRequest(): void
    {
        // Issue の主対象である MCP サーバ (mcp firewall) 経由でも記録する
        $this->enableMcp();

        $identifier = $this->createDcrClient('mcp:product:read');

        $this->requestMcpInitialize($this->newAccessToken($identifier, 'mcp:product:read'));

        $this->entityManager->clear();
        $record = static::getContainer()->get(DcrClientRepository::class)->findOneBy(['clientIdentifier' => $identifier]);
        $this->assertNotNull($record->getLastUsedDate());
    }

    public function testLastUsedDateIsRecordedForManuallyIssuedMcpToken(): void
    {
        // 手動発行のトークンは内部 client を共有するため、 client ではなくトークン単位で記録する
        $this->enableMcp();
        $mcpTokenService = static::getContainer()->get(McpTokenService::class);
        $used = $mcpTokenService->issue($this->createMember(), 'used', ['mcp:product:read'], 30);
        $mcpTokenService->issue($this->createMember(), 'unused', ['mcp:product:read'], 30);

        $this->requestMcpInitialize($used);

        $this->entityManager->clear();
        $repository = static::getContainer()->get(McpTokenRepository::class);
        $this->assertNotNull($repository->findOneBy(['label' => 'used'])->getLastUsedDate());
        $this->assertNull($repository->findOneBy(['label' => 'unused'])->getLastUsedDate(), '同じ client の別のトークンには記録しない');
    }

    public function testRequestSucceedsEvenIfRecordingFails(): void
    {
        // 記録の UPDATE を実際に失敗させても、 API のリクエストは成立する (PostgreSQL のトランザクション中断が波及しない)。
        // MySQL は DDL が暗黙にコミットされ、 テストのトランザクションで巻き戻せないため PostgreSQL に限る
        $connection = $this->entityManager->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('PostgreSQL のみ');
        }
        $identifier = $this->createDcrClient('read');
        $connection->executeStatement('ALTER TABLE plg_api_dcr_client RENAME COLUMN last_used_date TO last_used_date_renamed');

        $this->client->request('POST', $this->generateUrl('api'), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->newAccessToken($identifier, 'read'),
        ], (string) json_encode(['query' => '{ product(id:1) { id } }']));

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayNotHasKey('errors', $payload, '後続のクエリが失敗しない');
        $this->assertSame('1', (string) $payload['data']['product']['id']);
    }

    public function testUnauthenticatedRequestIsNotRecorded(): void
    {
        $identifier = hash('md5', random_bytes(16));
        $record = new DcrClient();
        $record->setClientIdentifier($identifier);
        $record->setCreateDate(new \DateTime());
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        $this->client->request('POST', $this->generateUrl('api'), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer invalid',
        ], (string) json_encode(['query' => '{ product(id:1) { id } }']));
        $this->assertSame(401, $this->client->getResponse()->getStatusCode());

        $this->entityManager->clear();
        $record = static::getContainer()->get(DcrClientRepository::class)->findOneBy(['clientIdentifier' => $identifier]);
        $this->assertNull($record->getLastUsedDate());
    }

    private function enableMcp(): void
    {
        $baseInfo = $this->entityManager->getRepository(BaseInfo::class)->get();
        $baseInfo->setMcpEnabled(true);
        $this->entityManager->flush();
    }

    private function requestMcpInitialize(string $bearer): void
    {
        $this->client->request('POST', '/'.static::getContainer()->getParameter('eccube_admin_route').'/mcp', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$bearer,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ], (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']],
        ]));
        $this->assertNotSame(401, $this->client->getResponse()->getStatusCode(), 'Bearer 認証が通る');
    }

    private function createDcrClient(string $scope): string
    {
        $identifier = hash('md5', random_bytes(16));
        $client = new Client('DCR:test', $identifier, null);
        $client->setScopes(new \League\Bundle\OAuth2ServerBundle\ValueObject\Scope($scope));
        static::getContainer()->get(ClientManagerInterface::class)->save($client);

        $record = new DcrClient();
        $record->setClientIdentifier($identifier);
        $record->setCreateDate(new \DateTime());
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        return $identifier;
    }

    private function newAccessToken(string $clientIdentifier, string $scopeIdentifier): string
    {
        $clientEntity = static::getContainer()->get(ClientRepositoryInterface::class)->getClientEntity($clientIdentifier);

        $accessToken = new AccessToken();
        $accessToken->setIdentifier(hash('md5', random_bytes(16)));
        $accessToken->setClient($clientEntity);
        $accessToken->setExpiryDateTime(new \DateTimeImmutable('+1 days'));
        $accessToken->setUserIdentifier('admin');
        $accessToken->setPrivateKey(new CryptKey(static::getContainer()->get(EccubeConfig::class)->get('kernel.project_dir').'/app/PluginData/Api44/oauth/private.key'));
        $accessToken->initJwtConfiguration();
        $scope = new Scope();
        $scope->setIdentifier($scopeIdentifier);
        $accessToken->addScope($scope);
        static::getContainer()->get(AccessTokenRepositoryInterface::class)->persistNewAccessToken($accessToken);

        return $accessToken->toString();
    }
}
