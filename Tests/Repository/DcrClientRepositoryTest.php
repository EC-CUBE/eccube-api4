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

namespace Plugin\Api44\Tests\Repository;

use Eccube\Tests\EccubeTestCase;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Repository\DcrClientRepository;

/**
 * 許可・最終利用の記録 (#202) が、 追跡レコードのある client だけに、 間引いて書き込まれることを担保する。
 */
class DcrClientRepositoryTest extends EccubeTestCase
{
    private ?DcrClientRepository $repository = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = static::getContainer()->get(DcrClientRepository::class);
    }

    public function testTouchLastUsedIsThrottled(): void
    {
        $this->createRecord('dcrrepo-touch');
        $first = new \DateTime('2026-12-01 10:00:00');

        $this->assertSame(1, $this->repository->touchLastUsed('dcrrepo-touch', $first, 60), '未記録なら書き込む');
        $this->assertSame(0, $this->repository->touchLastUsed('dcrrepo-touch', (clone $first)->modify('+30 seconds'), 60), '間隔内は書き込まない');
        $this->assertEquals($first, $this->reload('dcrrepo-touch')->getLastUsedDate());

        $later = (clone $first)->modify('+60 seconds');
        $this->assertSame(1, $this->repository->touchLastUsed('dcrrepo-touch', $later, 60), '間隔を過ぎたら書き込む');
        $this->assertEquals($later, $this->reload('dcrrepo-touch')->getLastUsedDate());
    }

    public function testTouchLastUsedIgnoresUntrackedClient(): void
    {
        $this->assertSame(0, $this->repository->touchLastUsed('not-a-dcr-client', new \DateTime(), 60));
    }

    public function testRecordAuthorization(): void
    {
        $this->createRecord('dcrrepo-authz');
        $date = new \DateTime('2026-12-01 09:00:00');

        $this->assertSame([], $this->repository->findApprovedScopes('dcrrepo-authz'), '許可前は空');
        $this->assertSame(1, $this->repository->recordAuthorization('dcrrepo-authz', 5, $date, ['mcp:product:read', 'mcp:order:read']));

        $record = $this->reload('dcrrepo-authz');
        $this->assertSame(5, $record->getAuthorizedMemberId());
        $this->assertEquals($date, $record->getAuthorizedDate());
        $this->assertSame(['mcp:product:read', 'mcp:order:read'], $this->repository->findApprovedScopes('dcrrepo-authz'));
        $this->assertSame(0, $this->repository->recordAuthorization('not-a-dcr-client', 5, $date, ['mcp:product:read']), 'DCR 以外は記録しない');
        $this->assertNull($this->repository->findApprovedScopes('not-a-dcr-client'), '追跡レコードが無ければ null');
    }

    public function testFindClientsWithoutRecord(): void
    {
        $clientManager = static::getContainer()->get(ClientManagerInterface::class);
        $clientManager->save(new Client('DCR:test', 'dcrrepo-tracked', null));
        $this->createRecord('dcrrepo-tracked');
        $clientManager->save(new Client('Manual', 'dcrrepo-manual', 'secret'));
        $clientManager->save(new Client('Excluded', 'dcrrepo-excluded', 'secret'));

        $identifiers = array_map(
            static fn (Client $c): string => $c->getIdentifier(),
            $this->repository->findClientsWithoutRecord(['dcrrepo-excluded']),
        );

        $this->assertContains('dcrrepo-manual', $identifiers);
        $this->assertNotContains('dcrrepo-tracked', $identifiers, 'DCR クライアントは一般の一覧に出さない');
        $this->assertNotContains('dcrrepo-excluded', $identifiers);
    }

    private function createRecord(string $identifier): void
    {
        $record = new DcrClient();
        $record->setClientIdentifier($identifier);
        $record->setCreateDate(new \DateTime());
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    private function reload(string $identifier): DcrClient
    {
        $this->entityManager->clear();

        return $this->repository->findOneBy(['clientIdentifier' => $identifier]);
    }
}
