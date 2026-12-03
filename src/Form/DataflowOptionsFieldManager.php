<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Form;

use CodeRhapsodie\DataflowBundle\Registry\DataflowTypeRegistryInterface;
use Ibexa\AdminUi\Form\Type\DateTimePickerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\Exception\ExceptionInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Makes the "options" field of a job / scheduled dataflow form depend on the selected dataflow type.
 */
class DataflowOptionsFieldManager
{
    public const string ROW_ATTRIBUTE = 'data-dataflow-options';
    /** Marks the row of a dataflow that declares no option: the field stays (it submits an empty value) but the UI hides it */
    public const string NO_OPTIONS_ATTRIBUTE = 'data-dataflow-no-options';

    public function __construct(
        private readonly DataflowTypeRegistryInterface $registry,
        private readonly FormFactoryInterface $formFactory,
    ) {
    }

    /**
     * @param bool $followSubmittedType true when the dataflow type is a field of the form, false when it is fixed by the bound data
     */
    public function register(FormBuilderInterface $builder, bool $followSubmittedType): void
    {
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($followSubmittedType): void {
            $type = $this->typeFromData($event->getData());
            if ($type === null && $followSubmittedType) {
                // Nothing selected yet: the browser shows the first choice, so the options match it
                $type = $this->firstDataflowType($event->getForm());
            }
            $this->setField($event->getForm(), $type);
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($followSubmittedType): void {
            $form = $event->getForm();
            if ($followSubmittedType) {
                $submitted = $event->getData();
                $type = is_array($submitted) && is_string($submitted['dataflowType'] ?? null) ? $submitted['dataflowType'] : null;
            } else {
                $type = $this->typeFromData($form->getData());
            }
            $this->setField($form, $type);
        });

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($followSubmittedType): void {
            $form = $event->getForm();
            if (!$form->has('options') || !$form->get('options')->isValid()) {
                return;
            }
            $type = $followSubmittedType && $form->has('dataflowType')
                ? $form->get('dataflowType')->getData()
                : $this->typeFromData($form->getData());
            $options = $form->get('options')->getData();

            $error = is_string($type) ? $this->validateOptions($type, is_array($options) ? $options : []) : null;
            if ($error !== null) {
                $form->get('options')->addError(new FormError($error));
            }
        });
    }

    /**
     * Validates the options with the OptionsResolver of the dataflow type, as done when the job runs.
     *
     * @return string|null the error message, null when the options are valid
     */
    public function validateOptions(string $dataflowType, array $options): ?string
    {
        try {
            $type = $this->registry->getDataflowType($dataflowType);
        } catch (\Throwable) {
            return null;
        }

        $resolver = new OptionsResolver();
        // configureOptions() is protected: it is called from the scope of the dataflow type
        $configure = \Closure::bind(static function (object $type, OptionsResolver $resolver): void {
            if (method_exists($type, 'configureOptions')) {
                $type->configureOptions($resolver);
            }
        }, null, $type::class);

        try {
            $configure($type, $resolver);
            $resolver->resolve($options);
        } catch (ExceptionInterface $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Whether the dataflow type declares at least one option (through the OptionsResolver, as done when the job runs).
     */
    public function hasOptions(string $dataflowType): bool
    {
        try {
            $type = $this->registry->getDataflowType($dataflowType);
        } catch (\Throwable) {
            return true;
        }

        $resolver = new OptionsResolver();
        $configure = \Closure::bind(static function (object $type, OptionsResolver $resolver): void {
            if (method_exists($type, 'configureOptions')) {
                $type->configureOptions($resolver);
            }
        }, null, $type::class);

        try {
            $configure($type, $resolver);
        } catch (\Throwable) {
            return true;
        }

        return $resolver->getDefinedOptions() !== [];
    }

    public function setField(FormInterface $form, ?string $dataflowType): void
    {
        $formType = $this->resolveFormType($dataflowType);
        if ($formType === null) {
            $options = $this->fieldOptions();
            if ($dataflowType !== null && $dataflowType !== '' && !$this->hasOptions($dataflowType)) {
                $options['row_attr'][self::NO_OPTIONS_ATTRIBUTE] = '';
            }
            $form->add('options', YamlType::class, $options);

            return;
        }

        // The dataflow provides its own fields: the "Options passed to dataflow (YAML)" label does not apply
        $field = $this->formFactory->createNamedBuilder('options', $formType, null, ['label' => false] + $this->fieldOptions() + ['auto_initialize' => false]);
        // Ibexa's DateTimePickerType works with DateTime objects, options are stored as scalars: timestamps in the options.
        $field->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event): void {
            $data = $event->getData();
            if (!is_array($data)) {
                return;
            }
            foreach ($event->getForm()->all() as $name => $child) {
                if ($child->getConfig()->getType()->getInnerType() instanceof DateTimePickerType && is_int($data[$name] ?? null)) {
                    $data[$name] = (new \DateTimeImmutable())->setTimestamp($data[$name]);
                }
            }
            $event->setData($data);
        });
        $field->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if (!is_array($data)) {
                return;
            }
            $data = array_map(static fn (mixed $v): mixed => $v instanceof \DateTimeInterface ? $v->getTimestamp() : $v, $data);
            // Drop options left empty, so that the dataflow's OptionsResolver defaults apply.
            $event->setData(array_filter($data, static fn (mixed $v): bool => $v !== null && $v !== ''));
        });
        $form->add($field->getForm());
    }

    private function firstDataflowType(FormInterface $form): ?string
    {
        if (!$form->has('dataflowType')) {
            return null;
        }

        return array_find($form->get('dataflowType')->getConfig()->getOption('choices') ?? [], fn ($choice) => is_string($choice) && $choice !== '');
    }

    private function typeFromData(mixed $data): ?string
    {
        return is_object($data) && method_exists($data, 'getDataflowType') ? $data->getDataflowType() : null;
    }

    private function resolveFormType(?string $dataflowType): ?string
    {
        if ($dataflowType === null || $dataflowType === '') {
            return null;
        }

        try {
            $type = $this->registry->getDataflowType($dataflowType);
        } catch (\Throwable) {
            return null;
        }

        return $type instanceof OptionsFormTypeProviderInterface ? $type->getOptionsFormType() : null;
    }

    /**
     * Options of the default (YAML) "options" field, to be added in the parent form where the field must appear.
     */
    public function fieldOptions(): array
    {
        return [
            'required' => false,
            // Resolver errors must stay on the field
            'error_bubbling' => false,
            'label' => 'coderhapsodie.dataflow.options',
            'row_attr' => [self::ROW_ATTRIBUTE => ''],
            'attr' => [
                'title' => 'coderhapsodie.dataflow.options.title',
                'placeholder' => 'coderhapsodie.dataflow.options.placeholder',
            ],
        ];
    }
}
