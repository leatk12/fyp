<?php

namespace App\Form;

use App\Entity\HubAction;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type as T;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

class HubActionType extends AbstractType
{
    private const PERFORMED_BY_CHOICES = [
        'Susan' => 'Susan',
        'Lea' => 'Lea',
        'Volunteer' => 'Volunteer',
        'Other' => 'Other',
    ];

    public function buildForm(
        FormBuilderInterface $builder,
        array $options
    ): void {
        $builder
            ->add('date', T\DateType::class, [
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'label' => 'Date',
            ])
            ->add('performedBy', T\ChoiceType::class, [
                'label' => 'Appointment performed by',
                'choices' => self::PERFORMED_BY_CHOICES,
                'placeholder' => 'Not recorded',
                'required' => false,
                'expanded' => false,
                'multiple' => false,
            ])
            ->add('actionLocation', T\ChoiceType::class, [
                'label' => 'Where was the action performed?',
                'choices' => HubAction::ACTION_LOCATION_CHOICES,
                'placeholder' => 'Select...',
                'required' => false,
            ])
            ->add('actionLocationOther', T\TextType::class, [
                'label' => 'If Other, describe the location',
                'required' => false,
            ])
            ->add('action', T\TextareaType::class, [
                'label' => 'Actions taken, referrals and support',
                'attr' => ['rows' => 5],
            ])
            ->add('achievements', T\TextareaType::class, [
                'label' => 'Achievements',
                'required' => false,
                'attr' => ['rows' => 3],
            ])
            ->add('outcome', T\NumberType::class, [
                'label' => 'Numeric outcome',
                'help' => 'Optional numeric outcome, matching the existing Independent Age module.',
                'required' => false,
                'input' => 'string',
                'scale' => 2,
            ]);

        /*
         * Preserve names entered before this field became a dropdown.
         * New actions offer only the four standard choices.
         */
        $builder->addEventListener(
            FormEvents::PRE_SET_DATA,
            static function (FormEvent $event): void {
                $action = $event->getData();

                if (!$action instanceof HubAction) {
                    return;
                }

                $currentValue = $action->performedBy;

                if (
                    $currentValue === null
                    || $currentValue === ''
                    || in_array(
                        $currentValue,
                        self::PERFORMED_BY_CHOICES,
                        true
                    )
                ) {
                    return;
                }

                $choices = self::PERFORMED_BY_CHOICES;

                $choices[
                'Previously recorded: ' . $currentValue
                ] = $currentValue;

                $event->getForm()->add(
                    'performedBy',
                    T\ChoiceType::class,
                    [
                        'label' => 'Appointment performed by',
                        'choices' => $choices,
                        'placeholder' => 'Not recorded',
                        'required' => false,
                        'expanded' => false,
                        'multiple' => false,
                        'help' => 'This action contains a previously entered name. You can retain it or select one of the standard options.',
                    ]
                );
            }
        );
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => HubAction::class,
            'csrf_protection' => true,
            'csrf_token_id' => 'hub_action',
        ]);
    }
}