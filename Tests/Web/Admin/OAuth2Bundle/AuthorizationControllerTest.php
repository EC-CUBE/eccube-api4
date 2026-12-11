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

namespace Plugin\Api44\Tests\Web\Admin\OAuth2Bundle;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Eccube\Common\Constant;
use Eccube\Repository\BaseInfoRepository;
use Eccube\Service\Mcp\McpToolScopeMap;
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
use League\Bundle\OAuth2ServerBundle\Manager\AccessTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Repository\DcrClientRepository;
use Symfony\Component\HttpFoundation\Response;

class AuthorizationControllerTest extends AbstractAdminWebTestCase
{
    private ?Client $testClient = null;

    public function setUp(): void
    {
        parent::setUp();

        // authorize の検証には redirectUris を持つ confidential client が必要。
        // confidential (secret あり) のため PKCE 必須対象外で、 既存テストの code_challenge 無しフローが通る。
        /** @var ClientManagerInterface $clientManager */
        $clientManager = static::getContainer()->get(ClientManagerInterface::class);
        $client = new Client('Authz Test', 'authztest', 'authztest-secret');
        $client->setActive(true);
        $client->setRedirectUris(new RedirectUri('http://127.0.0.1/callback'));
        $client->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
        $client->setScopes(new Scope('read'), new Scope('write'));
        $clientManager->save($client);
        $this->testClient = $client;
    }

    public function testRoutingAdminOauth2Authorizeログインしている場合は権限移譲確認画面を表示(): void
    {
        $Client = $this->testClient;

        $this->client->request('GET',
            $this->generateUrl(
                'oauth2_authorize',
                [
                    'client_id' => $Client->getIdentifier(),
                    'redirect_uri' => (string) current($Client->getRedirectUris()),
                    'response_type' => 'code',
                    'scope' => 'read',
                    'state' => 'xxx',
                ]
            )
        );

        // ログイン
        $this->assertEquals(
            200,
            $this->client->getResponse()->getStatusCode()
        );
    }

    public function testRoutingAdminOauth2Authorize権限移譲を許可(): void
    {
        $Client = $this->testClient;
        $authorize_url = $this->generateUrl(
            'oauth2_authorize',
            [
                'client_id' => $Client->getIdentifier(),
                'redirect_uri' => (string) current($Client->getRedirectUris()),
                'response_type' => 'code',
                'scope' => 'read',
                'state' => 'xxx',
            ]
        );

        $this->client->request('GET', $authorize_url);

        $parameters = [
            'oauth_authorization' => [
                'client_id' => $Client->getIdentifier(),
                'client_secret' => $Client->getSecret(),
                'redirect_uri' => current($Client->getRedirectUris()),
                'response_type' => 'code',
                'scope' => 'read',
                'state' => 'xxx',
                'approve' => '',
                Constant::TOKEN_NAME => 'dummy',
            ],
        ];

        $this->client->request(
            'POST', $authorize_url,
            $parameters
        );

        /** @var Response $response */
        $response = $this->client->getResponse();
        $this->assertTrue($response->isRedirection());

        $callbackParams = $this->parseCallbackParams($response);

        self::assertFalse(isset($callbackParams['error']));
        self::assertTrue(isset($callbackParams['code']));

        // RFC 9207: 認可応答に issuer が付与される (AuthorizationResponseIssListener)
        self::assertTrue(isset($callbackParams['iss']), '認可応答に iss が付与される');
        self::assertStringContainsString($this->client->getRequest()->getHttpHost(), $callbackParams['iss']);
    }

