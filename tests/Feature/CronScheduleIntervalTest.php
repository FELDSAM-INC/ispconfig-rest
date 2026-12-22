<?php

namespace Tests\Feature;

use App\Models\CronJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CronJob::minIntervalMinutes() — port of ISPConfig 3.4
 * validate_cron::min_interval: the shortest time between two runs, from the
 * run times of a day and the days the job runs on.
 */
class CronScheduleIntervalTest extends TestCase
{
    /**
     * @return array<string, array{0: array<int, string>, 1: int|null}>
     */
    public static function schedules(): array
    {
        return [
            // every five minutes -> run_min gap 5
            'every five minutes' => [['*/5', '*', '*', '*', '*'], 5],
            // every minute -> gap 1
            'every minute' => [['*', '*', '*', '*', '*'], 1],
            // hourly: run_min '0' yields 60, which exceeds its own max (59) and
            // is discarded; run_hour '*' contributes 1 * 60
            'hourly' => [['0', '*', '*', '*', '*'], 60],
            // daily at 03:00 -> run_hour '3' wraps to 24 hours
            'daily' => [['0', '3', '*', '*', '*'], 1440],
            // twice per hour through a list
            'half hourly list' => [['0,30', '*', '*', '*', '*'], 30],
            // range with a step
            'range with step' => [['0-30/10', '*', '*', '*', '*'], 10],
            // uneven list: the wrap-around gap is the smallest one
            'uneven list' => [['0,50', '*', '*', '*', '*'], 10],
            // weekdays only: run_wday 1-5 leaves a 1-day gap
            'weekdays' => [['0', '3', '*', '*', '1-5'], 1440],
            // @reboot runs once per boot: no interval
            'reboot month' => [['0', '3', '*', '@reboot', '*'], null],
            // ISPConfig 3.4 min_interval: the last run of a day against the first run of the next day
            'late and early hour' => [['0', '1,23', '*', '*', '*'], 120],
            'office hours' => [['*/15', '9-17', '*', '*', '*'], 15],
            'evening and morning' => [['30', '22', '*', '*', '*'], 1440],
            // day of month OR day of week when both are restricted: a Monday before the 1st runs on both days
            'first of month or monday' => [['0', '0', '1', '*', '1'], 1440],
            'mondays' => [['0', '0', '*', '*', '1'], 10080],
            'sunday as 7' => [['0', '0', '*', '*', '0,7'], 10080],
            // the 31st: July and August are the closest months
            'thirty first' => [['0', '0', '31', '*', '*'], 44640],
            'yearly' => [['0', '0', '1', '1', '*'], 525600],
            // the 30th of February never comes
            'never' => [['0', '0', '30', '2', '*'], null],
        ];
    }

    /**
     * @param  array<int, string>  $fields
     */
    #[DataProvider('schedules')]
    public function test_shortest_interval(array $fields, ?int $expected): void
    {
        [$min, $hour, $mday, $month, $wday] = $fields;

        $this->assertSame($expected, CronJob::minIntervalMinutes($min, $hour, $mday, $month, $wday));
    }

    public function test_invalid_expressions_do_not_constrain(): void
    {
        $this->assertNull(CronJob::minIntervalMinutes('nonsense', '*', '*', '*', '*'));
    }
}
