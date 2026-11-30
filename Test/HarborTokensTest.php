<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\TimeReport\Plugin;
use Kanboard\ServiceProvider\ApiProvider;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

class HarborTokensTest extends Base
{
    private const REPORT_CSS = 'Assets/css/timereport.css';
    private const PROGRESS_CSS = 'Assets/css/progress.css';
    private const REPORT_JS = 'Assets/js/timereport.js';
    private const KIT_TOKENS = [
        'background', 'border', 'destructive', 'destructive-text', 'foreground', 'highlight', 'muted',
        'muted-foreground', 'primary', 'primary-foreground', 'ring', 'secondary', 'success', 'warning',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokensFile = PLUGINS_DIR . '/Harbor/Assets/css/tokens.css';
        if (is_readable($tokensFile)) {
            $tokens = $this->stripComments(file_get_contents($tokensFile));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~--' . $token . '\s*:~', $tokens);
            }
        }

        $kitTokens = implode('|', self::KIT_TOKENS);
        foreach ([self::PROGRESS_CSS, self::REPORT_CSS] as $file) {
            $css = $this->stripComments(file_get_contents(__DIR__ . '/../' . $file));
            $outsideKitFallbacks = preg_replace(
                '~var\(\s*--(?:' . $kitTokens . ')\s*,[^()]*(?:\([^()]*\)[^()]*)*\)~',
                'var()',
                $css
            );
            $this->assertDoesNotMatchRegularExpression(
                '~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i',
                $outsideKitFallbacks,
                $file
            );
            $this->assertDoesNotMatchRegularExpression('~var\(\s*--[\w-]+\s*(?:\)|,\s*\))~', $css, $file);
        }
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../Template'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $html = file_get_contents($file->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '~\sstyle\s*=(?!"--[\w-]+:\s*<\?=)~i',
                $html,
                $file->getPathname()
            );
        }
    }

    public static function assetRoutes(): array
    {
        return [
            'dashboard' => ['DashboardController', 'show', '', false],
            'another controller' => ['OtherController', 'index', 'TimeReport', false],
            'same controller name in another plugin' => ['TimeReportController', 'index', 'OtherPlugin', false],
            'report form' => ['TimeReportController', 'index', 'TimeReport', true],
            'report results' => ['TimeReportController', 'view', 'TimeReport', true],
            'generated report' => ['TimeReportController', 'generate', 'TimeReport', true],
        ];
    }

    /** @dataProvider assetRoutes */
    public function testAssetsLoadOnlyOnOwnRoutes(string $controller, string $action, string $plugin, bool $report): void
    {
        $this->route($controller, $action, $plugin);
        foreach (['css' => self::REPORT_CSS, 'js' => self::REPORT_JS] as $type => $path) {
            $html = $this->container['helper']->hook->asset($type, 'template:layout:' . $type);
            $asset = 'plugins/TimeReport/' . $path;
            if ($report) {
                $this->assertStringContainsString($asset, $html);
            } else {
                $this->assertStringNotContainsString($asset, $html);
            }
        }
    }

    public function testSitewideStylesheetIsIntentional(): void
    {
        $this->route('DashboardController', 'show', '');
        $this->assertStringContainsString(
            'plugins/TimeReport/' . self::PROGRESS_CSS,
            $this->container['helper']->hook->asset('css', 'template:layout:css'),
            'The layout top hook renders the XP level sitewide, and the board footer hook renders card meters'
        );
        $css = file_get_contents(__DIR__ . '/../' . self::PROGRESS_CSS);
        $this->assertLessThanOrEqual(2048, strlen($css));

        preg_match_all('~([^{}]+)\{~', $this->stripComments($css), $matches);
        foreach ($matches[1] as $group) {
            foreach (explode(',', $group) as $selector) {
                $selector = trim($selector);
                // The existing TaskProgressBar compatibility rules hide duplicate meters and style the sitewide notice.
                $this->assertMatchesRegularExpression(
                    '~\A(?:\.tr-(?:progress|track|level)[\w-]*(?:\s+\.tr-(?:progress|track|level)[\w-]*)*'
                    . '|\.container-task-progress-bar|\.tr-tpb-notice(?: \.btn| \.tr-inline-form)?)\z~',
                    $selector,
                    $selector
                );
            }
        }
    }

    private function route(string $controller, string $action, string $plugin): void
    {
        $this->container->register(new ApiProvider());
        (new Plugin($this->container))->initialize();
        unset($this->container['request']);
        $this->container['request'] = new Request(
            $this->container, ['REQUEST_METHOD' => 'GET'], compact('controller', 'action', 'plugin'), [], [], []
        );
        $this->container['router']->dispatch();
        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');
    }

    private function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
