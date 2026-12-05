<?php

declare(strict_types=1);

namespace MwCli\Command;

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
     * aren't counted. All job types count, even those that `mw job run` skips without --type.
     * With an object cache such as memcached, MediaWiki caches the number for up to 30 seconds.
     *
     * ## OPTIONS
     *
     * [--type=<type>]
     * : Only jobs of this type, such as refreshLinks.
     *
     * ## EXAMPLES
     *
     *     mw job count
     *     mw job count --type=refreshLinks
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function count(array $args, array $assocArgs): void
    {
        $group = $this->services()->getJobQueueGroup();
        $count = 0;
        foreach ($this->queues($this->type($assocArgs)) as $queueType) {
            $count += $group->get($queueType)->getSize();
        }
        Runner::line((string) $count);
    }

    /**
     * Lists the queued jobs.
     *
     * Jobs that a job runner has claimed, including failed jobs that wait for another attempt,
     * aren't listed. All job types are listed, even those that `mw job run` skips without --type.
     *
     * ## OPTIONS
     *
     * [--type=<type>]
     * : Only jobs of this type, such as refreshLinks.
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
     *     mw job list --type=refreshLinks --limit=10
     *     mw job list --format=count
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $types = $this->queues($this->type($assocArgs));
        $group = $this->services()->getJobQueueGroup();
        $formatter = $this->services()->getTitleFormatter();
        $rows = [];
        foreach ($types as $queueType) {
            // The queue has no limit of its own, so the iteration stops at it.
            foreach ($group->get($queueType)->getAllQueuedJobs() as $job) {
                $params = $job->getParams();
                // Only the database queue gives jobs an ID. Its timestamps are YmdHis, the Redis
                // queue's are Unix times.
                $id = $job->getMetadata('id');
                $queued = $job->getMetadata('timestamp');
                $rows[] = [
                    'id' => $id === null ? null : (int) $id,
                    'type' => $job->getType(),
                    'title' => self::title($params, $formatter),
                    'timestamp' => self::timestamp(is_int($queued) ? "@$queued" : $queued),
                    'params' => array_diff_key($params, ['namespace' => true, 'title' => true]),
                ];
                if (count($rows) === $limit) {
                    break 2;
                }
            }
        }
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
     * Without --type, it runs the jobs of the default queue, which leaves out the types in
     * $wgJobTypesExcludedFromDefaultQueue. Fails if a job fails, though the other jobs still run,
     * and if the job runner stops early, for example because the replica databases lag behind.
     * Jobs that $wgJobBackoffThrottling holds back stay queued. Most failed jobs are queued again
     * later, up to a few attempts.
     *
     * ## OPTIONS
     *
     * [--type=<type>]
     * : Only jobs of this type, such as refreshLinks.
     *
     * [--limit=<n>]
     * : Run at most this many jobs.
     *
     * ## EXAMPLES
     *
     *     mw job run
     *     mw job run --type=refreshLinks --limit=100
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function run(array $args, array $assocArgs): void
    {
        $type = $this->type($assocArgs);
        $limit = $this->limit($assocArgs);
        // The job runner would stop too, but without the reason.
        $this->failIfReadOnly();
        $result = $this->services()->getJobRunner()->run([
            'type' => $type ?? false,
            'maxJobs' => $limit ?? false,
        ]);
        $failed = 0;
        foreach ($result['jobs'] as $job) {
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
        $total = 'Ran a total of ' . self::plural(count($result['jobs']), 'job');
        $failures = $failed ? '; ' . self::plural($failed, 'job') . ' failed' : '';
        // Anything but no ready job or the limit, such as replica lag.
        $reached = $result['reached'];
        $done = in_array($reached, ['none-ready', 'job-limit'], true);
        $stopped = $done ? '' : "; the job runner stopped early ($reached)";
        $failures . $stopped === '' || Runner::error("$total$failures$stopped.");
        Runner::success("$total.");
    }

    /**
     * The job types to look at: this one, or those with queued jobs in the configured order,
     * which the queue doesn't keep.
     *
     * @return string[]
     */
    private function queues(?string $type): array
    {
        $group = $this->services()->getJobQueueGroup();
        return $type === null
            ? array_intersect($group->getQueueTypes(), $group->getQueuesWithJobs())
            : [$type];
    }

    /**
     * The --type option, checked against the configured job types.
     *
     * @param array<string,string|bool> $assocArgs
     */
    private function type(array $assocArgs): ?string
    {
        if (!isset($assocArgs['type'])) {
            return null;
        }
        $type = (string) $assocArgs['type'];
        $types = $this->services()->getJobQueueGroup()->getQueueTypes();
        $known = implode(', ', $types);
        in_array($type, $types, true)
            || Runner::error("Unknown job type '$type'. Use one of: $known.");
        return $type;
    }
}
