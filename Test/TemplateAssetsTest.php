<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\TimeReport\Model\TimeReportModel;
use Kanboard\Plugin\TimeReport\Plugin;
use Kanboard\ServiceProvider\ApiProvider;

class TemplateAssetsTest extends Base
{
    public function testIntegrationRowsFollowTheSettingContract(): void
    {
        $this->container->register(new ApiProvider());
        (new Plugin($this->container))->initialize();
        $user = $this->container['userModel']->getById(1);
        $this->container['userSession']->initialize($user);

        $adminKey = 'timereport_send_descriptions';
        $profileKey = TimeReportModel::WEEK_START_KEY;
        $pages = [
            ['config/integrations', $adminKey, 'input[@type="checkbox"][@data-slot="switch"][@role="switch"]', '@data-kind="toggle" and @data-width="xs"', 'Off by default.'],
            ['user_view/integrations', $profileKey, 'select', '@data-width="sm"', 'This week'],
        ];
        foreach ($pages as [$template, $key, $input, $rowAttribute, $help]) {
            $html = $this->container['template']->render($template, ['user' => $user, 'values' => [$key => '1']]);
            $document = new DOMDocument();
            $document->loadHTML($html);
            $xpath = new DOMXPath($document);
            $row = '//form//*[@data-slot="setting"][' . $rowAttribute . ']';
            $this->assertSame(1, $xpath->query('//form')->length, $template);
            $this->assertSame(1, $xpath->query($row)->length, $template);
            $this->assertSame(0, $xpath->query('//*[@data-slot="settings-page" or @data-slot="save-bar" or @data-settings-form]')->length);

            $control = $xpath->query($row . '//*[@data-part="control"]/' . $input . '[@name="' . $key . '"]')->item(0);
            $this->assertInstanceOf(DOMElement::class, $control, $template);
            $id = $control->getAttribute('id');
            $this->assertNotSame('', $id, $template);
            $this->assertNotSame('', trim($xpath->evaluate('string(' . $row . '//label[@for="' . $id . '"])')), $template);
            $description = $row . '//*[@data-part="desc"][contains(concat(" ", normalize-space(@class), " "), " form-help ")]';
            $this->assertStringContainsString($help, $xpath->evaluate('normalize-space(' . $description . ')'), $template);
            $this->assertNotSame('', $control->getAttribute('aria-describedby'), $template);
            $this->assertSame($xpath->evaluate('string(' . $description . '/@id)'), $control->getAttribute('aria-describedby'), $template);

            if ($key === $adminKey) {
                $inputs = $xpath->query('//form//input[@name="' . $key . '"]');
                $this->assertSame(2, $inputs->length);
                $this->assertSame('hidden', $inputs->item(0)->getAttribute('type'));
                $this->assertSame('0', $inputs->item(0)->getAttribute('value'));
                $this->assertSame('checkbox', $inputs->item(1)->getAttribute('type'));
                $this->assertTrue($control->hasAttribute('checked'));
            }
        }
    }

    private function tpl(string $rel): string
    {
        return file_get_contents(dirname(__DIR__) . '/Template/report/' . $rel);
    }

