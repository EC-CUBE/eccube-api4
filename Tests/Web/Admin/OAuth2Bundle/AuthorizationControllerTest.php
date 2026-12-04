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
use Eccube\Tests\Web\Admin\AbstractAdminWebTestCase;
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
                'approve' => '',
                Constant::TOKEN_NAME => 'dummy',
            ],
        ]);
        $this->assertTrue($this->client->getResponse()->isRedirection());

        $this->entityManager->clear();
        $record = $this->findDcrRecord();
        $this->assertSame($member->getId(), $record->getAuthorizedMemberId());
        $this->assertNotNull($record->getAuthorizedDate());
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

    public function testRoutingAdminOauth2Authorize記録に失敗しても許可は成立する(): void
    {
        // PostgreSQL では文の失敗でトランザクション全体が中断し、 続く認可コードの保存まで失敗する。
        // 記録をセーブポイントで包んでいることを、 記録の UPDATE を実際に失敗させて確かめる。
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
        $this->assertTrue($response->isRedirection(), '記録の失敗で許可が 500 にならない');
        $callbackParams = $this->parseCallbackParams($response);
        $this->assertFalse(isset($callbackParams['error']));
        $this->assertTrue(isset($callbackParams['code']), '認可コードが発行される');
    }

    private function createDcrRecord(): void
    {
        $record = new DcrClient();
        $record->setClientIdentifier($this->testClient->getIdentifier());
        $record->setCreateDate(new \DateTime());
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    private function createAuthorizeUrl(): string
    {
        return $this->generateUrl('oauth2_authorize', [
            'client_id' => $this->testClient->getIdentifier(),
            'redirect_uri' => (string) current($this->testClient->getRedirectUris()),
            'response_type' => 'code',
            'scope' => 'read',
            'state' => 'xxx',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function createAuthorizationForm(bool $approve): array
    {
        $form = [
            'client_id' => $this->testClient->getIdentifier(),
            'client_secret' => $this->testClient->getSecret(),
            'redirect_uri' => current($this->testClient->getRedirectUris()),
            'response_type' => 'code',
            'scope' => 'read',
            'state' => 'xxx',
            Constant::TOKEN_NAME => 'dummy',
        ];
        $form[$approve ? 'approve' : 'deny'] = '';

        return $form;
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
