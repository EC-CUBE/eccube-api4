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
use League\Bundle\OAuth2ServerBundle\Model\AuthorizationCode;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Service\DcrConnection;
use Plugin\Api44\Service\DcrConnectionService;

/**
 * DCR クライアントの接続の状態 (#202) を、 league の token と追跡レコードから正しく組み立てることを担保する。
 */
class DcrConnectionServiceTest extends EccubeTestCase
{
    private ?DcrConnectionService $service = null;
    private ?ClientManagerInterface $clientManager = null;
    private ?AccessTokenManagerInterface $accessTokenManager = null;
    private ?RefreshTokenManagerInterface $refreshTokenManager = null;
    private ?EntityManagerInterface $em = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = static::getContainer()->get(DcrConnectionService::class);
        $this->clientManager = static::getContainer()->get(ClientManagerInterface::class);
        $this->accessTokenManager = static::getContainer()->get(AccessTokenManagerInterface::class);
        $this->refreshTokenManager = static::getContainer()->get(RefreshTokenManagerInterface::class);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testConnectableWithLiveAccessToken(): void
    {
        $id = $this->registerDcrClient('dcrconn-access');
        $accessExpiry = new \DateTimeImmutable('+1 hour');
        $refreshExpiry = new \DateTimeImmutable('+30 days');
        $access = $this->issueAccessToken($id, 'at-1', $accessExpiry, false);
        $this->issueRefreshToken($access, 'rt-1', $refreshExpiry, false);

        $connection = $this->findConnection($id);

        $this->assertTrue($connection->isConnectable());
        $this->assertSame($accessExpiry->format('Y-m-d H:i:s'), $connection->accessTokenExpiry?->format('Y-m-d H:i:s'));
        $this->assertSame($refreshExpiry->format('Y-m-d H:i:s'), $connection->refreshTokenExpiry?->format('Y-m-d H:i:s'));
        $this->assertSame($refreshExpiry->format('Y-m-d H:i:s'), $connection->getConnectableUntil()?->format('Y-m-d H:i:s'), '遅いほうの期限まで接続できる');
    }

    public function testConnectableWithRefreshTokenOnly(): void
    {
        // アクセストークンが切れていても、 リフレッシュトークンがあれば AI クライアントは自動で取り直せる
        $id = $this->registerDcrClient('dcrconn-refresh');
        $access = $this->issueAccessToken($id, 'at-2', new \DateTimeImmutable('-1 hour'), false);
        $this->issueRefreshToken($access, 'rt-2', new \DateTimeImmutable('+10 days'), false);

        $connection = $this->findConnection($id);

        $this->assertTrue($connection->isConnectable());
        $this->assertNull($connection->accessTokenExpiry, '期限切れのアクセストークンは数えない');
        $this->assertNotNull($connection->refreshTokenExpiry);
    }

    public function testDisconnectedWhenTokensRevokedOrExpired(): void
    {
        $id = $this->registerDcrClient('dcrconn-dead');
        $access = $this->issueAccessToken($id, 'at-3', new \DateTimeImmutable('+1 hour'), true);
        $this->issueRefreshToken($access, 'rt-3', new \DateTimeImmutable('-1 day'), false);

        $connection = $this->findConnection($id);

        $this->assertFalse($connection->isConnectable());
        $this->assertNull($connection->getConnectableUntil());
        $this->assertSame([], $connection->scopes, '接続できないトークンのスコープは出さない');
    }

    public function testScopesComeFromUsableTokens(): void
    {
        // AI クライアントは client に登録されたスコープの一部だけを要求できるため、 表示はトークンのスコープから求める
        $id = $this->registerDcrClient('dcrconn-scope');
        $this->issueAccessToken($id, 'at-s1', new \DateTimeImmutable('+1 hour'), false, ['mcp:product:read', 'mcp:order:read']);
        // 期限切れでも、 使えるリフレッシュトークンから参照されていれば取り直したトークンが同じスコープを持つ
        $expired = $this->issueAccessToken($id, 'at-s2', new \DateTimeImmutable('-1 hour'), false, ['mcp:customer:read']);
        $this->issueRefreshToken($expired, 'rt-s2', new \DateTimeImmutable('+10 days'), false);
        // 失効したトークンのスコープは含めない
        $this->issueAccessToken($id, 'at-s3', new \DateTimeImmutable('+1 hour'), true, ['mcp:plugin:read']);

        $connection = $this->findConnection($id);

        $this->assertSame(['mcp:customer:read', 'mcp:order:read', 'mcp:product:read'], $connection->scopes);
    }

