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

use Eccube\Entity\Member;
use League\Bundle\OAuth2ServerBundle\Model\ClientInterface;
use Plugin\Api44\Entity\DcrClient;

/**
 * 管理画面に表示する、 DCR クライアント 1 件分の接続の状態。
 */
final class DcrConnection
{
    public function __construct(
        public readonly DcrClient $record,
        public readonly ClientInterface $client,
        /** 失効しておらず期限内のアクセストークンのうち、 最も遅い有効期限 */
        public readonly ?\DateTimeImmutable $accessTokenExpiry,
        /** 失効しておらず期限内のリフレッシュトークンのうち、 最も遅い有効期限 */
        public readonly ?\DateTimeImmutable $refreshTokenExpiry,
        /** 同意画面で許可した管理者。 未許可、 または管理者が削除済みなら null */
        public readonly ?Member $authorizedMember,
        /**
         * 接続に使えるトークンに付いたスコープ。 接続できなければ空
         *
         * @var list<string>
         */
        public readonly array $scopes = [],
    ) {
    }

    /**
     * AI クライアントが人の操作なしにデータへ到達できる状態か。
     *
     * アクセストークンが切れていても、 有効なリフレッシュトークンがあれば AI クライアントは自動で取り直せる。
     */
    public function isConnectable(): bool
    {
        return null !== $this->getConnectableUntil();
    }

    /**
     * 人の操作なしに接続できる期限 (アクセス・リフレッシュトークンのうち遅いほうの有効期限)。
     */
    public function getConnectableUntil(): ?\DateTimeImmutable
    {
        if (null === $this->accessTokenExpiry || null === $this->refreshTokenExpiry) {
            return $this->accessTokenExpiry ?? $this->refreshTokenExpiry;
        }

        return max($this->accessTokenExpiry, $this->refreshTokenExpiry);
    }
}
