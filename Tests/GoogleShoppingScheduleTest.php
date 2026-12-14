<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Tests;

use GoogleShoppingXml\Scheduler\GenerateFeedsSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Container\ContainerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\DependencyInjection\AddScheduleMessengerPass;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Thelia\Scheduler\TheliaSchedule;
use Thelia\Test\IntegrationTestCase;

/*
 * Separate processes: the stubs the other unit tests of the module declare would shadow the real Propel classes.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GoogleShoppingScheduleTest extends IntegrationTestCase
{
    private const CORE_TASK = 'maintenance:purge';

    public function testTheGenerationJoinsTheScheduleOnTheGivenExpression(): void
    {
        $schedule = (new GenerateFeedsSchedule($this->coreSchedule(), '*/5 * * * *'))->getSchedule();

        self::assertSame('*/5 * * * *', self::commands($schedule)['googleshopping:generateXML'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function expressionsThatLeaveTheTaskOut(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'tab and new line' => ["\t\n"];
    }

    #[DataProvider('expressionsThatLeaveTheTaskOut')]
    public function testAnEmptyExpressionLeavesTheGenerationOut(string $expression): void
    {
        $schedule = (new GenerateFeedsSchedule($this->coreSchedule(), $expression))->getSchedule();

        self::assertArrayNotHasKey('googleshopping:generateXML', self::commands($schedule));
    }

    public function testTheTasksOfTheCoreStayInTheSchedule(): void
    {
        $schedule = (new GenerateFeedsSchedule($this->coreSchedule(), '0 * * * *'))->getSchedule();

        self::assertSame('30 3 * * *', self::commands($schedule)[self::CORE_TASK] ?? null);
        self::assertCount(2, $schedule->getRecurringMessages());
    }

    public function testTheScheduleOfTheCoreKeepsItsStateAndItsLock(): void
    {
        $core = $this->coreSchedule();
        $schedule = (new GenerateFeedsSchedule($core, '0 * * * *'))->getSchedule();

        self::assertSame($core, $schedule);
        self::assertNotNull($schedule->getState());
        self::assertNotNull($schedule->getLock());
        self::assertTrue($schedule->shouldProcessOnlyLastMissedRun());
    }

    /**
     * The module is active in the test database: the schedule a worker consumes is the one of the core
     * wrapped by the module, with the hourly default when the environment sets nothing.
     */
    public function testTheScheduleOfTheShopRunsTheGenerationHourlyByDefault(): void
    {
        self::assertArrayNotHasKey('GOOGLESHOPPINGXML_SCHEDULE', $_SERVER + $_ENV, 'The default is read from an environment that sets nothing.');

        $provider = $this->getService(TheliaSchedule::class);
        self::assertInstanceOf(GenerateFeedsSchedule::class, $provider);

        $commands = self::commands($provider->getSchedule());

        self::assertSame('0 * * * *', $commands['googleshopping:generateXML'] ?? null);
        self::assertArrayHasKey('maintenance:purge', $commands, 'The tasks of the core are still there.');
    }

    /**
     * A shop that keeps its crontab empties the variable: the worker must not run the generation as well.
     */
    public function testAnEmptyVariableLeavesTheGenerationOutOfTheScheduleOfTheShop(): void
    {
        $_SERVER['GOOGLESHOPPINGXML_SCHEDULE'] = $_ENV['GOOGLESHOPPINGXML_SCHEDULE'] = '';

        try {
            $provider = $this->getService(TheliaSchedule::class);
            self::assertInstanceOf(GenerateFeedsSchedule::class, $provider);

            $commands = self::commands($provider->getSchedule());

            self::assertArrayNotHasKey('googleshopping:generateXML', $commands);
            self::assertArrayHasKey('maintenance:purge', $commands, 'The tasks of the core are still there.');
        } finally {
            unset($_SERVER['GOOGLESHOPPINGXML_SCHEDULE'], $_ENV['GOOGLESHOPPINGXML_SCHEDULE']);
        }
    }

    public function testTheWorkerStillConsumesTheScheduleOfTheShopByItsName(): void
    {
        $receivers = static::getContainer()->get('messenger.receiver_locator');
        \assert($receivers instanceof ContainerInterface);

        self::assertTrue($receivers->has('scheduler_thelia'), 'messenger:consume knows no receiver of that name.');
        self::assertInstanceOf(SchedulerTransport::class, $receivers->get('scheduler_thelia'));
    }

    /**
     * The module shares the schedule with the core and with another module that wraps it the same way:
     * Symfony's own pass for the tasks declared by attribute, and each wrapper, still hand a single provider
     * named thelia to the worker, with every task.
     */
    public function testTheWrappersAndTheTasksDeclaredByAttributeShareOneSchedule(): void
    {
        $container = new ContainerBuilder();
        $container->register('messenger.transport_factory')->setSynthetic(true);
        $container->register('messenger.default_serializer')->setSynthetic(true);
        $container->register('core.schedule', Schedule::class)
            ->addMethodCall('add', [(new Definition(RecurringMessage::class, ['30 3 * * *', new Definition(RunCommandMessage::class, [self::CORE_TASK])]))->setFactory([RecurringMessage::class, 'cron'])])
            ->addMethodCall('stateful', [new Definition(ArrayAdapter::class)])
            ->addTag('scheduler.schedule_provider', ['name' => TheliaSchedule::NAME])
            ->setPublic(true);
        $container->register('googleshoppingxml.schedule', GenerateFeedsSchedule::class)
            ->setArguments([new Reference('.inner'), '0 * * * *'])
            ->setDecoratedService('core.schedule');
        $container->register('other.schedule', OtherModuleSchedule::class)
            ->setArguments([new Reference('.inner')])
            ->setDecoratedService('core.schedule');
        $container->register('stock_sync.nightly_check', \stdClass::class)
            ->addTag('scheduler.task', ['schedule' => TheliaSchedule::NAME, 'trigger' => 'cron', 'expression' => '0 5 * * *', 'method' => 'check']);
        $container->addCompilerPass(new AddScheduleMessengerPass());
        $container->compile();

        self::assertCount(1, $container->findTaggedServiceIds('scheduler.schedule_provider'), 'A single provider carries the name of the schedule.');

        $schedule = $container->get('core.schedule')->getSchedule();
        $commands = self::commands($schedule);

        self::assertSame('0 * * * *', $commands['googleshopping:generateXML'] ?? null);
        self::assertSame('30 3 * * *', $commands[self::CORE_TASK] ?? null);
        self::assertSame('*/10 * * * *', $commands['other:task'] ?? null);
        self::assertCount(4, $schedule->getRecurringMessages(), 'The task declared by attribute is there too.');
        self::assertNotNull($schedule->getState());
    }

    private function coreSchedule(): Schedule
    {
        return (new Schedule())
            ->stateful(new ArrayAdapter())
            ->lock((new LockFactory(new InMemoryStore()))->createLock('test_schedule'))
            ->processOnlyLastMissedRun(true)
            ->add(RecurringMessage::cron('30 3 * * *', new RunCommandMessage(self::CORE_TASK)));
    }

    /**
     * @return array<string, string> command => cron expression
     */
    private static function commands(Schedule $schedule): array
    {
        $commands = [];

        foreach ($schedule->getRecurringMessages() as $recurringMessage) {
            foreach ($recurringMessage->getMessages(new MessageContext(TheliaSchedule::NAME, 'id', $recurringMessage->getTrigger(), new \DateTimeImmutable())) as $message) {
                if ($message instanceof RunCommandMessage) {
                    $commands[$message->input] = (string) $recurringMessage->getTrigger();
                }
            }
        }

        return $commands;
    }
}

/**
 * Another module wrapping the schedule of the shop the same way.
 */
final readonly class OtherModuleSchedule implements ScheduleProviderInterface
{
    public function __construct(private ScheduleProviderInterface $inner)
    {
    }

    public function getSchedule(): Schedule
    {
        return $this->inner->getSchedule()->add(RecurringMessage::cron('*/10 * * * *', new RunCommandMessage('other:task')));
    }
}
