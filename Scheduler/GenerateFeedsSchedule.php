<?php

declare(strict_types=1);

namespace GoogleShoppingXml\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Thelia\Scheduler\TheliaSchedule;

/**
 * Adds the generation of the feeds to the schedule of the shop, so a worker consuming
 * `scheduler_thelia` regenerates them without any crontab.
 *
 * The cron expression comes from GOOGLESHOPPINGXML_SCHEDULE, hourly when the variable is not defined
 * (default set by the module class); an empty value leaves the task out,
 * for a shop that keeps its crontab: the crontab and the worker must not both run the command.
 *
 * It wraps the provider of the core, and the schedule it returns is the one of the core (state,
 * lock, tasks) with one more task.
 */
#[AsDecorator(decorates: TheliaSchedule::class)]
final readonly class GenerateFeedsSchedule implements ScheduleProviderInterface
{
    public const COMMAND = 'googleshopping:generateXML';
    public const DEFAULT_EXPRESSION = '0 * * * *';

    public function __construct(
        #[AutowireDecorated]
        private ScheduleProviderInterface $inner,
        #[Autowire(env: 'GOOGLESHOPPINGXML_SCHEDULE')]
        private string $expression,
    ) {
    }

    public function getSchedule(): Schedule
    {
        $schedule = $this->inner->getSchedule();
        $expression = trim($this->expression);

        if ('' !== $expression) {
            $schedule->add(RecurringMessage::cron($expression, new RunCommandMessage(self::COMMAND)));
        }

        return $schedule;
    }
}
