<?php

namespace Kanboard\Plugin\TimeReport\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\TimeReport\Model\AiGate;
use Kanboard\Plugin\TimeReport\Model\AiSummaryRefused;
use Kanboard\Plugin\TimeReport\Model\AiSummaryCache;
use Kanboard\Plugin\TimeReport\Model\ManualTimeLog;
use Kanboard\Plugin\TimeReport\Model\TimeReportModel;

/**
 * TimeReportController — the report form + the three delivery surfaces.
 *
 * Every action operates on the current user's OWN data (userSession id; login
 * enforced by the router). Access to the chosen project is enforced by
 * TimeReportModel::assertProjectAccess() before any mining. The AI narrative is
 * gated by AiGate and ignored (never errored) when the gate is closed.
 */
class TimeReportController extends BaseController
{
    private const GRANULARITIES = ['day', 'week', 'task', 'total', 'user'];

    /** User metadata key: the breakdown last generated, reused by the one-click report. */
    private const GRANULARITY_KEY = 'timereport_granularity';

    /** @var array<int, array<int,string>> accessibleProjects() per user, for this request. */
    private array $projectsByUser = [];

    /** @var ?array requestValues() for this request. */
    private ?array $requestValues = null;

    /** The report form: project picker, range inputs, toggles. */
    public function index(): void
    {
        $userId = $this->userSession->getId();
        $projects = $this->accessibleProjects($userId);

        $values = [
            'start_date'  => date('Y-m-01'),
            'end_date'    => date('Y-m-d'),
            'granularity' => 'day',
        ];
        $selected = $this->prefillProjectId($this->request->getIntegerParam('project_id'), $projects);
        if ($selected > 0) {
            $values['project_id'] = $selected;
        }

        $this->response->html($this->helper->layout->app('TimeReport:report/form', [
            'title'             => t('Time Report'),
            'projects'          => $projects,
            'ai_enabled'        => $this->isAiEnabled(),
            'ai_options'        => $this->aiOptions('timereport.summary', $selected > 0 ? $selected : null),
            'values'            => $values,
            'can_report_others' => $this->canReportOnAnyProject($userId),
            'send_descriptions' => $this->timeReportModel->sendDescriptionsEnabled(),
        ]));
    }

    /**
     * Validate + access-guard + compute + render the report (and the Markdown payload).
     *
     * The forms POST here, and a POST redirects to the same report as a GET, so the
     * page has an address: it survives a refresh and can be bookmarked. The one
     * exception is a report-level AI summary, which costs money every time it runs —
     * that is rendered straight from the POST and is never reachable by a link.
     */
    public function generate(): void
    {
        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            $values = $this->requestValues();
            $this->rememberGranularity($this->userSession->getId(), (string) ($values['granularity'] ?? ''));

            if (empty($values['include_ai_summary']) || ! $this->isAiEnabled()) {
                $this->response->redirect($this->reportUrl($values));
                return;
            }
        }

