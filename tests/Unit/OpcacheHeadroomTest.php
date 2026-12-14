<?php

declare(strict_types=1);

use Happenv\QueuePrefork\OpcacheHeadroom;

covers(OpcacheHeadroom::class);

/**
 * @return array<string, mixed>
 */
function opcacheStatus(int $usedMb = 100, int $freeMb = 156, int $wastedMb = 0, int $keys = 6_000, int $maxKeys = 130_987, int $stringsUsedMb = 10, int $stringsBufferMb = 32): array
{
    $mb = 1_048_576;

    return [
        'memory_usage' => ['used_memory' => $usedMb * $mb, 'free_memory' => $freeMb * $mb, 'wasted_memory' => $wastedMb * $mb],
        'opcache_statistics' => ['num_cached_keys' => $keys, 'max_cached_keys' => $maxKeys],
        'interned_strings_usage' => ['buffer_size' => $stringsBufferMb * $mb, 'used_memory' => $stringsUsedMb * $mb, 'free_memory' => ($stringsBufferMb - $stringsUsedMb) * $mb],
    ];
}

/**
 * @return array<string, mixed>
 */
function opcacheDirectives(): array
{
    return ['opcache.max_accelerated_files' => 100_000];
}

it('gives no advice while every limit has room', function (): void {
    expect(OpcacheHeadroom::advice(opcacheStatus(), opcacheDirectives()))->toBe([]);
});

it('advises more memory when less than a tenth is free, sized from what is used', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(usedMb: 236, freeMb: 20), opcacheDirectives());

    expect($advice)->toHaveKeys(['opcache.memory_consumption'])
        ->and($advice['opcache.memory_consumption'])->toBe('opcache has 7% of its memory left (20 of 256 MB); raise opcache.memory_consumption to 384 and restart the pool; until then, workers compile what does not fit into their own memory');
});

it('counts wasted memory as taken, since only a restart frees it', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(usedMb: 150, freeMb: 20, wastedMb: 86), opcacheDirectives());

    expect($advice)->toHaveKey('opcache.memory_consumption')
        ->and($advice['opcache.memory_consumption'])->toContain('raise opcache.memory_consumption to 320 and restart the pool');
});

it('says how much memory old versions of changed files waste, which only a restart of the pool frees', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(usedMb: 150, freeMb: 20, wastedMb: 86), opcacheDirectives());

    expect($advice['opcache.memory_consumption'])->toStartWith('opcache has 7% of its memory left (20 of 256 MB), 86 MB of it wasted on old versions of changed files, which only a restart of the pool frees; raise');
});

it('leaves out a little wasted memory', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(usedMb: 226, freeMb: 20, wastedMb: 10), opcacheDirectives());

    expect($advice['opcache.memory_consumption'])->not->toContain('wasted');
});

it('advises more script slots when less than a tenth is free', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(keys: 125_000), opcacheDirectives());

    expect($advice)->toBe(['opcache.max_accelerated_files' => 'opcache has 4% of its script slots left (5987 of 130987); raise opcache.max_accelerated_files to 261974 and restart the pool; until then, workers compile what does not fit into their own memory']);
});

it('never advises more script slots than opcache accepts', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(keys: 1_000_000, maxKeys: 1_020_379), ['opcache.max_accelerated_files' => 1_000_000]);

    expect($advice['opcache.max_accelerated_files'])->toContain('to 1000000 and restart the pool');
});

it('advises a bigger interned strings buffer when less than a tenth is free', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(stringsUsedMb: 30, stringsBufferMb: 32), opcacheDirectives());

    // Strings that do not fit still go into shared memory, with each script, not into a worker's own.
    expect($advice)->toBe(['opcache.interned_strings_buffer' => "opcache has 6% of its interned strings buffer left (2 of 32 MB); raise opcache.interned_strings_buffer to 48 and restart the pool; until then, strings that do not fit are stored with each script, which takes more of opcache's memory"]);
});

it('advises at least one step above the current setting', function (): void {
    $advice = OpcacheHeadroom::advice(opcacheStatus(usedMb: 150, freeMb: 10, stringsUsedMb: 8, stringsBufferMb: 8), opcacheDirectives());

    expect($advice['opcache.memory_consumption'])->toContain('to 256 and')
        ->and($advice['opcache.interned_strings_buffer'])->toContain('to 16 and');
});

it('advises raising a limit when opcache is full for a reason no other check sees', function (): void {
    expect(OpcacheHeadroom::advice([...opcacheStatus(), 'cache_full' => true], opcacheDirectives()))
        ->toBe(['opcache.cache_full' => 'opcache is full; raise opcache.memory_consumption or opcache.max_accelerated_files and restart the pool; until then, workers compile what does not fit into their own memory']);
});

it('gives only the specific advice when opcache is full and a limit is nearly reached', function (): void {
    expect(OpcacheHeadroom::advice([...opcacheStatus(keys: 125_000), 'cache_full' => true], opcacheDirectives()))
        ->toHaveKeys(['opcache.max_accelerated_files'])
        ->not->toHaveKey('opcache.cache_full');
});

it('ignores a status without the expected sections', function (): void {
    expect(OpcacheHeadroom::advice(['opcache_enabled' => true], []))->toBe([]);
});

it('accepts an opcache larger than its interned strings buffer', function (int $memory, int $interned): void {
    expect(OpcacheHeadroom::startupProblem($memory, $interned))->toBeNull();
})->with([
    'defaults' => [128, 8],
    '1 MB above the buffer' => [33, 32],
    'no buffer' => [8, 0],
]);

it('refuses an opcache no larger than its interned strings buffer, which stops PHP at startup', function (int $memory, int $interned, int $suggested): void {
    expect(OpcacheHeadroom::startupProblem($memory, $interned))
        ->toBe(sprintf('opcache.memory_consumption (%d MB) must be larger than opcache.interned_strings_buffer (%d MB), which is taken out of it; with these settings PHP stops at startup. Raise opcache.memory_consumption to at least %d', $memory, $interned, $suggested));
})->with([
    'equal' => [32, 32, 96],
    'smaller' => [64, 128, 192],
]);
