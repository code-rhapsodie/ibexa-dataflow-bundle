<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Form;

use CodeRhapsodie\DataflowBundle\Entity\Job;
use Ibexa\AdminUi\Form\Type\DateTimePickerType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class CreateOneshotType extends AbstractType
{
    public function __construct(private readonly DataflowOptionsFieldManager $optionsFieldManager)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('label', TextType::class, [
                'label' => 'coderhapsodie.dataflow.oneshot.label',
            ])
            ->add('dataflowType', DataflowTypeChoiceType::class, [
                'label' => 'coderhapsodie.dataflow.dataflowType',
            ])
            ->add('options', YamlType::class, $this->optionsFieldManager->fieldOptions())
            ->add('requestedDate', DateTimePickerType::class, [
                'label' => 'coderhapsodie.dataflow.requestedDate',
            ])
        ;

        $this->optionsFieldManager->register($builder, true);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Job::class,
        ]);
    }
}