    public function testAuthorizedMemberIsResolved(): void
    {
        $member = $this->createMember();
        $id = $this->registerDcrClient('dcrconn-member');
        $record = $this->em->getRepository(DcrClient::class)->findOneBy(['clientIdentifier' => $id]);
        $record->setAuthorizedMemberId($member->getId());
        $record->setAuthorizedDate(new \DateTime());
        $this->em->flush();

        $connection = $this->findConnection($id);

        $this->assertSame($member->getId(), $connection->authorizedMember?->getId());
    }

    public function testDeletedMemberIsNotResolved(): void
    {
        // 管理者を削除しても一覧は表示できる (関連ではなく ID だけを持つため)
        $id = $this->registerDcrClient('dcrconn-nomember');
        $record = $this->em->getRepository(DcrClient::class)->findOneBy(['clientIdentifier' => $id]);
        $record->setAuthorizedMemberId(999999);
        $record->setAuthorizedDate(new \DateTime());
        $this->em->flush();

        $connection = $this->findConnection($id);

        $this->assertNull($connection->authorizedMember);
        $this->assertNotNull($connection->record->getAuthorizedDate());
    }

    public function testOrphanRecordIsExcluded(): void
    {
        // league client が別経路で消えた追跡レコードは一覧に出さない
        $record = new DcrClient();
        $record->setClientIdentifier('dcrconn-orphan');
        $record->setCreateDate(new \DateTime());
        $this->em->persist($record);
        $this->em->flush();

        $identifiers = array_map(
            static fn (DcrConnection $c): string => $c->client->getIdentifier(),
            $this->service->findForDisplay(new \DateTimeImmutable(), 1000)->connections,
        );

        $this->assertNotContains('dcrconn-orphan', $identifiers);
    }

    public function testIdleClientsAreLimitedButActiveOnesAreAlwaysShown(): void
    {
        // 公開エンドポイントで未許可の client を量産されても、 許可済み・接続可能な client は一覧から押し出されない
        $connected = $this->registerDcrClient('dcrconn-old-connected', 20);
        $access = $this->issueAccessToken($connected, 'at-old-connected', new \DateTimeImmutable('-1 hour'), false);
        $this->issueRefreshToken($access, 'rt-old-connected', new \DateTimeImmutable('+10 days'), false);
        $authorized = $this->registerDcrClient('dcrconn-old-authorized', 19);
        $this->em->createQuery('UPDATE '.DcrClient::class.' d SET d.authorizedDate = :date WHERE d.clientIdentifier = :id')
            ->setParameter('date', new \DateTime('-19 days'))
            ->setParameter('id', $authorized)
            ->execute();
        $this->em->clear();

        $idleOlder = $this->registerDcrClient('dcrconn-idle-older', 2);
        $idleNewer = $this->registerDcrClient('dcrconn-idle-newer', 1);
        $idleNewest = $this->registerDcrClient('dcrconn-idle-newest', 0);
        $this->em->clear();

        $list = $this->service->findForDisplay(new \DateTimeImmutable(), 1);
        $identifiers = array_map(static fn (DcrConnection $c): string => $c->client->getIdentifier(), $list->connections);

        $this->assertContains($connected, $identifiers, '有効なトークンを持つものは件数にかかわらず表示する');
        $this->assertContains($authorized, $identifiers, '許可済みのものは件数にかかわらず表示する');
        $this->assertContains($idleNewest, $identifiers, '未許可のものは新しい順に上限まで');
        $this->assertNotContains($idleNewer, $identifiers);
        $this->assertNotContains($idleOlder, $identifiers);
        $this->assertGreaterThanOrEqual(2, $list->hiddenCount, '表示しなかった未許可の件数を返す');
        $this->assertSame(
            array_values(array_filter($identifiers, static fn (string $id): bool => str_starts_with($id, 'dcrconn-'))),
            [$idleNewest, $authorized, $connected],
            '登録の新しい順に並べる',
        );
    }