    public function testRoutingAdminOauth2Authorize許可するとDCRクライアントに許可者と日時を記録(): void
    {
        $member = $this->createMember();
        $this->loginTo($member);

        // DCR で登録された client として追跡レコードを作る (#202)
        $record = new DcrClient();
        $record->setClientIdentifier($this->testClient->getIdentifier());
        $record->setCreateDate(new \DateTime());
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        $authorizeUrl = $this->generateUrl('oauth2_authorize', [
            'client_id' => $this->testClient->getIdentifier(),
            'redirect_uri' => (string) current($this->testClient->getRedirectUris()),
            'response_type' => 'code',
            'scope' => 'read',
            'state' => 'xxx',
        ]);
        $this->client->request('GET', $authorizeUrl);
        $this->entityManager->clear();
        $this->assertNull(
            $this->findDcrRecord()->getAuthorizedDate(),
            '同意画面を開いただけでは記録しない',
        );

        $this->client->request('POST', $authorizeUrl, [
            'oauth_authorization' => [
                'client_id' => $this->testClient->getIdentifier(),
                'client_secret' => $this->testClient->getSecret(),
                'redirect_uri' => current($this->testClient->getRedirectUris()),
                'response_type' => 'code',
                'scope' => 'read',
                'state' => 'xxx',
                'approved_scopes' => ['read'],
                'approve' => '',
                Constant::TOKEN_NAME => 'dummy',
            ],
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirection());

        $this->entityManager->clear();
        $record = $this->findDcrRecord();
        $this->assertSame($member->getId(), $record->getAuthorizedMemberId());
        $this->assertNotNull($record->getAuthorizedDate());
        $this->assertSame(['read'], $record->getApprovedScopes(), '許可したスコープを記録する (#204)');
    }

    public function testRoutingAdminOauth2Authorize拒否するとDCRクライアントに記録しない(): void
    {
        $this->createDcrRecord();
        $authorizeUrl = $this->createAuthorizeUrl();
        $this->client->request('GET', $authorizeUrl);

        // 「拒否」ボタンで送信する
        $this->client->request('POST', $authorizeUrl, ['oauth_authorization' => $this->createAuthorizationForm(false)]);
        $this->assertTrue($this->client->getResponse()->isRedirection());
        $this->assertSame('access_denied', $this->parseCallbackParams($this->client->getResponse())['error'] ?? null);

        $this->entityManager->clear();
        $this->assertNull($this->findDcrRecord()->getAuthorizedDate());
        $this->assertNull($this->findDcrRecord()->getAuthorizedMemberId());
    }

    public function testRoutingAdminOauth2Authorize記録に失敗したら許可しない(): void
    {
        // 許可したスコープはトークンの発行範囲を決めるため、 記録できなければ許可しない (#204)。
        // 記録の UPDATE を実際に失敗させても 500 にならず (セーブポイントで包んでいる)、 access_denied を返す。
        // (MySQL は DDL が暗黙にコミットされ、 テストのトランザクションで巻き戻せないため PostgreSQL に限る)
        $connection = $this->entityManager->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('PostgreSQL のみ');
        }
        $this->createDcrRecord();
        $connection->executeStatement('ALTER TABLE plg_api_dcr_client RENAME COLUMN authorized_date TO authorized_date_renamed');

        $authorizeUrl = $this->createAuthorizeUrl();
        $this->client->request('GET', $authorizeUrl);
        $this->client->request('POST', $authorizeUrl, ['oauth_authorization' => $this->createAuthorizationForm(true)]);

        $response = $this->client->getResponse();
        $this->assertTrue($response->isRedirection(), '記録の失敗で 500 にならない');
        $callbackParams = $this->parseCallbackParams($response);
        $this->assertSame('access_denied', $callbackParams['error'] ?? null);
        $this->assertFalse(isset($callbackParams['code']), '認可コードを発行しない');
    }

