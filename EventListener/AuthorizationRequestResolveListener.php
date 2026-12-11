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
use Eccube\Entity\Master\Authority;
use Eccube\Entity\Member;
use League\Bundle\OAuth2ServerBundle\Event\AuthorizationRequestResolveEvent;
use League\Bundle\OAuth2ServerBundle\Model\AbstractClient;
use League\Bundle\OAuth2ServerBundle\Model\ClientInterface;
use League\Bundle\OAuth2ServerBundle\OAuth2Events;
use League\OAuth2\Server\Exception\OAuthServerException;
use Plugin\Api44\Controller\ClientRegistrationController;
use Plugin\Api44\Form\Type\Admin\OAuth2AuthorizationType;
use Plugin\Api44\Repository\DcrClientRepository;
use Plugin\Api44\Service\DcrConnectionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment as Twig;

final class AuthorizationRequestResolveListener implements EventSubscriberInterface
{
    /** @var Twig */
    private Twig $twig;

    /** @var FormFactoryInterface */
    private FormFactoryInterface $formFactory;

    /** @var RequestStack */
    private RequestStack $requestStack;

    public function __construct(
        Twig $twig,
        FormFactoryInterface $formFactory,
        RequestStack $requestStack,
        private readonly DcrClientRepository $dcrClientRepository,
        private readonly DcrConnectionService $dcrConnectionService,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
        $this->twig = $twig;
        $this->formFactory = $formFactory;
        $this->requestStack = $requestStack;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            OAuth2Events::AUTHORIZATION_REQUEST_RESOLVE => 'onAuthorizationRequestResolve',
        ];
    }

    public function onAuthorizationRequestResolve(AuthorizationRequestResolveEvent $event): void
    {
        $user = $event->getUser();
        $request = $this->requestStack->getMainRequest();

        // システム管理者以外は承認しない
        if (!$user instanceof Member || $user->getAuthority()->getId() !== Authority::ADMIN) {
            $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_DENIED);

            return;
        }

        if (!$request->query->has('redirect_uri')) {
            // redirect_uri_mismatch を返すべきだが OAuthServerException ではサポートされていない
            // http://openid-foundation-japan.github.io/draft-ietf-oauth-v2.ja.html#auth-error-codes
            throw OAuthServerException::invalidRequest('redirect_uri');
        }

        if ($event->isAuthorizationApproved()) {
            return;
        }

        $client = $event->getClient();
        $clientIdentifier = $client->getIdentifier();
        $requestedScopes = array_map('strval', $event->getScopes());
        // DCR のクライアントは、 許可するスコープを管理者が選ぶ (#204)。 選んだスコープは追跡レコードに残し、
        // トークンの発行時に DcrScopeResolveListener がこの範囲へ絞る
        $isDcrClient = $this->isDcrClient($client);
        if ($isDcrClient) {
            // league は要求されたスコープを client のスコープと照合しない (トークンの交換時に初めて弾く)。
            // client が受け取れないスコープを選択肢に出さないよう、 同意画面の時点で拒否する。
            // redirect_uri は league が検証済みのため、 エラーはクライアントへリダイレクトで返す (RFC 6749 4.1.2.1)
            $clientScopes = array_map('strval', $client->getScopes());
            $outOfRange = array_values(array_diff($requestedScopes, $clientScopes));
            if ([] !== $outOfRange) {
                throw OAuthServerException::invalidScope(implode(' ', $outOfRange), $event->getRedirectUri());
            }
        }

        $form = $this->formFactory->createBuilder(OAuth2AuthorizationType::class, null, [
            'selectable_scopes' => $isDcrClient ? $requestedScopes : [],
        ])->getForm();
        $form['client_id']->setData($clientIdentifier);
        $form['client_secret']->setData($event->getClient()->getSecret());
        $form['redirect_uri']->setData($event->getRedirectUri());
        $form['state']->setData($event->getState());
        $form['scope']->setData(join(' ', $requestedScopes));

        if ('POST' !== $request->getMethod()) {
            $event->setResponse($this->renderConsent($form, $requestedScopes));

            return;
        }

        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_DENIED);

            return;
        }

        $approveButton = $form->get('approve');
        if (!$approveButton instanceof ClickableInterface || !$approveButton->isClicked()) {
            // 「拒否」 (未解決のまま返すと league が access_denied を返す)
            return;
        }

        if (!$isDcrClient) {
            $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_APPROVED);

            return;
        }

        /** @var list<string> $approvedScopes */
        $approvedScopes = array_values($form->get('approved_scopes')->getData() ?? []);
        if ([] === $approvedScopes) {
            $form->get('approved_scopes')->addError(new FormError(trans('api.admin.oauth.allow__scope_required')));
            $event->setResponse($this->renderConsent($form, $requestedScopes));

            return;
        }

        // 許可したスコープを記録できなければ許可しない。 記録が無いとトークンを絞れず、 要求されたスコープが
        // すべて付いてしまう (追跡レコードが無い DCR クライアントも、 記録できないため許可しない)
        if ($this->recordAuthorization($client, $user, $approvedScopes)) {
            $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_APPROVED);
        } else {
            $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_DENIED);
        }
    }

    /**
     * @param list<string> $requestedScopes
     */
    private function renderConsent(FormInterface $form, array $requestedScopes): Response
    {
        return new Response($this->twig->render('@Api44/admin/OAuth/authorization.twig', [
            'scopes' => $requestedScopes,
            'form' => $form->createView(),
        ]));
    }

    /**
     * DCR で登録されたクライアントか。
     *
     * 追跡レコード (plg_api_dcr_client) で判定する。 登録時の追跡レコードの作成は失敗しても登録を成立させるため、
     * レコードが無くても DCR の登録形式 (シークレットなし・名前の接頭辞) なら DCR として扱う。 その場合は許可を
     * 記録できず、 許可しない (スコープを絞れないまま許可しない)。
     */
    private function isDcrClient(ClientInterface $client): bool
    {
        if (null !== $this->dcrClientRepository->findApprovedScopes($client->getIdentifier())) {
            return true;
        }

        return null === $client->getSecret()
            && $client instanceof AbstractClient
            && str_starts_with($client->getName(), ClientRegistrationController::CLIENT_NAME_PREFIX);
    }

    /**
     * DCR クライアントを許可した管理者・日時・スコープを記録し、 それまでのトークンと認可コードを失効させる。
     *
     * 許可したスコープはトークンの発行範囲を決めるため、 記録に失敗したら許可しない (呼び出し側で拒否する)。
     * 許可し直したときは、 前回の許可で発行したトークンと未交換の認可コードを失効させ、 最新の許可だけを有効にする
     * (範囲を狭めて許可し直しても、 前回のトークンで広い範囲を読めてしまうため)。 この許可で発行する認可コードは、
     * このイベントの後に league が保存するため失効の対象にならない。
     *
     * このリクエストは本体の TransactionListener が開いたトランザクションの中で動く。 PostgreSQL では文の失敗で
     * トランザクション全体が中断するため、 セーブポイント (ネストしたトランザクション) で包み、 失敗時はセーブポイントまで
     * 戻す。 EntityManager::wrapInTransaction() は失敗時に EntityManager を閉じるため使わない。
     *
     * @param list<string> $approvedScopes
     *
     * @return bool 記録できたか
     */
    private function recordAuthorization(ClientInterface $client, Member $member, array $approvedScopes): bool
    {
        $clientIdentifier = $client->getIdentifier();
        try {
            $recorded = $this->entityManager->getConnection()->transactional(function () use ($client, $clientIdentifier, $member, $approvedScopes): bool {
                $updated = $this->dcrClientRepository->recordAuthorization($clientIdentifier, (int) $member->getId(), new \DateTime(), $approvedScopes);
                // MySQL は値の変わらない行を件数に数えない。 同じ秒に同じ内容で許可し直すと 0 件になるため、
                // 0 件のときは追跡レコードの有無で判定する
                $recorded = 1 === $updated || null !== $this->dcrClientRepository->findApprovedScopes($clientIdentifier);
                if ($recorded) {
                    $this->dcrConnectionService->revokeTokens($client);
                }

                return $recorded;
            });
        } catch (\Throwable $e) {
            $this->logger->error('Failed to record OAuth authorization of DCR client', ['client_id' => $clientIdentifier, 'exception' => $e]);

            return false;
        }

        if (!$recorded) {
            $this->logger->error('DCR client has no tracking record; authorization denied', ['client_id' => $clientIdentifier]);

            return false;
        }

        return true;
    }
}
