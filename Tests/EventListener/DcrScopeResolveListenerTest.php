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

namespace Plugin\Api44\Tests\EventListener;

use Eccube\Tests\EccubeTestCase;
use League\Bundle\OAuth2ServerBundle\Event\ScopeResolveEvent;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use League\OAuth2\Server\Exception\OAuthServerException;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\EventListener\DcrScopeResolveListener;

/**
 * DCR クライアントに発行するトークンのスコープを、 同意画面で許可した範囲に絞ることを担保する (#204)。
 */
class DcrScopeResolveListenerTest extends EccubeTestCase
{
    private ?DcrScopeResolveListener $listener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listener = static::getContainer()->get(DcrScopeResolveListener::class);
    }

    public function testNarrowsToApprovedScopes(): void
    {
        $client = $this->createDcrClient('scope-narrow', ['mcp:product:read']);

        foreach (['authorization_code', 'refresh_token'] as $grant) {
            $event = $this->resolve($client, $grant, ['mcp:product:read', 'mcp:order:read']);
            $this->assertSame(['mcp:product:read'], array_map('strval', $event->getScopes()), $grant);
        }
    }

    public function testThrowsWhenNothingRemains(): void
    {
        // 許可し直して範囲が変わり、 リフレッシュトークンのスコープと重ならなくなった場合
        $client = $this->createDcrClient('scope-disjoint', ['mcp:product:read']);

        $this->expectException(OAuthServerException::class);
        $this->resolve($client, 'refresh_token', ['mcp:order:read']);
    }

    public function testDoesNotNarrowWhenApprovedScopesAreNotRecorded(): void
    {
        // 本機能より前に許可された client は、 これまでどおり要求されたスコープで発行する
        $client = $this->createDcrClient('scope-legacy', []);

        $event = $this->resolve($client, 'refresh_token', ['mcp:product:read', 'mcp:order:read']);
        $this->assertSame(['mcp:product:read', 'mcp:order:read'], array_map('strval', $event->getScopes()));
    }

    public function testDoesNotTouchNonDcrClient(): void
    {
        $client = new Client('Manual', 'scope-manual', 'secret');
        $client->setScopes(new Scope('read'), new Scope('write'));

        $event = $this->resolve($client, 'authorization_code', ['read', 'write']);
        $this->assertSame(['read', 'write'], array_map('strval', $event->getScopes()));
    }

    /**
     * @param list<string> $approvedScopes
     */
    private function createDcrClient(string $identifier, array $approvedScopes): Client
    {
        $record = new DcrClient();
        $record->setClientIdentifier($identifier);
        $record->setCreateDate(new \DateTime());
        $record->setApprovedScopes($approvedScopes);
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        return new Client('DCR:test', $identifier, null);
    }

    /**
     * @param list<string> $scopes
     */
    private function resolve(Client $client, string $grant, array $scopes): ScopeResolveEvent
    {
        $event = new ScopeResolveEvent(
            array_map(static fn (string $scope): Scope => new Scope($scope), $scopes),
            new Grant($grant),
            $client,
            'admin',
        );
        $this->listener->onScopeResolve($event);

        return $event;
    }
}
