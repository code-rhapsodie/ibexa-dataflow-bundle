<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Tests\Form;

use CodeRhapsodie\DataflowBundle\DataflowType\AbstractDataflowType;
use CodeRhapsodie\DataflowBundle\DataflowType\DataflowBuilder;
use CodeRhapsodie\DataflowBundle\Entity\Job;
use CodeRhapsodie\DataflowBundle\Registry\DataflowTypeRegistry;
use CodeRhapsodie\IbexaDataflowBundle\Form\DataflowOptionsFieldManager;
use CodeRhapsodie\IbexaDataflowBundle\Form\OptionsFormTypeProviderInterface;
use CodeRhapsodie\IbexaDataflowBundle\Form\YamlType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\Forms;

final class FormDataflowStub extends AbstractDataflowType implements OptionsFormTypeProviderInterface
{
    public function getLabel(): string
    {
        return 'form stub';
    }

    public function getOptionsFormType(): string
    {
        return StubOptionsType::class;
    }

    protected function configureOptions(\Symfony\Component\OptionsResolver\OptionsResolver $optionsResolver): void
    {
        $optionsResolver->setDefined(['url', 'limit', 'dry']);
        $optionsResolver->setAllowedTypes('limit', 'int');
        $optionsResolver->setAllowedValues('limit', static fn (int $v): bool => $v <= 100);
    }

    protected function buildDataflow(DataflowBuilder $builder, array $options): void
    {
    }
}

final class PlainDataflowStub extends AbstractDataflowType
{
    public function getLabel(): string
    {
        return 'plain stub';
    }

    protected function buildDataflow(DataflowBuilder $builder, array $options): void
    {
    }
}

final class StubOptionsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('url', TextType::class, ['required' => false])
            ->add('limit', IntegerType::class, ['required' => false])
            ->add('dry', CheckboxType::class, ['required' => false]);
    }
}

final class DataflowOptionsFieldManagerTest extends TestCase
{
    private FormFactoryInterface $factory;

    private DataflowOptionsFieldManager $manager;

    protected function setUp(): void
    {
        $registry = new DataflowTypeRegistry();
        $registry->registerDataflowType(new FormDataflowStub());
        $registry->registerDataflowType(new PlainDataflowStub());

        $this->factory = Forms::createFormFactory();
        $this->manager = new DataflowOptionsFieldManager($registry, $this->factory);
    }

    private function build(Job $job, bool $follow)
    {
        $builder = $this->factory->createBuilder(\Symfony\Component\Form\Extension\Core\Type\FormType::class, $job, ['data_class' => Job::class]);
        $builder
            ->add('dataflowType', TextType::class)
            ->add('options', YamlType::class, $this->manager->fieldOptions());
        $this->manager->register($builder, $follow);

        return $builder->getForm();
    }

    public function testProviderTypeGivesOneFieldPerOption(): void
    {
        $job = new Job();
        $job->setDataflowType(FormDataflowStub::class);
        $form = $this->build($job, true);

        self::assertSame(['url', 'limit', 'dry'], array_keys($form->get('options')->all()));
        self::assertSame(['dataflowType', 'options'], array_keys($form->all()));
    }

    public function testFallbackToYamlForPlainDataflow(): void
    {
        $job = new Job();
        $job->setDataflowType(PlainDataflowStub::class);
        $form = $this->build($job, true);

        self::assertSame('coderhapsodie_port_yaml', $form->get('options')->getConfig()->getType()->getBlockPrefix());
    }

    public function testSubmitFollowsSubmittedTypeAndDropsEmptyOptions(): void
    {
        $job = new Job();
        $form = $this->build($job, true);
        $form->submit([
            'dataflowType' => FormDataflowStub::class,
            'options' => ['url' => 'http://x', 'limit' => '', 'dry' => '1'],
        ]);

        self::assertTrue($form->isValid());
        self::assertSame(['url' => 'http://x', 'dry' => true], $job->getOptions());
    }

    public function testFixedTypeIgnoresSubmittedType(): void
    {
        $job = new Job();
        $job->setDataflowType(FormDataflowStub::class);
        $form = $this->build($job, false);
        $form->submit(['dataflowType' => PlainDataflowStub::class, 'options' => ['limit' => '5']]);

        self::assertSame(['limit' => 5, 'dry' => false], $job->getOptions());
    }

    public function testResolverErrorsAreReportedOnTheOptionsField(): void
    {
        $job = new Job();
        $form = $this->build($job, true);
        $form->submit(['dataflowType' => FormDataflowStub::class, 'options' => ['limit' => '500']]);

        self::assertFalse($form->isValid());
        self::assertCount(1, $form->get('options')->getErrors());
    }

    public function testValidOptionsPassTheResolver(): void
    {
        $job = new Job();
        $form = $this->build($job, true);
        $form->submit(['dataflowType' => FormDataflowStub::class, 'options' => ['limit' => '5']]);

        self::assertTrue($form->isValid());
    }
}
