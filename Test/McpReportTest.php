<?php

require_once 'tests/units/Base.php';
require_once __DIR__ . '/ProgressFixture.php';

use JsonRPC\Exception\AccessDeniedException;
use KanboardTests\units\Base;
use Kanboard\Core\Http\Request;
use Kanboard\Plugin\TimeReport\Controller\TimeReportController;
use Kanboard\Plugin\TimeReport\Helper\TimeReportHelper;
use Kanboard\Plugin\TimeReport\Model\ManualTimeLog;
use Kanboard\Plugin\TimeReport\Model\McpReport;
use Kanboard\Plugin\TimeReport\Model\TimeReportModel;

/** The MCP hours tool. Clients are billed from these numbers, so they must be the web report's numbers. */
class McpReportTest extends Base
{
    use ProgressFixture;

    private const RANGE = ['start_date' => '2026-03-01', 'end_date' => '2026-03-31'];

    private int $projectId;
    private int $manager;
    private int $member;
    private int $viewer;
    private int $stranger;
    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createProgressSchema();
        $this->container['helper']->register('timeReport', TimeReportHelper::class);
        $this->container['timeReportModel'] = fn ($c) => new TimeReportModel($c);

        $this->projectId = $this->project('Acme');
        $roles = $this->container['projectUserRoleModel'];
        foreach (['manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'agent' => 'project-member'] as $name => $role) {
            $this->$name = $this->user($name);
            $roles->addUser($this->projectId, $this->$name, $role);
        }
        $this->stranger = $this->user('stranger');
        $this->signIn($this->manager);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    private function signIn(int $userId, string $timezone = 'UTC'): void
    {
        $this->container['userModel']->update(['id' => $userId, 'timezone' => $timezone]);
        $this->container['userSession']->initialize($this->container['userModel']->getById($userId));
    }

    private function call(array $args = []): array
    {
        return (new McpReport($this->container))->reportHours($args + ['project_id' => $this->projectId] + self::RANGE);
    }

    /** A timer row of $hours for $userId starting at $when (UTC). */
    private function tracked(int $userId, float $hours, string $when, ?int $taskId = null): int
    {
        $taskId ??= $this->task($this->projectId, ['owner_id' => $userId]);
        $start = (new DateTime($when, new DateTimeZone('UTC')))->getTimestamp();
        $this->container['db']->table('subtask_time_tracking')->insert([
            'user_id' => $userId, 'subtask_id' => $this->subtask($taskId, $userId),
            'start' => $start, 'end' => $start + (int) ($hours * 3600), 'time_spent' => $hours,
        ]);

        return $taskId;
    }

    /** Manual time typed into a subtask; $when '' leaves it undated. */
    private function manual(int $userId, float $hours, string $when): int
    {
        $taskId = $this->task($this->projectId, ['owner_id' => $userId]);
        $subtaskId = $this->subtask($taskId, $userId);
        $this->container['db']->table('subtasks')->eq('id', $subtaskId)->update(['time_spent' => $hours]);
        $this->container['db']->table(ManualTimeLog::TABLE)->insert([
            'subtask_id' => $subtaskId, 'user_id' => $userId, 'hours' => $hours, 'entered_at' => $when === '' ? 0 : strtotime($when),
        ]);

        return $taskId;
    }

    /** Two people and an agent with timer, manual, fallback, undated and out-of-range time. */
    private function seed(): void
    {
        $this->agentsTable([$this->agent => $this->manager]);
        $shared = $this->tracked($this->manager, 1.5, '2026-03-02 10:00');
        $this->tracked($this->member, 2.25, '2026-03-02 11:00', $shared);
        $this->tracked($this->member, 0.33, '2026-03-09 11:00');
        $this->tracked($this->agent, 12.25, '2026-03-10 09:00');
        $this->manual($this->member, 3.5, '2026-03-12 12:00');
        $this->manual($this->manager, 7.0, '');
        $this->tracked($this->manager, 9.0, '2026-04-01 09:00');
        $done = $this->task($this->projectId, ['owner_id' => $this->manager]);
        $this->container['db']->table('tasks')->eq('id', $done)->update([
            'time_spent' => 4.0, 'is_active' => 0, 'date_completed' => strtotime('2026-03-20 12:00'),
        ]);
    }

    /** What the Time Report page builds for this address, through its own controller. */
    private function web(array $query): array
    {
        $query += ['project_id' => $this->projectId] + self::RANGE;
        $this->container['request'] = new Request($this->container, ['QUERY_STRING' => http_build_query($query), 'REQUEST_METHOD' => 'GET'], $query);
        $controller = new class($this->container) extends TimeReportController {
            public function build(): array { return $this->buildReportFromRequest(); }
        };

        return $controller->build();
    }

    private function assertSameNumbers(array $web, array $mcp, string $message): void
    {
        $hours = static fn (float $h): float => (float) number_format($h, 2, '.', '');
        foreach (['total_hours', 'tracked_hours', 'manual_hours'] as $key) {
            $this->assertSame($hours($web[$key]), $mcp[$key], "$message $key");
        }
        $rows = array_map(static fn (array $row): array => [
            'key' => $row['key'], 'label' => $row['label'], 'hours' => $hours($row['hours']),
            'tracked_hours' => $hours($row['tracked_hours']), 'manual_hours' => $hours($row['manual_hours']),
            'task_count' => $row['task_count'], 'task_ids' => $row['task_ids'],
        ], $web['breakdown']);
        $this->assertSame($rows, $mcp['rows'], "$message rows");
        $people = [];
        foreach ($web['users'] as $id => $user) {
            $people[$id] = [$user['name'], $hours($user['hours'])];
        }
        $actual = [];
        foreach ($mcp['people'] as $person) {
            $actual[$person['user_id']] = [$person['name'], $person['hours']];
        }
        ksort($people);
        ksort($actual);
        $this->assertSame($people, $actual, "$message people");
        $this->assertSame([$web['untracked']['total_hours'], $web['untracked']['task_count']], [$mcp['undated']['hours'], $mcp['undated']['tasks']], "$message undated");
    }

    private function assertInvalid(array $args, string $contains): void
    {
        try {
            $this->call($args);
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($contains, $error->getMessage());
            return;
        }
        $this->fail('Accepted ' . json_encode($args));
    }

    private function assertDenied(array $args = []): void
    {
        try {
            $this->call($args);
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('Allowed ' . json_encode($args));
    }

    // ── The web report's numbers ─────────────────────────────────────────────

    /** Catches: any change of subject set, rounding, breakdown or range between the page and the tool. */
    public function testEveryScopeAndBreakdownEqualsTheWebReport(): void
    {
        $this->seed();
        foreach (['user', 'day', 'week', 'task', 'total'] as $group) {
            $this->assertSameNumbers($this->web(['granularity' => $group, 'scope' => 'all']), $this->call(['group_by' => $group, 'scope' => 'all']), "all/$group");
            $this->assertSameNumbers($this->web(['granularity' => $group, 'scope' => 'self']), $this->call(['group_by' => $group, 'scope' => 'self']), "self/$group");
            $humans = ['user_ids' => [$this->manager, $this->member]];
            $this->assertSameNumbers($this->web(['granularity' => $group] + $humans), $this->call(['group_by' => $group]), "humans/$group");
            $one = ['user_ids' => [$this->member]];
            $this->assertSameNumbers($this->web(['granularity' => $group] + $one), $this->call(['group_by' => $group] + $one), "user_ids/$group");
        }
    }

    /** Catches: defaulting to all, or to the caller. */
    public function testTheDefaultIsEveryHumanWithHoursGroupedByPerson(): void
    {
        $this->seed();
        $report = $this->call();

        $this->assertSame(['humans', 'user'], [$report['scope'], $report['group_by']]);
        $this->assertSame(11.58, $report['total_hours']);
        $this->assertSame([$this->member, $this->manager], array_column($report['people'], 'user_id'), 'most hours first');
        $this->assertSame([6.08, 5.5], array_column($report['people'], 'hours'));
        $this->assertSame(2, $report['people_count']);
        $this->assertSame(['people' => 1, 'hours' => 12.25], $report['agents_excluded']);
        $this->assertSame(['id' => $this->projectId, 'name' => 'Acme'], $report['project']);
        $this->assertSame(['2026-03-01', '2026-03-31', 'UTC', 'sunday'], [$report['start_date'], $report['end_date'], $report['timezone'], $report['week_starts']]);
    }

    /** Catches: leaving agents out of all, or refusing one that was named. */
    public function testAgentsAppearWhenAskedFor(): void
    {
        $this->seed();
        $humans = $this->call();
        $all = $this->call(['scope' => 'all']);

        $this->assertSame(round($humans['total_hours'] + $humans['agents_excluded']['hours'], 2), $all['total_hours']);
        $this->assertNull($all['agents_excluded'], 'nobody was left out');
        $named = $this->call(['user_ids' => [$this->agent]]);
        $this->assertSame(['selected', 12.25], [$named['scope'], $named['total_hours']]);
    }

    /** Catches: the empty selection falling back to the caller, whose hours would then pass as human hours. */
    public function testOnlyAgentHoursNeverBecomeTheCallersHumanHours(): void
    {
        $this->agentsTable([$this->agent => $this->manager]);
        $this->container['projectUserRoleModel']->changeUserRole($this->projectId, $this->agent, 'project-manager');
        $this->tracked($this->agent, 4.0, '2026-03-10 09:00');
        $this->manual($this->manager, 7.0, '');
        $this->signIn($this->agent);

        $report = $this->call();

        $this->assertSame([0.0, 0.0, 0.0], [$report['total_hours'], $report['tracked_hours'], $report['manual_hours']]);
        $this->assertSame([[], [], 0, null], [$report['people'], $report['rows'], $report['people_count'], $report['next_offset']]);
        $this->assertSame(['people' => 1, 'hours' => 4.0], $report['agents_excluded']);
        $this->assertSame(7.0, $report['undated']['hours'], 'undated time is still reported');
        $this->assertSame('Acme', $report['project']['name']);
    }

    public function testWithoutTheAgentsPluginEveryoneCountsAsHuman(): void
    {
        $this->tracked($this->agent, 4.0, '2026-03-10 09:00');
        $report = $this->call();
        $this->assertSame(4.0, $report['total_hours']);
        $this->assertSame(['people' => 0, 'hours' => 0.0], $report['agents_excluded']);
    }

    /** Catches: telling a caller that an id exists, and answering with the caller's hours instead. */
    public function testUnknownAndIdlePeopleAreBothSimplyAbsent(): void
    {
        $this->seed();
        $report = $this->call(['user_ids' => [$this->member, $this->stranger, 99999]]);
        $this->assertSame([$this->member], array_column($report['people'], 'user_id'));

        $none = $this->call(['user_ids' => [$this->stranger, 99999]]);
        $this->assertSame([0.0, [], []], [$none['total_hours'], $none['people'], $none['rows']]);
    }

    // ── Who may ask ──────────────────────────────────────────────────────────

    public function testAnAdministratorWhoIsAMemberMayReportOnEveryone(): void
    {
        $this->seed();
        $this->container['projectUserRoleModel']->addUser($this->projectId, 1, 'project-member');
        $this->signIn(1);
        $this->assertSame(11.58, $this->call()['total_hours']);
    }

    /** Catches: dropping the check, narrowing in silence, or refusing a person their own hours. */
    public function testMembersAndViewersMayOnlyReportOnThemselves(): void
    {
        $this->seed();
        foreach ([$this->member, $this->viewer] as $user) {
            $this->signIn($user);
            foreach ([[], ['scope' => 'humans'], ['scope' => 'all'], ['user_ids' => [$this->manager]], ['user_ids' => [$user, $this->manager]]] as $args) {
                $this->assertInvalid($args, 'Use scope=self');
            }
            $own = $this->call(['scope' => 'self']);
            $this->assertSame($user === $this->member ? 6.08 : 0.0, $own['total_hours']);
            $this->assertNull($own['agents_excluded']);
            $this->assertSame(0.0, $own['undated']['hours'], 'the manager\'s undated time stays private');
            $this->assertSame($own['total_hours'], $this->call(['user_ids' => [$user]])['total_hours']);
        }
    }

    /** Catches: using admin as a bypass, or trusting a project id. */
    public function testOutsidersClosedAndUnknownProjectsAreDenied(): void
    {
        $this->seed();
        $private = (int) $this->container['projectModel']->create(['name' => 'Private'], $this->stranger, true);
        foreach ([$this->stranger => $this->projectId, 1 => $private, $this->manager => $private] as $user => $project) {
            $this->signIn($user);
            foreach (['humans', 'self'] as $scope) {
                $this->assertDenied(['project_id' => $project, 'scope' => $scope]);
            }
        }
        $this->signIn($this->manager);
        $this->assertDenied(['project_id' => 99999]);
        $this->container['projectModel']->disable($this->projectId);
        $this->assertDenied(['scope' => 'self']);
    }

    public function testNobodySignedInIsDenied(): void
    {
        $_SESSION = [];
        $this->assertDenied(['scope' => 'self']);
    }

    /** Catches: a bad date telling an outsider that the project exists. */
    public function testProjectAccessIsCheckedBeforeTheDates(): void
    {
        $this->signIn($this->stranger);
        $this->assertDenied(['start_date' => 'nonsense']);
    }

    // ── Dates, bounds and arguments ──────────────────────────────────────────

    /** Catches: the web form's lenient fallback to this month, and its swap of a reversed range. */
    public function testARangeNobodyAskedForIsNeverReported(): void
    {
        foreach ([['2026-02-31', '2026-03-31'], ['2026-03-31', '2026-03-01'], ['', ''], ['', '2026-03-31'], ['tomorrow', '2026-03-31'], ['2026-3-1', '2026-03-31'], ['2026-03-01', '2026-03-31 12:00']] as [$start, $end]) {
            $this->assertInvalid(['start_date' => $start, 'end_date' => $end], 'YYYY-MM-DD');
        }
        $this->seed();
        $this->assertSame(3.75, $this->call(['start_date' => '2026-03-02', 'end_date' => '2026-03-02'])['total_hours']);
    }

    /** Catches: removing setCurrentTimezone(), which cuts the days in the application timezone. */
    public function testDaysAreCutInTheCallersTimezone(): void
    {
        $this->tracked($this->manager, 2.0, '2026-04-01 02:30');
        $this->assertSame(0.0, $this->call()['total_hours'], '1 April in UTC');

        $this->signIn($this->manager, 'America/New_York');
        date_default_timezone_set('UTC');
        $report = $this->call(['group_by' => 'day']);
        $this->assertSame(['America/New_York', 2.0, '2026-03-31'], [$report['timezone'], $report['total_hours'], $report['rows'][0]['key']]);
        $this->assertSameNumbers($this->web(['granularity' => 'day', 'scope' => 'all']), $report, 'New York');
    }

    /** Catches: totals summed from a page of rows, and a wrong or missing next_offset. */
    public function testRowsPageWhileTotalsStayWhole(): void
    {
        $this->container['db']->startTransaction();
        for ($i = 0; $i < 201; $i++) {
            $this->tracked($this->manager, 1.0, '2026-03-02 10:00');
        }
        $this->container['db']->closeTransaction();

        $default = $this->call(['group_by' => 'task']);
        $this->assertSame([50, 50, 201.0], [count($default['rows']), $default['next_offset'], $default['total_hours']]);
        $first = $this->call(['group_by' => 'task', 'limit' => 200]);
        $last = $this->call(['group_by' => 'task', 'limit' => 200, 'offset' => 200]);
        $this->assertSame([200, 200, 1, null], [count($first['rows']), $first['next_offset'], count($last['rows']), $last['next_offset']]);
        $this->assertSame(201.0, $last['total_hours']);
        $this->assertNotContains($last['rows'][0]['key'], array_column($first['rows'], 'key'));

        $person = $this->call()['rows'][0];
        $this->assertSame([201, 50], [$person['task_count'], count($person['task_ids'])]);
    }

    public function testBadArgumentsAreRefused(): void
    {
        $this->assertInvalid(['limit' => 0], 'limit');
        $this->assertInvalid(['limit' => 201], 'limit');
        $this->assertInvalid(['offset' => -1], 'offset');
        $this->assertInvalid(['scope' => 'team'], 'scope');
        $this->assertInvalid(['group_by' => 'month'], 'group_by');
        $this->assertInvalid(['user_ids' => []], 'user_ids');
        $this->assertInvalid(['user_ids' => ['1 OR 1']], 'user_ids');
        $this->assertInvalid(['user_ids' => range(1, 101)], 'user_ids');
        $this->assertInvalid(['user_ids' => [$this->manager], 'scope' => 'humans'], 'not both');
    }

    /** Catches: a row label that returns a whole oversized title. */
    public function testLongTitlesAreCut(): void
    {
        $taskId = $this->task($this->projectId, ['title' => str_repeat('é', 250)]);
        $this->tracked($this->manager, 1.0, '2026-03-02 10:00', $taskId);
        $this->assertSame(200, mb_strlen($this->call(['group_by' => 'task'])['rows'][0]['label']));
    }

    /** Catches: any write behind a tool that read-only tokens may call. */
    public function testNothingIsWritten(): void
    {
        $this->seed();
        $writes = fn (): int => (int) $this->container['db']->getConnection()->query('SELECT total_changes()')->fetchColumn();
        $before = $writes();
        $this->call();
        $this->call(['scope' => 'all', 'group_by' => 'week']);
        $this->call(['user_ids' => [$this->stranger]]);
        $this->assertSame($before, $writes());
    }
}
