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

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Tests\EccubeTestCase;
use League\Bundle\OAuth2ServerBundle\Manager\AccessTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\RefreshTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Service\DcrConnection;
use Plugin\Api44\Service\DcrConnectionService;
use Plugin\Api44\Service\RefreshTokenPreservingAccessTokenManager;

/**
 * 期限切れのアクセストークンを削除しても、 まだ使えるリフレッシュトークンが client から辿れなくならないことを担保する (#202)。
 *
 * 辿れなくなると、 管理画面で接続中と表示できず、 トークンを失効しても失効されずに接続が続く。
 */
class RefreshTokenPreservingAccessTokenManagerTest extends EccubeTestCase
{
    private ?AccessTokenManagerInterface $accessTokenManager = null;
    private ?RefreshTokenManagerInterface $refreshTokenManager = null;
    private ?ClientManagerInterface $clientManager = null;
    private ?EntityManagerInterface $em = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accessTokenManager = static::getContainer()->get(AccessTokenManagerInterface::class);
        $this->refreshTokenManager = static::getContainer()->get(RefreshTokenManagerInterface::class);
        $this->clientManager = static::getContainer()->get(ClientManagerInterface::class);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testDecoratesLeagueManager(): void
    {
        // 管理画面のボタンと league:oauth2-server:clear-expired-tokens はどちらもこのインターフェースを使う
        $this->assertInstanceOf(RefreshTokenPreservingAccessTokenManager::class, $this->accessTokenManager);
    }

    public function testKeepsExpiredAccessTokenReferencedByLiveRefreshToken(): void
    {
        $client = $this->createOAuthClient('preserve-client');
        $this->issue($client, 'at-live-refresh', '-1 hour', 'rt-live', '+10 days', false);
        $this->issue($client, 'at-revoked-refresh', '-1 hour', 'rt-revoked', '+10 days', true);
        $this->issue($client, 'at-expired-refresh', '-2 days', 'rt-expired', '-1 day', false);
        $this->issue($client, 'at-no-refresh', '-1 hour', null, null, false);
        $this->issue($client, 'at-live', '+1 hour', null, null, false);

        $this->accessTokenManager->clearExpired();
        $this->em->clear();

        $this->assertNotNull($this->accessTokenManager->find('at-live-refresh'), '使えるリフレッシュトークンが参照するものは残す');
        // identifier は CHAR(80) のため、 DB から読み直すと末尾が空白で埋まる
        $this->assertSame('at-live-refresh', rtrim((string) $this->refreshTokenManager->find('rt-live')?->getAccessToken()?->getIdentifier()));
        $this->assertNull($this->accessTokenManager->find('at-revoked-refresh'));
        $this->assertNull($this->accessTokenManager->find('at-expired-refresh'));
        $this->assertNull($this->accessTokenManager->find('at-no-refresh'));
        $this->assertNotNull($this->accessTokenManager->find('at-live'), '期限内のものは消さない');
        $this->assertNull($this->refreshTokenManager->find('rt-revoked')?->getAccessToken(), '使えないリフレッシュトークンは league と同じく参照を外す');
    }

    public function testRevokeStillReachesRefreshTokenAfterClearingExpired(): void
    {
        // AI クライアントが 1 時間以上使われず、 その間に期限切れのトークンが削除されたあとでも、 接続を止められる
        $client = $this->createOAuthClient('preserve-dcr');
        $record = new DcrClient();
        $record->setClientIdentifier('preserve-dcr');
        $record->setCreateDate(new \DateTime());
        $this->em->persist($record);
        $this->em->flush();
        $this->issue($client, 'at-preserve-dcr', '-1 hour', 'rt-preserve-dcr', '+10 days', false);

        $this->accessTokenManager->clearExpired();
        $this->em->clear();

        /** @var DcrConnectionService $service */
        $service = static::getContainer()->get(DcrConnectionService::class);
        $connections = array_values(array_filter(
            $service->findForDisplay(new \DateTimeImmutable(), 1000)->connections,
            static fn (DcrConnection $c): bool => 'preserve-dcr' === $c->client->getIdentifier(),
        ));
        $this->assertCount(1, $connections);
        $this->assertTrue($connections[0]->isConnectable(), '接続可能と表示する');

        $service->revokeTokens($this->clientManager->find('preserve-dcr'));
        $this->em->clear();
        $this->assertTrue($this->refreshTokenManager->find('rt-preserve-dcr')->isRevoked(), 'リフレッシュトークンも失効される');
    }

    private function createOAuthClient(string $identifier): Client
    {
        $client = new Client('DCR:test', $identifier, null);
        $this->clientManager->save($client);

        return $client;
    }

    private function issue(Client $client, string $accessId, string $accessExpiry, ?string $refreshId, ?string $refreshExpiry, bool $refreshRevoked): void
    {
        $access = new AccessToken($accessId, new \DateTimeImmutable($accessExpiry), $client, 'admin', [new Scope('mcp:product:read')]);
        $this->accessTokenManager->save($access);
        if (null === $refreshId) {
            return;
        }
        $refresh = new RefreshToken($refreshId, new \DateTimeImmutable((string) $refreshExpiry), $access);
        if ($refreshRevoked) {
            $refresh->revoke();
        }
        $this->refreshTokenManager->save($refresh);
    }
}
