<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\DependencyInjection;

use CodeRhapsodie\IbexaDataflowBundle\Core\Field\FieldValueCreatorInterface;
use Ibexa\Contracts\Mcp\McpCapabilityInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

class CodeRhapsodieIbexaDataflowExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('coderhapsodie.ibexa_dataflow.admin_login_or_id', $config['admin_login_or_id']);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.yaml');

        // MCP tools are only available with Ibexa 5.0.8+ and ibexa/mcp.
        if (interface_exists(McpCapabilityInterface::class)) {
            $loader->load('services/mcp.yaml');
        }

        $container
            ->registerForAutoconfiguration(FieldValueCreatorInterface::class)
            ->addTag('coderhapsodie.ibexa_dataflow.field_value_creator')
        ;
    }
}
