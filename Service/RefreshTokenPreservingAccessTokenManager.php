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
use League\Bundle\OAuth2ServerBundle\Manager\AccessTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\AccessTokenInterface;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;

/**
 * 期限切れのアクセストークンを削除するとき、 まだ使えるリフレッシュトークンを孤立させない (#202)。
 *
 * league の clearExpired() は、 期限切れのアクセストークンを消す前にリフレッシュトークンからの参照を NULL にする。
 * リフレッシュトークンの行は client への列を持たないため、 参照を失うとどの client のものか DB から辿れなくなる。
 * 一方 refresh grant は暗号化された payload の client_id と行の revoked しか見ないため、 孤立した
 * リフレッシュトークンでも新しいアクセストークンを取得できる。 その結果、 管理画面でクライアントのトークンを
 * 失効しても孤立したものは失効されず、 接続が続いてしまう。
 *
 * そこで、 失効しておらず期限内のリフレッシュトークンから参照されているアクセストークンは削除しない。
 * それらはリフレッシュトークンの使用・失効・期限切れの後に削除される。 管理画面の「期限切れのトークンを削除」と
 * league:oauth2-server:clear-expired-tokens コマンドの双方がこのクラスを通る。
 */
final class RefreshTokenPreservingAccessTokenManager implements AccessTokenManagerInterface
{
    public function __construct(
        private readonly AccessTokenManagerInterface $inner,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $identifier): ?AccessTokenInterface
    {
        return $this->inner->find($identifier);
    }

    public function save(AccessTokenInterface $accessToken): void
    {
        $this->inner->save($accessToken);
    }

    public function clearExpired(): int
    {
        $now = new \DateTimeImmutable();

        /** @var list<string> $ids */
        $ids = array_column($this->entityManager->createQuery(
            'SELECT a.identifier FROM '.AccessToken::class.' a WHERE a.expiry < :now'
            .' AND NOT EXISTS (SELECT r.identifier FROM '.RefreshToken::class.' r'
            .' WHERE r.accessToken = a AND r.revoked = false AND r.expiry > :now)'
        )
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getScalarResult(), 'identifier');
        if ([] === $ids) {
            return 0;
        }

        // 残るリフレッシュトークン (失効済み・期限切れ) は使えないため、 league と同じく参照を外してから消す
        $this->entityManager->createQuery(
            'UPDATE '.RefreshToken::class.' r SET r.accessToken = NULL WHERE r.accessToken IN (:ids)'
        )->setParameter('ids', $ids)->execute();

        $this->entityManager->createQuery(
            'DELETE FROM '.AccessToken::class.' a WHERE a.identifier IN (:ids)'
        )->setParameter('ids', $ids)->execute();

        return \count($ids);
    }
}
