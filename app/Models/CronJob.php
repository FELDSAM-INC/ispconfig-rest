<?php

namespace App\Models;

use App\Casts\YesNoBoolean;
use App\Extensions\Hooks;
use App\Models\Concerns\HasSitesDisplayFields;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Facades\App;

/**
 * cron — a scheduled job for a website. Table `cron`, primary key `id`
 * (contract: api/components/schemas/CronJob.yaml; legacy:
 * source_code/interface/web/sites/form/cron.tform.php + cron_edit.php).
 *
 * The static validators are exact ports of
 * source_code/interface/lib/classes/validate_cron.inc.php
 * (run_time_format / run_month_format / command_format).
 */
class CronJob extends BaseModel
{
    use HasSitesDisplayFields;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'cron';

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * `type` is derived server-side (never fillable); server_id and
     * sys_groupid come from the parent domain.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'parent_domain_id',
        'run_min',
        'run_hour',
        'run_mday',
        'run_month',
        'run_wday',
        'command',
        'log',
        'active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'server_id' => 'integer',
        'parent_domain_id' => 'integer',
        'sys_userid' => 'integer',
        'sys_groupid' => 'integer',
        'log' => YesNoBoolean::class,
        'active' => YesNoBoolean::class,
    ];

    /**
     * @var array<int, string>
     */
    protected $appends = [
        'server_name',
        'parent_domain',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'url',
        'log' => 'n',
        'active' => 'y',
    ];

    protected function serverName(): Attribute
    {
        return Attribute::get(fn () => $this->lookupServerName((int) ($this->getAttributes()['server_id'] ?? 0)));
    }

    /** The task's own command; an extension may keep a managed wrapper in the native row only (spec 058). */
    protected function command(): Attribute
    {
        return Attribute::get(fn ($value) => App::make(Hooks::class)->filterAttribute($this, 'command', $value));
    }

    protected function parentDomain(): Attribute
    {
        return Attribute::get(fn () => $this->lookupDomainName((int) ($this->getAttributes()['parent_domain_id'] ?? 0)));
    }

    /**
     * Shortest time in minutes between two runs — port of ISPConfig 3.4
     * validate_cron::min_interval, which cron_edit.php compares with the
     * client limit `limit_cron_frequency`.
     *
     * The run times of a day (hours x minutes) give the shortest gap within a
     * day; the days on which the job runs over eight years (every day pattern
     * twice, also February 29) give the gap from the last run of a day to the
     * first run of the next one. Day of month and day of week combine like
     * cron: either one when both are restricted, both when one starts with *.
     * Null when a field is invalid (validation refuses those with 422 before
     * any limit check), for the `@reboot` month and for a job that never runs
     * twice.
     */
    public static function minIntervalMinutes(string $min, string $hour, string $mday, string $month, string $wday): ?int
    {
        if (trim($month) === '@reboot') {
            return null;
        }

        foreach (['run_min' => $min, 'run_hour' => $hour, 'run_mday' => $mday, 'run_month' => $month, 'run_wday' => $wday] as $field => $value) {
            if (! self::isValidRunTime($field, $value)) {
                return null;
            }
        }

        $times = [];
        foreach (array_keys(self::fieldValues($hour, 0, 23)) as $runHour) {
            foreach (array_keys(self::fieldValues($min, 0, 59)) as $runMinute) {
                $times[] = $runHour * 60 + $runMinute;
            }
        }
        if ($times === []) {
            return 0;
        }
        sort($times);

        $interval = PHP_INT_MAX;
        for ($i = 1; $i < count($times); $i++) {
            $interval = min($interval, $times[$i] - $times[$i - 1]);
        }
        $daySpan = $times[count($times) - 1] - $times[0];

        $mdays = self::fieldValues($mday, 1, 31);
        $months = self::fieldValues($month, 1, 12);
        $wdays = self::fieldValues($wday, 0, 7);
        if (isset($wdays[7])) {
            $wdays[0] = true;
        }
        $anyDay = str_starts_with(trim($mday), '*') || str_starts_with(trim($wday), '*');

        $lastDay = null;
        for ($day = 0; $day < 8 * 366; $day++) {
            [$dayOfMonth, $monthOfYear, $dayOfWeek] = array_map('intval', explode(' ', gmdate('j n w', (int) gmmktime(0, 0, 0, 1, 1 + $day, 2000))));
            if (! isset($months[$monthOfYear])) {
                continue;
            }
            $runs = $anyDay
                ? isset($mdays[$dayOfMonth]) && isset($wdays[$dayOfWeek])
                : isset($mdays[$dayOfMonth]) || isset($wdays[$dayOfWeek]);
            if (! $runs) {
                continue;
            }
            if ($lastDay !== null) {
                $interval = min($interval, ($day - $lastDay) * 1440 - $daySpan);
            }
            $lastDay = $day;
        }

        return $interval === PHP_INT_MAX ? null : $interval;
    }

    /**
     * The values of a cron time field as array keys (ISPConfig 3.4
     * validate_cron::field_values): lists, ranges, * and steps; `5/10` runs
     * from 5 to the end of the range.
     *
     * @return array<int, true>
     */
    private static function fieldValues(string $value, int $minEntry, int $maxEntry): array
    {
        $values = [];

        foreach (explode(',', str_replace(' ', '', $value)) as $entry) {
            if (preg_match('/^(?:\*|(\d+)(?:-(\d+))?)(?:\/(\d+))?$/D', $entry, $matches) !== 1) {
                continue;
            }

            $step = isset($matches[3]) ? max(1, (int) $matches[3]) : 1;

            if (isset($matches[1]) && $matches[1] !== '') {
                $from = (int) $matches[1];
                $to = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : (isset($matches[3]) ? $maxEntry : $from);
            } else {
                $from = $minEntry;
                $to = $maxEntry;
            }

            for ($tick = $from; $tick <= $to; $tick += $step) {
                $values[$tick] = true;
            }
        }

        return $values;
    }

    /**
     * Port of validate_cron::run_time_format. Returns true when the value
     * is a valid cron time expression for the given field
     * (run_min/run_hour/run_mday/run_month/run_wday).
     */
    public static function isValidRunTime(string $fieldName, string $value): bool
    {
        $value = str_replace(' ', '', $value);

        // Allowed characters 0-9 , - / * — and separators never adjacent.
        if (! preg_match("'^[0-9\-\,\/\*]+$'", $value)) {
            return false;
        }
        if (preg_match("'[\-\,\/][\-\,\/]'", $value)) {
            return false;
        }

        [$minEntry, $maxEntry] = match ($fieldName) {
            'run_min' => [0, 59],
            'run_hour' => [0, 23],
            'run_mday' => [1, 31],
            'run_month' => [1, 12],
            'run_wday' => [0, 7],
            default => [0, 0],
        };

        if ($maxEntry === 0) {
            return false;
        }

        foreach (explode(',', $value) as $entry) {
            // x | x-y | x/y | x-y/z | */x  (combined legacy regex)
            if (! preg_match("'^(((\d+)(\-(\d+))?)|\*)(\/([1-9]\d*))?$'", $entry, $matches)) {
                return false;
            }

            if ($matches[1] !== '*') {
                if ((int) $matches[3] < $minEntry || (int) $matches[3] > $maxEntry) {
                    return false;
                }
                if (! empty($matches[4]) && ((int) $matches[5] < $minEntry || (int) $matches[5] > $maxEntry || (int) $matches[5] <= (int) $matches[3])) {
                    return false;
                }
            }

            if (! empty($matches[6]) && ((int) $matches[7] < 2 || (int) $matches[7] > $maxEntry - 1)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Port of validate_cron::run_month_format — like run_time_format but
     * additionally accepting the literal '@reboot'.
     */
    public static function isValidRunMonth(string $value): bool
    {
        if ($value === '@reboot') {
            return true;
        }

        return self::isValidRunTime('run_month', $value);
    }

    /**
     * Port of validate_cron::command_format. URL commands must parse with
     * scheme http/https and a hostname (after substituting {DOMAIN} with
     * the parent domain); backslashes in URLs and CR/LF/NUL anywhere are
     * rejected.
     */
    public static function isValidCommand(string $command, ?string $parentDomain): bool
    {
        if (preg_match("'^(\w+):\/\/'", $command)) {
            $checkValue = $command;

            if (str_contains($checkValue, '{DOMAIN}') && $parentDomain !== null) {
                $checkValue = strtr($checkValue, ['{DOMAIN}' => $parentDomain]);
            }

            $parsed = parse_url($checkValue);

            if ($parsed === false) {
                return false;
            }
            if (($parsed['scheme'] ?? '') !== 'http' && ($parsed['scheme'] ?? '') !== 'https') {
                return false;
            }
            if (! preg_match("'^([a-z0-9][a-z0-9\-]{0,62}\.)+([A-Za-z0-9\-]{2,63})$'i", $parsed['host'] ?? '')) {
                return false;
            }
            if (str_contains($checkValue, '\\')) {
                return false;
            }
        }

        return ! str_contains($command, "\n")
            && ! str_contains($command, "\r")
            && ! str_contains($command, chr(0));
    }
}
