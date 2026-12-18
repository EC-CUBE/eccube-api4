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
     * 管理画面に出すリダイレクト URI を、 ホストとそれ以降に分けて返す。
     *
     * クライアント名は /register で誰でも決められるため、 本物のクライアントかを見分ける手掛かりはホストになる。
     * 1 行に収まらないときもホストは省略せず、 それ以降 (パス・クエリ) だけを省略して表示できるようにする。
     * https は自明なため省き、 それ以外のスキーム (http やカスタムスキーム) は見落とさないようホストに含める。
     * ホストを取り出せない URI は、 全体をホストとして扱い省略させない。
     *
     * @return list<array{host: string, rest: string, full: string}>
     */
    public function getRedirectUriParts(): array
    {
        $parts = [];
        foreach ($this->client->getRedirectUris() as $redirectUri) {
            $full = (string) $redirectUri;
            $url = parse_url($full);
            if (false === $url || !isset($url['scheme'], $url['host'])) {
                $parts[] = ['host' => $full, 'rest' => '', 'full' => $full];
                continue;
            }

            $host = $url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
            if ('https' !== strtolower($url['scheme'])) {
                $host = $url['scheme'].'://'.$host;
            }
            $rest = ($url['path'] ?? '')
                .(isset($url['query']) ? '?'.$url['query'] : '')
                .(isset($url['fragment']) ? '#'.$url['fragment'] : '');

            $parts[] = ['host' => $host, 'rest' => $rest, 'full' => $full];
        }

        return $parts;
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
