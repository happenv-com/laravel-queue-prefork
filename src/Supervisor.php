<?php

declare(strict_types=1);

namespace Happenv\QueuePrefork;

use RuntimeException;

/**
 * The pool parent. It loads no application code: it owns opcache's shared
 * memory, fills it with one throwaway warm-up run, then forks the workers and
 * keeps their number up until it is told to stop.
 *
 * run() returns an exit code in the parent, and an ArtisanCommand in a forked
 * child, so that the child leaves every frame of this class before it boots
 * the application at the launcher's top level.
 */
final class Supervisor
{
    /**
     * This many workers dying before their first loop within CRASH_WINDOW_SECONDS
     * stop the pool with exit code 1, so the process manager restarts it with
     * its own backoff instead of this pool forking in a tight loop.
     */
    public const int CRASH_LIMIT = 5;

    public const float CRASH_WINDOW_SECONDS = 60.0;

    /**
     * The pool checks opcache's headroom after the warm-up, then at most this
     * often, when it replaces a worker.
     */
    public const float OPCACHE_CHECK_INTERVAL_SECONDS = 60.0;

    /**
     * Signals passed on to every worker that also stop the pool.
     */
    private const array STOP_SIGNALS = [SIGTERM, SIGINT, SIGQUIT];

    /**
     * Pause and continue. Until its first loop a worker has no handler for
     * them, and USR2's default action kills it, so the pool remembers the
     * latest one and hands it to each worker when that worker reports ready.
     */
    private const array PAUSE_SIGNALS = [SIGUSR2, SIGCONT];

    /**
     * A worker killed by one of these was stopped from outside, not crashed.
     */
    private const array EXTERNAL_STOP_SIGNALS = [SIGTERM, SIGINT, SIGQUIT, SIGHUP];

    /** @var array<int, true> Pids of running workers. */
    private array $workers = [];

    /** @var array<int, true> Workers that reached their first loop. */
    private array $ready = [];

    private ?int $warmupPid = null;

    private bool $stopping = false;

    private bool $paused = false;

    private int $exitCode = 0;

    /** @var list<float> When workers died before their first loop. */
    private array $bootFailures = [];

    /** @var array<string, true> Opcache settings the pool has already advised raising. */
    private array $opcacheAdvised = [];

    private float $opcacheCheckedAt = 0.0;

    /** @var list<string> Warnings no worker has reported to the application yet. */
    private array $pendingWarnings = [];

    /** @var array<int, list<string>> Warnings handed to a worker that has not reached its first loop. */
    private array $warningCarriers = [];

    /** @var resource|null The pool's end of the ready channel. */
    private $readyReader;

    /** @var resource|null The workers' end, handed to every fork. */
    private $readyWriter;

    /**
     * @param  string|null  $opcacheOffReason  Why the launcher left opcache off, when it did.
     */
    public function __construct(private readonly PoolOptions $options, private readonly ?string $opcacheOffReason = null) {}

    public function run(): int | ArtisanCommand
    {
        $this->setTitle('queue-prefork: pool of ' . $this->options->workers . ' (php artisan queue:work ' . implode(' ', $this->options->workerArguments) . ')');
        $this->installSignalHandlers();
        $this->openReadyChannel();

        // A worker replaced after `queue:restart` must compile the new code, not
        // reuse what the pool cached before the deploy.
        ini_set('opcache.validate_timestamps', '1');
        ini_set('opcache.revalidate_freq', '0');
        // Opcache keeps a file out of shared memory while it is newer than the
        // process's start time minus this many seconds, and a fork inherits the
        // pool's start time. After an in-place deploy every changed file would
        // be newer, so each worker would compile it into its own memory until
        // the pool restarts.
        ini_set('opcache.file_update_protection', '0');

        if (! $this->opcacheIsOn()) {
            $this->warn('opcache is off for this PHP, so the workers share no compiled code and each compiles the app into its own memory'
                . ($this->opcacheOffReason !== null ? '; the pool did not turn it on: ' . $this->opcacheOffReason : ''));
        }

        $warmup = $this->warmUp();

        if ($warmup instanceof ArtisanCommand) {
            return $warmup;
        }

        while (! $this->stopping && count($this->workers) < $this->options->workers) {
            $child = $this->spawnWorker();

            if ($child instanceof ArtisanCommand) {
                return $child;
            }
        }

        if (! $this->stopping) {
            $this->log('started ' . count($this->workers) . ' workers: ' . implode(', ', array_keys($this->workers)));
        }

        return $this->superviseUntilStopped();
    }

    private function warmUp(): ?ArtisanCommand
    {
        if ($this->options->warmup === null) {
            return null;
        }

        $startedAt = microtime(true);
        $pool = (int) getmypid();
        $pid = $this->fork();

        if ($pid === 0) {
            return $this->becomeChild(new ArtisanCommand($this->options->basePath, $this->options->warmup, $pool));
        }

        $this->warmupPid = $pid;
        $status = 0;

        while (($reaped = pcntl_waitpid($pid, $status, WNOHANG)) === 0) {
            if (microtime(true) - $startedAt > $this->options->warmupTimeout) {
                $this->log(sprintf('warm-up still running after %ds; killing it', $this->options->warmupTimeout));
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);

                break;
            }

            usleep(10_000);
        }

