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

namespace Plugin\Api44\EventListener;

use League\Bundle\OAuth2ServerBundle\Event\ScopeResolveEvent;
use League\Bundle\OAuth2ServerBundle\OAuth2Events;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use League\OAuth2\Server\Exception\OAuthServerException;
use Plugin\Api44\Repository\DcrClientRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * DCR クライアントに発行するトークンのスコープを、 同意画面で管理者が許可した範囲に絞る (#204)。
 *
 * 認可コードには AI クライアントが要求したスコープがそのまま載る (league の同意イベントはスコープを変える手段を
 * 持たない)。 そのため、 認可コードとリフレッシュトークンからアクセストークンを発行する時点で絞る。
 * 許可したスコープが記録されていない client (本機能より前に許可されたもの) は絞らない。
 */
final class DcrScopeResolveListener implements EventSubscriberInterface
{
    private const TARGET_GRANTS = ['authorization_code', 'refresh_token'];

    public function __construct(
        private readonly DcrClientRepository $dcrClientRepository,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            OAuth2Events::SCOPE_RESOLVE => 'onScopeResolve',
        ];
    }

    public function onScopeResolve(ScopeResolveEvent $event): void
    {
        if (!\in_array((string) $event->getGrant(), self::TARGET_GRANTS, true)) {
            return;
        }

        $approvedScopes = $this->dcrClientRepository->findApprovedScopes($event->getClient()->getIdentifier());
        if (null === $approvedScopes || [] === $approvedScopes) {
            return;
        }

        $scopes = array_values(array_filter(
            $event->getScopes(),
            static fn (Scope $scope): bool => \in_array((string) $scope, $approvedScopes, true),
        ));
        if ([] === $scopes) {
            // 許可し直して範囲が変わり、 リフレッシュトークンのスコープと重ならなくなった場合など。
            // スコープの無いトークンは発行せず、 再び管理者の許可を求める
            throw OAuthServerException::invalidScope(implode(' ', array_map('strval', $event->getScopes())));
        }

        $event->setScopes(...$scopes);
    }
}
