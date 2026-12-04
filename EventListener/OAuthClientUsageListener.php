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

use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Security\Authentication\Token\OAuth2Token;
use Plugin\Api44\Repository\DcrClientRepository;
use Plugin\Api44\Repository\McpTokenRepository;
use Plugin\Api44\Service\McpTokenService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * アクセストークンで認証されたときに、 DCR クライアントと手動発行の MCP トークンの最終利用日時を記録する。
 *
 * league の token は利用日時を持たず、 MCP の監査ログをたどらないと最後に使われた日時が分からないため。
 * api / mcp firewall はステートレスなので、 認証の成功はリクエストごとに通知される。
 */
final class OAuthClientUsageListener implements EventSubscriberInterface
{
    /**
     * 最終利用日時を書き込む最小間隔 (秒)。 MCP は 1 回の対話で多数のリクエストを送るため間引く。
     */
    public const TOUCH_INTERVAL_SECONDS = 60;

    public function __construct(
        private readonly DcrClientRepository $dcrClientRepository,
        private readonly McpTokenRepository $mcpTokenRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $token = $event->getAuthenticatedToken();
        if (!$token instanceof OAuth2Token) {
            return;
        }

        $clientId = $token->getOAuthClientId();
        try {
            // 追跡レコードの無い client (DCR 以外) では UPDATE が 0 件になるだけ。
            // 外側のトランザクションの中で呼ばれても、 失敗が PostgreSQL のトランザクション中断として後続のクエリへ
            // 波及しないよう、 セーブポイント (ネストしたトランザクション) で包む
            // 手動発行の MCP トークンは 1 つの内部 client を共有するため、 トークン単位で記録する
            $this->entityManager->getConnection()->transactional(
                fn (): int => McpTokenService::CLIENT_IDENTIFIER === $clientId
                    ? $this->mcpTokenRepository->touchLastUsed($token->getCredentials(), new \DateTime(), self::TOUCH_INTERVAL_SECONDS)
                    : $this->dcrClientRepository->touchLastUsed($clientId, new \DateTime(), self::TOUCH_INTERVAL_SECONDS)
            );
        } catch (\Throwable $e) {
            // 表示用の記録のため、 失敗してもリクエストは止めない
            $this->logger->warning('Failed to record last use of OAuth client', ['client_id' => $clientId, 'exception' => $e]);
        }
    }
}
