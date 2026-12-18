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
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use Plugin\Api44\Repository\DcrClientRepository;
use Plugin\Api44\Service\DcrClientCleaner;
use Plugin\Api44\Service\DcrConnectionService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * 動的クライアント登録 (DCR) で接続した AI クライアントの接続を管理画面から止める・整理する (#202)。
 *
 * 一覧の表示は {@see OAuthController::index()} が担う。
 */
class DcrConnectionController extends AbstractController
{
    public function __construct(
        private readonly DcrClientRepository $dcrClientRepository,
        private readonly ClientManagerInterface $clientManager,
        private readonly DcrConnectionService $dcrConnectionService,
        private readonly DcrClientCleaner $dcrClientCleaner,
    ) {
    }

    /**
     * client を残したまま、 その client のトークンだけを失効させる。
     */
    #[Route(path: '/%eccube_admin_route%/api/oauth/dcr/{identifier}/revoke_tokens', requirements: ['identifier' => '[\w\-]+'], name: 'admin_api_oauth_dcr_revoke_tokens', methods: ['DELETE'])]
    public function revokeTokens(Request $request, string $identifier): RedirectResponse
    {
        $this->isTokenValid();

        // DCR で登録した client に限る (手動登録の API クライアントは本機能の対象外)
        $record = $this->dcrClientRepository->findOneBy(['clientIdentifier' => $identifier]);
        $client = null === $record ? null : $this->clientManager->find($identifier);
        if (null === $client) {
            $this->addError('admin.common.delete_error_already_deleted', 'admin');

            return $this->redirectToRoute('admin_api_oauth');
        }

        try {
            $count = $this->dcrConnectionService->revokeTokens($client);
            log_info('DCR クライアントのトークンを失効', ['client_id' => $identifier, 'revoked' => $count]);
            $this->addSuccess(trans('api.admin.oauth.dcr.revoke_tokens__complete', ['%count%' => $count]), 'admin');
        } catch (\Exception $e) {
            $this->addError('api.admin.oauth.dcr.revoke_tokens__error', 'admin');
            log_error('DCR クライアントのトークン失効エラー', ['exception' => $e, 'client_id' => $identifier]);
        }

        return $this->redirectToRoute('admin_api_oauth');
    }

    /**
     * 使われていない DCR クライアントを削除する (eccube:api:mcp:cleanup-dcr-clients と同じ条件)。
     */
    #[Route(path: '/%eccube_admin_route%/api/oauth/dcr/cleanup', name: 'admin_api_oauth_dcr_cleanup', methods: ['DELETE'])]
    public function cleanup(Request $request): RedirectResponse
    {
        $this->isTokenValid();

        try {
            $result = $this->dcrClientCleaner->cleanup(new \DateTime(), DcrClientCleaner::DEFAULT_GRACE_DAYS, false);
            // 破壊的操作の監査証跡として、 コマンドと同じく何を消したかを残す
            log_info('DCR クライアントを整理', [
                'examined' => $result->examinedCount,
                'kept_active' => $result->keptActiveCount,
                'deleted' => $result->deletedCount(),
                'deleted_client_ids' => $result->deletedClientIdentifiers,
            ]);
            $this->addSuccess(trans('api.admin.oauth.dcr.cleanup__complete', ['%count%' => $result->deletedCount()]), 'admin');
        } catch (\Exception $e) {
            $this->addError('api.admin.oauth.dcr.cleanup__error', 'admin');
            log_error('DCR クライアントの整理エラー', ['exception' => $e]);
        }

        return $this->redirectToRoute('admin_api_oauth');
    }
}