        $this->warmupPid = null;

        if ($reaped === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0) {
            $this->log(sprintf('warm-up took %.2fs%s', microtime(true) - $startedAt, $this->describeOpcache()));
        } elseif (! $this->stopping) {
            $this->log(sprintf('warm-up "%s" failed (%s); workers start on a partly empty opcache', implode(' ', $this->options->warmup), $this->describeStatus($status)));
        }

        $this->adviseOnOpcache();

        return null;
    }

    private function spawnWorker(): ?ArtisanCommand
    {
        $pool = (int) getmypid();
        $warnings = $this->pendingWarnings;
        $pid = $this->fork();

        if ($pid === 0) {
            return $this->becomeChild(new ArtisanCommand(
                $this->options->basePath,
                ['queue:work', ...$this->options->workerArguments],
                $pool,
                $this->readyWriter,
                $warnings,
            ));
        }

        $this->workers[$pid] = true;

        if ($warnings !== []) {
            // This worker reports them; should it die before its first loop, the next one does.
            $this->warningCarriers[$pid] = $warnings;
            $this->pendingWarnings = [];
        }

        return null;
    }

    private function superviseUntilStopped(): int | ArtisanCommand
    {
        while ($this->workers !== []) {
            $this->waitForActivity();
            $this->readReadyReports();

            while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                $child = $this->handleExit($pid, $status);

                if ($child instanceof ArtisanCommand) {
                    return $child;
                }
            }

            if ($pid === -1 && pcntl_get_last_error() === PCNTL_ECHILD) {
                // Nothing left to wait for, whatever the bookkeeping says.
                break;
            }
        }

        $this->log('stopped');

        return $this->exitCode;
    }

    /**
     * Sleeps until a worker reports its first loop, a signal arrives (SIGCHLD
     * included) or the timeout passes: a second while the ready channel is
     * open, a tenth of a second without it.
     */
    private function waitForActivity(): void
    {
        if (! is_resource($this->readyReader)) {
            usleep(100_000);

            return;
        }

        $read = [$this->readyReader];
        $write = null;
        $except = null;
        $error = null;

        // A signal interrupting the wait is expected and ends it early; any other failure is logged.
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });

        try {
            $result = stream_select($read, $write, $except, 1);
        } finally {
            restore_error_handler();
        }

        if ($result === false && $error !== null && ! str_contains($error, 'Interrupted system call')) {
            $this->log('waiting for workers failed: ' . $error);
            usleep(100_000);
        }
    }

    private function handleExit(int $pid, int $status): ?ArtisanCommand
    {
        if (! isset($this->workers[$pid])) {
            // An orphan this process adopted as PID 1; reaping it is all it needs.
            return null;
        }

        $this->readReadyReports();
        $wasReady = isset($this->ready[$pid]);
        $carried = $this->warningCarriers[$pid] ?? [];
        unset($this->workers[$pid], $this->ready[$pid], $this->warningCarriers[$pid]);

        if (! $wasReady) {
            $this->pendingWarnings = [...$carried, ...$this->pendingWarnings];
        }

        if ($this->stopping) {
            return null;
        }

        $this->log(sprintf('worker %d exited (%s)%s; starting a new one', $pid, $this->describeStatus($status), $wasReady ? '' : ' before its first loop'));

        if (! $wasReady && $this->tripsCrashBreaker($status)) {
            $this->log(sprintf('%d workers died before their first loop within %.0fs; stopping the pool', self::CRASH_LIMIT, self::CRASH_WINDOW_SECONDS));
            $this->exitCode = 1;
            $this->stop(SIGTERM);

            return null;
        }

        // A replacement often follows a deploy, whose new files take more of the segment.
        if (microtime(true) - $this->opcacheCheckedAt >= self::OPCACHE_CHECK_INTERVAL_SECONDS) {
            $this->adviseOnOpcache();
        }

        return $this->spawnWorker();
    }

    private function tripsCrashBreaker(int $status): bool
    {
        if (pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0) {
            return false;
        }

        if (pcntl_wifsignaled($status) && in_array(pcntl_wtermsig($status), self::EXTERNAL_STOP_SIGNALS, true)) {
            return false;
        }

        $now = microtime(true);
        $this->bootFailures[] = $now;
        $this->bootFailures = array_values(array_filter($this->bootFailures, static fn (float $at): bool => $at > $now - self::CRASH_WINDOW_SECONDS));

        return count($this->bootFailures) >= self::CRASH_LIMIT;
    }

    private function openReadyChannel(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new RuntimeException('Could not open the channel workers report their first loop on.');
        }

        [$this->readyReader, $this->readyWriter] = $pair;
        // Non-blocking: reading the reports never waits, whether or not the select saw data.
        stream_set_blocking($this->readyReader, false);
    }

    private function readReadyReports(): void
    {
        if (! is_resource($this->readyReader)) {
            return;
        }

        while (($line = fgets($this->readyReader)) !== false) {
            $pid = (int) trim($line);

            if (! isset($this->workers[$pid]) || isset($this->ready[$pid])) {
                continue;
            }

            $this->ready[$pid] = true;
            // It reported them at this loop.
            unset($this->warningCarriers[$pid]);

            if ($this->paused && ! $this->stopping) {
                posix_kill($pid, SIGUSR2);
            }
        }
    }

    private function installSignalHandlers(): void
    {
        pcntl_async_signals(true);

        // `false`: do not restart the interrupted wait, or the handler would
        // only run once a worker exits.
        foreach (self::STOP_SIGNALS as $signal) {
            pcntl_signal($signal, $this->stop(...), false);
        }

        foreach (self::PAUSE_SIGNALS as $signal) {
            pcntl_signal($signal, $this->pauseOrContinue(...), false);
        }

        // Only so that a worker's exit interrupts the wait at once.
        pcntl_signal(SIGCHLD, static function (): void {}, false);
    }

    private function stop(int $signal): void
    {
        if (! $this->stopping) {
            $this->log('received signal ' . $signal . '; waiting for ' . count($this->workers) . ' workers to finish their jobs');
        }

        $this->stopping = true;

        foreach (array_keys($this->workers) as $pid) {
            // Before its first loop a worker has no handlers, and QUIT's default action dumps core.
            posix_kill($pid, $signal === SIGQUIT && ! isset($this->ready[$pid]) ? SIGTERM : $signal);
        }

        if ($this->warmupPid !== null) {
            posix_kill($this->warmupPid, SIGTERM);
        }
    }

    private function pauseOrContinue(int $signal): void
    {
        $this->paused = $signal === SIGUSR2;

        foreach (array_keys($this->ready) as $pid) {
            posix_kill($pid, $signal);
        }
    }

    private function fork(): int
    {
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('pcntl_fork() failed: ' . pcntl_strerror(pcntl_get_last_error()));
        }

        return $pid;
    }

    /**
     * Turns a fresh fork into a plain process again: default signal handling,
     * its own random seed, an empty realpath cache and its own title.
     */
    private function becomeChild(ArtisanCommand $command): ArtisanCommand
    {
        foreach ([...self::STOP_SIGNALS, ...self::PAUSE_SIGNALS, SIGCHLD] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }

        pcntl_async_signals(false);

        if (is_resource($this->readyReader)) {
            fclose($this->readyReader);
        }

        if (! $command->isWorker() && is_resource($this->readyWriter)) {
            fclose($this->readyWriter);
        }

        mt_srand(random_int(0, PHP_INT_MAX));
        clearstatcache(true);
        memory_reset_peak_usage();

        $this->setTitle('queue-prefork: ' . ($command->isWorker() ? 'worker' : 'warm-up') . ' (php artisan ' . implode(' ', $command->arguments) . ')');

        return $command;
    }

    private function describeStatus(int $status): string
    {
        if (pcntl_wifsignaled($status)) {
            return 'killed by signal ' . pcntl_wtermsig($status);
        }

        return 'exit code ' . pcntl_wexitstatus($status);
    }

    private function describeOpcache(): string
    {
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;

        if (! is_array($status)) {
            // The pool said so when it started.
            return '';
        }

        $memory = $status['memory_usage'];
        $total = $memory['used_memory'] + $memory['free_memory'] + $memory['wasted_memory'];

        return sprintf(
            '; opcache holds %d scripts in %.0f of %.0f MB%s',
            $status['opcache_statistics']['num_cached_scripts'],
            $memory['used_memory'] / 1048576,
            $total / 1048576,
            $status['cache_full'] ? ' and is FULL: raise opcache.memory_consumption' : '',
        );
    }

    private function opcacheIsOn(): bool
    {
        return function_exists('opcache_get_status') && is_array(opcache_get_status(false));
    }

    /**
     * Logs each opcache limit that is nearly reached, once until it recovers.
     */
    private function adviseOnOpcache(): void
    {
        $this->opcacheCheckedAt = microtime(true);
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        $configuration = function_exists('opcache_get_configuration') ? opcache_get_configuration() : false;

        if (! is_array($status) || ! is_array($configuration)) {
            return;
        }

        $advice = OpcacheHeadroom::advice($status, $configuration['directives']);

        foreach ($advice as $setting => $message) {
            if (! isset($this->opcacheAdvised[$setting])) {
                $this->warn($message);
            }
        }

        $this->opcacheAdvised = array_fill_keys(array_keys($advice), true);
    }

    private function setTitle(string $title): void
    {
        // Not every platform lets a process rename itself; the title is cosmetic.
        @cli_set_process_title($title);
    }

    /**
     * Logs a warning, and has the next worker report it to the application,
     * whose log is more likely to be read than the pool's stderr.
     */
    private function warn(string $message): void
    {
        $this->log($message);
        $this->pendingWarnings[] = $message;
    }

    private function log(string $message): void
    {
        fwrite(STDERR, sprintf("[queue-prefork %s] %s\n", date('Y-m-d H:i:s'), $message));
    }
}