    public function testRevokeTokensKeepsClientAndRevokesOnlyItsTokens(): void
    {
        $id = $this->registerDcrClient('dcrconn-revoke');
        $access = $this->issueAccessToken($id, 'at-revoke', new \DateTimeImmutable('+1 hour'), false);
        $this->issueRefreshToken($access, 'rt-revoke', new \DateTimeImmutable('+30 days'), false);
        $this->issueAuthorizationCode($id, 'code-revoke');

        $otherId = $this->registerDcrClient('dcrconn-other');
        $otherAccess = $this->issueAccessToken($otherId, 'at-other', new \DateTimeImmutable('+1 hour'), false);
        $this->issueRefreshToken($otherAccess, 'rt-other', new \DateTimeImmutable('+30 days'), false);

        $count = $this->service->revokeTokens($this->clientManager->find($id));
        $this->em->clear();

        $this->assertSame(2, $count, 'アクセス・リフレッシュトークンを 1 件ずつ失効');
        $this->assertNotNull($this->clientManager->find($id), 'client は削除しない');
        $this->assertTrue($this->accessTokenManager->find('at-revoke')->isRevoked());
        $this->assertTrue($this->refreshTokenManager->find('rt-revoke')->isRevoked());
        $this->assertNull($this->em->find(AuthorizationCode::class, 'code-revoke'), '未使用の認可コードも使えなくする');
        $this->assertFalse($this->findConnection($id)->isConnectable());

        $this->assertFalse($this->accessTokenManager->find('at-other')->isRevoked(), '他の client のトークンは失効しない');
        $this->assertFalse($this->refreshTokenManager->find('rt-other')->isRevoked());
    }

    private function findConnection(string $identifier): DcrConnection
    {
        foreach ($this->service->findForDisplay(new \DateTimeImmutable(), 1000)->connections as $connection) {
            if ($connection->client->getIdentifier() === $identifier) {
                return $connection;
            }
        }
        $this->fail('接続の状態が見つからない: '.$identifier);
    }

    private function registerDcrClient(string $identifier, int $ageDays = 0): string
    {
        $client = new Client('DCR:test', $identifier, null);
        $client->setActive(true);
        $client->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
        $client->setScopes(new Scope('mcp:product:read'));
        $this->clientManager->save($client);

        $record = new DcrClient();
        $record->setClientIdentifier($identifier);
        $record->setCreateDate(new \DateTime());
        $this->em->persist($record);
        $this->em->flush();

        // timestampable が persist 時に create_date を上書きするため、 DQL UPDATE で過去の登録時刻にする
        $this->em->createQuery(
            'UPDATE '.DcrClient::class.' d SET d.createDate = :date WHERE d.clientIdentifier = :id'
        )
            ->setParameter('date', (new \DateTime())->modify(sprintf('-%d days', $ageDays)))
            ->setParameter('id', $identifier)
            ->execute();

        return $identifier;
    }

    /**
     * @param list<string> $scopes
     */
    private function issueAccessToken(string $clientIdentifier, string $identifier, \DateTimeImmutable $expiry, bool $revoked, array $scopes = ['mcp:product:read']): AccessToken
    {
        $token = new AccessToken($identifier, $expiry, $this->clientManager->find($clientIdentifier), 'admin', array_map(static fn (string $scope): Scope => new Scope($scope), $scopes));
        if ($revoked) {
            $token->revoke();
        }
        $this->accessTokenManager->save($token);

        return $token;
    }

    private function issueRefreshToken(AccessToken $accessToken, string $identifier, \DateTimeImmutable $expiry, bool $revoked): void
    {
        $token = new RefreshToken($identifier, $expiry, $accessToken);
        if ($revoked) {
            $token->revoke();
        }
        $this->refreshTokenManager->save($token);
    }

    private function issueAuthorizationCode(string $clientIdentifier, string $identifier): void
    {
        $code = new AuthorizationCode($identifier, new \DateTimeImmutable('+10 minutes'), $this->clientManager->find($clientIdentifier), 'admin', [new Scope('mcp:product:read')]);
        $this->em->persist($code);
        $this->em->flush();
    }
}
