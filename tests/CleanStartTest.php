<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\CleanStart;
use PHPUnit\Framework\TestCase;

final class CleanStartTest extends TestCase
{
    public function testABinaryThatCannotRunKeepsTheLocksOfTheProcess(): void
    {
        $file = (string) \tempnam(\sys_get_temp_dir(), 'wmb1263');
        $held = \fopen($file, 'c');
        self::assertIsResource($held);
        self::assertTrue(\flock($held, \LOCK_EX | \LOCK_NB));
        $level = \ob_get_level();

        $reason = (new \ReflectionMethod(CleanStart::class, 'execute'))->invoke(null, [], '{}', $file);

        self::assertSame(\sprintf('the PHP binary "%s" cannot be executed', $file), $reason);
        self::assertSame($level, \ob_get_level());
        $other = \fopen($file, 'c');
        self::assertIsResource($other);
        self::assertFalse(\flock($other, \LOCK_EX | \LOCK_NB));
        \fclose($other);
        \fclose($held);
        \unlink($file);
    }
}
