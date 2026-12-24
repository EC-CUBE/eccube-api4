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

namespace Plugin\Api44\Entity;

use Doctrine\ORM\Mapping as ORM;
use Eccube\Entity\AbstractEntity;
use Plugin\Api44\Repository\DcrClientRepository;

/**
 * 動的クライアント登録 (DCR) で作成した OAuth クライアントの追跡メタデータ。
 *
 * league の oauth2_client / oauth2_access_token には作成時刻・許可日時・利用日時が無い。
 * 死蔵クライアント掃除の grace 判定 (登録直後の in-flight な client を消さない) に使う作成時刻と、
 * 管理画面で接続の状態を確かめるための許可者・許可日時・最終利用日時をここで保持する。
 * 認証の正本は league の Client (oauth2_client)。 本エンティティはその識別子を参照するだけ。
 */
#[ORM\Table(name: 'plg_api_dcr_client')]
#[ORM\Entity(repositoryClass: DcrClientRepository::class)]
class DcrClient extends AbstractEntity
{
    /**
     * @var int|null
     */
    #[ORM\Column(name: 'id', type: 'integer', options: ['unsigned' => true])]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private ?int $id = null;

    /**
     * @var string league Client の識別子 (oauth2_client.identifier)。 掃除対象の特定に使う
     */
    #[ORM\Column(name: 'client_identifier', type: 'string', length: 32, unique: true)]
    private string $clientIdentifier;

    /**
     * @var \DateTime DCR 登録時刻 (grace 判定の基準)
     */
    #[ORM\Column(name: 'create_date', type: 'datetimetz')]
    private \DateTime $createDate;

    /**
     * @var int|null 同意画面で許可した管理者 (dtb_member.id)。 未許可なら null
     *
     * 管理者を削除しても FK 違反にならないよう、 関連ではなく ID だけを持つ (McpToken::$memberId と同じ方針)。
     */
    #[ORM\Column(name: 'authorized_member_id', type: 'integer', nullable: true, options: ['unsigned' => true])]
    private ?int $authorizedMemberId = null;

    /**
     * @var \DateTime|null 同意画面で最後に許可した日時。 未許可なら null
     */
    #[ORM\Column(name: 'authorized_date', type: 'datetimetz', nullable: true)]
    private ?\DateTime $authorizedDate = null;

    /**
     * @var list<string>|null 同意画面で許可したスコープ (#204)。 発行するトークンのスコープをこの範囲に絞る
     *
     * 空 (NULL) なら絞らない。 本機能より前に許可された client が該当する。
     */
    #[ORM\Column(name: 'approved_scopes', type: 'simple_array', nullable: true)]
    private ?array $approvedScopes = null;

    /**
     * @var \DateTime|null アクセストークンで最後に認証された日時。 書き込みを間引くため最大 1 分遅れる
     */
    #[ORM\Column(name: 'last_used_date', type: 'datetimetz', nullable: true)]
    private ?\DateTime $lastUsedDate = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClientIdentifier(): string
    {
        return $this->clientIdentifier;
    }

    public function setClientIdentifier(string $clientIdentifier): void
    {
        $this->clientIdentifier = $clientIdentifier;
    }

    public function getCreateDate(): \DateTime
    {
        return $this->createDate;
    }

    public function setCreateDate(\DateTime $createDate): void
    {
        $this->createDate = $createDate;
    }

    public function getAuthorizedMemberId(): ?int
    {
        return $this->authorizedMemberId;
    }

    public function setAuthorizedMemberId(?int $authorizedMemberId): void
    {
        $this->authorizedMemberId = $authorizedMemberId;
    }

    public function getAuthorizedDate(): ?\DateTime
    {
        return $this->authorizedDate;
    }

    public function setAuthorizedDate(?\DateTime $authorizedDate): void
    {
        $this->authorizedDate = $authorizedDate;
    }

    public function getLastUsedDate(): ?\DateTime
    {
        return $this->lastUsedDate;
    }

    public function setLastUsedDate(?\DateTime $lastUsedDate): void
    {
        $this->lastUsedDate = $lastUsedDate;
    }

    /**
     * @return list<string>
     */
    public function getApprovedScopes(): array
    {
        return $this->approvedScopes ?? [];
    }

    /**
     * @param list<string> $approvedScopes
     */
    public function setApprovedScopes(array $approvedScopes): void
    {
        $this->approvedScopes = $approvedScopes;
    }
}
