<?php

declare(strict_types=1);

namespace MwCli\Command;

use Generator;
use MediaWiki\Title\TitleFormatter;
use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;

/**
 * Lists, counts and runs the jobs in the job queue.
 */
class Job extends Command
{
    /**
     * Prints the number of queued jobs.
     *
     * Jobs that a job runner has claimed, including failed jobs that wait for another attempt,
     * aren't counted. All job types count, even those that `mw job run` skips without types.
     * With an object cache such as memcached, MediaWiki caches the number for up to 30 seconds.
     *
     * ## OPTIONS
     *
     * [<type>...]
     * : Only jobs of these types, such as refreshLinks.
     *
     * ## EXAMPLES
     *
     *     mw job count
     *     mw job count refreshLinks htmlCacheUpdate
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function count(array $args, array $assocArgs): void
    {
        $group = $this->services()->getJobQueueGroup();
        $count = 0;
        foreach ($this->queues($this->types($args)) as $queueType) {
            $count += $group->get($queueType)->getSize();
        }
        Runner::line((string) $count);
    }

    /**
     * Lists the queued jobs.
     *
     * Jobs that a job runner has claimed, including failed jobs that wait for another attempt,
     * aren't listed. All job types are listed, even those that `mw job run` skips without types.
     *
     * ## OPTIONS
     *
     * [<type>...]
     * : Only jobs of these types, such as refreshLinks.
     *
     * [--limit=<n>]
     * : List at most this many jobs.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: id, type, title (the page the job is for, if any),
     * timestamp (when the job was queued, in UTC), params (the job's parameters, as JSON in a
     * table).
     * Default: id, type, title, timestamp.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw job list
     *     mw job list refreshLinks --limit=10
     *     mw job list --format=count
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $types = $this->queues($this->types($args));
        $group = $this->services()->getJobQueueGroup();
        $formatter = $this->services()->getTitleFormatter();
        $rows = (static function () use ($types, $group, $formatter, $limit): Generator {
            $count = 0;
            foreach ($types as $queueType) {
                // The queue has no limit of its own, so the iteration stops at it.
                foreach ($group->get($queueType)->getAllQueuedJobs() as $job) {
                    $params = $job->getParams();
                    // Only the database queue gives jobs an ID. Its timestamps are YmdHis, the Redis
                    // queue's are Unix times.
                    $id = $job->getMetadata('id');
                    $queued = $job->getMetadata('timestamp');
                    yield [
                        'id' => $id === null ? null : (int) $id,
                        'type' => $job->getType(),
                        'title' => self::title($params, $formatter),
                        'timestamp' => self::timestamp(is_int($queued) ? "@$queued" : $queued),
                        'params' => array_diff_key($params, ['namespace' => true, 'title' => true]),
                    ];
                    if (++$count === $limit) {
                        return;
                    }
                }
            }
        })();
        Formatter::items($rows, $assocArgs, ['id', 'type', 'title', 'timestamp']);
    }

    /**
     * The page a job is for, from its parameters.
     *
     * @param array<mixed> $params
     */
    private static function title(array $params, TitleFormatter $formatter): ?string
    {
        // Jobs that aren't about a page have an empty title.
        $title = $params['title'] ?? null;
        return isset($params['namespace']) && is_string($title) && $title !== ''
            ? $formatter->formatTitle((int) $params['namespace'], $title)
            : null;
    }

    /**
     * Runs queued jobs until no more are ready.
     *
     * Without types, it runs the jobs of the default queue, which leaves out the types in
     * $wgJobTypesExcludedFromDefaultQueue. Fails if a job fails, though the other jobs still run,
     * and if the job runner stops early, for example because the replica databases lag behind.
     * Jobs that $wgJobBackoffThrottling holds back stay queued. Most failed jobs are queued again
     * later, up to a few attempts.
     *
     * ## OPTIONS
     *
     * [<type>...]
     * : Only jobs of these types, such as refreshLinks, one type after the other. Jobs that a
     * later type queues for an earlier one stay queued.
     *
     * [--limit=<n>]
     * : Run at most this many jobs.
     *
     * ## EXAMPLES
     *
     *     mw job run
     *     mw job run refreshLinks htmlCacheUpdate --limit=100
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function run(array $args, array $assocArgs): void
    {
        $types = $this->types($args);
        $limit = $this->limit($assocArgs);
        // The job runner would stop too, but without the reason.
        $this->failIfReadOnly();
        $runner = $this->services()->getJobRunner();
        $ran = 0;
        $failed = 0;
        // The job runner takes one type, or none for the default queue.
        foreach ($types ?: [false] as $type) {
            $result = $runner->run([
                'type' => $type,
                'maxJobs' => $limit === null ? false : $limit - $ran,
            ]);
            $ran += count($result['jobs']);
            $failed += self::report($result['jobs']);
            // Anything but no ready job, such as the limit or replica lag, ends the run. A
            // maxJobs of 0 would mean no limit.
            if ($result['reached'] !== 'none-ready' || $ran === $limit) {
                break;
            }
        }
        $total = 'Ran a total of ' . self::plural($ran, 'job');
        $failures = $failed ? '; ' . self::plural($failed, 'job') . ' failed' : '';
        $reached = $result['reached'];
        $done = in_array($reached, ['none-ready', 'job-limit'], true);
        $stopped = $done ? '' : "; the job runner stopped early ($reached)";
        $failures . $stopped === '' || Runner::error("$total$failures$stopped.");
        Runner::success("$total.");
    }

    /**
     * Prints a line for each job the job runner ran.
     *
     * @param array<array{type:string,status:string,error:?string,time:int|float}> $jobs
     * @return int The number of failed jobs.
     */
    private static function report(array $jobs): int
    {
        $failed = 0;
        foreach ($jobs as $job) {
            $seconds = round($job['time'] / 1000, 3);
            if ($job['status'] === 'ok') {
                Runner::progress("Ran the job '{$job['type']}' in {$seconds}s.");
                continue;
            }
            $failed++;
            // Database errors add the function and query on lines of their own.
            $error = rtrim(trim((string) preg_replace('/\s+/', ' ', (string) $job['error'])), '.');
            $error = $error === '' ? '' : ": $error";
            Runner::warning("The job '{$job['type']}' failed after {$seconds}s$error.");
        }
        return $failed;
    }

    /**
     * The job types to look at: these, or those with queued jobs in the configured order,
     * which the queue doesn't keep.
     *
     * @param string[] $types
     * @return string[]
     */
    private function queues(array $types): array
    {
        $group = $this->services()->getJobQueueGroup();
        return $types ?: array_intersect($group->getQueueTypes(), $group->getQueuesWithJobs());
    }

    /**
     * The job types from the arguments, checked against the configured ones.
     *
     * @param string[] $args
     * @return string[]
     */
    private function types(array $args): array
    {
        $known = $args ? $this->services()->getJobQueueGroup()->getQueueTypes() : [];
        return self::known($args, $known, 'job type');
    }
}
