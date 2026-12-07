<?php

declare(strict_types=1);

/*
 * ibexa/mcp is only available from Ibexa's private repository, so it cannot be a dev dependency of this open
 * source bundle. Minimal stand-ins of the contracts used by the bundle are declared here, only when the real
 * packages are not installed.
 */

namespace Ibexa\Contracts\Mcp {
    if (!interface_exists(McpCapabilityInterface::class)) {
        interface McpCapabilityInterface
        {
        }
    }
}

namespace Ibexa\Contracts\Mcp\Attribute {
    if (!class_exists(McpTool::class)) {
        #[\Attribute(\Attribute::TARGET_METHOD)]
        final readonly class McpTool
        {
            public function __construct(
                public array $servers = [],
                public ?string $name = null,
                public ?string $description = null,
                public ?string $title = null,
                public ?\Mcp\Schema\ToolAnnotations $annotations = null,
                public ?array $icons = null,
                public ?array $meta = null,
                public ?array $outputSchema = null,
            ) {
            }
        }
    }
}

namespace Mcp\Schema {
    if (!class_exists(ToolAnnotations::class)) {
        final readonly class ToolAnnotations
        {
            public function __construct(
                public ?bool $readOnlyHint = null,
                public ?bool $destructiveHint = null,
                public ?bool $idempotentHint = null,
                public ?bool $openWorldHint = null,
            ) {
            }
        }
    }
}

namespace Mcp\Exception {
    if (!interface_exists(ExceptionInterface::class)) {
        interface ExceptionInterface extends \Throwable
        {
        }
    }

    if (!class_exists(ToolCallException::class)) {
        final class ToolCallException extends \RuntimeException implements ExceptionInterface
        {
        }
    }
}
