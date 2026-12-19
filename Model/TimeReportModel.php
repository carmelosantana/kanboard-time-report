<?php

namespace Kanboard\Plugin\TimeReport\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Security\Role;

/**
 * TimeReportModel — computes a deduped hours union and buckets it.
 *
 * The aggregation methods are pure (operate on plain arrays) so the union/dedup
 * and bucketing math is unit-testable without a database. Data gathering (the
 * report() method, added in a later task) normalizes Kanboard rows into the
 * shapes these pure methods consume.
 */
class TimeReportModel extends Base
{
    /** User metadata key: first day of the week, '0' Sunday (default) or '1' Monday. */
    public const WEEK_START_KEY = 'timereport_week_start';

    /**
     * Hours of one subtask_time_tracking row: the recorded figure, else end − start.
     * 0.0 for a timer that is still running.
     */
    public static function rowHours(array $row): float
    {
        $timeSpent = (float) ($row['time_spent'] ?? 0);
        if ($timeSpent > 0) {
            return $timeSpent;
        }
        $start = (int) ($row['start'] ?? 0);
        $end   = (int) ($row['end'] ?? 0);

        return $end > $start ? ($end - $start) / 3600 : 0.0;
    }

    /**
     * Task ids disqualified from the task-level fallback, from lean tracking rows.
     *
     * Fed by an UNRANGED query: tasks.time_spent is an all-time pool, so tracked time
     * from any period and any user disqualifies the fallback in every report window.
     * Applies the same round-to-2dp rule as the contribution math, so a two-second
     * timer toggle neither counts as work nor hides a real fallback.
     *
     * @param  list<array{task_id:int,start:int,end:int,time_spent:float}> $rows
     * @return array<int,bool>
     */
    public static function suppressedTaskIdsFromRows(array $rows): array
    {
        $suppressed = [];
        foreach ($rows as $row) {
            if (round(self::rowHours($row), 2) > 0) {
                $suppressed[(int) $row['task_id']] = true;
            }
        }

        return $suppressed;
    }

    /**
     * Build the deduped flat contribution list for the SELECTED users.
     *
     * $subtaskRows and $taskRows are PROJECT-WIDE (every user). $userIds governs only
     * which contributions are emitted — never which rows are seen. That separation is
     * load-bearing: tasks.time_spent is SUM(subtasks.time_spent) across all users and
     * all time, so building suppression from the selected users' in-range rows alone
     * lets an excluded user's time resurface as the owner's fallback — which would make
     * narrowing the set INCREASE the total.
     *
     * $suppressedTaskIds supplies all-time eligibility from an unranged query; rows
     * seen in range are merged into it. Pass it whenever the report window could
     * exclude tracking that still disqualifies a fallback.
     *
     * $manualRows are dated manual-time ledger entries (see ManualTimeLog), counted on
     * the day they were typed. Every contribution carries a 'source': 'tracked' for
     * timer rows, 'manual' for ledger entries and for the task-level fallback.
     *
     * $datedManualByTask is each task's dated manual time over ALL time and all users.
     * It is taken off the task-level fallback rather than switching the fallback off:
     * a completed task keeps reporting its undated hours on its completion date, and
     * hours dated later are counted once, on their own day. Suppressing the whole
     * fallback instead would pull hours out of a period that may already be invoiced.
     *
     * @return array{0: list<array{task_id:int,hours:float,date:string,user_id:int,source:string}>, 1: array<int,bool>}
     */
    public static function buildContributions(array $subtaskRows, array $taskRows, int $startTs, int $endTs, int $projectId, array $userIds, array $suppressedTaskIds = [], array $manualRows = [], array $datedManualByTask = []): array
    {
        $contributions = [];
        $suppressed    = $suppressedTaskIds;
        $selected      = array_flip(array_filter(array_map('intval', $userIds), static fn ($id) => $id > 0));

        foreach ($subtaskRows as $row) {
            if ((int) $row['project_id'] !== $projectId) {
                continue;
            }
            $start = (int) $row['start'];
            if ($start < $startTs || $start > $endTs) {
                continue;
            }

            $hours = self::rowHours($row);

            // An entry that rounds to 0.00h at the report's own precision represents no
            // logged work — a still-running timer, or an instant start/stop toggle.
            if (round($hours, 2) <= 0) {
                continue;
            }

            $taskId = (int) $row['task_id'];

            // Suppression deliberately precedes the user filter.
            $suppressed[$taskId] = true;

            if (! isset($selected[(int) $row['user_id']])) {
                continue;
            }

            $contributions[] = [
                'task_id' => $taskId,
                'hours'   => (float) $hours,
                'date'    => date('Y-m-d', $start),
                'user_id' => (int) $row['user_id'],
                'source'  => 'tracked',
            ];
        }

        foreach ($manualRows as $row) {
            $enteredAt = (int) $row['entered_at'];
            if ((int) $row['project_id'] !== $projectId || $enteredAt < $startTs || $enteredAt > $endTs) {
                continue;
            }
            $hours = (float) $row['hours'];
            if (round($hours, 2) <= 0) {
                continue;
            }

            if (! isset($selected[(int) $row['user_id']])) {
                continue;
            }

            $contributions[] = [
                'task_id' => (int) $row['task_id'],
                'hours'   => $hours,
                'date'    => date('Y-m-d', $enteredAt),
                'user_id' => (int) $row['user_id'],
                'source'  => 'manual',
            ];
        }

        foreach ($taskRows as $task) {
            $ownerId = (int) $task['owner_id'];
            // owner_id 0 means UNASSIGNED, not a person: its pool is unattributable.
            if ((int) $task['project_id'] !== $projectId || $ownerId <= 0 || ! isset($selected[$ownerId])) {
                continue;
            }
            $timeSpent = round((float) $task['time_spent'] - (float) ($datedManualByTask[(int) $task['id']] ?? 0.0), 2);
            if ($timeSpent <= 0) {
                continue;
            }
            $completed = (int) $task['date_completed'];
            if ($completed < $startTs || $completed > $endTs) {
                continue;
            }
            $taskId = (int) $task['id'];
            if (isset($suppressed[$taskId])) {
                continue; // dedup: already represented by tracked subtask time
            }

            $contributions[] = [
                'task_id' => $taskId,
                'hours'   => $timeSpent,
                'date'    => date('Y-m-d', $completed),
                'user_id' => $ownerId,
                'source'  => 'manual',
            ];
        }

        return [$contributions, $suppressed];
    }

