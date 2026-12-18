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

namespace Plugin\Api44\Tests\Web\Admin;

use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use League\Bundle\OAuth2ServerBundle\Manager\AccessTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\RefreshTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Plugin\Api44\Controller\Admin\OAuthController;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Entity\McpToken;
use Plugin\Api44\Service\DcrClientCleaner;
use Plugin\Api44\Service\McpTokenService;

/**
 * 管理画面で DCR クライアントの接続の状態を確かめ、 止め、 整理できることを担保する (#202)。
 */
class DcrConnectionControllerTest extends AbstractAdminWebTestCase
{
    private ?ClientManagerInterface $clientManager = null;
    private ?AccessTokenManagerInterface $accessTokenManager = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->clientManager = static::getContainer()->get(ClientManagerInterface::class);
        $this->accessTokenManager = static::getContainer()->get(AccessTokenManagerInterface::class);
    }

    public function testIndexShowsDcrClientsSeparately(): void
    {
        $member = $this->createMember();
        $connected = $this->registerDcrClient('dcrweb-connected', 'DCR:Claude', redirectUris: ['https://claude.ai/api/mcp/auth_callback', 'https://example.com/callback?a=1&b=2']);
        $this->issueAccessToken($connected, 'at-dcrweb-connected', new \DateTimeImmutable('+1 hour'));
        $this->entityManager->createQuery(
            'UPDATE '.DcrClient::class.' d SET d.authorizedMemberId = :member, d.authorizedDate = :date, d.lastUsedDate = :used WHERE d.clientIdentifier = :id'
        )
            ->setParameter('member', $member->getId())
            ->setParameter('date', new \DateTime('2026-12-01 09:00:00'))
            ->setParameter('used', new \DateTime('2026-12-01 09:30:00'))
            ->setParameter('id', $connected)
            ->execute();
        // DQL UPDATE は読み込み済みのエンティティに反映されないため、 画面が DB から読み直すようにする
        $this->entityManager->clear();
        $this->registerDcrClient('dcrweb-idle', 'DCR:Claude');

        $manual = new Client('Manual client', 'dcrweb-manual', 'secret');
        $this->clientManager->save($manual);

        $crawler = $this->client->request('GET', $this->generateUrl('admin_api_oauth'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $connectedRow = $crawler->filter('#mcp-connections #dcr-client-dcrweb-connected');
        $this->assertCount(1, $connectedRow);
        $this->assertStringContainsString('接続可能', $connectedRow->text());
        $this->assertStringContainsString($member->getName(), $connectedRow->text(), '許可した管理者');
        $this->assertStringContainsString('2026-12-01 09:00', $connectedRow->text(), '許可した日時');
        $this->assertStringContainsString('2026-12-01 09:30', $connectedRow->text(), '最終利用日時');
        $this->assertStringContainsString('mcp:product:read', $connectedRow->text(), 'トークンのスコープ');
        $this->assertCount(1, $connectedRow->filter('.action-revoke'), '接続可能ならトークンを失効できる');
        // クライアント名は誰でも決められるため、 リダイレクト URI で本物かを見分けられるようにする
        $redirectUris = $connectedRow->filter('.redirect-uri');
        $this->assertCount(2, $redirectUris, '複数あればすべて出す');
        $this->assertSame('claude.ai', $redirectUris->eq(0)->filter('.redirect-uri-host')->text(), 'ホストは省略せずに出す');
        $this->assertSame('/api/mcp/auth_callback', $redirectUris->eq(0)->filter('.redirect-uri-rest')->text());
        $this->assertSame('リダイレクトURI: https://claude.ai/api/mcp/auth_callback', $redirectUris->eq(0)->attr('title'), 'マウスオーバーで全文を見られる');
        $this->assertSame('/callback?a=1&b=2', $redirectUris->eq(1)->filter('.redirect-uri-rest')->text());
        $this->assertStringContainsString('/callback?a=1&amp;b=2', $redirectUris->eq(1)->html(), 'エスケープして出す');

        $idleRow = $crawler->filter('#mcp-connections #dcr-client-dcrweb-idle');
        $this->assertStringContainsString('未接続', $idleRow->text());
        $this->assertStringContainsString('リダイレクトURI: -', $idleRow->text(), 'リダイレクト URI が無いことを明示する');
        $this->assertCount(0, $idleRow->filter('.action-revoke'));

        // DCR クライアントは一般の API クライアント一覧に重ねて出さない
        $this->assertCount(0, $crawler->filter('#client-dcrweb-connected'));
        $this->assertCount(1, $crawler->filter('#client-dcrweb-manual'));
    }

    public function testIndexShowsManualTokensAndOAuthConnectionsInOneTable(): void
    {
        // 手動発行のトークンと OAuth の接続を 1 つの表に並べ、 発行方法の列で見分ける
        $member = $this->createMember();
        $this->registerDcrClient('mcpweb-oauth', 'DCR:Claude');
        $mcpTokenService = static::getContainer()->get(McpTokenService::class);
        $mcpTokenService->issue($member, 'mcpweb-active', ['mcp:order:read'], 30);
        $mcpTokenService->issue($member, 'mcpweb-expired', ['mcp:product:read'], 30);
        $this->entityManager->createQuery(
            'UPDATE '.McpToken::class.' t SET t.expireDate = :expired, t.lastUsedDate = :used WHERE t.label = :label'
        )
            ->setParameter('expired', new \DateTime('-1 day'))
            ->setParameter('used', new \DateTime('2026-12-01 10:15'))
            ->setParameter('label', 'mcpweb-expired')
            ->execute();
        $this->entityManager->clear();

        $crawler = $this->client->request('GET', $this->generateUrl('admin_api_oauth'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $rows = $crawler->filter('#mcp-connections tbody tr');
        $rowIds = $rows->each(static fn ($tr): string => (string) $tr->attr('id'));
        $oauthIndex = array_search('dcr-client-mcpweb-oauth', $rowIds, true);
        $this->assertNotFalse($oauthIndex, 'OAuth の接続が同じ表にある');
        $this->assertStringContainsString('OAuth', $rows->eq($oauthIndex)->filter('td')->eq(1)->text());

        $active = $crawler->filter('#mcp-connections tbody tr')->reduce(static fn ($tr): bool => str_contains($tr->text(), 'mcpweb-active'));
        $this->assertCount(1, $active);
        $this->assertStringContainsString('手動発行', $active->filter('td')->eq(1)->text(), '発行方法');
        $this->assertLessThan($oauthIndex, array_search($active->attr('id'), $rowIds, true), '手動発行の行を先に並べる');
        $this->assertStringContainsString('mcp:order:read', $active->text());
        $this->assertStringContainsString('接続可能', $active->text());
        $this->assertStringContainsString($member->getName(), $active->text(), '発行した管理者を名前で出す');

        $expired = $crawler->filter('#mcp-connections tbody tr')->reduce(static fn ($tr): bool => str_contains($tr->text(), 'mcpweb-expired'));
        $this->assertStringContainsString('期限切れ', $expired->text());
        $this->assertStringContainsString('2026-12-01 10:15', $expired->text(), '最終利用日時');
    }

    public function testRevokeTokensKeepsClient(): void
    {
        $id = $this->registerDcrClient('dcrweb-revoke', 'DCR:Claude');
        $this->issueAccessToken($id, 'at-dcrweb-revoke', new \DateTimeImmutable('+1 hour'));

        $this->client->request('DELETE', $this->generateUrl('admin_api_oauth_dcr_revoke_tokens', ['identifier' => $id]));

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_api_oauth')));
        $this->entityManager->clear();
        $this->assertTrue($this->accessTokenManager->find('at-dcrweb-revoke')->isRevoked());
        $this->assertNotNull($this->clientManager->find($id), 'client は残る');

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('1 件失効しました', $crawler->filter('div.alert-success')->text());
    }

    public function testRevokeTokensRejectsNonDcrClient(): void
    {
        // 手動登録の API クライアントは本機能の対象外 (トークンを失効させない)
        $client = new Client('Manual client', 'dcrweb-manual-revoke', 'secret');
        $this->clientManager->save($client);
        $this->issueAccessToken('dcrweb-manual-revoke', 'at-dcrweb-manual', new \DateTimeImmutable('+1 hour'));

        $this->client->request('DELETE', $this->generateUrl('admin_api_oauth_dcr_revoke_tokens', ['identifier' => 'dcrweb-manual-revoke']));

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_api_oauth')));
        $this->entityManager->clear();
        $this->assertFalse($this->accessTokenManager->find('at-dcrweb-manual')->isRevoked());
    }

    public function testDeleteRemovesTrackingRecordAndTokens(): void
    {
        $id = $this->registerDcrClient('dcrweb-delete', 'DCR:Claude');
        $this->issueAccessToken($id, 'at-dcrweb-delete', new \DateTimeImmutable('+1 hour'));
        $refreshTokenManager = static::getContainer()->get(RefreshTokenManagerInterface::class);
        $refreshTokenManager->save(new RefreshToken('rt-dcrweb-delete', new \DateTimeImmutable('+30 days'), $this->accessTokenManager->find('at-dcrweb-delete')));

        $this->client->request('DELETE', $this->generateUrl('admin_api_oauth_delete', ['identifier' => $id]));

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_api_oauth')));
        $this->entityManager->clear();
        $this->assertNull($this->clientManager->find($id));
        $this->assertNull(
            $this->entityManager->getRepository(DcrClient::class)->findOneBy(['clientIdentifier' => $id]),
            '追跡レコードも消す',
        );
        $this->assertNull($refreshTokenManager->find('rt-dcrweb-delete'), 'リフレッシュトークンの行を孤立させない');
    }

    public function testCleanupRemovesOnlyAbandonedClients(): void
    {
        $abandoned = $this->registerDcrClient('dcrweb-abandoned', 'DCR:Claude', DcrClientCleaner::DEFAULT_GRACE_DAYS + 1);
        $recent = $this->registerDcrClient('dcrweb-recent', 'DCR:Claude');
        $active = $this->registerDcrClient('dcrweb-active', 'DCR:Claude', DcrClientCleaner::DEFAULT_GRACE_DAYS + 1);
        $this->issueAccessToken($active, 'at-dcrweb-active', new \DateTimeImmutable('+1 hour'));

        $this->client->request('DELETE', $this->generateUrl('admin_api_oauth_dcr_cleanup'));

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_api_oauth')));
        $this->entityManager->clear();
        $this->assertNull($this->clientManager->find($abandoned));
        $this->assertNotNull($this->clientManager->find($recent), '登録から日が浅いものは残す');
        $this->assertNotNull($this->clientManager->find($active), '有効なトークンを持つものは残す');
    }

    public function testCleanupRejectsGet(): void
    {
        $this->client->request('GET', $this->generateUrl('admin_api_oauth_dcr_cleanup'));

        $this->assertSame(405, $this->client->getResponse()->getStatusCode());
    }

    public function testRevokeTokensRejectsGet(): void
    {
        $id = $this->registerDcrClient('dcrweb-revoke-get', 'DCR:Claude');
        $this->issueAccessToken($id, 'at-dcrweb-revoke-get', new \DateTimeImmutable('+1 hour'));

        $this->client->request('GET', $this->generateUrl('admin_api_oauth_dcr_revoke_tokens', ['identifier' => $id]));

        $this->assertSame(405, $this->client->getResponse()->getStatusCode());
        $this->entityManager->clear();
        $this->assertFalse($this->accessTokenManager->find('at-dcrweb-revoke-get')->isRevoked());
    }

    public function testRevokeTokensWithUnknownIdentifierShowsError(): void
    {
        $this->client->request('DELETE', $this->generateUrl('admin_api_oauth_dcr_revoke_tokens', ['identifier' => 'dcrweb-unknown']));

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_api_oauth')));
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString(
            static::getContainer()->get('translator')->trans('admin.common.delete_error_already_deleted'),
            $crawler->filter('div.alert-danger')->text(),
        );
    }

    public function testIndexShowsHiddenCountWhenIdleClientsExceedLimit(): void
    {
        for ($i = 0; $i <= OAuthController::DCR_IDLE_LIMIT; ++$i) {
            $this->registerDcrClient(sprintf('dcrweb-idle-%03d', $i), 'DCR:Claude');
        }
        // 接続可能なもの (有効なトークンを持つもの) は件数の上限に関係なく表示する。
        // 未許可の 101 件より古くし、 上限を一覧全体にかける実装なら押し出されるようにする
        $connected = $this->registerDcrClient('dcrweb-limit-connected', 'DCR:Claude', 1);
        $this->issueAccessToken($connected, 'at-dcrweb-limit-connected', new \DateTimeImmutable('+1 hour'));
        $this->entityManager->clear();
        // DB に既存の未許可クライアントがあっても成り立つよう、 表示しなかった件数は DB から求める
        $hiddenCount = $this->entityManager->getRepository(DcrClient::class)->countIdle(new \DateTimeImmutable()) - OAuthController::DCR_IDLE_LIMIT;

        $crawler = $this->client->request('GET', $this->generateUrl('admin_api_oauth'));
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        $this->assertCount(1, $crawler->filter('#dcr-hidden-count'), '表示しなかった件数を案内する');
        $this->assertSame(
            static::getContainer()->get('translator')->trans('api.admin.oauth.dcr.list_limited', [
                '%limit%' => OAuthController::DCR_IDLE_LIMIT,
                '%count%' => $hiddenCount,
            ]),
            $crawler->filter('#dcr-hidden-count')->text(),
        );
        $this->assertCount(1, $crawler->filter('#mcp-connections #dcr-client-dcrweb-limit-connected'));
    }

    public function testClearExpiredTokensKeepsUsableRefreshToken(): void
    {
        $id = $this->registerDcrClient('dcrweb-clear', 'DCR:Claude');
        $refreshTokenManager = static::getContainer()->get(RefreshTokenManagerInterface::class);

        // 使えるリフレッシュトークンが参照する、 期限切れのアクセストークン
        $this->issueAccessToken($id, 'at-dcrweb-clear-kept', new \DateTimeImmutable('-1 hour'));
        $refreshTokenManager->save(new RefreshToken('rt-dcrweb-clear-kept', new \DateTimeImmutable('+30 days'), $this->accessTokenManager->find('at-dcrweb-clear-kept')));
        // 参照されていない期限切れのアクセストークン
        $this->issueAccessToken($id, 'at-dcrweb-clear-removed', new \DateTimeImmutable('-1 hour'));

        $this->client->request('DELETE', $this->generateUrl('admin_api_oauth_clear_expired_tokens'));

        $this->assertTrue($this->client->getResponse()->isRedirect($this->generateUrl('admin_api_oauth')));
        $this->entityManager->clear();
        $this->assertNull($this->accessTokenManager->find('at-dcrweb-clear-removed'));
        $this->assertNotNull($this->accessTokenManager->find('at-dcrweb-clear-kept'), 'client へたどるためのアクセストークンを残す');
        $kept = $refreshTokenManager->find('rt-dcrweb-clear-kept');
        $this->assertNotNull($kept);
        $this->assertNotNull($kept->getAccessToken(), 'リフレッシュトークンから client へたどれる');
    }

    /**
     * @param list<string> $redirectUris
     */
    private function registerDcrClient(string $identifier, string $name, int $ageDays = 0, array $redirectUris = []): string
    {
        $client = new Client($name, $identifier, null);
        $client->setActive(true);
        $client->setRedirectUris(...array_map(static fn (string $uri): RedirectUri => new RedirectUri($uri), $redirectUris));
        $client->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
        $client->setScopes(new Scope('mcp:product:read'));
        $this->clientManager->save($client);

        $record = new DcrClient();
        $record->setClientIdentifier($identifier);
        $record->setCreateDate(new \DateTime());
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        $this->entityManager->createQuery(
            'UPDATE '.DcrClient::class.' d SET d.createDate = :date WHERE d.clientIdentifier = :id'
        )
            ->setParameter('date', (new \DateTime())->modify(sprintf('-%d days', $ageDays)))
            ->setParameter('id', $identifier)
            ->execute();

        return $identifier;
    }

    private function issueAccessToken(string $clientIdentifier, string $identifier, \DateTimeImmutable $expiry): void
    {
        $token = new AccessToken($identifier, $expiry, $this->clientManager->find($clientIdentifier), 'admin', [new Scope('mcp:product:read')]);
        $this->accessTokenManager->save($token);
    }
}
