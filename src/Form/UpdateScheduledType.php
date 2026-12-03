<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Form;

use CodeRhapsodie\DataflowBundle\Entity\ScheduledDataflow;
use Ibexa\AdminUi\Form\Type\DateTimePickerType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class UpdateScheduledType extends AbstractType
{
    public function __construct(private readonly DataflowOptionsFieldManager $optionsFieldManager)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('label', TextType::class, [
                'label' => 'coderhapsodie.dataflow.label',
            ])
            ->add('options', YamlType::class, $this->optionsFieldManager->fieldOptions())
            ->add('frequency', FrequencyType::class, [
                'attr' => [
                    'title' => 'coderhapsodie.dataflow.frequency.title',
                ],
                'label' => 'coderhapsodie.dataflow.frequency',
            ])
            ->add('next', DateTimePickerType::class, [
                'label' => 'coderhapsodie.dataflow.update.next',
            ])
        ;

        $this->optionsFieldManager->register($builder, false);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ScheduledDataflow::class,
        ]);
    }
}