    /**
     * Stable content digest of a task Row — what must change its cached AI summary.
     *
     * Subtask edits bump no task timestamp and subtasks carry none of their own, so
     * the hash digests subtask content directly (title|status|time_spent|position)
     * alongside the task's date_modification. The task description participates ONLY
     * when $includeDescriptions is on, so flipping the admin opt-in invalidates the
     * hash and forces a correct regeneration.
     *
     * @param array{date_modification?:int|string, description?:string, subtasks?:list<array{title?:string,status?:int,time_spent?:float,position?:int}>} $row
     */
    public static function taskContentHash(array $row, bool $includeDescriptions): string
    {
        $subtasks = [];
        foreach ($row['subtasks'] ?? [] as $s) {
            $subtasks[] = [
                (string) ($s['title'] ?? ''),
                (int) ($s['status'] ?? 0),
                round((float) ($s['time_spent'] ?? 0.0), 2),
                (int) ($s['position'] ?? 0),
            ];
        }

        $parts = [
            'm' => (int) ($row['date_modification'] ?? 0),
            's' => $subtasks,
        ];
        if ($includeDescriptions) {
            $parts['d'] = (string) ($row['description'] ?? '');
        }

        return sha1(json_encode($parts, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Content digest of an aggregate (day/week) Row: a function of its member tasks
     * and each member's own content hash. Order-independent; changes when the row's
     * task set changes or any member's content changes.
     *
     * @param array<int,string> $memberTaskHashes taskId => taskContentHash
     */
    public static function aggregateContentHash(array $memberTaskHashes): string
    {
        $pairs = [];
        foreach ($memberTaskHashes as $taskId => $hash) {
            $pairs[] = (int) $taskId . ':' . (string) $hash;
        }
        sort($pairs, SORT_STRING);

        return sha1(implode('|', $pairs));
    }

    public static function dayKey(int $ts): string
    {
        return date('Y-m-d', $ts);
    }

    /** The first day of the user's week: 0 = Sunday (the default), 1 = Monday. */
    public function weekStartFor(int $userId): int
    {
        $saved = $userId > 0 ? (string) $this->userMetadataModel->get($userId, self::WEEK_START_KEY, '0') : '0';

        return $saved === '1' ? 1 : 0;
    }

    /** Midnight on the first day of the week containing $ts ($firstDay: 0 Sunday, 1 Monday). */
    public static function weekStart(int $ts, int $firstDay = 1): int
    {
        $daysIn = ((int) date('w', $ts) - $firstDay + 7) % 7;

        return (int) strtotime(date('Y-m-d', $ts) . ' 00:00:00 -' . $daysIn . ' days');
    }

    /**
     * Row key of the week containing $ts. Monday weeks keep the ISO-8601 key
     * (<ISO-year>-W<week>) their cached summaries were stored under; Sunday weeks are
     * keyed by their first day (W<YYYY-MM-DD>). Both sort chronologically.
     */
    public static function weekKey(int $ts, int $firstDay = 1): string
    {
        if ($firstDay === 1) {
            return date('o', $ts) . '-W' . date('W', $ts);
        }

        return 'W' . date('Y-m-d', self::weekStart($ts, $firstDay));
    }

    /** "Nov 08 – Nov 14" span of the week containing $ts. */
    public static function weekLabel(int $ts, int $firstDay = 1): string
    {
        $start = self::weekStart($ts, $firstDay);

        return date('M d', $start) . ' – ' . date('M d', strtotime('+6 days', $start));
    }

    /**
     * Sum contributions into breakdown rows per the chosen granularity.
     *
     * @param  list<array{task_id:int,hours:float,date:string,user_id?:int}> $contributions
     * @param  array<int,array{reference:string,title:string}>  $taskMeta
     * @param  array<int,array{name:string}>                    $userMeta
     * @return array{total_hours:float, tracked_hours:float, manual_hours:float, breakdown: list<array{key:string,label:string,hours:float,tracked_hours:float,manual_hours:float,task_count:int}>}
     */
    public static function bucket(array $contributions, string $granularity, array $taskMeta = [], array $userMeta = [], int $weekStart = 1): array
    {
        $buckets = []; // key => ['label'=>, 'hours'=>, 'tasks'=>[id=>true], 'sort'=>]
        $total = 0.0;
        $manualTotal = 0.0;

        foreach ($contributions as $c) {
            $hours  = (float) $c['hours'];
            $taskId = (int) $c['task_id'];
            $manual = ($c['source'] ?? 'tracked') === 'manual' ? $hours : 0.0;
            $total += $hours;
            $manualTotal += $manual;
            $ts = strtotime($c['date'] . ' 12:00:00');

            switch ($granularity) {
                case 'week':
                    $key   = self::weekKey($ts, $weekStart);
                    $label = self::weekLabel($ts, $weekStart);
                    $sort  = $key;
                    break;
                case 'task':
                    $key   = (string) $taskId;
                    $ref   = $taskMeta[$taskId]['reference'] ?? '';
                    $title = $taskMeta[$taskId]['title'] ?? '';
                    $label = $title !== '' ? ('#' . $taskId . ' ' . $title) : ('#' . $taskId);
                    $sort  = ($ref !== '' ? $ref : str_pad((string) $taskId, 12, '0', STR_PAD_LEFT));
                    break;
                case 'user':
                    $uid   = (int) ($c['user_id'] ?? 0);
                    $key   = 'u' . $uid;
                    $label = (string) ($userMeta[$uid]['name'] ?? ('#' . $uid));
                    $sort  = $label;
                    break;
                case 'total':
                    $key   = 'total';
                    $label = t('Total');
                    $sort  = 'total';
                    break;
                case 'day':
                default:
                    $key   = self::dayKey($ts);
                    $label = $key;
                    $sort  = $key;
                    break;
            }

            if (! isset($buckets[$key])) {
                $buckets[$key] = ['label' => $label, 'hours' => 0.0, 'manual' => 0.0, 'tasks' => [], 'sort' => $sort];
            }
            $buckets[$key]['hours'] += $hours;
            $buckets[$key]['manual'] += $manual;
            $buckets[$key]['tasks'][$taskId] = true;
        }

        uasort($buckets, static fn ($a, $b) => strcmp((string) $a['sort'], (string) $b['sort']));

        $breakdown = [];
        foreach ($buckets as $key => $b) {
            $taskIds = array_map('intval', array_keys($b['tasks']));
            sort($taskIds);
            $breakdown[] = [
                'key'        => (string) $key,
                'label'      => $b['label'],
                'hours'         => (float) $b['hours'],
                'tracked_hours' => (float) round($b['hours'] - $b['manual'], 2),
                'manual_hours'  => (float) round($b['manual'], 2),
                'task_count' => count($b['tasks']),
                // The member task ids of this row — lets the per-row AI summary locate
                // a row's tasks without a second mining path.
                'task_ids'   => $taskIds,
            ];
        }

        return [
            'total_hours'   => (float) $total,
            'tracked_hours' => (float) round($total - $manualTotal, 2),
            'manual_hours'  => (float) round($manualTotal, 2),
            'breakdown'     => $breakdown,
        ];
    }

    /**
     * Detect subtask time recorded on the subtask but not date-tracked (so it is not
     * counted in the report). Untracked = recorded time_spent − the user's tracked hours
     * for that subtask (clamped >= 0), flagged when >= 0.01h. Grouped per task.
     *
     * @param  list<array{subtask_id:int,task_id:int,time_spent:float}> $subtaskRecords
     * @param  array<int,float>                                         $trackedBySubtask
     * @param  array<int,array{reference:string,title:string}>          $taskMeta
     * @return array{task_count:int, subtask_count:int, total_hours:float, tasks: list<array{task_id:int,reference:string,title:string,hours:float}>}
     */
    public static function findUntrackedSubtaskTime(array $subtaskRecords, array $trackedBySubtask, array $taskMeta): array
    {
        $byTask = [];       // task_id => hours (untracked sum)
        $subtaskCount = 0;
        $total = 0.0;

        foreach ($subtaskRecords as $rec) {
            $recorded  = round((float) $rec['time_spent'], 2);
            $tracked   = round((float) ($trackedBySubtask[(int) $rec['subtask_id']] ?? 0.0), 2);
            $untracked = round($recorded - $tracked, 2);
            if ($untracked < 0.01) {
                continue;
            }
            $taskId = (int) $rec['task_id'];
            $byTask[$taskId] = round(($byTask[$taskId] ?? 0.0) + $untracked, 2);
            $subtaskCount++;
            $total = round($total + $untracked, 2);
        }

        $tasks = [];
        foreach ($byTask as $taskId => $hours) {
            $ref = (string) ($taskMeta[$taskId]['reference'] ?? '');
            $tasks[] = [
                'task_id'   => $taskId,
                'reference' => $ref,
                'title'     => (string) ($taskMeta[$taskId]['title'] ?? ''),
                'hours'     => (float) $hours,
                '_sort'     => $ref !== '' ? $ref : str_pad((string) $taskId, 12, '0', STR_PAD_LEFT),
            ];
        }
        usort($tasks, static fn ($a, $b) => [$a['_sort'], $a['task_id']] <=> [$b['_sort'], $b['task_id']]);
        foreach ($tasks as &$t) {
            unset($t['_sort']);
        }
        unset($t);

        return [
            'task_count'    => count($tasks),
            'subtask_count' => $subtaskCount,
            'total_hours'   => (float) $total,
            'tasks'         => $tasks,
        ];
    }

    /**
     * May $userId include OTHER users' hours in reports for $projectId?
     *
     * App administrators always may. Otherwise the requester must hold the
     * project-manager role on this specific project. Note that app-manager is
     * deliberately NOT sufficient: it confers project creation, not visibility
     * into an existing project's time.
     */
    public function canReportOnOthers(int $projectId, int $userId): bool
    {
        if ($this->userSession->isAdmin()) {
            return true;
        }

        return $this->projectUserRoleModel->getUserRole($projectId, $userId) === Role::PROJECT_MANAGER;
    }

    /**
     * May $userId change time records in $projectId? App administrators always may;
     * otherwise any project role above viewer (member, manager or a custom role).
     */
    public function canEditTime(int $projectId, int $userId): bool
    {
        if ($this->userSession->isAdmin()) {
            return true;
        }

        $role = (string) $this->projectUserRoleModel->getUserRole($projectId, $userId);

        return $role !== '' && $role !== Role::PROJECT_VIEWER;
    }

    /** Every POSITIVE user id in the gathered rows, as a logger or a task owner. */
    public static function allUserIds(array $subtaskRows, array $taskRows): array
    {
        $ids = array_merge(
            array_map('intval', array_column($subtaskRows, 'user_id')),
            array_map('intval', array_column($taskRows, 'owner_id'))
        );

        // 0 is Kanboard's "unassigned" sentinel for both columns, not a person.
        return array_values(array_unique(array_filter($ids, static fn ($id) => $id > 0)));
    }

    /**
     * Sum contribution hours per user.
     *
     * @return array<int,float>
     */
    public static function hoursByUser(array $contributions): array
    {
        $byUser = [];
        foreach ($contributions as $c) {
            $uid = (int) ($c['user_id'] ?? 0);
            $byUser[$uid] = round(($byUser[$uid] ?? 0.0) + (float) $c['hours'], 2);
        }

        return $byUser;
    }

    /**
     * Display names for the given ids, preferring the full name and falling back to
     * the username, then to "#id" for a deleted user still referenced by old rows.
     *
     * @return array<int,string>
     */
    public function userNames(array $userIds): array
    {
        $names = [];
        foreach (array_unique(array_map('intval', $userIds)) as $uid) {
            if ($uid <= 0) {
                continue;
            }
            $user = $this->userModel->getById($uid);
            if (empty($user)) {
                continue;
            }
            $name = trim((string) ($user['name'] ?? ''));
            $names[$uid] = $name !== '' ? $name : (string) ($user['username'] ?? ('#' . $uid));
        }

        return $names;
    }

    /**
     * Every user with hours in $projectId over the range, with their totals.
     *
     * Public entry point for callers outside report(); report() computes the same thing
     * from rows it has already gathered, so a single request never runs discovery twice.
     *
     * @return array<int, array{name:string, hours:float}> Ordered by hours desc, then name.
     */
    public function participants(int $projectId, string $startDate, string $endDate, int $requestingUserId): array
    {
        $this->assertProjectAccess($projectId, $requestingUserId);

        $startTs = (int) strtotime($startDate . ' 00:00:00');
        $endTs   = (int) strtotime($endDate . ' 23:59:59');

        $subtaskRows = $this->gatherSubtaskRows($projectId, $startTs, $endTs);
        $taskRows    = $this->gatherRangeTaskRows($projectId, $startTs, $endTs);
        $manualRows  = $this->gatherManualRows($projectId, $startTs, $endTs);
        $suppressed  = self::suppressedTaskIdsFromRows($this->gatherSuppressionRows($projectId));
        $datedManual = $this->gatherDatedManualByTask($projectId);

        $ids = $this->canReportOnOthers($projectId, $requestingUserId)
            ? self::allUserIds(array_merge($subtaskRows, $manualRows), $taskRows)
            : [$requestingUserId];

        return $this->buildParticipants($subtaskRows, $taskRows, $startTs, $endTs, $projectId, $ids, $suppressed, $manualRows, $datedManual);
    }

    /**
     * Group already-gathered rows into the participant panel shape.
     *
     * Reuses the SAME contribution union the report itself uses, so the panel's
     * per-user totals and the report's numbers agree by construction. A divergence
     * between the two would be a billing bug, not a cosmetic one.
     *
     * @return array<int, array{name:string, hours:float}>
     */
    private function buildParticipants(array $subtaskRows, array $taskRows, int $startTs, int $endTs, int $projectId, array $userIds, array $suppressedTaskIds, array $manualRows, array $datedManualByTask): array
    {
        [$contributions] = self::buildContributions($subtaskRows, $taskRows, $startTs, $endTs, $projectId, $userIds, $suppressedTaskIds, $manualRows, $datedManualByTask);

        $hours = self::hoursByUser($contributions);
        $names = $this->userNames(array_keys($hours));

        $out = [];
        foreach ($hours as $uid => $h) {
            if ($uid <= 0) {
                continue;
            }
            $out[$uid] = ['name' => $names[$uid] ?? ('#' . $uid), 'hours' => (float) $h];
        }

        uasort($out, static fn ($a, $b) => [$b['hours'], $a['name']] <=> [$a['hours'], $b['name']]);

        return $out;
    }

    /**
     * Resolve the requested scope into a subject set that is safe to report on.
     *
     * $allUsers carries the "every participant" INTENT rather than a pre-resolved id
     * list. That distinction is what makes denial visible: an unauthorized request for
     * the whole team must raise $scopeDenied, not quietly collapse to a set of one that
     * looks like it was never asking for anyone else.
     *
     * Fail-closed: without permission the set collapses to the requester alone and
     * $scopeDenied is raised so the UI can say so out loud (silently narrowing would
     * under-bill with no signal). Requested ids are also intersected with actual
     * participants, so a tampered user_ids[] can neither read a stranger's hours nor
     * probe for the existence of a user id.
     *
     * @param  ?array $requested       Explicit ids from the request; null when none given.
     * @param  bool   $allUsers        The scope=all intent.
     * @param  array  $participantIds  Ids with hours in this project + range.
     * @return array{0: list<int>, 1: bool}  [subject ids, scope denied]
     */
    public static function sanitizeSubjectUserIds(?array $requested, bool $allUsers, int $requestingUserId, array $participantIds, bool $canReportOnOthers): array
    {
        // 0 is Kanboard's "unassigned" sentinel, never a person to report on.
        $requestedIds = $requested === null
            ? null
            : array_values(array_unique(array_filter(array_map('intval', $requested), static fn ($id) => $id > 0)));

        $wantsOthers = $allUsers
            || ($requestedIds !== null && $requestedIds !== [] && array_diff($requestedIds, [$requestingUserId]) !== []);

        if (! $canReportOnOthers) {
            return [[$requestingUserId], $wantsOthers];
        }

        $participants = array_values(array_unique(array_map('intval', $participantIds)));

        if ($allUsers) {
            $resolved = $participants;
        } elseif ($requestedIds === null) {
            return [[$requestingUserId], false];
        } else {
            $resolved = array_values(array_intersect($requestedIds, $participants));
        }

        if ($resolved === []) {
            return [[$requestingUserId], false];
        }

        sort($resolved);

        return [$resolved, false];
    }

    /** Throw unless $projectId is one the user may access. Always call first. */
    public function assertProjectAccess(int $projectId, int $userId): void
    {
        $allowed = $this->projectPermissionModel->getActiveProjectIds($userId);
        if (! in_array($projectId, array_map('intval', $allowed), true)) {
            throw new AccessForbiddenException(t('You are not allowed to access this project.'));
        }
    }

    /**
     * Compute the full report aggregate for one project + range.
     *
     * $userId is the REQUESTING user and drives both authorization layers. The subject
     * set arrives separately: $subjectUserIds names specific users, $allUsers carries
     * the "every participant" intent. The first six parameters are frozen — TimeInvoice
     * calls this positionally with six arguments.
     *
     * AI is not attached here (ai => null); the controller adds it when enabled.
     */
    public function report(int $projectId, string $startDate, string $endDate, string $granularity, bool $includeDetail, int $userId, ?array $subjectUserIds = null, bool $allUsers = false): array
    {
        $this->assertProjectAccess($projectId, $userId);

        $startTs = (int) strtotime($startDate . ' 00:00:00');
        $endTs   = (int) strtotime($endDate . ' 23:59:59');

        // Gathered ONCE. The subject set decides what is emitted, never what is seen.
        $subtaskRows = $this->gatherSubtaskRows($projectId, $startTs, $endTs);
        $taskRows    = $this->gatherRangeTaskRows($projectId, $startTs, $endTs, $includeDetail && $this->sendDescriptionsEnabled());
        $manualRows  = $this->gatherManualRows($projectId, $startTs, $endTs);
        $suppressed  = self::suppressedTaskIdsFromRows($this->gatherSuppressionRows($projectId));
        $datedManual = $this->gatherDatedManualByTask($projectId);

        $canReportOthers = $this->canReportOnOthers($projectId, $userId);

        // Discovery runs at most once per request and doubles as the refine panel's data.
        $participants = $canReportOthers
            ? $this->buildParticipants($subtaskRows, $taskRows, $startTs, $endTs, $projectId, self::allUserIds(array_merge($subtaskRows, $manualRows), $taskRows), $suppressed, $manualRows, $datedManual)
            : [];

        [$subjectIds, $scopeDenied] = self::sanitizeSubjectUserIds(
            $subjectUserIds,
            $allUsers,
            $userId,
            array_keys($participants),
            $canReportOthers
        );

        [$contributions] = self::buildContributions($subtaskRows, $taskRows, $startTs, $endTs, $projectId, $subjectIds, $suppressed, $manualRows, $datedManual);

        // Labels for every contributed task, including one completed outside the range
        // or owned by somebody outside the subject set.
        $taskMeta = [];
        foreach ($taskRows as $t) {
            $taskMeta[(int) $t['id']] = ['reference' => (string) ($t['reference'] ?? ''), 'title' => (string) ($t['title'] ?? '')];
        }
        $missing = array_diff(array_unique(array_map('intval', array_column($contributions, 'task_id'))), array_keys($taskMeta));
        foreach ($this->gatherTaskMeta($projectId, $missing) as $tid => $meta) {
            $taskMeta[$tid] = $meta;
        }

        $userNames = $this->userNames($subjectIds);
        $userMeta  = [];
        foreach ($userNames as $uid => $name) {
            $userMeta[$uid] = ['name' => $name];
        }

        $weekStart = $this->weekStartFor($userId);
        $bucketed = self::bucket($contributions, $granularity, $taskMeta, $userMeta, $weekStart);

        $perUser = self::hoursByUser($contributions);
        $users   = [];
        foreach ($subjectIds as $uid) {
            $users[$uid] = [
                'name'  => $userNames[$uid] ?? ('#' . $uid),
                'hours' => (float) ($perUser[$uid] ?? 0.0),
            ];
        }

        // XP earned in range (spec Kanboard #5380); 2 grouped queries. Subject users are
        // zero-filled; all-users mode also takes everyone who earned XP without being a
        // participant (e.g. subtask completions only), matching getXpLeaderboard.
        $xpByUser = (new XpModel($this->container))->byUser($projectId, $startTs, $endTs);
        $xpUsers  = [];
        foreach ($subjectIds as $uid) {
            $xpUsers[(int) $uid] = (int) ($xpByUser[(int) $uid] ?? 0);
        }
        if ($allUsers && $canReportOthers) {
            foreach ($xpByUser as $uid => $xp) {
                $xpUsers[(int) $uid] = (int) $xp;
            }
            ksort($xpUsers);
        }

        $project = $this->projectModel->getById($projectId);

        $report = [
            'project_id'        => $projectId,
            'project_name'      => (string) ($project['name'] ?? ('#' . $projectId)),
            'start_date'        => $startDate,
            'end_date'          => $endDate,
            'granularity'       => $granularity,
            'total_hours'       => $bucketed['total_hours'],
            'tracked_hours'     => $bucketed['tracked_hours'],
            'manual_hours'      => $bucketed['manual_hours'],
            'xp'                => ['users' => $xpUsers, 'total' => array_sum($xpUsers)],
            'breakdown'         => $bucketed['breakdown'],
            'include_detail'    => $includeDetail,
            'detail'            => [],
            'ai'                => null,
            'subject_user_ids'  => $subjectIds,
            'users'             => $users,
            'participants'      => $participants,
            'multi_user'        => count($subjectIds) > 1,
            // The granted "every participant" intent, kept even when nobody has hours
            // in range and the subject set therefore fell back to the requester.
            'all_users'         => $allUsers && $canReportOthers,
            'week_start'        => $weekStart,
            'can_report_others' => $canReportOthers,
            'scope_denied'      => $scopeDenied,
        ];

        if ($includeDetail) {
            $report['detail'] = $this->buildDetail($contributions, $taskRows, $subjectIds, $this->sendDescriptionsEnabled());
        }

        $report['untracked'] = $this->undatedTime($projectId, $userId);

        return $report;
    }

    /**
     * Manual time with no entry date, which no report counts. Call assertProjectAccess() first.
     *
     * Scoped by PERMISSION, not by a report's subject set, so the warning is invariant
     * under selection changes.
     */
    public function undatedTime(int $projectId, int $userId): array
    {
        [$records, $trackedBySubtask, $taskMeta] = $this->gatherUntrackedInputs($projectId, $this->canReportOnOthers($projectId, $userId) ? null : $userId);

        return self::findUntrackedSubtaskTime($records, $trackedBySubtask, $taskMeta);
    }

    /**
     * In-range subtask time rows for the whole project, every user.
     *
     * Hand-rolled rather than SubtaskTimeTrackingModel::getUserQuery(), which is scoped
     * to one user, omits user_id, and applies no range at all. The range predicate is
     * in SQL because this query is project-wide.
     */
    private function gatherSubtaskRows(int $projectId, int $startTs, int $endTs): array
    {
        $table = \Kanboard\Model\SubtaskTimeTrackingModel::TABLE;

        $rows = $this->db->table($table)
            ->columns(
                $table . '.user_id',
                $table . '.start',
                $table . '.end',
                $table . '.time_spent',
                \Kanboard\Model\SubtaskModel::TABLE . '.task_id',
                \Kanboard\Model\TaskModel::TABLE . '.project_id'
            )
            ->join(\Kanboard\Model\SubtaskModel::TABLE, 'id', 'subtask_id', $table)
            ->join(\Kanboard\Model\TaskModel::TABLE, 'id', 'task_id', \Kanboard\Model\SubtaskModel::TABLE)
            ->eq(\Kanboard\Model\TaskModel::TABLE . '.project_id', $projectId)
            ->gte($table . '.start', $startTs)
            ->lte($table . '.start', $endTs)
            ->findAll();

        $normalized = [];
        foreach ($rows as $r) {
            $normalized[] = [
                'task_id'    => (int) $r['task_id'],
                'project_id' => (int) $r['project_id'],
                'user_id'    => (int) $r['user_id'],
                'start'      => (int) $r['start'],
                'end'        => (int) $r['end'],
                'time_spent' => (float) $r['time_spent'],
            ];
        }

        return $normalized;
    }

    /**
     * Dated manual-time ledger entries in range for the whole project, every user.
     * Undated entries (entered_at 0) predate the ledger and are never counted.
     */
    private function gatherManualRows(int $projectId, int $startTs, int $endTs): array
    {
        $table = ManualTimeLog::TABLE;

        $rows = $this->manualTimeQuery($projectId)
            ->columns($table . '.user_id', $table . '.hours', $table . '.entered_at', \Kanboard\Model\SubtaskModel::TABLE . '.task_id')
            ->gte($table . '.entered_at', max(1, $startTs))
            ->lte($table . '.entered_at', $endTs)
            ->findAll();

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'task_id'    => (int) $r['task_id'],
                'project_id' => $projectId,
                'user_id'    => (int) $r['user_id'],
                'entered_at' => (int) $r['entered_at'],
                'hours'      => (float) $r['hours'],
            ];
        }

        return $out;
    }

    /** Dated ledger entries of one project, any time. Callers add columns and bounds. */
    private function manualTimeQuery(int $projectId)
    {
        $table = ManualTimeLog::TABLE;

        return $this->db->table($table)
            ->join(\Kanboard\Model\SubtaskModel::TABLE, 'id', 'subtask_id', $table)
            ->join(\Kanboard\Model\TaskModel::TABLE, 'id', 'task_id', \Kanboard\Model\SubtaskModel::TABLE)
            ->eq(\Kanboard\Model\TaskModel::TABLE . '.project_id', $projectId)
            ->gt($table . '.entered_at', 0);
    }

    /**
     * Dated manual hours per task, over ALL time and every user — what the task-level
     * fallback must leave out because it is already counted on the day it was entered.
     *
     * @return array<int,float>
     */
    private function gatherDatedManualByTask(int $projectId): array
    {
        $rows = $this->manualTimeQuery($projectId)
            ->columns(\Kanboard\Model\SubtaskModel::TABLE . '.task_id', ManualTimeLog::TABLE . '.hours')
            ->findAll();

        $byTask = [];
        foreach ($rows as $r) {
            $byTask[(int) $r['task_id']] = ($byTask[(int) $r['task_id']] ?? 0.0) + (float) $r['hours'];
        }

        return $byTask;
    }

    /**
     * Lean, UNRANGED tracking rows used only to decide task-level fallback eligibility.
     *
     * Deliberately not range-bounded: tasks.time_spent is an all-time pool, so tracked
     * time from any period disqualifies the fallback in every window. Four small
     * columns from one indexed table — this is the cheap query, not the expensive one.
     */
    private function gatherSuppressionRows(int $projectId): array
    {
        $table = \Kanboard\Model\SubtaskTimeTrackingModel::TABLE;

        $rows = $this->db->table($table)
            ->columns($table . '.start', $table . '.end', $table . '.time_spent', \Kanboard\Model\SubtaskModel::TABLE . '.task_id')
            ->join(\Kanboard\Model\SubtaskModel::TABLE, 'id', 'subtask_id', $table)
            ->join(\Kanboard\Model\TaskModel::TABLE, 'id', 'task_id', \Kanboard\Model\SubtaskModel::TABLE)
            ->eq(\Kanboard\Model\TaskModel::TABLE . '.project_id', $projectId)
            ->findAll();

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'task_id'    => (int) $r['task_id'],
                'start'      => (int) $r['start'],
                'end'        => (int) $r['end'],
                'time_spent' => (float) $r['time_spent'],
            ];
        }

