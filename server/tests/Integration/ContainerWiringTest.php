<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Cli\Application;
use Polder\Cli\Command;
use Polder\Jobs\JobHandler;
use Polder\Jobs\WorkerRunner;
use Polder\Notify\AdminNotifier;
use Polder\Notify\Notifier;
use Polder\Tests\TestCase;

/** Alle registrierten Jobs, Befehle und Controller lassen sich aus dem Container bauen. */
final class ContainerWiringTest extends TestCase
{
    public function testEverythingResolves(): void
    {
        $base = dirname(__DIR__, 2);
        /** @var array<string, class-string> $jobs */
        $jobs = require $base . '/config/jobs.php';
        foreach ($jobs as $type => $class) {
            self::assertInstanceOf(JobHandler::class, $this->c->get($class), $type);
        }
        /** @var list<class-string> $commands */
        $commands = require $base . '/config/commands.php';
        $names = [];
        foreach ($commands as $class) {
            $cmd = $this->c->get($class);
            self::assertInstanceOf(Command::class, $cmd);
            $names[] = $cmd->name();
        }
        foreach (['schedule:tick', 'notify:send', 'notify:test', 'session:list', 'session:revoke', 'storage:status',
                  'storage:verify', 'key:rotate', 'recover:scan', 'jobs:list', 'jobs:retry', 'storage:register', 'storage:list',
                  'storage:set'] as $n) {
            self::assertContains($n, $names);
        }
        foreach (glob($base . '/src/Api/*Controller.php') ?: [] as $file) {
            $class = 'Polder\\Api\\' . basename($file, '.php');
            self::assertIsObject($this->c->get($class), $class);
        }
        self::assertInstanceOf(AdminNotifier::class, $this->c->get(Notifier::class));
        self::assertInstanceOf(WorkerRunner::class, $this->c->get(WorkerRunner::class));
        self::assertInstanceOf(Application::class, $this->c->get(Application::class));
        self::assertInstanceOf(\Slim\App::class, $this->c->get(\Slim\App::class));
    }
}
