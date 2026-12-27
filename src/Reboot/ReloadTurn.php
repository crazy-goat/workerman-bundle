<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Reboot;

use CrazyGoat\WorkermanBundle\Worker\RestartBackoff;
use Workerman\Worker;

/**
 * @internal
 * @see docs/reload-strategies.md#one-worker-at-a-time-with-reuse_port
 */
final class ReloadTurn
{
    private const LIMIT_SECONDS = 30.0;

    private static ?self $current = null;

    /** @var \Closure(): float */
    private readonly \Closure $now;

    /**
     * @param (\Closure(): float)|null $now
     */
    public function __construct(
        private readonly RestartBackoff $state,
        private readonly string $server,
        private readonly int $worker,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): float => hrtime(true) / 1e9;
    }

    public static function join(Worker $worker, RestartBackoff $state, string $server): void
    {
        self::$current = $worker->reusePort && $worker->count > 1 ? new self($state, $server, $worker->id) : null;
        self::$current?->release();
    }

    public static function take(): bool
    {
        return self::$current?->acquire() ?? true;
    }

    public function acquire(): bool
    {
        $now = ($this->now)();

        return $this->state->withLockedFile($this->server, function (mixed $file) use ($now): bool {
            [$holder, $until] = $this->read($file);
            if ($holder !== null && $until > $now) {
                return $holder === $this->worker;
            }

            ftruncate($file, 0);
            rewind($file);
            fwrite($file, sprintf('%d %F', $this->worker, $now + self::LIMIT_SECONDS));

            return true;
        }) !== false;
    }

    public function release(): void
    {
        $this->state->withLockedFile($this->server, function (mixed $file): void {
            if ($this->read($file)[0] === $this->worker) {
                ftruncate($file, 0);
            }
        });
    }

    /**
     * @param resource $file
     * @return array{?int, float}
     */
    private function read(mixed $file): array
    {
        $parts = explode(' ', (string) stream_get_contents($file, offset: 0));

        return \count($parts) === 2 ? [(int) $parts[0], (float) $parts[1]] : [null, 0.0];
    }
}
