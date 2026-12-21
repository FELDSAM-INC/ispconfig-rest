<?php

namespace App\Services;

use App\Models\RemoteAction;
use App\Models\WebDomain;
use App\Support\IspContext;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Queues backup remote actions exactly like legacy plugin_backuplist.inc.php
 * (spec 018 research R1-R3, R9): direct inserts into sys_remoteaction — the
 * documented Principle II exception (plan.md Complexity Tracking).
 *
 * ISPConfig 3.4 records the acting panel user in sys_remoteaction.sys_userid
 * (upd_0109.sql; plugin_backuplist.inc.php), and the panel's job notifications
 * list only the rows of the logged-in user. The column is written where it
 * exists, so jobs queued through the API show up for that user too.
 */
class RemoteActionService
{
    private static ?bool $hasUserColumn = null;

    public function __construct(protected WebBackupService $backups) {}

    /**
     * Queue one action row per target server.
     *
     * Inside a transaction the website row is locked (serialises concurrent
     * API requests for the same website; no-op on SQLite), then:
     *  - every target server must have backups configured → 409 (R9);
     *  - a pending action with the same type and parameter → 409 (R3).
     *
     * @param  array<int, int>  $serverIds
     * @return array<int, RemoteAction>
     */
    public function queue(WebDomain $website, string $actionType, string $param, array $serverIds): array
    {
        $serverIds = array_values(array_unique(array_map('intval', $serverIds)));

        return DB::transaction(function () use ($website, $actionType, $param, $serverIds): array {
            WebDomain::query()->whereKey($website->getKey())->lockForUpdate()->first();

            foreach ($serverIds as $serverId) {
                if (! $this->backups->backupsAvailable($serverId)) {
                    throw new ConflictHttpException('Backups are not configured on the server that processes this action.');
                }
            }

            $pending = RemoteAction::query()
                ->where('action_state', 'pending')
                ->where('action_type', $actionType)
                ->where('action_param', $param)
                ->exists();

            if ($pending) {
                throw new ConflictHttpException('The same backup action is already pending.');
            }

            $actions = [];
            $user = $this->hasUserColumn() ? ['sys_userid' => App::make(IspContext::class)->authScope()->sysUserId] : [];

            foreach ($serverIds as $serverId) {
                $id = DB::table('sys_remoteaction')->insertGetId($user + [
                    'server_id' => $serverId,
                    'tstamp' => time(),
                    'action_type' => $actionType,
                    'action_param' => $param,
                    'action_state' => 'pending',
                    'response' => '',
                ], 'action_id');

                $actions[] = RemoteAction::query()->findOrFail($id);
            }

            return $actions;
        });
    }

    /**
     * Whether sys_remoteaction has sys_userid (ISPConfig 3.4 and later); asked
     * once per process.
     */
    private function hasUserColumn(): bool
    {
        return self::$hasUserColumn ??= Schema::hasColumn('sys_remoteaction', 'sys_userid');
    }
}
