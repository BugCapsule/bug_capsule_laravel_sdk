<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php artisan bugcapsule:doctor [--json]`: configuration and state of the
 * package, from Integration::diagnostics(). Only reads: no flush, no
 * transport I/O, nothing sent. Never prints the key, the URL or the
 * service/environment/release values. Exit 0 when healthy, 1 otherwise.
 */
final class DoctorCommand extends Command
{
    /** @var string */
    protected $signature = 'bugcapsule:doctor {--json : Print the report as JSON}';

    /** @var string */
    protected $description = 'Show the BugCapsule configuration and state (sends nothing)';

    public function handle(): int
    {
        $s = Status::collect($this->laravel);
        if ($this->option('json') === true) {
            $this->output->writeln((string) json_encode($s + ['sent' => false], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION), OutputInterface::OUTPUT_RAW);

            return $s['healthy'] ? self::SUCCESS : self::FAILURE;
        }
        $yes = static fn (bool $v): string => $v ? 'yes' : 'no';
        $on = static fn (bool $v): string => $v ? 'on' : 'off';
        $c = $s['counters'];
        $lines = [
            'BugCapsule doctor',
            'Status: ' . $s['status'],
            'Enabled: ' . $yes($s['enabled']),
            'Active: ' . $yes($s['active']),
            'Client: ' . $s['clientSource'],
            'Service: ' . $s['service'],
            'Environment: ' . $s['environment'],
            'Release: ' . $s['release'],
            'Ingest key: ' . $s['ingestKey'],
            'URL: ' . $s['url'],
            'HTTP requests: ' . $on($s['integrations']['http']),
            'Exceptions: ' . $on($s['integrations']['reportExceptions']),
            'Queue workers: ' . $on($s['integrations']['queue']),
            'Console commands: ' . $on($s['integrations']['console']),
            'Traces sample rate: ' . Status::rate($s['tracesSampleRate']),
            'Queue: ' . $s['queue']['items'] . ' items, ' . $s['queue']['bytes'] . ' bytes',
            \sprintf('Counters: captured %d, queued %d, sent %d, rejected %d, dropped %d', $c['captured'], $c['queued'], $c['sent'], $c['rejected'], $c['dropped']),
            'Transport: ' . ($s['transport'] === null ? 'none' : $s['transport']['kind'] . ' (' . $s['transport']['state'] . ')'),
            \sprintf('Versions: PHP %s, Laravel %s, bugcapsule/laravel %s, bugcapsule/sdk %s', $s['versions']['php'], $s['versions']['laravel'], $s['versions']['package'], $s['versions']['sdk']),
        ];
        foreach (['Warnings' => $s['warnings'], 'Errors' => $s['errors'], 'Notes' => $s['notes']] as $label => $list) {
            if ($list === []) {
                $lines[] = $label . ': none';
                continue;
            }
            $lines[] = $label . ':';
            foreach ($list as $item) {
                $lines[] = '  - ' . $item;
            }
        }
        $lines[] = 'Nothing was sent.';
        // Raw: messages such as "<service>@<semver>" are not console markup.
        $this->output->writeln($lines, OutputInterface::OUTPUT_RAW);

        return $s['healthy'] ? self::SUCCESS : self::FAILURE;
    }
}
