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
use League\Bundle\OAuth2ServerBundle\OAuth2Events;
use League\OAuth2\Server\Exception\OAuthServerException;
use Plugin\Api44\Form\Type\Admin\OAuth2AuthorizationType;
use Plugin\Api44\Repository\DcrClientRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormFactoryInterface;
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

        if (!$event->isAuthorizationApproved()) {
            $builder = $this->formFactory->createBuilder(OAuth2AuthorizationType::class);
            $form = $builder->getForm();

            $form['client_id']->setData($event->getClient()->getIdentifier());
            $form['client_secret']->setData($event->getClient()->getSecret());
            $form['redirect_uri']->setData($event->getRedirectUri());
            $form['state']->setData($event->getState());
            $form['scope']->setData(join(' ', $event->getScopes()));
            $content = $this->twig->render(
                '@Api44/admin/OAuth/authorization.twig',
                [
                    'scopes' => $event->getScopes(),
                    'form' => $form->createView(),
                ]
            );

            if ('POST' === $request->getMethod()) {
                $form->handleRequest($request);
                if ($form->isSubmitted() && $form->isValid()) {
                    $approveButton = $form->get('approve');
                    if ($approveButton instanceof ClickableInterface && $approveButton->isClicked()) {
                        $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_APPROVED);
                        $this->recordAuthorization($event->getClient()->getIdentifier(), $user);
                    }
                } else {
                    $event->resolveAuthorization(AuthorizationRequestResolveEvent::AUTHORIZATION_DENIED);
                }
            } else {
                $event->setResponse(new Response($content));
            }
        }
    }

    /**
     * DCR クライアントを許可した管理者と日時を記録する (管理画面で接続の状態を確かめるため)。
     *
     * 記録は表示用のため、 失敗しても許可そのものは成立させる。 DCR 以外の client では何もしない。
     *
     * このリクエストは本体の TransactionListener が開いたトランザクションの中で動く。 PostgreSQL では文の失敗で
     * トランザクション全体が中断し、 続く認可コードの保存まで失敗するため、 セーブポイント (ネストした
     * トランザクション) で包み、 失敗時はセーブポイントまで戻す。 EntityManager::wrapInTransaction() は失敗時に
     * EntityManager を閉じ、 認可コードを保存できなくなるため使わない。
     */
    private function recordAuthorization(string $clientIdentifier, Member $member): void
    {
        try {
            $this->entityManager->getConnection()->transactional(
                fn (): int => $this->dcrClientRepository->recordAuthorization($clientIdentifier, (int) $member->getId(), new \DateTime())
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to record OAuth authorization of DCR client', ['client_id' => $clientIdentifier, 'exception' => $e]);
        }
    }
}
