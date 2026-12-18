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

namespace Plugin\Api44\Repository;

use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Eccube\Repository\AbstractRepository;
use Plugin\Api44\Entity\McpToken;

/**
 * @extends AbstractRepository<McpToken>
 */
class McpTokenRepository extends AbstractRepository
{
    public function __construct(ManagerRegistry $registry, string $entityClass = McpToken::class)
    {
        parent::__construct($registry, $entityClass);
    }

    /**
     * 発行済み MCP トークンを新しい順に返す (一覧表示用)。
     *
     * @return list<McpToken>
     */
    public function findAllOrderByCreateDate(): array
    {
        return $this->findBy([], ['createDate' => 'DESC']);
    }

    /**
     * 最終利用日時を記録する。 前回の記録から $interval 秒以上経った場合だけ書き込む (DcrClientRepository::touchLastUsed と同じ)。
     *
     * @return int 更新した行数
     */
    public function touchLastUsed(string $tokenIdentifier, \DateTime $now, int $interval): int
    {
        $threshold = (clone $now)->modify(sprintf('-%d seconds', $interval));

        return $this->getEntityManager()->createQuery(
            'UPDATE '.McpToken::class.' t SET t.lastUsedDate = :now'
            .' WHERE t.tokenIdentifier = :token AND (t.lastUsedDate IS NULL OR t.lastUsedDate <= :threshold)'
        )
            ->setParameter('now', $now, Types::DATETIMETZ_MUTABLE)
            ->setParameter('threshold', $threshold, Types::DATETIMETZ_MUTABLE)
            ->setParameter('token', $tokenIdentifier)
            ->execute();
    }
}
