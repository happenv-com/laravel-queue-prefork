<?php

declare(strict_types=1);

namespace Happenv\QueuePrefork;

/**
 * Tells when opcache's shared memory is close to full. What no longer fits
 * there, each worker compiles into its own memory, and nothing else says so.
 */
final class OpcacheHeadroom
{
    /**
     * Below this share of a limit left, the pool advises raising it.
     */
    public const float WARN_BELOW = 0.1;

    /**
     * Opcache's own ceiling for opcache.max_accelerated_files.
     */
    private const int MAX_ACCELERATED_FILES = 1_000_000;

    private const int MB = 1_048_576;

    /**
     * What a pool loses while opcache is short of memory or script slots.
     * Opcache's size is fixed when the pool starts, so `queue:restart` does
     * not apply a raised setting; only a restart of the pool does.
     */
    private const string COMPILED_PRIVATELY = 'until then, workers compile what does not fit into their own memory';

    /**
     * @param  array<string, mixed>  $status  opcache_get_status(false)
     * @param  array<string, mixed>  $directives  opcache_get_configuration()['directives']
     * @return array<string, string> One piece of advice per limit nearly reached, keyed by its setting.
     */
    public static function advice(array $status, array $directives): array
    {
        $advice = [];

        $memory = self::section($status, 'memory_usage');
        $used = self::number($memory, 'used_memory');
        $free = self::number($memory, 'free_memory');
        $total = $used + $free + self::number($memory, 'wasted_memory');

        if ($total > 0 && $free / $total < self::WARN_BELOW) {
            $current = (int) round($total / self::MB);
            $wasted = self::number($memory, 'wasted_memory');
            $advice['opcache.memory_consumption'] = sprintf(
                'opcache has %d%% of its memory left (%d of %d MB)%s; raise opcache.memory_consumption to %d and restart the pool; %s',
                self::percent($free, $total),
                (int) round($free / self::MB),
                $current,
                $wasted / $total >= self::WARN_BELOW
                    ? sprintf(', %d MB of it wasted on old versions of changed files, which only a restart of the pool frees', (int) round($wasted / self::MB))
                    : '',
                self::suggest($used / self::MB, $current, 64),
                self::COMPILED_PRIVATELY,
            );
        }

        $statistics = self::section($status, 'opcache_statistics');
        $keys = self::number($statistics, 'num_cached_keys');
        $maxKeys = self::number($statistics, 'max_cached_keys');

        if ($maxKeys > 0 && ($maxKeys - $keys) / $maxKeys < self::WARN_BELOW) {
            $current = (int) self::number($directives, 'opcache.max_accelerated_files');
            $advice['opcache.max_accelerated_files'] = sprintf(
                'opcache has %d%% of its script slots left (%d of %d); raise opcache.max_accelerated_files to %d and restart the pool; %s',
                self::percent($maxKeys - $keys, $maxKeys),
                (int) ($maxKeys - $keys),
                (int) $maxKeys,
                min(self::MAX_ACCELERATED_FILES, max(2 * $current, 2 * (int) $maxKeys)),
                self::COMPILED_PRIVATELY,
            );
        }

        $strings = self::section($status, 'interned_strings_usage');
        $buffer = self::number($strings, 'buffer_size');
        $stringsFree = self::number($strings, 'free_memory');

        if ($buffer > 0 && $stringsFree / $buffer < self::WARN_BELOW) {
            $current = (int) round($buffer / self::MB);
            $advice['opcache.interned_strings_buffer'] = sprintf(
                'opcache has %d%% of its interned strings buffer left (%d of %d MB); raise opcache.interned_strings_buffer to %d and restart the pool; until then, strings that do not fit are stored with each script, which takes more of opcache\'s memory',
                self::percent($stringsFree, $buffer),
                (int) round($stringsFree / self::MB),
                $current,
                self::suggest(self::number($strings, 'used_memory') / self::MB, $current, 8),
            );
        }

        // Full for a reason the checks above do not see, such as wasted memory past opcache.max_wasted_percentage.
        if ($advice === [] && ($status['cache_full'] ?? false) === true) {
            $advice['opcache.cache_full'] = 'opcache is full; raise opcache.memory_consumption or opcache.max_accelerated_files and restart the pool; ' . self::COMPILED_PRIVATELY;
        }

        return $advice;
    }

    /**
     * Opcache takes its interned strings buffer out of opcache.memory_consumption.
     * When the buffer is not smaller, PHP stops at startup with "Insufficient
     * shared memory for interned strings buffer!" (Linux).
     */
    public static function startupProblem(int $memoryConsumptionMb, int $internedStringsBufferMb): ?string
    {
        if ($memoryConsumptionMb > $internedStringsBufferMb) {
            return null;
        }

        return sprintf(
            'opcache.memory_consumption (%d MB) must be larger than opcache.interned_strings_buffer (%d MB), which is taken out of it; with these settings PHP stops at startup. Raise opcache.memory_consumption to at least %d',
            $memoryConsumptionMb,
            $internedStringsBufferMb,
            self::suggest(0, $internedStringsBufferMb, 64),
        );
    }

    /**
     * Half again what is used, in whole steps, and at least one step above the current setting.
     */
    private static function suggest(float $usedMb, int $currentMb, int $step): int
    {
        $wanted = (int) (ceil($usedMb * 1.5 / $step) * $step);

        return max($wanted, $currentMb + $step);
    }

    private static function percent(float $part, float $whole): int
    {
        return (int) floor($part / $whole * 100);
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private static function section(array $status, string $key): array
    {
        return is_array($status[$key] ?? null) ? $status[$key] : [];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function number(array $values, string $key): float
    {
        return is_numeric($values[$key] ?? null) ? (float) $values[$key] : 0.0;
    }
}
