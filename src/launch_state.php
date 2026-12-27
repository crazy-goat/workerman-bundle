<?php

declare(strict_types=1);

if (\PHP_SAPI === 'cli') {
    \CrazyGoat\WorkermanBundle\Util\LaunchState::capture();
}
