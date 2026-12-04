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

namespace Plugin\Api44\Controller\Admin;

use Eccube\Controller\AbstractController;
use Eccube\Repository\MemberRepository;
use League\Bundle\OAuth2ServerBundle\Manager\AccessTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Manager\RefreshTokenManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\AuthorizationCode;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\ClientInterface;
use League\Bundle\OAuth2ServerBundle\OAuth2Grants;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Plugin\Api44\Entity\McpToken;
use Plugin\Api44\Form\Type\Admin\AgentCommerceClientType;
use Plugin\Api44\Form\Type\Admin\ClientType;
use Plugin\Api44\Repository\DcrClientRepository;
use Plugin\Api44\Repository\McpTokenRepository;
use Plugin\Api44\Service\DcrClientCleaner;
use Plugin\Api44\Service\DcrConnectionService;
use Plugin\Api44\Service\McpTokenService;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class OAuthController extends AbstractController
{
    /**
     * 一覧に表示する、 未許可で接続できない DCR クライアントの上限。 公開エンドポイントで量産され得るため絞る
     * (許可済み・接続可能なものは件数にかかわらず表示する)。
     */
    public const DCR_IDLE_LIMIT = 100;

    /**
     * @var ClientManagerInterface
     */
    private ClientManagerInterface $clientManager;
    /**
     * @var AccessTokenManagerInterface
     */
    private AccessTokenManagerInterface $accessTokenManager;
    /**
     * @var RefreshTokenManagerInterface
     */
    private RefreshTokenManagerInterface $refreshTokenManager;

    /**
     * OAuthController constructor.
     *
     * @param ClientManagerInterface $clientManager
     * @param AccessTokenManagerInterface $accessTokenManager
     * @param RefreshTokenManagerInterface $refreshTokenManager
     */
    public function __construct(
        ClientManagerInterface $clientManager,
        AccessTokenManagerInterface $accessTokenManager,
        RefreshTokenManagerInterface $refreshTokenManager,
        private readonly McpTokenRepository $mcpTokenRepository,
        private readonly DcrClientRepository $dcrClientRepository,
        private readonly DcrConnectionService $dcrConnectionService,
        private readonly DcrClientCleaner $dcrClientCleaner,
        private readonly MemberRepository $memberRepository,
    ) {
        $this->clientManager = $clientManager;
        $this->accessTokenManager = $accessTokenManager;
        $this->refreshTokenManager = $refreshTokenManager;
    }

    /**
     * @param Request $request
     *
     * @return Response
     */
    #[Route(path: '/%eccube_admin_route%/api/config', name: 'admin_api_config', methods: ['GET'])]
    #[Route(path: '/%eccube_admin_route%/api/oauth', name: 'admin_api_oauth', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // MCP トークン用の内部クライアント (mcp_pat) は API クライアント一覧に出さない。
        // DCR で登録されたクライアントは接続の状態と合わせて別の一覧に出す (#202)
        $clients = $this->dcrClientRepository->findClientsWithoutRecord([McpTokenService::CLIENT_IDENTIFIER]);
        $now = new \DateTimeImmutable();
        $dcrConnections = $this->dcrConnectionService->findForDisplay($now, self::DCR_IDLE_LIMIT);
        $mcpTokens = $this->mcpTokenRepository->findAllOrderByCreateDate();
        // 発行した管理者を名前で出す。 削除された管理者は一覧に無く、 テンプレートで「削除された管理者」と出す
        $mcpTokenMembers = [];
        if ([] !== $mcpTokens) {
            $memberIds = array_unique(array_map(static fn (McpToken $token): int => $token->getMemberId(), $mcpTokens));
            foreach ($this->memberRepository->findBy(['id' => $memberIds]) as $member) {
                $mcpTokenMembers[$member->getId()] = $member;
            }
        }

        return $this->render('@Api44/admin/OAuth/index.twig', [
            'clients' => $clients,
            'mcpTokens' => $mcpTokens,
            'mcpTokenMembers' => $mcpTokenMembers,
            'now' => $now,
            'dcrConnections' => $dcrConnections->connections,
            'dcrHiddenCount' => $dcrConnections->hiddenCount,
            'dcrIdleLimit' => self::DCR_IDLE_LIMIT,
            'dcrCleanupGraceDays' => DcrClientCleaner::DEFAULT_GRACE_DAYS,
            // エージェントコマース用クライアントのシークレットは一覧で再表示しない (#188)。
            // league は初回のトークン取得成功時に保存値を bcrypt へ差し替えるため、 一覧の値は
            // そのまま事業者へ渡せない。 平文は発行直後の画面でだけ提示する。
            'agentCommerceClientIds' => array_values(array_map(
                static fn (ClientInterface $client): string => $client->getIdentifier(),
                array_filter($clients, self::isAgentCommerceClient(...))
            )),
        ]);
    }

    /**
     * @param Request $request
     *
     * @return Response|RedirectResponse
     *
     * @throws \Exception
     */
    #[Route(path: '/%eccube_admin_route%/api/oauth/new', name: 'admin_api_oauth_new', methods: ['GET', 'POST'])]
    public function create(Request $request): RedirectResponse|Response
    {
        $builder = $this->formFactory
            ->createBuilder(ClientType::class);

        $form = $builder->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $name = (string) $form->get('name')->getData();
            $identifier = $form->get('identifier')->getData();
            $secret = $form->get('secret')->getData();

            try {
                $client = new Client($name, $identifier, $secret);
                $client = $this->updateClientFromForm($client, $form);

                $this->clientManager->save($client);

                $this->addSuccess('admin.common.save_complete', 'admin');

                return $this->redirectToRoute('admin_api_oauth');
            } catch (\Exception $e) {
                $this->addError(trans('admin.common.save_error'), 'admin');
                log_error('OAuth2 Client 登録エラー', [$e->getMessage()]);
            }
        }

        return $this->render('@Api44/admin/OAuth/edit.twig', [
            'form' => $form->createView(),
        ]);
    }

    /**
     * @param Request $request
     * @param string $identifier
     *
     * @return RedirectResponse
     */
    #[Route(path: '/%eccube_admin_route%/api/oauth/delete/{identifier}', requirements: ['identifier' => '[\w\-]+'], name: 'admin_api_oauth_delete', methods: ['DELETE'])]
    public function delete(Request $request, string $identifier): RedirectResponse
    {
        $this->isTokenValid();

        $client = $this->clientManager->find($identifier);
        if (null === $client) {
            $this->addError('admin.common.delete_error_already_deleted', 'admin');

            return $this->redirectToRoute('admin_api_oauth');
        }

        try {
            $this->deleteAuthorizationCode($client);
            $dcrRecord = $this->dcrClientRepository->findOneBy(['clientIdentifier' => $identifier]);
            if (null !== $dcrRecord) {
                // DCR クライアントはリフレッシュトークンと追跡レコードも残さないよう、 掃除と同じ手順で消す
                $this->dcrClientCleaner->delete($dcrRecord);
            } else {
                $this->clientManager->remove($client);
            }

            $this->addSuccess('admin.common.delete_complete', 'admin');
        } catch (\Exception $e) {
            $this->addError('admin.common.delete_error', 'admin');

            log_error('OAuth2 Client 削除エラー', [$e->getMessage()]);
        }

        return $this->redirectToRoute('admin_api_oauth');
    }

    /**
     * @param Request $request
     *
     * @return RedirectResponse
     */
    #[Route(path: '/%eccube_admin_route%/api/oauth/clear_expired_tokens', name: 'admin_api_oauth_clear_expired_tokens', methods: ['DELETE'])]
    public function clearExpiredTokens(Request $request): RedirectResponse
    {
        try {
            $this->accessTokenManager->clearExpired();
            $this->refreshTokenManager->clearExpired();

            $this->addSuccess('admin.common.delete_complete', 'admin');
        } catch (\Exception $e) {
            $this->addError(trans('admin.common.delete_error'), 'admin');
            log_error('OAuth2 Token 削除エラー', [$e->getMessage()]);
        }

        return $this->redirectToRoute('admin_api_oauth');
    }

    /**
     * エージェントコマース (ACP/UCP) 用に発行されたクライアントか判定する.
     *
     * scope の protocol 接頭辞で判定する ({@link AgentCommerceClientType} が付与する scope)。
     */
    private static function isAgentCommerceClient(ClientInterface $client): bool
    {
        $prefixes = array_map(
            static fn (string $protocol): string => $protocol.':',
            array_keys(AgentCommerceClientType::PROTOCOL_SCOPES)
        );

        foreach ($client->getScopes() as $scope) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with((string) $scope, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param Client $client
     * @param FormInterface $form
     *
     * @return Client
     */
    private function updateClientFromForm(Client $client, FormInterface $form): Client
    {
        $client->setActive(true);

        $redirectUris = array_map(
            function (string $redirectUri): RedirectUri {
                return new RedirectUri($redirectUri);
            },
            explode(',', $form->get('redirect_uris')->getData())
        );
        $client->setRedirectUris(...$redirectUris);

        $grants = array_map(
            function (string $grant): Grant {
                return new Grant($grant);
            },
            $form->get('grants')->getData()
        );
        // authorization code grant が選択されていた場合には refresh token grant も付与
        if (in_array(OAuth2Grants::AUTHORIZATION_CODE, $grants)) {
            array_push($grants, new Grant(OAuth2Grants::REFRESH_TOKEN));
        }
        $client->setGrants(...$grants);

        $scopes = array_map(
            function (string $scope): Scope {
                return new Scope($scope);
            },
            $form->get('scopes')->getData()
        );
        $client->setScopes(...$scopes);

        return $client;
    }

    /**
     * AuthorizationCode が保存されている場合は削除
     *
     * @param ClientInterface $client
     *
     * @return int
     */
    private function deleteAuthorizationCode(ClientInterface $client): int
    {
        return $this->entityManager->createQueryBuilder()
            ->delete(AuthorizationCode::class, 'ac')
            ->where('ac.client = :client')
            ->setParameter('client', $client)
            ->getQuery()
            ->execute();
    }
}