        $this->renderReport($this->buildReportFromRequest());
    }

    /**
     * The submitted report parameters: the form body on POST, the query string on GET.
     *
     * Read once per request: core's Request::getValues() removes csrf_token as it
     * validates it, so a second call returns an empty array (project 0 → Forbidden).
     */
    protected function requestValues(): array
    {
        if ($this->requestValues === null) {
            if ($this->request->isPost()) {
                $this->requestValues = $this->request->getValues();
            } else {
                parse_str((string) $this->request->getQueryString(), $values);
                $this->requestValues = $values;
            }
        }

        return $this->requestValues;
    }

    /**
     * The GET address of the report $values describes. Carries only what selects the
     * report — never the CSRF token, and never the AI summary flag.
     */
    protected function reportUrl(array $values): string
    {
        [$start, $end] = $this->dateRange($values);

        $params = [
            'project_id'  => (int) ($values['project_id'] ?? 0),
            'start_date'  => $start,
            'end_date'    => $end,
            'granularity' => in_array($values['granularity'] ?? '', self::GRANULARITIES, true) ? $values['granularity'] : 'day',
        ];
        if (! empty($values['include_detail'])) {
            $params['include_detail'] = 1;
        }
        if (! empty($values['ai_profile']) && is_string($values['ai_profile'])) {
            $params['ai_profile'] = $values['ai_profile'];
        }

        [$userIds, $allUsers] = $this->subjectSelection($values);
        if ($allUsers) {
            $params['scope'] = 'all';
        } elseif ($userIds !== null) {
            $params['user_ids'] = $userIds;
        }

        // Appended by hand: with URL rewriting on, the URL helper keeps only the route
        // path and drops every other parameter.
        $base = $this->helper->url->to('TimeReportController', 'generate', ['plugin' => 'TimeReport']);

        return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($params);
    }

    /** Keep the breakdown the user just generated as their default for the one-click report. */
    protected function rememberGranularity(int $userId, string $granularity): void
    {
        if (in_array($granularity, self::GRANULARITIES, true)) {
            $this->userMetadataModel->save($userId, [self::GRANULARITY_KEY => $granularity]);
        }
    }

    /**
     * Render the report screen with the inline control bar's data (Option B).
     *
     * Carries the accessible projects, the AI picker options and permission flag so the
     * collapse-to-summary "Edit filters" panel can re-submit to generate() in place.
     */
    protected function renderReport(array $report): void
    {
        $userId = $this->userSession->getId();
        $this->response->html($this->helper->layout->app('TimeReport:report/show', [
            'title'             => t('Time Report'),
            'report'            => $report,
            'markdown'          => $this->helper->timeReport->toMarkdown($report),
            'ai_enabled'        => $this->isAiEnabled(),
            'projects'          => $this->accessibleProjects($userId),
            'ai_options'        => $this->aiOptions('timereport.summary', $this->routingProject((int) ($report['project_id'] ?? 0))),
            'can_report_others' => $this->canReportOnAnyProject($userId),
            'current_user_id'   => (int) $userId,
        ]));
    }

    /**
     * Accessible projects as id => name (by name), for the report form and the inline
     * control bar. One query, kept for the request: a page asks for it more than once.
     */
    protected function accessibleProjects(int $userId): array
    {
        if (! isset($this->projectsByUser[$userId])) {
            $projects = [];
            foreach ($this->projectModel->getAllByIds($this->projectPermissionModel->getActiveProjectIds($userId)) as $p) {
                $projects[(int) $p['id']] = $p['name'];
            }
            $this->projectsByUser[$userId] = $projects;
        }

        return $this->projectsByUser[$userId];
    }

    /** True when the user may report on others in at least one accessible project. */
    protected function canReportOnAnyProject(int $userId): bool
    {
        if ($this->userSession->isAdmin()) {
            return true;
        }
        foreach (array_keys($this->accessibleProjects($userId)) as $pid) {
            if ($this->timeReportModel->canReportOnOthers((int) $pid, $userId)) {
                return true;
            }
        }
        return false;
    }

    /** One-click report for a project: read-only GET, fixed quick defaults. No CSRF (no state change). */
    public function view(): void
    {
        $userId    = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');

        try {
            $report = $this->quickReport($projectId, $userId);
        } catch (AccessForbiddenException $e) {
            $this->response->redirect($this->helper->url->to('TimeReportController', 'index', ['plugin' => 'TimeReport']));
            return;
        }

        $this->renderReport($report);
    }

    /**
     * Quick defaults: this month to date, the breakdown the user last generated (per
     * task until they have), no detail, no AI. Access-guarded by the model.
     */
    protected function quickReport(int $projectId, int $userId): array
    {
        $granularity = (string) $this->userMetadataModel->get($userId, self::GRANULARITY_KEY, 'task');
        if (! in_array($granularity, self::GRANULARITIES, true)) {
            $granularity = 'task';
        }

        return $this->timeReportModel->report($projectId, date('Y-m-01'), date('Y-m-d'), $granularity, false, $userId);
    }

    /** The project id to pre-select in the form, or 0 when the requested id isn't in the user's accessible list. */
    protected function prefillProjectId(int $requested, array $projects): int
    {
        return ($requested > 0 && isset($projects[$requested])) ? $requested : 0;
    }

    /**
     * POST: give the ticked tasks' undated manual time an entry date, then return to
     * the report it was sent from.
     */
    public function dateUndated(): void
    {
        $this->checkCSRFForm();
        $values = $this->request->getValues();
        $hours  = $this->dateUndatedFromValues($values, $this->userSession->getId());

        if ($hours === null) {
            $this->flash->failure(t('Tick at least one task and choose a date.'));
        } elseif ($hours < 0.01) {
            $this->flash->failure(t('No undated time was found on the selected tasks.'));
        } else {
            $this->flash->success(t('%sh of undated time is now dated %s.', $this->helper->timeReport->formatHours($hours), $this->helper->timeReport->fieldDate($this->validDate((string) $values['entered_date'], ''))));
        }

        $this->response->redirect($this->reportUrl($values));
    }

    /**
     * Date the undated manual time of $values['task_ids'] on $values['entered_date'].
     * A member dates only the time they logged; whoever may report on others dates all.
     *
     * @return ?float hours dated, or null when no task or no valid date was given
     */
    protected function dateUndatedFromValues(array $values, int $userId): ?float
    {
        $projectId = (int) ($values['project_id'] ?? 0);
        $this->timeReportModel->assertProjectAccess($projectId, $userId);
        if (! $this->timeReportModel->canEditTime($projectId, $userId)) {
            throw new AccessForbiddenException(t('You are not allowed to change time in this project.'));
        }

        $date    = $this->validDate((string) ($values['entered_date'] ?? ''), '');
        $taskIds = is_array($values['task_ids'] ?? null) ? $values['task_ids'] : [];
        if ($date === '' || $taskIds === []) {
            return null;
        }

        $ownUserId = $this->timeReportModel->canReportOnOthers($projectId, $userId) ? null : $userId;

        // Noon: the entry stays on the chosen day whatever the timezone offset.
        return (new ManualTimeLog($this->container))->dateUndated($projectId, $taskIds, (int) strtotime($date . ' 12:00:00'), $ownUserId);
    }

    /** Same params, streamed as a CSV download. */
    public function exportCsv(): void
    {
        $this->checkCSRFForm();
        $report = $this->buildReportFromRequest();

        // A CSV carries no on-screen notice, so a silently narrowed export would look
        // like a valid team invoice covering people it does not contain. Refuse it.
        if (! empty($report['scope_denied'])) {
            $this->flash->failure(t('The CSV was not exported: you do not have permission to include other users in this project.'));
            $this->response->redirect($this->helper->url->to('TimeReportController', 'index', ['plugin' => 'TimeReport']));
            return;
        }

        // Attach cache-only per-row summaries (generates nothing); fresh rows fill the
        // Summary column, uncached/stale rows export blank.
        if ($this->isAiEnabled()) {
            $report['row_summaries'] = $this->cachedRowSummaries($report);
        }

        $helper = $this->helper->timeReport;
        $csv = $helper->toCsv($report);
        $filename = $helper->csvFilename($report['project_name'], $report['start_date'], $report['end_date']);

        // NOTE: adapted from the brief's send()-then-echo to withBody()-then-send()
        // — Response::send() only emits $this->httpBody (set via withBody()); a
        // bare echo() after send() would rely on output-buffering side effects
        // outside the Response class's own contract, which is fragile under test
        // and not guaranteed across SAPIs. withoutCache() matches core's own CSV
        // export behavior in Response::csv()/ExportController.
        $this->response->withoutCache();
        $this->response->withContentType('text/csv; charset=utf-8');
        $this->response->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $this->response->withBody($csv);
        $this->response->send();
    }

    /**
     * Per-row AI summary (POST, CSRF, JSON). Lazy, cache-backed, content-hashed.
     *
     * Rebuilds the report context (reusing report() — no new mining path), locates the
     * requested row, and runs the fresh/stale/missing/force state machine (§6.5).
     * Guarded by login (router), CSRF, the AI gate, and assertProjectAccess (inside
     * report()). Stale rows are served from cache WITHOUT spending — regeneration only
     * happens on an explicit force.
     */
    public function rowSummary(): void
    {
        $this->checkCSRFForm();

        if (! $this->isAiEnabled()) {
            throw new AccessForbiddenException(t('AI summaries are not available.'));
        }

        try {
            $this->response->json($this->computeRowSummary($this->request->getValues()));
        } catch (AiSummaryRefused $e) {
            $this->response->json(['error' => $e->getMessage()], 429);
        }
    }

    /**
     * Cache-only per-row summaries for the CSV export (rowKey => summary text).
     *
     * Reads the same cache the endpoint writes and returns ONLY fresh rows — a row whose
     * content hash no longer matches (stale) or that was never generated (missing) is
     * omitted, so its Summary cell exports blank. Generates nothing and never spends.
     *
     * @return array<string,string>
     */
    protected function cachedRowSummaries(array $report): array
    {
        $granularity = (string) ($report['granularity'] ?? '');
        if (! in_array($granularity, ['task', 'day', 'week'], true)) {
            return [];
        }

        $projectId           = (int) $report['project_id'];
        $includeDescriptions = $this->timeReportModel->sendDescriptionsEnabled();

        // Mine ONCE over the UNION of member task ids across every row — the report already
        // computed these rows, so a per-row buildTaskContentRows() would be an N+1 (2 DB
        // queries each) re-mining content we already have. One content-hash map serves all
        // rows below.
        $allTaskIds = [];
        foreach ($report['breakdown'] as $row) {
            foreach ($row['task_ids'] ?? [] as $tid) {
                $allTaskIds[(int) $tid] = true;
            }
        }
        $content    = $this->timeReportModel->buildTaskContentRows($projectId, array_keys($allTaskIds), $includeDescriptions);
        $hashByTask = [];
        foreach ($content as $tid => $contentRow) {
            $hashByTask[(int) $tid] = TimeReportModel::taskContentHash($contentRow, $includeDescriptions);
        }

        $out = [];
        foreach ($report['breakdown'] as $row) {
            $rowKey       = (string) $row['key'];
            $memberHashes = [];
            foreach ($row['task_ids'] ?? [] as $tid) {
                $tid = (int) $tid;
                if (isset($hashByTask[$tid])) {
                    $memberHashes[$tid] = $hashByTask[$tid];
                }
            }

            [$hash, $cached] = $this->rowHashAndCache($projectId, $granularity, $rowKey, $memberHashes);

            if (AiSummaryCache::classify($cached, $hash) === 'fresh') {
                $out[$rowKey] = (string) $cached['summary'];
            }
        }

        return $out;
    }

    /** The rowSummary state machine, isolated from the HTTP shell for testing. */
    protected function computeRowSummary(array $values): array
    {
        $userId      = $this->userSession->getId();
        $projectId   = (int) ($values['project_id'] ?? 0);
        $granularity = in_array($values['granularity'] ?? '', ['task', 'day', 'week'], true) ? $values['granularity'] : '';
        $rowKey      = (string) ($values['row_key'] ?? '');
        $force       = ! empty($values['force']);

        if ($granularity === '' || $rowKey === '') {
            return ['error' => t('Invalid summary request.')];
        }

        [$startDate, $endDate] = $this->dateRange($values);
        [$subjectUserIds, $allUsers] = $this->subjectSelection($values);

        // Access is enforced inside report(); detail on so subtasks/descriptions are present.
        $report = $this->timeReportModel->report($projectId, $startDate, $endDate, $granularity, true, $userId, $subjectUserIds, $allUsers);

        $row = null;
        foreach ($report['breakdown'] as $b) {
            if ((string) $b['key'] === $rowKey) {
                $row = $b;
                break;
            }
        }
        if ($row === null) {
            return ['error' => t('This row is not part of the current report.')];
        }

        $profileId = $this->resolveProfile('timereport.row_summary', $projectId, $values['ai_profile'] ?? null);
        if ($profileId === '') {
            return ['error' => t('AI summaries are not available.')];
        }
        $includeDescriptions = $this->timeReportModel->sendDescriptionsEnabled();
        $memberTaskIds       = array_map('intval', $row['task_ids'] ?? []);
        $contentRows         = $this->timeReportModel->buildTaskContentRows($projectId, $memberTaskIds, $includeDescriptions);

        // Resolve every member task's summary (cache-first), collecting current hashes.
        $memberSummaries = [];
        $memberHashes    = [];
        $anyStale        = false;
        foreach ($memberTaskIds as $taskId) {
            $contentRow = $contentRows[$taskId] ?? null;
            if ($contentRow === null) {
                continue;
            }
            [$summary, $hash, $stale] = $this->resolveTaskSummary($contentRow, $includeDescriptions, $force, $profileId, $this->routingProject($projectId));
            $memberHashes[$taskId]    = $hash;
            $memberSummaries[]        = ['title' => $contentRow['title'], 'summary' => $summary['summary'], 'highlights' => $summary['highlights']];
            $anyStale = $anyStale || $stale;
        }

        if ($granularity === 'task') {
            $only = $memberSummaries[0] ?? ['summary' => '', 'highlights' => []];
            return [
                'summary'    => $only['summary'],
                'highlights' => $only['highlights'],
                'stale'      => $anyStale && ! $force,
            ];
        }

        return $this->resolveAggregateSummary(
            $projectId,
            $granularity,
            $rowKey,
            (string) $row['label'],
            $memberSummaries,
            $memberHashes,
            $anyStale,
            $force,
            $profileId
        );
    }

    /**
     * The row's current content hash and cached entry, selected by granularity from a map
     * of its members' content hashes. The single home of the task-vs-aggregate selection,
     * shared by the CSV export (cachedRowSummaries) and the endpoint's aggregate path so
     * both classify a row identically. task → the member task's own hash + task cache;
     * day/week → the aggregate-of-members hash + aggregate cache.
     *
     * @param  array<int,string> $memberHashes taskId => taskContentHash
     * @return array{0:string,1:?array} [currentHash, cachedEntry]
     */
    private function rowHashAndCache(int $projectId, string $granularity, string $rowKey, array $memberHashes): array
    {
        if ($granularity === 'task') {
            $taskId = (int) $rowKey;
            return [$memberHashes[$taskId] ?? '', $this->aiSummaryCache->getTask($taskId)];
        }

        return [
            TimeReportModel::aggregateContentHash($memberHashes),
            $this->aiSummaryCache->getAggregate($projectId, $granularity, $rowKey),
        ];
    }

    /**
     * One member task's summary via the cache state machine.
     *
     * @return array{0: array{summary:string,highlights:array}, 1: string, 2: bool} [summary, currentHash, stale]
     */
    protected function resolveTaskSummary(array $contentRow, bool $includeDescriptions, bool $force, ?string $profileId, ?int $routingProject = null): array
    {
        $hash   = TimeReportModel::taskContentHash($contentRow, $includeDescriptions);
        $cache  = $this->aiSummaryCache;
        $cached = $cache->getTask((int) $contentRow['task_id']);
        $state  = AiSummaryCache::classify($cached, $hash);

        if ($force || $state === 'missing') {
            $generated = $this->aiSummaryModel->summarizeTask($contentRow, $profileId, $routingProject);
            $cache->saveTask((int) $contentRow['task_id'], $hash, $generated['summary'], $generated['highlights']);
            return [$generated, $hash, false];
        }

        // fresh or stale: serve cache with no spend; stale is flagged, not regenerated.
        return [
            ['summary' => (string) $cached['summary'], 'highlights' => $cached['highlights']],
            $hash,
            $state === 'stale',
        ];
    }

    /**
     * The aggregate (day/week) row via its own cache state machine, composed from the
     * already-resolved member summaries. Any member staleness ⇒ aggregate hash mismatch.
     */
    protected function resolveAggregateSummary(int $projectId, string $granularity, string $rowKey, string $rowLabel, array $memberSummaries, array $memberHashes, bool $anyStale, bool $force, ?string $profileId): array
    {
        [$aggHash, $cached] = $this->rowHashAndCache($projectId, $granularity, $rowKey, $memberHashes);
        $cache = $this->aiSummaryCache;
        $state = AiSummaryCache::classify($cached, $aggHash);

        // A member served stale from cache (no regeneration) would compose an outdated
        // narrative. Per D7 we neither spend to fix it nor persist it as fresh: even a
        // MISSING aggregate is left uncomposed and flagged stale so the UI badges it,
        // and it re-composes cleanly once the members are regenerated (force below,
        // which regenerates the members first so $anyStale is false).
        if ($force || ($state === 'missing' && ! $anyStale)) {
            $generated = $this->aiSummaryModel->summarizeAggregate($granularity, $rowLabel, $memberSummaries, $profileId, $this->routingProject($projectId));
            $cache->saveAggregate($projectId, $granularity, $rowKey, $aggHash, $generated['summary'], $generated['highlights']);
            return ['summary' => $generated['summary'], 'highlights' => $generated['highlights'], 'stale' => false];
        }

        // fresh or stale (or missing-over-a-stale-member): serve whatever is cached
        // without spending, flagged stale when the entry mismatches OR any member was stale.
        return [
            'summary'    => (string) ($cached['summary'] ?? ''),
            'highlights' => $cached['highlights'] ?? [],
            'stale'      => $state === 'stale' || $anyStale,
        ];
    }

    /** Shared: read/validate params, compute the report, attach AI only when the gate is open. */
    protected function buildReportFromRequest(): array
    {
        $userId      = $this->userSession->getId();
        $values      = $this->requestValues();
        $projectId   = (int) ($values['project_id'] ?? 0);
        [$startDate, $endDate] = $this->dateRange($values);
        $granularity = in_array($values['granularity'] ?? '', self::GRANULARITIES, true) ? $values['granularity'] : 'day';
        $includeDetail = ! empty($values['include_detail']);
        $wantsAi       = $this->request->isPost() && ! empty($values['include_ai_summary']) && $this->isAiEnabled();

        [$subjectUserIds, $allUsers] = $this->subjectSelection($values);

        // Mine ONCE. Compute the detail set when the user asked to display it OR the AI
        // summary needs it, so the AI branch never re-runs report() a second time.
        // Model access-guards the project (assertProjectAccess) before any mining.
        $needDetail = $includeDetail || $wantsAi;
        $report = $this->timeReportModel->report($projectId, $startDate, $endDate, $granularity, $needDetail, $userId, $subjectUserIds, $allUsers);

        // The selected profile is validated once and carried on the report so the per-row
        // summary context (_breakdown.php) forwards it, honoring the chosen profile on a
        // miss/force. The per-row CACHE stays profile-independent (D6): last generation wins.
        $pick = isset($values['ai_profile']) && is_string($values['ai_profile']) && $values['ai_profile'] !== '' ? $values['ai_profile'] : null;
        $report['ai_profile'] = (string) $pick;

        if ($wantsAi) {
            try {
                $profileId = $this->resolveProfile('timereport.summary', $projectId, $pick);
                if ($profileId === '') {
                    throw new AiSummaryRefused(t('AI summaries are not available.'));
                }
                $report['ai'] = $this->aiSummaryModel->summarize($report['detail'], $profileId, $this->routingProject($projectId));
            } catch (AiSummaryRefused $e) {
                $report['ai'] = ['summary' => '', 'highlights' => [], 'error' => $e->getMessage()];
            } catch (\Throwable $e) {
                $report['ai'] = ['summary' => '', 'highlights' => [], 'error' => t('The AI summary could not be generated.')];
            }
        }

        // Detail is displayed/exported only per the user's explicit choice, even when it
        // was computed solely to feed the AI summary above.
        $report['include_detail'] = $includeDetail;

        return $report;
    }

    /**
     * What the request asked for: an explicit set, or the "all users" intent.
     *
     * scope=all is deliberately NOT resolved into ids here. The model needs the intact
     * intent to tell "asked for the team and may not have it" (which must warn) apart
     * from "asked only for myself" (which must not). Resolving it here would collapse
     * the two for any user without permission on the chosen project.
     *
     * @return array{0: ?array, 1: bool} [explicit ids or null, all-users intent]
     */
    protected function subjectSelection(array $values): array
    {
        $scope = (string) ($values['scope'] ?? '');

        // An explicit "Just me" / "All users" choice wins over a user selection the same
        // form is still carrying, or the filters could never leave a hand-picked subset.
        if ($scope === 'all' || $scope === 'self') {
            return [null, $scope === 'all'];
        }

        if (! empty($values['user_ids']) && is_array($values['user_ids'])) {
            return [array_map('intval', $values['user_ids']), false];
        }

        return [null, false];
    }

    /**
     * The submitted range as [start, end] ISO dates. A reversed range is swapped: read
     * literally it matches nothing, which looks like "no hours" rather than a typo.
     *
     * @return array{0:string,1:string}
     */
    protected function dateRange(array $values): array
    {
        $start = $this->validDate((string) ($values['start_date'] ?? ''), date('Y-m-01'));
        $end   = $this->validDate((string) ($values['end_date'] ?? ''), date('Y-m-d'));

        return $start <= $end ? [$start, $end] : [$end, $start];
    }

    /** AiGate delegate — overridable in tests. */
    protected function isAiEnabled(): bool
    {
        return AiGate::isReady($this->container);
    }

    /** The AiConnector registry — overridable in tests. */
    protected function registry(): \Kanboard\Plugin\AiConnector\Model\ProviderRegistry
    {
        return new \Kanboard\Plugin\AiConnector\Model\ProviderRegistry($this->container);
    }

    /** The project a report covers: its id when it covers exactly one, else null. */
    private function routingProject(int $projectId): ?int
    {
        return $projectId > 0 ? $projectId : null;
    }

    /** Picker data for the shared AiConnector select; hidden when the gate is closed. */
    private function aiOptions(string $feature, ?int $projectId): array
    {
        if (! $this->isAiEnabled()) {
            return ['show' => false, 'profiles' => [], 'selected' => ''];
        }
        return $this->registry()->pickerOptions($feature, $projectId);
    }

    /** The profile id to generate with ('' when nothing is ready); the posted pick is only a request. */
    private function resolveProfile(string $feature, int $projectId, mixed $pick): string
    {
        $pick = is_string($pick) && $pick !== '' ? $pick : null;
        return $this->registry()->resolve($feature, $this->routingProject($projectId), $pick);
    }

    /**
     * Normalize a submitted date to ISO YYYY-MM-DD, or fall back.
     *
     * Accepts an ISO date directly and, so the native datepicker (form->date, which
     * posts in the user's configured date format) round-trips correctly, parses any
     * user-format date via the DateParser. Unparseable input falls back.
     */
    private function validDate(string $value, string $fallback): string
    {
        $value = trim($value);
        if ($value === '') {
            return $fallback;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }
        $ts = (int) $this->dateParser->getTimestamp($value);
        return $ts > 0 ? date('Y-m-d', $ts) : $fallback;
    }

    /** POST: hide the TaskProgressBar notice for the current admin (spec Kanboard #5382). */
    public function dismissTpbNotice(): void
    {
        $this->checkCSRFForm();
        $this->userMetadataModel->save($this->userSession->getId(), [\Kanboard\Plugin\TimeReport\Helper\ProgressHelper::TPB_DISMISS_KEY => '1']);
        $this->response->redirect($this->helper->url->to('DashboardController', 'show'));
    }
}
