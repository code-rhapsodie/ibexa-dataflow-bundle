<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Tests\Mcp;

use CodeRhapsodie\IbexaDataflowBundle\Mcp\RunConfirmation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

class RunConfirmationTest extends TestCase
{
    private function confirmation(string $user = 'alice', string $secret = 's3cret'): RunConfirmation
    {
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser($user, null), 'main'));

        return new RunConfirmation($secret, $storage);
    }

    public function testSameRequestGivesSameToken(): void
    {
        $c = $this->confirmation();
        $token = $c->create(1, 'Type', ['a' => 1], 'Label');

        $this->assertTrue($c->isValid($c->create(1, 'Type', ['a' => 1], 'Label'), $token));
    }

    public function testTokenIsBoundToTheRequest(): void
    {
        $c = $this->confirmation();
        $token = $c->create(1, 'Type', ['a' => 1], 'Label');

        $this->assertFalse($c->isValid($c->create(1, 'Type', ['a' => 2], 'Label'), $token));
        $this->assertFalse($c->isValid($c->create(2, 'Type', ['a' => 1], 'Label'), $token));
        $this->assertFalse($c->isValid($c->create(1, 'Other', ['a' => 1], 'Label'), $token));
    }

    public function testTokenIsBoundToTheUserAndSecret(): void
    {
        $token = $this->confirmation()->create(1, 'Type', [], 'Label');

        $this->assertFalse($this->confirmation('bob')->isValid($this->confirmation('bob')->create(1, 'Type', [], 'Label'), $token));
        $this->assertFalse($this->confirmation('alice', 'other')->isValid($this->confirmation('alice', 'other')->create(1, 'Type', [], 'Label'), $token));
    }
}
