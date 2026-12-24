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

namespace Plugin\Api44\Service;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Member;
use Eccube\Repository\MemberRepository;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\AuthorizationCode;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\ClientInterface;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use Plugin\Api44\Entity\DcrClient;
use Plugin\Api44\Repository\DcrClientRepository;

/**
 * 動的クライアント登録 (DCR) で接続した AI クライアントの接続の状態を集め、 トークンを失効させる。
 *
 * league の token は作成日時を持たないため、 許可日時・最終利用日時は追跡レコード (plg_api_dcr_client) から、
 * 有効期限は league の token から求める。
 */
class DcrConnectionService
{
    public function __construct(
        private readonly DcrClientRepository $dcrClientRepository,
        private readonly MemberRepository $memberRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * 管理画面に表示する接続の一覧を返す。
     *
     * 管理者が許可したもの・有効なトークンを持つものは件数にかかわらずすべて表示する
     * (件数制限で押し出されると失効も削除もできなくなるため)。 それ以外 (登録されたまま許可されていないもの) は、
     * 公開エンドポイントで量産され得るため新しく登録された順に $idleLimit 件までにする。
     */
    public function findForDisplay(\DateTimeInterface $now, int $idleLimit): DcrConnectionList
    {
        $active = $this->dcrClientRepository->findAuthorizedOrConnected($now);
        $idle = $this->dcrClientRepository->findIdle($now, $idleLimit);
        $hiddenCount = \count($idle) < $idleLimit ? 0 : max(0, $this->dcrClientRepository->countIdle($now) - \count($idle));

        $records = array_merge($active, $idle);
        usort($records, static fn (DcrClient $a, DcrClient $b): int => [$b->getCreateDate(), $b->getId()] <=> [$a->getCreateDate(), $a->getId()]);

        return new DcrConnectionList($this->buildConnections($records, $now), $hiddenCount);
    }

    /**
     * @param list<DcrClient> $records
     *
     * @return list<DcrConnection>
     */
    private function buildConnections(array $records, \DateTimeInterface $now): array
    {
        if ([] === $records) {
            return [];
        }

        $identifiers = array_map(static fn (DcrClient $r): string => $r->getClientIdentifier(), $records);
        $clients = $this->findClients($identifiers);
        [$accessExpiries, $refreshExpiries] = $this->findLiveTokenExpiries($identifiers, $now);
        $scopes = $this->findLiveTokenScopes($identifiers, $now);
        $members = $this->findMembers($records);

        $connections = [];
        foreach ($records as $record) {
            $identifier = $record->getClientIdentifier();
            if (!isset($clients[$identifier])) {
                continue;
            }
            $memberId = $record->getAuthorizedMemberId();
            $connections[] = new DcrConnection(
                $record,
                $clients[$identifier],
                $accessExpiries[$identifier] ?? null,
                $refreshExpiries[$identifier] ?? null,
                null === $memberId ? null : ($members[$memberId] ?? null),
                $scopes[$identifier] ?? [],
            );
        }

        return $connections;
    }

    /**
     * client を削除せずに、 その client へ発行したトークンだけを失効させる。
     *
     * アクセス・リフレッシュトークンを revoke し、 未使用の認可コードを削除する。 AI クライアントは
     * 以後のリクエストが 401 になり、 再び接続するには管理者の許可 (同意画面) が必要になる。
     *
     * DQL の一括 UPDATE / DELETE だけで完結するため、 EntityManager::wrapInTransaction() (flush を伴い、 失敗時に
     * EntityManager を閉じる) ではなく、 接続のトランザクションで包む。 同意画面のように外側のトランザクションの中で
     * 呼ばれても、 セーブポイントになり、 失敗しても EntityManager は使い続けられる。
     *
     * @return int 新たに失効させたアクセス・リフレッシュトークンの数
     */
    public function revokeTokens(ClientInterface $client): int
    {
        $identifier = $client->getIdentifier();

        return $this->entityManager->getConnection()->transactional(function () use ($identifier): int {
            // refresh は client への直接の関連を持たないため、 access token 経由でたどる
            $refreshCount = (int) $this->entityManager->createQuery(
                'UPDATE '.RefreshToken::class.' r SET r.revoked = true WHERE r.revoked = false AND IDENTITY(r.accessToken) IN'
                .' (SELECT a.identifier FROM '.AccessToken::class.' a WHERE IDENTITY(a.client) = :client)'
            )->setParameter('client', $identifier)->execute();

            $accessCount = (int) $this->entityManager->createQuery(
                'UPDATE '.AccessToken::class.' a SET a.revoked = true WHERE a.revoked = false AND a.client = :client'
            )->setParameter('client', $identifier)->execute();

            $this->entityManager->createQuery(
                'DELETE FROM '.AuthorizationCode::class.' c WHERE c.client = :client'
            )->setParameter('client', $identifier)->execute();

            return $refreshCount + $accessCount;
        });
    }

    /**
     * @param list<string> $identifiers
     *
     * @return array<string, ClientInterface>
     */
    private function findClients(array $identifiers): array
    {
        /** @var list<Client> $clients */
        $clients = $this->entityManager->createQuery(
            'SELECT c FROM '.Client::class.' c WHERE c.identifier IN (:ids)'
        )->setParameter('ids', $identifiers)->getResult();

        $map = [];
        foreach ($clients as $client) {
            $map[$client->getIdentifier()] = $client;
        }

        return $map;
    }

    /**
     * client ごとに、 失効しておらず期限内のアクセス・リフレッシュトークンの最も遅い有効期限を求める。
     *
     * @param list<string> $identifiers
     *
     * @return array{0: array<string, \DateTimeImmutable>, 1: array<string, \DateTimeImmutable>}
     */
    private function findLiveTokenExpiries(array $identifiers, \DateTimeInterface $now): array
    {
        // token の expiry は datetime_immutable (naive local 保存)。 DcrClientCleaner と同じく同じ型で束縛して比較する
        $nowParam = \DateTimeImmutable::createFromInterface($now);

        $access = $this->entityManager->createQuery(
            'SELECT IDENTITY(a.client) AS client, MAX(a.expiry) AS expiry FROM '.AccessToken::class.' a'
            .' WHERE IDENTITY(a.client) IN (:ids) AND a.revoked = false AND a.expiry > :now GROUP BY a.client'
        )
            ->setParameter('ids', $identifiers)
            ->setParameter('now', $nowParam, Types::DATETIME_IMMUTABLE)
            ->getArrayResult();

        $refresh = $this->entityManager->createQuery(
            'SELECT IDENTITY(a.client) AS client, MAX(r.expiry) AS expiry FROM '.RefreshToken::class.' r JOIN r.accessToken a'
            .' WHERE IDENTITY(a.client) IN (:ids) AND r.revoked = false AND r.expiry > :now GROUP BY a.client'
        )
            ->setParameter('ids', $identifiers)
            ->setParameter('now', $nowParam, Types::DATETIME_IMMUTABLE)
            ->getArrayResult();

        return [$this->toExpiryMap($access), $this->toExpiryMap($refresh)];
    }

    /**
     * client ごとに、 接続に使えるトークンに付いたスコープを求める。
     *
     * DCR の client には MCP の read スコープがすべて登録されるが、 AI クライアントは認可のときにその一部だけを要求できる。
     * 実際に読み取れる範囲はトークンのスコープで決まるため、 client ではなくトークンから求める。
     * リフレッシュトークンで取り直したアクセストークンは元のスコープを引き継ぐため、 期限切れのアクセストークンでも
     * 使えるリフレッシュトークンから参照されていれば対象にする。
     *
     * @param list<string> $identifiers
     *
     * @return array<string, list<string>>
     */
    private function findLiveTokenScopes(array $identifiers, \DateTimeInterface $now): array
    {
        $nowParam = \DateTimeImmutable::createFromInterface($now);

        $rows = array_merge(
            $this->entityManager->createQuery(
                'SELECT IDENTITY(a.client) AS client, a.scopes AS scopes FROM '.AccessToken::class.' a'
                .' WHERE IDENTITY(a.client) IN (:ids) AND a.revoked = false AND a.expiry > :now'
            )
                ->setParameter('ids', $identifiers)
                ->setParameter('now', $nowParam, Types::DATETIME_IMMUTABLE)
                ->getArrayResult(),
            $this->entityManager->createQuery(
                'SELECT IDENTITY(a.client) AS client, a.scopes AS scopes FROM '.RefreshToken::class.' r JOIN r.accessToken a'
                .' WHERE IDENTITY(a.client) IN (:ids) AND r.revoked = false AND r.expiry > :now'
            )
                ->setParameter('ids', $identifiers)
                ->setParameter('now', $nowParam, Types::DATETIME_IMMUTABLE)
                ->getArrayResult(),
        );

        $map = [];
        foreach ($rows as $row) {
            foreach ($row['scopes'] as $scope) {
                $map[(string) $row['client']][(string) $scope] = true;
            }
        }

        return array_map(static function (array $set): array {
            $scopes = array_keys($set);
            sort($scopes);

            return $scopes;
        }, $map);
    }

    /**
     * @param array<int, array{client: string, expiry: string}> $rows
     *
     * @return array<string, \DateTimeImmutable>
     */
    private function toExpiryMap(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            // 集約関数の結果は型変換されず DB の文字列で返る。 保存時と同じ naive local として解釈する
            $map[(string) $row['client']] = new \DateTimeImmutable((string) $row['expiry']);
        }

        return $map;
    }

    /**
     * @param list<DcrClient> $records
     *
     * @return array<int, Member>
     */
    private function findMembers(array $records): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (DcrClient $r): ?int => $r->getAuthorizedMemberId(), $records),
            static fn (?int $id): bool => null !== $id,
        )));
        if ([] === $ids) {
            return [];
        }

        $map = [];
        foreach ($this->memberRepository->findBy(['id' => $ids]) as $member) {
            $map[(int) $member->getId()] = $member;
        }

        return $map;
    }
}
