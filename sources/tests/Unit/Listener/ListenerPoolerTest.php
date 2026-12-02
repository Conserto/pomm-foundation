<?php

/*
 * This file is part of the PommProject/Foundation package.
 *
 * (c) 2014 - 2015 Grégoire HUBERT <hubert.greg@gmail.com>
 * (c) Conserto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PommProject\Foundation\Tests\Unit\Listener;

use PHPUnit\Framework\Attributes\CoversClass;
use PommProject\Foundation\Exception\FoundationException;
use PommProject\Foundation\Listener\Listener;
use PommProject\Foundation\Listener\ListenerPooler;
use PommProject\Foundation\Session\Session;
use PommProject\Foundation\Tester\FoundationSessionTestCase;

#[CoversClass(ListenerPooler::class)]
final class ListenerPoolerTest extends FoundationSessionTestCase
{
    /** @var array<string, array<int, string>> captured notify() arguments per listener identifier */
    private array $notifyCalls = [];

    /**
     * @throws FoundationException from buildSession() / registerClientPooler() / getPoolerForType()
     */
    public function testNotifySingleListener(): void
    {
        $session = $this->buildSession();
        $session->registerClientPooler(new ListenerPooler());

        self::assertInstanceOf(
            ListenerPooler::class,
            $this->getListenerPooler($session)->notify('pika', ['data' => 1])
        );

        self::assertSame(['pika'], $this->notifyCalls['pika']);
        self::assertArrayNotHasKey('chu', $this->notifyCalls);
    }

    /**
     * @throws FoundationException from buildSession() / registerClientPooler() / getPoolerForType()
     */
    public function testNotifyMultipleListeners(): void
    {
        $session = $this->buildSession();
        $session->registerClientPooler(new ListenerPooler());

        $this->getListenerPooler($session)->notify(['pika', 'chu', 'whatever'], ['data' => 1]);

        self::assertContains('pika', $this->notifyCalls['pika']);
        self::assertContains('chu', $this->notifyCalls['chu']);
    }

    /**
     * @throws FoundationException from buildSession() / registerClientPooler() / getPoolerForType()
     */
    public function testNotifyAllListeners(): void
    {
        $session = $this->buildSession();
        $session->registerClientPooler(new ListenerPooler());

        self::assertInstanceOf(
            ListenerPooler::class,
            $this->getListenerPooler($session)->notify('*', ['data' => 1])
        );

        self::assertContains('*', $this->notifyCalls['pika']);
        self::assertContains('*', $this->notifyCalls['chu']);
    }

    /**
     * @throws FoundationException from buildSession() / registerClientPooler() / getPoolerForType()
     */
    public function testNotifyWithSubspace(): void
    {
        $session = $this->buildSession();
        $session->registerClientPooler(new ListenerPooler());

        self::assertInstanceOf(
            ListenerPooler::class,
            $this->getListenerPooler($session)->notify('pika:plop', ['data' => 1])
        );

        self::assertSame(['pika:plop'], $this->notifyCalls['pika']);
        self::assertArrayNotHasKey('chu', $this->notifyCalls);
    }

    /**
     * @throws FoundationException from registerClient()
     */
    protected function initializeSession(Session $session): void
    {
        // Real listeners whose action records each event name dispatched to them.
        foreach (['pika', 'chu'] as $identifier) {
            $session->registerClient(new Listener($identifier)->attachAction(
                function (string $name) use ($identifier): void {
                    $this->notifyCalls[$identifier][] = $name;
                }
            ));
        }
    }

    /** @throws FoundationException */
    private function getListenerPooler(Session $session): ListenerPooler
    {
        $pooler = $session->getPoolerForType('listener');
        self::assertInstanceOf(ListenerPooler::class, $pooler);

        return $pooler;
    }
}
