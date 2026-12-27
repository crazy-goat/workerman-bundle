<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Scheduler\Trigger;

use CrazyGoat\WorkermanBundle\Exception\InvalidCronExpressionException;
use CrazyGoat\WorkermanBundle\Exception\InvalidTriggerException;
use Cron\CronExpression;

final class TriggerFactory
{
    /**
     * @see https://en.wikipedia.org/wiki/ISO_8601#Durations
     * @see https://www.php.net/manual/en/dateinterval.createfromdatestring.php
     * @see https://github.com/dragonmantank/cron-expression
     * @throws \InvalidArgumentException
     */
    public static function create(string|int|\DateInterval|\DateTimeImmutable $expression, int $jitter = 0): TriggerInterface
    {
        if (is_string($expression) && preg_match('/^\d+$/', $expression) === 1) {
            $expression = (int) $expression;
        }

        if (is_string($expression)) {
            $dateTime = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $expression);
            if ($dateTime instanceof \DateTimeImmutable) {
                $expression = $dateTime;
            }
        }

        $trigger = match (true) {
            $expression instanceof \DateTimeImmutable => new DateTimeTrigger($expression),
            is_string($expression) && class_exists(CronExpression::class) && CronExpression::isValidExpression($expression) => new CronExpressionTrigger($expression),
            default => self::periodical($expression),
        };

        return $jitter > 0 ? new JitterTrigger($trigger, $jitter) : $trigger;
    }

    /**
     * @throws InvalidTriggerException
     * @throws InvalidCronExpressionException
     */
    private static function periodical(string|int|\DateInterval $expression): PeriodicalTrigger
    {
        try {
            return new PeriodicalTrigger($expression);
        } catch (InvalidTriggerException $e) {
            $fields = is_string($expression) ? count(preg_split('/\s+/', $expression, -1, \PREG_SPLIT_NO_EMPTY) ?: []) : 0;
            if (!is_string($expression) || ($fields !== 5 && $fields !== 6)) {
                throw $e;
            }

            throw new InvalidCronExpressionException(sprintf(
                class_exists(CronExpression::class)
                    ? 'Invalid cron expression "%s"'
                    : 'Cannot use the cron expression "%s": the package "dragonmantank/cron-expression" is not installed. Run "composer require dragonmantank/cron-expression"',
                $expression,
            ), 0, $e);
        }
    }
}