        return $out;
    }

    /**
     * Inputs for findUntrackedSubtaskTime().
     *
     * $ownUserId null = project-wide (the requester may see others' time); otherwise
     * only that user's own subtasks. Scoped by PERMISSION, never by the subject set,
     * so the warning is selection-invariant.
     *
     * The tracked side is deliberately unfiltered by user and unranged: subtasks.
     * time_spent is a pool contributed to by every logger over all time, so offsetting
     * it with one user's tracked hours would invent untracked time that does not exist.
     *
     * @return array{0: list<array{subtask_id:int,task_id:int,time_spent:float}>, 1: array<int,float>, 2: array<int,array{reference:string,title:string}>}
     */
    private function gatherUntrackedInputs(int $projectId, ?int $ownUserId): array
    {
        $query = $this->db->table(\Kanboard\Model\SubtaskModel::TABLE)
            ->columns(
                \Kanboard\Model\SubtaskModel::TABLE . '.id',
                \Kanboard\Model\SubtaskModel::TABLE . '.task_id',
                \Kanboard\Model\SubtaskModel::TABLE . '.time_spent',
                \Kanboard\Model\TaskModel::TABLE . '.reference',
                \Kanboard\Model\TaskModel::TABLE . '.title'
            )
            ->join(\Kanboard\Model\TaskModel::TABLE, 'id', 'task_id')
            ->eq(\Kanboard\Model\TaskModel::TABLE . '.project_id', $projectId)
            ->gt(\Kanboard\Model\SubtaskModel::TABLE . '.time_spent', 0);

        if ($ownUserId !== null) {
            $query->eq(\Kanboard\Model\SubtaskModel::TABLE . '.user_id', $ownUserId);
        }

        $rows = $query->findAll();

        $records  = [];
        $taskMeta = [];
        foreach ($rows as $r) {
            $records[] = [
                'subtask_id' => (int) $r['id'],
                'task_id'    => (int) $r['task_id'],
                'time_spent' => (float) $r['time_spent'],
            ];
            $taskMeta[(int) $r['task_id']] = [
                'reference' => (string) ($r['reference'] ?? ''),
                'title'     => (string) ($r['title'] ?? ''),
            ];
        }

        // Tracked hours per subtask across ALL loggers and ALL time — see the docblock.
        $trackedBySubtask = [];
        $ttTable = \Kanboard\Model\SubtaskTimeTrackingModel::TABLE;

        $ttRows = $this->db->table($ttTable)
            ->columns($ttTable . '.subtask_id', $ttTable . '.start', $ttTable . '.end', $ttTable . '.time_spent')
            ->join(\Kanboard\Model\SubtaskModel::TABLE, 'id', 'subtask_id', $ttTable)
            ->join(\Kanboard\Model\TaskModel::TABLE, 'id', 'task_id', \Kanboard\Model\SubtaskModel::TABLE)
            ->eq(\Kanboard\Model\TaskModel::TABLE . '.project_id', $projectId)
            ->findAll();

        foreach ($ttRows as $tt) {
            $sid = (int) $tt['subtask_id'];
            $trackedBySubtask[$sid] = ($trackedBySubtask[$sid] ?? 0.0) + self::rowHours($tt);
        }

        // Dated manual time has a place in a report, so it is accounted for as well.
        // What is left is manual time with no entry date.
        $dated = $this->manualTimeQuery($projectId)
            ->columns(ManualTimeLog::TABLE . '.subtask_id', ManualTimeLog::TABLE . '.hours')
            ->findAll();
        foreach ($dated as $m) {
            $sid = (int) $m['subtask_id'];
            $trackedBySubtask[$sid] = ($trackedBySubtask[$sid] ?? 0.0) + (float) $m['hours'];
        }

        return [$records, $trackedBySubtask, $taskMeta];
    }

    /**
     * Tasks COMPLETED in range, every owner, as a lean projection.
     *
     * Replaces getExtendedQuery(), which carries seven correlated COUNT(*) subqueries
     * and ~35 columns for the nine fields this report needs. Owner-agnostic, because it
     * feeds both the task-level fallback and the completed-task detail, and a selected
     * user can have worked on a task somebody else owns.
     */
    private function gatherRangeTaskRows(int $projectId, int $startTs, int $endTs, bool $includeDescriptions = false): array
    {
        $t = \Kanboard\Model\TaskModel::TABLE;

        // date_modification anchors the task content hash; description is fetched ONLY
        // when the admin opt-in is on, so it never enters the process otherwise.
        $columns = [
            $t . '.id', $t . '.project_id', $t . '.owner_id', $t . '.time_spent',
            $t . '.date_completed', $t . '.date_modification', $t . '.reference',
            $t . '.title', $t . '.category_id',
        ];
        if ($includeDescriptions) {
            $columns[] = $t . '.description';
        }

        $rows = $this->db->table($t)
            ->columns(...$columns)
            ->eq($t . '.project_id', $projectId)
            ->gte($t . '.date_completed', $startTs)
            ->lte($t . '.date_completed', $endTs)
            ->findAll();

        // Category names resolved from a small per-project map rather than a join, so
        // the task query stays a single-table projection.
        $categories = [];
        foreach ($this->categoryModel->getAll($projectId) as $c) {
            $categories[(int) $c['id']] = (string) $c['name'];
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'                => (int) $r['id'],
                'project_id'        => (int) $r['project_id'],
                'owner_id'          => (int) $r['owner_id'],
                'time_spent'        => (float) $r['time_spent'],
                'date_completed'    => (int) $r['date_completed'],
                'date_modification' => (int) ($r['date_modification'] ?? 0),
                'reference'         => (string) $r['reference'],
                'title'             => (string) $r['title'],
                'category_id'       => (int) $r['category_id'],
                'category'          => $categories[(int) $r['category_id']] ?? '',
                'description'       => $includeDescriptions ? (string) ($r['description'] ?? '') : '',
            ];
        }

        return $out;
    }

    /**
     * Completed subtasks for the given tasks, grouped by task id.
     *
     * Core subtasks carry no description column, so only title/status/hours/position/
     * time are gathered — descriptions here are always empty. `hours` mirrors the
     * recorded time_spent so the AI narrative can ground itself in what was actually
     * done. Ordered by position within each task for stable hashing and display.
     *
     * @param  list<int> $taskIds
     * @return array<int, list<array{title:string,status:int,hours:float,time_spent:float,time_estimated:float,position:int}>>
     */
    public function gatherSubtasksForTasks(array $taskIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $taskIds)));
        if ($ids === []) {
            return [];
        }

        $s = \Kanboard\Model\SubtaskModel::TABLE;

        $rows = $this->db->table($s)
            ->columns(
                $s . '.id', $s . '.task_id', $s . '.title', $s . '.status',
                $s . '.time_spent', $s . '.time_estimated', $s . '.position'
            )
            ->in($s . '.task_id', $ids)
            ->asc($s . '.position')
            ->asc($s . '.id')
            ->findAll();

        $grouped = [];
        foreach ($rows as $r) {
            $taskId = (int) $r['task_id'];
            $grouped[$taskId][] = [
                'title'          => (string) $r['title'],
                'status'         => (int) $r['status'],
                'hours'          => (float) $r['time_spent'],
                'time_spent'     => (float) $r['time_spent'],
                'time_estimated' => (float) $r['time_estimated'],
                'position'       => (int) $r['position'],
            ];
        }

        return $grouped;
    }

    /** True when the admin opted in to send task descriptions to the AI provider (off by default). */
    public function sendDescriptionsEnabled(): bool
    {
        return (string) $this->configModel->get('timereport_send_descriptions', '0') === '1';
    }

    /**
     * Per-task CONTENT rows for the given task ids, keyed by task id — the grounding
     * for a per-task AI summary and its content hash. Carries only intrinsic, stable
     * content (title, reference, date_modification, completed subtasks, and the
     * description when the opt-in is on), never report-attributed hours, so a cached
     * task summary is shared across reports (D6). Project-scoped as a guard against a
     * task id from another project.
     *
     * @param  list<int> $taskIds
     * @return array<int, array{task_id:int,title:string,reference:string,date_modification:int,description:string,subtasks:list<array>}>
     */
    public function buildTaskContentRows(int $projectId, array $taskIds, bool $includeDescriptions): array
    {
        $ids = array_values(array_unique(array_map('intval', $taskIds)));
        if ($ids === []) {
            return [];
        }

        $t = \Kanboard\Model\TaskModel::TABLE;
        $columns = [$t . '.id', $t . '.reference', $t . '.title', $t . '.date_modification'];
        if ($includeDescriptions) {
            $columns[] = $t . '.description';
        }

        $rows = $this->db->table($t)
            ->columns(...$columns)
            ->eq($t . '.project_id', $projectId)
            ->in($t . '.id', $ids)
            ->findAll();

        $subtasksByTask = $this->gatherSubtasksForTasks($ids);

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $out[$id] = [
                'task_id'           => $id,
                'title'             => (string) $r['title'],
                'reference'         => (string) $r['reference'],
                'date_modification' => (int) ($r['date_modification'] ?? 0),
                'description'       => $includeDescriptions ? (string) ($r['description'] ?? '') : '',
                'subtasks'          => $subtasksByTask[$id] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Reference + title for specific task ids.
     *
     * Used for tasks a selected user contributed to that fall outside the completed-in-
     * range set, so their breakdown label is a real title instead of "#id".
     *
     * @return array<int,array{reference:string,title:string}>
     */
    private function gatherTaskMeta(int $projectId, array $taskIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $taskIds)));
        if ($ids === []) {
            return [];
        }

        $t = \Kanboard\Model\TaskModel::TABLE;

        $rows = $this->db->table($t)
            ->columns($t . '.id', $t . '.reference', $t . '.title')
            ->eq($t . '.project_id', $projectId)
            ->in($t . '.id', $ids)
            ->findAll();

        $meta = [];
        foreach ($rows as $r) {
            $meta[(int) $r['id']] = ['reference' => (string) $r['reference'], 'title' => (string) $r['title']];
        }

        return $meta;
    }

    /**
     * Completed-task detail set.
     *
     * $taskRows is already restricted to tasks completed in range. A task belongs in
     * the detail when a selected user owns it OR a selected user contributed hours to
     * it. The second half matters: without it, a user's work on somebody else's task
     * would be counted in the total but missing from the artifact justifying the invoice.
     */
    private function buildDetail(array $contributions, array $taskRows, array $subjectIds, bool $includeDescriptions = false): array
    {
        $selected = array_flip(array_map('intval', $subjectIds));

        $hoursByTask = [];
        foreach ($contributions as $c) {
            $hoursByTask[(int) $c['task_id']] = ($hoursByTask[(int) $c['task_id']] ?? 0.0) + (float) $c['hours'];
        }

        $completed = [];
        foreach ($taskRows as $t) {
            $id = (int) $t['id'];
            if (! isset($selected[(int) $t['owner_id']]) && ! isset($hoursByTask[$id])) {
                continue;
            }
            $completed[$id] = $t;
        }

        $ids = array_keys($completed);
        $tagsByTask = empty($ids) ? [] : $this->taskTagModel->getTagsByTaskIds($ids);
        $subtasksByTask = empty($ids) ? [] : $this->gatherSubtasksForTasks($ids);
        $assigneeNames = $this->userNames(array_map(static fn ($t) => (int) $t['owner_id'], $completed));

        $detail = [];
        foreach ($completed as $id => $t) {
            $tagNames = array_map(static fn ($tag) => (string) $tag['name'], $tagsByTask[$id] ?? []);
            $detail[] = [
                'task_id'           => $id,
                'reference'         => (string) $t['reference'],
                'title'             => (string) $t['title'],
                'assignee'          => (string) ($assigneeNames[(int) $t['owner_id']] ?? ''),
                'hours'             => (float) ($hoursByTask[$id] ?? 0.0),
                'date_completed'    => date('Y-m-d', (int) $t['date_completed']),
                'date_modification' => (int) ($t['date_modification'] ?? 0),
                'category'          => (string) $t['category'],
                'tags'              => $tagNames,
                // Descriptions only ever populated when the admin opt-in is on (§6.1).
                'description'       => $includeDescriptions ? (string) ($t['description'] ?? '') : '',
                'subtasks'          => $subtasksByTask[$id] ?? [],
            ];
        }
        usort($detail, static fn ($a, $b) => [$a['date_completed'], $a['reference']] <=> [$b['date_completed'], $b['reference']]);

        return $detail;
    }
}
