<?php

declare(strict_types=1);

use Happenv\QueuePrefork\Tests\Support\RunningPool;

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 * @param  list<string>  $phpOptions
 */
function startPool(array $arguments, array $env = [], array $phpOptions = []): RunningPool
{
    return RunningPool::start($arguments, $env, $phpOptions);
}