    public function testNoInlineScriptOrHandlersInTemplates(): void
    {
        $templates = [
            'report/form.php', 'report/show.php', 'report/_breakdown.php', 'report/_detail.php',
            'report/header_dropdown.php', 'report/_untracked.php', 'report/_users.php',
            'config/integrations.php', 'board/progress.php', 'project/track.php', 'layout/level.php', 'config/tpb_notice.php',
        ];
        foreach ($templates as $f) {
            $src = file_get_contents(dirname(__DIR__) . '/Template/' . $f);
            $this->assertStringNotContainsString('<script', $src, "$f must not contain inline <script> (CSP)");
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=\s*["\']/i', $src, "$f must not contain inline on* handlers (CSP)");
        }
    }

    public function testHoursCellsAreClickToCopy(): void
    {
        foreach (['_breakdown.php', '_detail.php', 'show.php'] as $f) {
            $src = $this->tpl($f);
            $this->assertStringContainsString('data-tr-copyval', $src, "$f hours value must be click-to-copy");
            $this->assertStringContainsString('tr-copy-num', $src, "$f must mark the copyable cell");
        }
    }

    public function testBreakdownAndDetailDecorateDatesWithWeekday(): void
    {
        $this->assertStringContainsString('withWeekday', $this->tpl('_breakdown.php'));
        $this->assertStringContainsString('withWeekday', $this->tpl('_detail.php'));
    }

    public function testShowEmitsMarkdownPayloadAndCopyButton(): void
    {
        $src = $this->tpl('show.php');
        $this->assertStringContainsString('tr-markdown', $src, 'show must emit the Markdown payload container');
        $this->assertStringContainsString('data-tr-copy', $src, 'show must have the delegated copy button');
    }

    public function testJsUsesClipboardAndDelegation(): void
    {
        $js = file_get_contents(dirname(__DIR__) . '/Assets/js/timereport.js');
        $this->assertStringContainsString('navigator.clipboard', $js);
        $this->assertStringContainsString('data-tr-copy', $js);
    }

    public function testJsHandlesSingleValueCopyAndKeyboard(): void
    {
        $js = file_get_contents(dirname(__DIR__) . '/Assets/js/timereport.js');
        $this->assertStringContainsString('data-tr-copyval', $js, 'JS must copy single values');
        $this->assertStringContainsString('keydown', $js, 'JS must support Enter/Space copy');
        $this->assertStringContainsString('tr-copy-badge', $js, 'JS must show the Copied badge');
    }

    public function testCopyLabelIsLocalizableAndBadgeDedupes(): void
    {
        foreach (['_breakdown.php', '_detail.php', 'show.php'] as $f) {
            $this->assertStringContainsString('data-tr-copied', $this->tpl($f), "$f copy target must carry a localizable copied label");
        }
        $js = file_get_contents(dirname(__DIR__) . '/Assets/js/timereport.js');
        $this->assertStringContainsString('data-tr-copied', $js);
        $this->assertStringContainsString('querySelector(".tr-copy-badge")', $js, 'badge must be deduped before append');
    }

    public function testProjectMenuHasOneClearEntry(): void
    {
        $src = file_get_contents(dirname(__DIR__) . '/Template/project/menu.php');
        $this->assertStringNotContainsString('<script', $src, 'menu partial must not contain inline <script> (CSP)');
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=\s*["\']/i', $src, 'menu partial must not contain inline on* handlers (CSP)');
        $this->assertSame(1, substr_count($src, '<li'), 'one entry: two near-identical links confused users');
        $this->assertStringContainsString("'view'", $src, 'the entry opens this project\'s report');
        $this->assertStringContainsString("t('Time Report')", $src, 'same name as the header entry');
        $this->assertStringNotContainsString('Generate report', $src);
        $this->assertStringContainsString("project['id']", $src, 'menu link must carry the project id');
    }

    public function testMenuEntriesRenderWorkingLinks(): void
    {
        $tpl = $this->container['template'];
        $project = $tpl->render('TimeReport:project/menu', ['project' => ['id' => 7]]);
        $header  = $tpl->render('TimeReport:report/header_dropdown', []);

        preg_match_all('/href="([^"]+)"/', $project . $header, $m);
        $this->assertCount(2, $m[1]);
        $this->assertMatchesRegularExpression('/(action=view.*project_id=7|timereport\/view.*project_id=7)/', html_entity_decode($m[1][0]));
        $this->assertMatchesRegularExpression('/(action=index|\/timereport)/', html_entity_decode($m[1][1]));
        $this->assertStringContainsString('Time Report', strip_tags($project));
        $this->assertStringContainsString('Time Report', strip_tags($header));
    }

    public function testPluginWiresProjectMenuAndViewRoute(): void
    {
        $plugin = file_get_contents(dirname(__DIR__) . '/Plugin.php');
        $this->assertStringContainsString("addRoute('timereport/view'", $plugin, 'view route must be registered');
        $this->assertStringContainsString('template:project:dropdown', $plugin, 'project ≡ menu hook must be attached');
        $this->assertStringContainsString('TimeReport:project/menu', $plugin, 'the menu partial must be attached to the hook');
    }

    public function testUntrackedPartialIsGatedAndWired(): void
    {
        $partial = $this->tpl('_untracked.php');
        $this->assertStringContainsString('tr-untracked', $partial, 'partial must carry its container class');
        $this->assertStringContainsString("untracked", $partial);
        $this->assertStringContainsString("task_count", $partial, 'banner block must be gated on untracked.task_count');

        $show = $this->tpl('show.php');
        $this->assertStringContainsString('TimeReport:report/_untracked', $show, 'show must render the untracked partial');
        $this->assertStringContainsString("task_count", $show, 'show must gate the partial on untracked.task_count');
    }

    public function testUsersPanelExistsAndPostsUserIds(): void
    {
        $src = $this->tpl('_users.php');
        $this->assertStringContainsString('user_ids[]', $src);
        $this->assertStringContainsString('csrf', $src, 'the refine panel is a POST and must carry CSRF');
        $this->assertStringContainsString("'generate'", $src);
    }

    public function testCsvExportCarriesTheSubjectSet(): void
    {
        $src = $this->tpl('show.php');
        $this->assertStringContainsString('subject_user_ids', $src, 'CSV must export the same people shown on screen');
        $this->assertStringContainsString('scope_denied', $src, 'the denial notice must be rendered');
    }

    /**
     * A denied result posts back [self], which would look like an ordinary self-only
     * request and slip past exportCsv()'s guard. The export action must not be
     * rendered at all in that state.
     */
    public function testDeniedResultRendersNoCsvExportAction(): void
    {
        $src = $this->tpl('show.php');
        $this->assertMatchesRegularExpression(
            '/empty\(\$report\[.scope_denied.\]\).*?exportCsv/s',
            $src,
            'the CSV export form must be suppressed when the scope was denied'
        );
    }

    public function testFormHasScopeToggleAndUserGranularity(): void
    {
        $src = $this->tpl('form.php');
        $this->assertStringContainsString("'scope'", $src);
        $this->assertStringContainsString('can_report_others', $src, 'the toggle is gated on permission');
        $this->assertStringContainsString("'user' => t('By user')", $src);
    }

    public function testDetailAssigneeColumnIsConditional(): void
    {
        $src = $this->tpl('_detail.php');
        $this->assertStringContainsString('multi_user', $src);
        $this->assertStringContainsString('Assignee', $src);
    }

    // ── Task 8: expandable per-row summaries ───────────────────────────────────

    public function testBreakdownRendersExpanderAndSummaryContextWhenAiEnabled(): void
    {
        $src = $this->tpl('_breakdown.php');
        // Gated on ai_enabled + the task/day/week granularities only.
        $this->assertStringContainsString('ai_enabled', $src);
        $this->assertMatchesRegularExpression("/'task',\s*'day',\s*'week'/", $src, 'per-row summaries limited to task/day/week');
        $this->assertStringContainsString('data-tr-row-toggle', $src, 'each summarizable row has an expander');
        $this->assertStringContainsString('data-row-key', $src);
        $this->assertStringContainsString('tr-summary-row', $src, 'a lazily-populated detail row follows each row');
        $this->assertStringContainsString('id="tr-summary-context"', $src, 'the AJAX context form must exist');
        $this->assertStringContainsString('rowSummary', $src, 'context must point at the row-summary endpoint');
        $this->assertStringContainsString('csrf', $src, 'the POST context must carry CSRF');
    }

    public function testSummaryContextForwardsSelectedProfile(): void
    {
        $src = $this->tpl('_breakdown.php');
        // The per-row AJAX context must carry the selected AI profile so generation on a
        // miss/force honors it (the cache stays profile-independent per D6).
        $this->assertStringContainsString("name=\"ai_profile\"", $src, 'the per-row context must forward the selected AI profile');
        $this->assertStringContainsString("ai_profile", $src);
    }

    public function testShowPassesAiEnabledToBreakdown(): void
    {
        $src = $this->tpl('show.php');
        $this->assertMatchesRegularExpression("/_breakdown.*ai_enabled/s", $src);
    }

    // ── Task 9: inline control bar (Option B) + datepicker ─────────────────────

    public function testFormUsesNativeDatepickerForDates(): void
    {
        $src = $this->tpl('form.php');
        $this->assertStringContainsString("form->date(t('Start date'), 'start_date'", $src, 'start date must use the datepicker helper');
        $this->assertStringContainsString("form->date(t('End date'), 'end_date'", $src, 'end date must use the datepicker helper');
        $this->assertStringNotContainsString("form->text('start_date'", $src, 'plain text date input must be gone');
    }

    public function testFormPrivacyNoteReflectsOptInState(): void
    {
        $src = $this->tpl('form.php');
        $this->assertStringContainsString('send_descriptions', $src, 'the privacy note must branch on the opt-in state');
        $this->assertStringContainsString('subtasks', $src, 'the note must mention completed subtasks are sent');
    }

    public function testShowHasInlineControlBar(): void
    {
        $src = $this->tpl('show.php');
        $this->assertStringContainsString('tr-controlbar', $src, 'Option B control bar container');
        $this->assertStringContainsString('data-tr-edit-filters', $src, 'collapse-to-summary edit toggle');
        $this->assertStringContainsString('id="tr-filters"', $src, 'the inline filter form');
        $this->assertMatchesRegularExpression("/id=\"tr-filters\".*?'generate'/s", $src, 'the filter form re-submits to generate');
        $this->assertStringContainsString("form->date(t('Start date'), 'start_date'", $src, 'control bar dates use the datepicker');
        $this->assertStringContainsString('form="tr-filters"', $src, 'the Update button submits the filter form');
        $this->assertStringContainsString('data-tr-generate-all', $src, 'Generate all summaries action');
    }

    public function testEditFiltersToggleInJs(): void
    {
        $js = file_get_contents(dirname(__DIR__) . '/Assets/js/timereport.js');
        $this->assertStringContainsString('data-tr-edit-filters', $js, 'JS must toggle the filter panel');
    }

    public function testSummaryJsIsDelegatedAndFetchesEndpoint(): void
    {
        $js = file_get_contents(dirname(__DIR__) . '/Assets/js/timereport.js');
        $this->assertStringContainsString('data-tr-row-toggle', $js, 'JS must delegate the expander toggle');
        $this->assertStringContainsString('data-tr-regenerate', $js, 'JS must handle regenerate');
        $this->assertStringContainsString('fetch(', $js, 'JS must POST to the endpoint');
        $this->assertStringContainsString('tr-stale-badge', $js, 'JS must render the may-be-outdated badge when stale');
        $this->assertStringContainsString('TimeReportSummaries', $js, 'bulk fill hook must be exposed');
        // XSS-safety: model text set via textContent, never innerHTML of untrusted data.
        $this->assertStringContainsString('textContent', $js);
    }

    // ── Task 10: Generate all + client-side Markdown ───────────────────────────

    public function testGenerateAllAndMarkdownAssemblerInJs(): void
    {
        $js = file_get_contents(dirname(__DIR__) . '/Assets/js/timereport.js');
        $this->assertStringContainsString('data-tr-generate-all', $js, 'JS must handle the bulk Generate all action');
        $this->assertStringContainsString('data-progress', $js, 'bulk fill must show progress');
        $this->assertStringContainsString('assembleMarkdown', $js, 'copy must assemble Markdown client-side');
        $this->assertStringContainsString('Row summaries', $js, 'assembler must append loaded per-row summaries');
        // Cache-respecting: an already-loaded row is skipped during bulk fill.
        $this->assertStringContainsString('data-loaded', $js);
    }

    public function testCopyMarkdownUsesAssembler(): void
    {
        $js = file_get_contents(dirname(__DIR__) . '/Assets/js/timereport.js');
        $this->assertMatchesRegularExpression(
            '/copyMarkdown[\s\S]*?TimeReportSummaries\.assembleMarkdown/',
            $js,
            'copyMarkdown must prefer the client-side assembler'
        );
    }
}
