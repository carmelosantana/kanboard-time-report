<?php

declare(strict_types=1);

namespace Kanboard\Plugin\TimeReport\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use RuntimeException;

/**
 * The MCP hours tool. McpServer has already authenticated a named token.
 *
 * Every figure comes from TimeReportModel::report(), the method the Time Report page calls:
 * clients are billed from these numbers, so nothing is added up here. Read-only tokens may
 * call it, so it must write nothing.
 */
final class McpReport extends Base
{
    private const SCOPES = ['humans', 'all', 'self'];
    private const GROUPS = ['user', 'day', 'week', 'task', 'total'];
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 200;
    private const MAX_PEOPLE = 100;
    private const MAX_TASK_IDS = 50;
    private const MAX_TEXT = 200;

    public function reportHours(array $args): array
    {
        $me = (int) $this->userSession->getId();
        if ($me < 1) {
            throw new AccessDeniedException();
        }
        // Days are cut with date(), so they follow the caller's timezone as on the web.
        $this->timezoneModel->setCurrentTimezone();

        try {
            return $this->hours($args, $me);
        } catch (AccessForbiddenException $error) {
            throw new AccessDeniedException($error->getMessage(), 0, $error);
        }
    }

    private function hours(array $args, int $me): array
    {
        $project = (int) $args['project_id'];
        $model = $this->timeReportModel;
        $model->assertProjectAccess($project, $me);

        [$start, $end] = [$args['start_date'], $args['end_date']];
        if (! ProgressApi::range($start, $end)) {
            throw new InvalidArgumentException('start_date and end_date must be real dates as YYYY-MM-DD, with start_date first.');
        }
        [$scope, $requested, $group, $limit, $offset] = $this->options($args);

        $onlySelf = $scope === 'self' || $requested === [$me];
        if (! $onlySelf && ! $model->canReportOnOthers($project, $me)) {
            throw new InvalidArgumentException('Only a project manager or administrator can report on other people here. Use scope=self.');
        }

        $excluded = null;
        if ($scope === 'humans' || $scope === 'selected') {
            $people = $model->participants($project, $start, $end, $me);
            if ($scope === 'humans') {
                $agents = array_intersect_key($people, (new XpModel($this->container))->agentOwnerMap());
                $excluded = ['people' => count($agents), 'hours' => self::round(array_sum(array_column($agents, 'hours')))];
                $ids = array_keys(array_diff_key($people, $agents));
            } else {
                $ids = array_values(array_intersect($requested, array_keys($people)));
            }
            // report() answers an empty selection with the caller's own hours.
            $report = $ids === []
                ? $this->emptyReport($project, $me)
                : $model->report($project, $start, $end, $group, false, $me, $ids);
            if (array_diff($report['subject_user_ids'], $ids) !== []) {
                throw new RuntimeException('The time report covered people who were not asked for.');
            }
        } else {
            $report = $model->report($project, $start, $end, $group, false, $me, null, $scope === 'all');
        }

        return [
            'project'         => ['id' => $project, 'name' => self::text($report['project_name'])],
            'start_date'      => $start,
            'end_date'        => $end,
            'timezone'        => $this->timezoneModel->getCurrentTimezone(),
            'week_starts'     => $report['week_start'] === 1 ? 'monday' : 'sunday',
            'scope'           => $scope,
            'group_by'        => $group,
            'total_hours'     => self::round($report['total_hours']),
            'tracked_hours'   => self::round($report['tracked_hours']),
            'manual_hours'    => self::round($report['manual_hours']),
            'people'          => $this->people($report['users']),
            'people_count'    => count($report['users']),
            'agents_excluded' => $excluded,
            'rows'            => array_map(self::row(...), array_slice($report['breakdown'], $offset, $limit)),
            'next_offset'     => count($report['breakdown']) > $offset + $limit ? $offset + $limit : null,
            'undated'         => [
                'hours' => self::round($report['untracked']['total_hours']),
                'tasks' => $report['untracked']['task_count'],
                'note'  => 'All time, not in the totals. Date it in Time Report.',
            ],
        ];
    }

    /** @return array{0: string, 1: ?list<int>, 2: string, 3: int, 4: int} scope, user ids, group, limit, offset */
    private function options(array $args): array
    {
        $requested = null;
        $scope = $args['scope'] ?? 'humans';
        if (isset($args['user_ids'])) {
            if (isset($args['scope'])) {
                throw new InvalidArgumentException('Pass scope or user_ids, not both.');
            }
            $ids = $args['user_ids'];
            if (! is_array($ids) || $ids === [] || count($ids) > self::MAX_PEOPLE || $ids !== array_filter($ids, is_int(...))) {
                throw new InvalidArgumentException('user_ids must be a list of 1 to ' . self::MAX_PEOPLE . ' user ids.');
            }
            $scope = 'selected';
            $requested = array_values(array_unique($ids));
        } elseif (! in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('scope must be one of ' . implode(', ', self::SCOPES) . '.');
        }

        $group = $args['group_by'] ?? 'user';
        if (! in_array($group, self::GROUPS, true)) {
            throw new InvalidArgumentException('group_by must be one of ' . implode(', ', self::GROUPS) . '.');
        }
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to ' . self::MAX_LIMIT . '.');
        }
        $offset = $args['offset'] ?? 0;
        if (! is_int($offset) || $offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more.');
        }

        return [$scope, $requested, $group, $limit, $offset];
    }

    /** Nobody in the selection has hours. Only the undated total still has something to say. */
    private function emptyReport(int $project, int $me): array
    {
        return [
            'project_name'     => (string) $this->projectModel->getById($project)['name'],
            'week_start'       => $this->timeReportModel->weekStartFor($me),
            'total_hours'      => 0.0,
            'tracked_hours'    => 0.0,
            'manual_hours'     => 0.0,
            'users'            => [],
            'breakdown'        => [],
            'subject_user_ids' => [],
            'untracked'        => $this->timeReportModel->undatedTime($project, $me),
        ];
    }

    /** Most hours first, as the Time Report people panel lists them. */
    private function people(array $users): array
    {
        uasort($users, static fn (array $a, array $b): int => [$b['hours'], $a['name']] <=> [$a['hours'], $b['name']]);
        $people = [];
        foreach (array_slice($users, 0, self::MAX_PEOPLE, true) as $id => $user) {
            $people[] = ['user_id' => $id, 'name' => self::text($user['name']), 'hours' => self::round($user['hours'])];
        }

        return $people;
    }

    private static function row(array $row): array
    {
        return [
            'key'           => $row['key'],
            'label'         => self::text($row['label']),
            'hours'         => self::round($row['hours']),
            'tracked_hours' => self::round($row['tracked_hours']),
            'manual_hours'  => self::round($row['manual_hours']),
            'task_count'    => $row['task_count'],
            'task_ids'      => array_slice($row['task_ids'], 0, self::MAX_TASK_IDS),
        ];
    }

    /** Two decimals, rounded the way TimeReportHelper::formatHours() shows them. */
    private static function round(float|int $hours): float
    {
        return (float) number_format((float) $hours, 2, '.', '');
    }

    private static function text(string $text): string
    {
        return mb_substr($text, 0, self::MAX_TEXT);
    }
}
