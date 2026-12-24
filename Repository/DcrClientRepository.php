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
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Eccube\Repository\AbstractRepository;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use Plugin\Api44\Entity\DcrClient;

/**
 * @extends AbstractRepository<DcrClient>
 */
class DcrClientRepository extends AbstractRepository
{
    public function __construct(ManagerRegistry $registry, string $entityClass = DcrClient::class)
    {
        parent::__construct($registry, $entityClass);
    }

    /**
     * 指定時刻より前に登録された DCR クライアントを返す (grace を過ぎた掃除候補)。
     *
     * 追跡レコードのある client のみが対象。 機能導入前や記録漏れの client は作成時刻が無く対象外。
     *
     * @return list<DcrClient>
     */
    public function findRegisteredBefore(\DateTimeInterface $threshold): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.createDate < :threshold')
            ->setParameter('threshold', $threshold)
            ->orderBy('d.createDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * 追跡レコードの無い OAuth クライアント (手動登録の API クライアント等) を返す。
     *
     * DCR クライアントは接続の状態と合わせて別の一覧に出すため、 一般の一覧からは DB 側で除外する
     * (DCR は公開エンドポイントで量産され得るため、 全件を読み込んでから PHP で除外しない)。
     *
     * @param list<string> $excludedIdentifiers 追跡レコードの有無にかかわらず除外する識別子
     *
     * @return list<Client>
     */
    public function findClientsWithoutRecord(array $excludedIdentifiers): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('c')
            ->from(Client::class, 'c')
            ->where('NOT EXISTS (SELECT d.id FROM '.DcrClient::class.' d WHERE d.clientIdentifier = c.identifier)');
        if ([] !== $excludedIdentifiers) {
            $qb->andWhere('c.identifier NOT IN (:excluded)')->setParameter('excluded', $excludedIdentifiers);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * 管理者が許可した、 または有効なトークンを持つ DCR クライアントの追跡レコードを返す (件数制限なし)。
     *
     * 一覧の件数制限で押し出されると失効も削除もできなくなるため、 これらは必ず表示する。
     * 許可には管理者の操作が要るため、 公開エンドポイントからの登録だけでは増えない。
     * league の client が既に無いレコード (別経路で削除された残骸) は含めない。
     *
     * @return list<DcrClient>
     */
    public function findAuthorizedOrConnected(\DateTimeInterface $now): array
    {
        return $this->createDisplayQueryBuilder($now, true)
            ->orderBy('d.createDate', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * 未許可で有効なトークンも持たない DCR クライアントの追跡レコードを、 新しく登録された順に返す。
     *
     * 公開エンドポイントで量産され得るため、 画面に出す件数に上限を設ける
     * (登録はレート制限で 1 時間あたり最大 200 件。 不要なものは掃除コマンド・画面の整理で消す)。
     *
     * @return list<DcrClient>
     */
    public function findIdle(\DateTimeInterface $now, int $limit): array
    {
        return $this->createDisplayQueryBuilder($now, false)
            ->orderBy('d.createDate', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * 未許可で有効なトークンも持たない DCR クライアントの件数。
     */
    public function countIdle(\DateTimeInterface $now): int
    {
        return (int) $this->createDisplayQueryBuilder($now, false)
            ->select('COUNT(d.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param bool $active true なら許可済みまたは有効なトークンを持つもの、 false ならそれ以外
     */
    private function createDisplayQueryBuilder(\DateTimeInterface $now, bool $active): QueryBuilder
    {
        // token の expiry は datetime_immutable (naive local 保存)。 DcrClientCleaner と同じく同じ型で束縛して比較する
        $liveAccess = 'EXISTS (SELECT a1.identifier FROM '.AccessToken::class.' a1'
            .' WHERE IDENTITY(a1.client) = d.clientIdentifier AND a1.revoked = false AND a1.expiry > :now)';
        $liveRefresh = 'EXISTS (SELECT r1.identifier FROM '.RefreshToken::class.' r1 JOIN r1.accessToken a2'
            .' WHERE IDENTITY(a2.client) = d.clientIdentifier AND r1.revoked = false AND r1.expiry > :now)';
        $activeCondition = 'd.authorizedDate IS NOT NULL OR '.$liveAccess.' OR '.$liveRefresh;

        return $this->createQueryBuilder('d')
            // league の client が無い追跡レコードは表示しない
            ->innerJoin(Client::class, 'c', Join::WITH, 'c.identifier = d.clientIdentifier')
            ->where($active ? $activeCondition : 'NOT ('.$activeCondition.')')
            ->setParameter('now', \DateTimeImmutable::createFromInterface($now), Types::DATETIME_IMMUTABLE);
    }

    /**
     * 同意画面で許可した管理者・日時・スコープを記録する。
     *
     * 追跡レコードの無い client (DCR 以外・記録漏れ) では何もしない。
     *
     * @param list<string> $approvedScopes
     *
     * @return int 更新した件数 (0 または 1)
     */
    public function recordAuthorization(string $clientIdentifier, int $memberId, \DateTime $authorizedDate, array $approvedScopes): int
    {
        return $this->getEntityManager()->createQuery(
            'UPDATE '.DcrClient::class.' d SET d.authorizedMemberId = :member, d.authorizedDate = :date, d.approvedScopes = :scopes'
            .' WHERE d.clientIdentifier = :client'
        )
            ->setParameter('member', $memberId)
            ->setParameter('date', $authorizedDate, Types::DATETIMETZ_MUTABLE)
            ->setParameter('scopes', $approvedScopes, Types::SIMPLE_ARRAY)
            ->setParameter('client', $clientIdentifier)
            ->execute();
    }

    /**
     * 同意画面で許可したスコープを返す。 追跡レコードが無ければ null。
     *
     * 読み込み済みのエンティティは DQL UPDATE を反映しないため、 identity map を経由せず DB から読む。
     *
     * @return list<string>|null
     */
    public function findApprovedScopes(string $clientIdentifier): ?array
    {
        $row = $this->getEntityManager()->createQuery(
            'SELECT d.approvedScopes AS scopes FROM '.DcrClient::class.' d WHERE d.clientIdentifier = :client'
        )
            ->setParameter('client', $clientIdentifier)
            ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);

        return null === $row ? null : array_values($row['scopes'] ?? []);
    }

    /**
     * 最終利用日時を更新する。
     *
     * MCP は 1 回の対話で多数のリクエストを送るため、 前回の記録から $interval 秒以上経った場合だけ書き込む
     * (条件付き UPDATE 1 本で判定し、 読み込みを挟まない)。 追跡レコードの無い client では何もしない。
     *
     * @return int 更新した件数 (0 または 1)
     */
    public function touchLastUsed(string $clientIdentifier, \DateTime $now, int $interval): int
    {
        $threshold = (clone $now)->modify(sprintf('-%d seconds', $interval));

        return $this->getEntityManager()->createQuery(
            'UPDATE '.DcrClient::class.' d SET d.lastUsedDate = :now'
            .' WHERE d.clientIdentifier = :client AND (d.lastUsedDate IS NULL OR d.lastUsedDate <= :threshold)'
        )
            ->setParameter('now', $now, Types::DATETIMETZ_MUTABLE)
            ->setParameter('threshold', $threshold, Types::DATETIMETZ_MUTABLE)
            ->setParameter('client', $clientIdentifier)
            ->execute();
    }
}
