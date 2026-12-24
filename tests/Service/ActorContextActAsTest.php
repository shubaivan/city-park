<?php

namespace App\Tests\Service;

use App\Service\ActionLog\ActorContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/** A console command acting for a panel login is journalled under that login, not as console. */
class ActorContextActAsTest extends TestCase
{
    public function testTheLoginReplacesTheCommandName(): void
    {
        $actor = new ActorContext(new TokenStorage(), new RequestStack());
        $actor->markCommand('resident:set-role');
        $this->assertSame('console:resident:set-role', $actor->actor());

        $actor->actAs('main_admin');
        $this->assertSame('main_admin', $actor->actor());
    }
}
