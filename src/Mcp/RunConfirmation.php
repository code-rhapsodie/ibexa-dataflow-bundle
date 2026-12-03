<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Mcp;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Stateless confirmation token for the "run dataflow" tool.
 *
 * The token is bound to the exact run request and to the current user, so it cannot be reused for
 * another dataflow, other options or another user.
 */
final readonly class RunConfirmation
{
    public function __construct(private string $secret, private TokenStorageInterface $tokenStorage)
    {
    }

    /**
     * @param array<mixed> $options
     */
    public function create(?int $scheduledDataflowId, string $type, array $options, string $label): string
    {
        $payload = json_encode([$scheduledDataflowId, $type, $options, $label, $this->tokenStorage->getToken()?->getUserIdentifier()], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, $this->secret);
    }

    public function isValid(string $expected, string $given): bool
    {
        return hash_equals($expected, $given);
    }
}