    public function testRoutingAdminOauth2Authorize更新件数が0でも追跡レコードがあれば許可する(): void
    {
        // MySQL は値の変わらない行を更新件数に数えないため、 同じ秒に同じ内容で許可し直すと 0 件になる。
        // 行を書き換えない BEFORE UPDATE トリガーで 0 件を再現し、 追跡レコードがあれば許可することを確かめる
        // (トリガーの DDL をテストのトランザクションで巻き戻すため PostgreSQL に限る)
        $connection = $this->entityManager->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('PostgreSQL のみ');
        }
        $this->createDcrRecord();
        $connection->executeStatement('CREATE FUNCTION plg_api_test_skip_update() RETURNS trigger AS $$ BEGIN RETURN NULL; END $$ LANGUAGE plpgsql');
        $connection->executeStatement('CREATE TRIGGER plg_api_test_skip_update BEFORE UPDATE ON plg_api_dcr_client FOR EACH ROW EXECUTE FUNCTION plg_api_test_skip_update()');

        $authorizeUrl = $this->createAuthorizeUrl();
        $this->client->request('GET', $authorizeUrl);
        $this->client->request('POST', $authorizeUrl, ['oauth_authorization' => $this->createAuthorizationForm(true)]);

        $this->assertArrayHasKey('code', $this->parseCallbackParams($this->client->getResponse()));
    }

    public function testRoutingAdminOauth2AuthorizeDCRクライアントは許可するスコープを選べる(): void
    {
        $this->createDcrRecord();
        $authorizeUrl = $this->createAuthorizeUrl('read write');

        $crawler = $this->client->request('GET', $authorizeUrl);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $checkboxes = $crawler->filter('#approved-scopes input[type=checkbox]');
        $this->assertSame(['read', 'write'], $checkboxes->each(static fn ($input): string => (string) $input->attr('value')));
        $this->assertCount(2, $crawler->filter('#approved-scopes input[checked]'), '既定ですべて選択済み');
    }

    public function testRoutingAdminOauth2Authorize一部だけ許可するとトークンもその範囲になる(): void
    {
        $this->createDcrRecord();
        $tokens = $this->authorizeAndExchange('read write', ['read']);

        $this->assertSame(['read'], $this->findAccessTokenScopes($tokens['access_token']), '認可コードには write も載るが、 発行時に絞る');
    }

    public function testRoutingAdminOauth2Authorizeリフレッシュでも許可した範囲に絞る(): void
    {
        // 広い範囲で発行済みのリフレッシュトークンでも、 記録された許可の範囲を超えて取り直せない。
        // (league がリフレッシュでも SCOPE_RESOLVE を発火することを、 実際のトークンエンドポイントで確かめる)
        $this->createDcrRecord();
        $tokens = $this->authorizeAndExchange('read write', ['read', 'write']);
        $this->assertSame(['read', 'write'], $this->findAccessTokenScopes($tokens['access_token']));

        static::getContainer()->get(DcrClientRepository::class)
            ->recordAuthorization($this->testClient->getIdentifier(), 1, new \DateTime(), ['read']);

        $refreshed = $this->requestToken(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
        $this->assertSame(['read'], $this->findAccessTokenScopes($refreshed['access_token']));
    }

    public function testRoutingAdminOauth2Authorize許可し直すと前回のトークンを失効する(): void
    {
        // 範囲を狭めて許可し直しても、 前回のトークンで広い範囲を読めないようにする
        $this->createDcrRecord();
        $first = $this->authorizeAndExchange('read write', ['read', 'write']);
        $unexchangedCode = $this->authorize('read write', ['read', 'write']);
        $this->authorizeAndExchange('read write', ['read']);

        $this->client->request('POST', $this->generateUrl('oauth2_token'), [
            'grant_type' => 'authorization_code',
            'code' => $unexchangedCode,
            'redirect_uri' => (string) current($this->testClient->getRedirectUris()),
            'client_id' => $this->testClient->getIdentifier(),
            'client_secret' => 'authztest-secret',
        ]);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode(), '前回の未交換の認可コードは使えない');
        $this->assertSame('invalid_grant', json_decode((string) $this->client->getResponse()->getContent(), true)['error'] ?? null);

        $this->client->request('POST', $this->generateUrl('oauth2_token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $first['refresh_token'],
            'client_id' => $this->testClient->getIdentifier(),
            'client_secret' => 'authztest-secret',
        ]);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode(), '前回のリフレッシュトークンは使えない');
        $this->entityManager->clear();
        $old = static::getContainer()->get(AccessTokenManagerInterface::class)->find($this->decodeJti($first['access_token']));
        $this->assertTrue($old->isRevoked(), '前回のアクセストークンは失効している');
    }

    public function testRoutingAdminOauth2Authorize一部のMCPスコープだけ許可してもMCPに接続できる(): void
    {
        // 本体の access_decision_manager は unanimous のため、 /admin/mcp の access_control に role を並べると
        // すべての role を求めてしまう。 一部だけ許可したトークンでも MCP に入れることを、 実際の同意から確かめる
        if (!class_exists(McpToolScopeMap::class)) {
            $this->markTestSkipped('MCP サーバを持たない本体では /admin/mcp が無い');
        }
        static::getContainer()->get(BaseInfoRepository::class)->get()->setMcpEnabled(true);
        $this->entityManager->flush();

        $this->createDcrRecord();
        $this->testClient->setScopes(new Scope('read'), new Scope('mcp:product:read'), new Scope('mcp:order:read'));
        static::getContainer()->get(ClientManagerInterface::class)->save($this->testClient);

        $withoutMcpScope = $this->authorizeAndExchange('read', ['read']);
        $this->assertSame(403, $this->initializeMcp($withoutMcpScope['access_token']), 'MCP のスコープが 1 つも無ければ入れない');

        $productOnly = $this->authorizeAndExchange('mcp:product:read mcp:order:read', ['mcp:product:read']);
        $this->assertSame(['mcp:product:read'], $this->findAccessTokenScopes($productOnly['access_token']));
        $this->assertSame(200, $this->initializeMcp($productOnly['access_token']), '許可した MCP のスコープが 1 つあれば入れる');
    }

    public function testRoutingAdminOauth2Authorizeクライアントが持たないスコープの要求は拒否する(): void
    {
        // league は要求を client のスコープと照合しないため、 同意画面の時点で拒否する
        $this->createDcrRecord();
        $this->testClient->setScopes(new Scope('read'));
        static::getContainer()->get(ClientManagerInterface::class)->save($this->testClient);

        $this->client->request('GET', $this->createAuthorizeUrl('read write'));

        $response = $this->client->getResponse();
        $this->assertTrue($response->isRedirection(), 'エラーはクライアントへ返す');
        $this->assertSame('invalid_scope', $this->parseCallbackParams($response)['error'] ?? null);
    }

    public function testRoutingAdminOauth2Authorize追跡レコードの無いDCRクライアントは許可しない(): void
    {
        // 登録時の追跡レコードの作成は失敗しても登録が成立する。 許可を記録できず、 トークンを絞れないため許可しない
        $client = new Client('DCR:Claude', 'authzdcrnorecord', null);
        $client->setActive(true);
        $client->setRedirectUris(new RedirectUri('http://127.0.0.1/callback'));
        $client->setGrants(new Grant('authorization_code'), new Grant('refresh_token'));
        $client->setScopes(new Scope('read'));
        static::getContainer()->get(ClientManagerInterface::class)->save($client);
        $this->testClient = $client;

        // public client のため PKCE が必要
        $authorizeUrl = $this->createAuthorizeUrl('read').'&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM&code_challenge_method=S256';
        $crawler = $this->client->request('GET', $authorizeUrl);
        $this->assertCount(1, $crawler->filter('#approved-scopes'), 'DCR として選択欄を出す');

        $this->client->request('POST', $authorizeUrl, ['oauth_authorization' => $this->createAuthorizationForm(true)]);
        $this->assertSame('access_denied', $this->parseCallbackParams($this->client->getResponse())['error'] ?? null);
    }

    public function testRoutingAdminOauth2Authorize要求されていないスコープは許可できない(): void
    {
        // client には write もあるが、 要求は read だけ。 フォームに write を加えて送っても許可しない
        $this->createDcrRecord();
        $authorizeUrl = $this->createAuthorizeUrl('read');
        $this->client->request('GET', $authorizeUrl);
        $this->client->request('POST', $authorizeUrl, [
            'oauth_authorization' => $this->createAuthorizationForm(true, 'read', ['read', 'write']),
        ]);

        $this->assertSame('access_denied', $this->parseCallbackParams($this->client->getResponse())['error'] ?? null);
        $this->entityManager->clear();
        $this->assertNull($this->findDcrRecord()->getAuthorizedDate());
    }

    public function testRoutingAdminOauth2Authorize何も選ばずに許可すると選び直しを求める(): void
    {
        $this->createDcrRecord();
        $authorizeUrl = $this->createAuthorizeUrl('read write');
        $this->client->request('GET', $authorizeUrl);
        $crawler = $this->client->request('POST', $authorizeUrl, [
            'oauth_authorization' => $this->createAuthorizationForm(true, 'read write', []),
        ]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), 'クライアントへ戻さず同意画面を出し直す');
        $this->assertStringContainsString('許可する範囲を 1 つ以上選んでください。', $crawler->filter('#form1')->text());
        $this->entityManager->clear();
        $this->assertNull($this->findDcrRecord()->getAuthorizedDate());
    }

    public function testRoutingAdminOauth2AuthorizeDCR以外のクライアントは選択欄を出さない(): void
    {
        $crawler = $this->client->request('GET', $this->createAuthorizeUrl('read write'));

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertCount(0, $crawler->filter('#approved-scopes'));
    }

    private function createDcrRecord(): void
    {
        $record = new DcrClient();
        $record->setClientIdentifier($this->testClient->getIdentifier());
        $record->setCreateDate(new \DateTime());
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    private function createAuthorizeUrl(string $scope = 'read'): string
    {
        return $this->generateUrl('oauth2_authorize', [
            'client_id' => $this->testClient->getIdentifier(),
            'redirect_uri' => (string) current($this->testClient->getRedirectUris()),
            'response_type' => 'code',
            'scope' => $scope,
            'state' => 'xxx',
        ]);
    }

    /**
     * @param list<string>|null $approvedScopes null なら要求したスコープをすべて選ぶ
     *
     * @return array<string, mixed>
     */
    private function createAuthorizationForm(bool $approve, string $scope = 'read', ?array $approvedScopes = null): array
    {
        $form = [
            'client_id' => $this->testClient->getIdentifier(),
            'client_secret' => $this->testClient->getSecret(),
            'redirect_uri' => current($this->testClient->getRedirectUris()),
            'response_type' => 'code',
            'scope' => $scope,
            'state' => 'xxx',
            'approved_scopes' => $approvedScopes ?? explode(' ', $scope),
            Constant::TOKEN_NAME => 'dummy',
        ];
        $form[$approve ? 'approve' : 'deny'] = '';

        return $form;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, mixed>
     */
    private function requestToken(array $parameters): array
    {
        $this->client->request('POST', $this->generateUrl('oauth2_token'), $parameters + [
            'client_id' => $this->testClient->getIdentifier(),
            'client_secret' => 'authztest-secret',
        ]);
        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }

    /**
     * 同意画面で許可し、 認可コードをトークンに交換する。
     *
     * @param list<string> $approvedScopes
     *
     * @return array<string, mixed>
     */
    private function authorizeAndExchange(string $scope, array $approvedScopes): array
    {
        return $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $this->authorize($scope, $approvedScopes),
            'redirect_uri' => (string) current($this->testClient->getRedirectUris()),
        ]);
    }

    /**
     * 同意画面で許可し、 認可コードを返す。
     *
     * @param list<string> $approvedScopes
     */
    private function authorize(string $scope, array $approvedScopes): string
    {
        $authorizeUrl = $this->createAuthorizeUrl($scope);
        $this->client->request('GET', $authorizeUrl);
        $this->client->request('POST', $authorizeUrl, [
            'oauth_authorization' => $this->createAuthorizationForm(true, $scope, $approvedScopes),
        ]);
        $callbackParams = $this->parseCallbackParams($this->client->getResponse());
        $this->assertArrayHasKey('code', $callbackParams);

        return $callbackParams['code'];
    }

    /**
     * 管理画面のセッションを使わず、 アクセストークンだけで MCP の initialize を送り、 ステータスコードを返す。
     */
    private function initializeMcp(string $accessToken): int
    {
        $cookieJar = $this->client->getCookieJar();
        $cookies = $cookieJar->all();
        $cookieJar->clear();
        $this->client->request('POST', '/'.static::getContainer()->getParameter('eccube_admin_route').'/mcp', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer '.$accessToken,
        ], content: (string) json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26', 'clientInfo' => ['name' => 'test', 'version' => '1'], 'capabilities' => []],
        ]));
        $statusCode = $this->client->getResponse()->getStatusCode();

        // 同意画面のために管理画面のログインを戻す
        $cookieJar->clear();
        foreach ($cookies as $cookie) {
            $cookieJar->set($cookie);
        }

        return $statusCode;
    }

    private function decodeJti(string $jwt): string
    {
        return json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true)['jti'];
    }

    /**
     * @return list<string>
     */
    private function findAccessTokenScopes(string $jwt): array
    {
        $this->entityManager->clear();
        $token = static::getContainer()->get(AccessTokenManagerInterface::class)->find($this->decodeJti($jwt));
        $this->assertNotNull($token);

        return array_map('strval', $token->getScopes());
    }

    private function findDcrRecord(): DcrClient
    {
        return static::getContainer()->get(DcrClientRepository::class)
            ->findOneBy(['clientIdentifier' => $this->testClient->getIdentifier()]);
    }

    public function testRoutingAdminOauth2Authorize権限移譲を許可しない(): void
    {
        $Client = $this->testClient;
        $authorize_url = $this->generateUrl(
            'oauth2_authorize',
            [
                'client_id' => $Client->getIdentifier(),
                'redirect_uri' => (string) current($Client->getRedirectUris()),
                'response_type' => 'code',
                'scope' => 'read',
                'state' => 'xxx',
            ]
        );

        $this->client->request('GET', $authorize_url);

        $parameters = [
            'oauth_authorization' => [
                'client_id' => $Client->getIdentifier(),
                'client_secret' => $Client->getSecret(),
                'redirect_uri' => current($Client->getRedirectUris()),
                'response_type' => 'code',
                'scope' => 'read',
                'state' => 'xxx',
                'deny' => '',
                Constant::TOKEN_NAME => 'dummy',
            ],
        ];

        $this->client->request(
            'POST', $authorize_url,
            $parameters
        );

        /** @var Response $response */
        $response = $this->client->getResponse();
        $this->assertTrue($response->isRedirection());

        $redirectUrl = $response->headers->get('Location');
        self::assertStringStartsWith((string) $Client->getRedirectUris()[0], $redirectUrl);

        $callbackParams = $this->parseCallbackParams($response);
        self::assertEquals('access_denied', $callbackParams['error']);

        // RFC 9207: エラー応答にも iss が付与される (AuthorizationResponseIssListener)
        self::assertTrue(isset($callbackParams['iss']), 'エラー応答にも iss が付与される');
    }

    public function testRoutingAdminOauth2Authorize権限移譲を許可パラメータが足りない場合(): void
    {
        $parameters = [
            'oauth_authorization' => [
                'client_id' => '',
                'client_secret' => '',
                'redirect_uri' => '',
                'response_type' => '',
                'state' => '',
                'scope' => '',
                Constant::TOKEN_NAME => '',
            ],
        ];

        $this->client->request(
            'POST', $this->generateUrl('oauth2_authorize'),
            $parameters
        );

        $this->assertFalse($this->client->getResponse()->isRedirection());
    }

    #[DataProvider('xssSnippetsProvider')]
    public function testRoutingAdminOauth2AuthorizeXSS(string $snippet): void
    {
        // 基本設定＞店舗設定へ移動
        $shop_url = $this->generateUrl('admin_setting_shop');
        $this->client->request('GET', $shop_url);
        $this->assertTrue($this->client->getResponse()->isSuccessful());

        // 店舗名を入力
        $form = [
            'shop_name' => $snippet,
            'email01' => 'admin@example.com',
            'email03' => 'admin@example.com',
            'email04' => 'admin@example.com',
            'email02' => 'admin@example.com',
            '_token' => 'dummy',
        ];

        $this->client->enableProfiler();
        $crawler = $this->client->request(
            'POST',
            $shop_url,
            ['shop_master' => $form]
        );

        /** @var Response $response */
        $response = $this->client->getResponse();
        $this->assertTrue($response->isRedirection());

        // OAuth画面へ移動
        $Client = $this->testClient;
        $authorize_url = $this->generateUrl(
            'oauth2_authorize',
            [
                'client_id' => $Client->getIdentifier(),
                'redirect_uri' => (string) current($Client->getRedirectUris()),
                'response_type' => 'code',
                'scope' => 'read write',
                'state' => 'xxx',
            ]
        );

        $crawler = $this->client->request('GET', $authorize_url);

        // XSSが発火しないことを確認（XSSが発火するとscriptタグが文字列として表示されない）
        $accsessMessage = $crawler->filter('p.text-start')->eq(0);
        $this->assertEquals('アプリから'.$snippet.'へのアクセスを許可しますか？', $accsessMessage->text());

        // XSSが発火しないことを確認（XSSが発火するとscriptタグが文字列として表示されない）
        $readMessage = $crawler->filter('ul li.text-start')->eq(0);
        $this->assertEquals($snippet.'のデータに対する読み取り', $readMessage->text());

        // XSSが発火しないことを確認（XSSが発火するとscriptタグが文字列として表示されない）
        $writeMessage = $crawler->filter('ul li.text-start')->eq(1);
        $this->assertEquals($snippet.'のデータに対する書き込み', $writeMessage->text());

        // 店舗URLへ遷移することを確認
        $accsessLink = $accsessMessage->filter('a')->eq(0)->attr('href');
        $this->client->request('GET', $accsessLink);

        $crawler = $this->client->getCrawler();
        $title = $crawler->filter('title')->text();
        $this->assertEquals($snippet.' / TOPページ', $title);

        // 店舗URLへ遷移することを確認
        $readLink = $readMessage->filter('a')->eq(0)->attr('href');
        $this->client->request('GET', $readLink);

        $crawler = $this->client->getCrawler();
        $title = $crawler->filter('title')->text();
        $this->assertEquals($snippet.' / TOPページ', $title);

        // 店舗URLへ遷移することを確認
        $writeLink = $writeMessage->filter('a')->eq(0)->attr('href');
        $this->client->request('GET', $writeLink);

        $crawler = $this->client->getCrawler();
        $title = $crawler->filter('title')->text();
        $this->assertEquals($snippet.' / TOPページ', $title);
    }

    /**
     * @return string[][]
     */
    public static function xssSnippetsProvider(): array
    {
        return [
            ['<script>alert(1)</script>'],
            ['<img src="javascript:alert(\'XSS\');">'],
            ['<body onload="alert(\'XSS\')">'],
        ];
    }

    /**
     * @return mixed[][]|string[]
     */
    private function parseCallbackParams(Response $response): array
    {
        $url = parse_url($response->headers->get('Location'));
        $redirectParams = [];
        parse_str($url['query'], $redirectParams);

        return $redirectParams;
    }
}
