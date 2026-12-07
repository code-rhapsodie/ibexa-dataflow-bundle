<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Mcp;

use CodeRhapsodie\DataflowBundle\DataflowType\AbstractDataflowType;
use CodeRhapsodie\DataflowBundle\DataflowType\DataflowTypeInterface;
use CodeRhapsodie\DataflowBundle\Registry\DataflowTypeRegistryInterface;
use Symfony\Component\OptionsResolver\Exception\ExceptionInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Describes and validates the options of a dataflow type, using the same OptionsResolver configuration
 * as the one the dataflow uses when it runs (`AbstractDataflowType::configureOptions()`).
 */
final readonly class DataflowOptionsInspector
{
    public function __construct(private DataflowTypeRegistryInterface $registry)
    {
    }

    /**
     * @return array{defined: list<string>, required: list<string>}|null null when the dataflow type does not declare its options
     */
    public function describe(DataflowTypeInterface $dataflowType): ?array
    {
        $resolver = $this->createResolver($dataflowType);
        if ($resolver === null) {
            return null;
        }

        return [
            'defined' => array_values($resolver->getDefinedOptions()),
            'required' => array_values($resolver->getRequiredOptions()),
        ];
    }

    /**
     * @param array<mixed> $options
     *
     * @throws \InvalidArgumentException when the options are not valid for this dataflow type
     */
    public function validate(string $type, array $options): void
    {
        $resolver = $this->createResolver($this->registry->getDataflowType($type));
        if ($resolver === null) {
            return;
        }

        try {
            $resolver->resolve($options);
        } catch (ExceptionInterface $e) {
            throw new \InvalidArgumentException('Invalid options for this dataflow type: '.$e->getMessage(), 0, $e);
        }
    }

    private function createResolver(DataflowTypeInterface $dataflowType): ?OptionsResolver
    {
        if (!$dataflowType instanceof AbstractDataflowType) {
            return null;
        }

        $resolver = new OptionsResolver();
        // configureOptions() is protected in AbstractDataflowType.
        new \ReflectionMethod($dataflowType, 'configureOptions')->invoke($dataflowType, $resolver);

        return $resolver;
    }
}
