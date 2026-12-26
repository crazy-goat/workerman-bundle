<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidEventLoopException;
use Workerman\Events\Event;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;

/**
 * @see docs/configuration.md#event-loop
 */
enum EventLoop: string
{
    case Auto = 'auto';
    case Select = 'select';
    case Event = 'event';

    /**
     * @throws InvalidEventLoopException
     */
    public static function fromConfig(mixed $value): self
    {
        if ($value === null || $value === '') {
            return self::Auto;
        }

        return (\is_string($value) ? self::tryFrom($value) : null) ?? throw new InvalidEventLoopException(\sprintf(
            'Invalid "workerman.event_loop" value %s. Allowed values: "%s".',
            \var_export($value, true),
            \implode('", "', \array_column(self::cases(), 'value')),
        ));
    }

    /**
     * @return class-string<EventInterface>|null
     * @throws InvalidEventLoopException
     */
    public function workermanClass(?bool $eventExtensionLoaded = null): ?string
    {
        if ($this === self::Event && !($eventExtensionLoaded ?? \extension_loaded('event'))) {
            throw new InvalidEventLoopException('"workerman.event_loop: event" needs the PHP extension "event" (ext-event), which is not loaded. Install it, or set "event_loop" to "auto" or "select".');
        }

        return match ($this) {
            self::Auto => null,
            self::Select => Select::class,
            self::Event => Event::class,
        };
    }
}
