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

namespace Plugin\Api44\Form\Type\Admin;

use Eccube\Common\EccubeConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class OAuth2AuthorizationType extends AbstractType
{
    /**
     * @var EccubeConfig
     */
    protected EccubeConfig $eccubeConfig;

    public function __construct(EccubeConfig $eccubeConfig)
    {
        $this->eccubeConfig = $eccubeConfig;
    }

    /**
     * {@inheritdoc}
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // TODO
        $builder
            ->add('client_id', HiddenType::class, [
                'constraints' => [
                    new Assert\NotBlank(),
                ],
            ])
            ->add('client_secret', HiddenType::class, [
                //                'constraints' => [
                //                     new Assert\NotBlank(),
                //                ],
            ])
            ->add('redirect_uri', HiddenType::class, [
                //                'constraints' => [
                //                    new Assert\NotBlank(),
                //                ],
            ])
            ->add('response_type', HiddenType::class, [
                'constraints' => [
                    // new Assert\NotBlank(),
                ],
            ])
            ->add('state', HiddenType::class, [
                'constraints' => [
                    new Assert\NotBlank(),
                ],
            ])
            ->add('scope', HiddenType::class, [
                'constraints' => [
                    new Assert\NotBlank(),
                ],
            ])
            ->add('approve', SubmitType::class)
            ->add('deny', SubmitType::class);

        // 許可するスコープを管理者が選ぶ (#204)。 選べるのは client が要求したスコープだけで、 それ以外の値は
        // ChoiceType が不正な選択として弾く。 未選択の扱いは「許可」と「拒否」で変わるため、 ここでは必須にせず
        // 呼び出し側 (AuthorizationRequestResolveListener) で判定する
        if ([] !== $options['selectable_scopes']) {
            $builder->add('approved_scopes', ChoiceType::class, [
                'choices' => array_combine($options['selectable_scopes'], $options['selectable_scopes']),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'data' => $options['selectable_scopes'],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            // 空なら選択欄を出さない (要求されたスコープをそのまま許可する)
            'selectable_scopes' => [],
        ]);
        $resolver->setAllowedTypes('selectable_scopes', 'string[]');
    }

    public function getBlockPrefix(): string
    {
        return 'oauth_authorization';
    }
}
