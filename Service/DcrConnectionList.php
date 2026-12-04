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

/**
 * 管理画面に表示する DCR クライアントの接続の一覧。
 */
final readonly class DcrConnectionList
{
    /**
     * @param list<DcrConnection> $connections 許可済み・接続可能なものはすべて、 それ以外は新しい順に上限まで
     * @param int                 $hiddenCount 上限を超えたため表示しなかった、 未許可で接続できないクライアントの数
     */
    public function __construct(
        public array $connections,
        public int $hiddenCount,
    ) {
    }
}
