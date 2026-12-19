<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\TimeReport\Plugin;

/** The suite's MCP description rules, checked against this plugin's own manifest. */
class McpManifestTest extends Base
{
    private function manifest(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__) . '/mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Catches: a release that bumps one version and forgets another. */
    public function testPluginAndVersionMatch(): void
    {
        $plugin = new Plugin($this->container);
        $manifest = $this->manifest();
        $meta = json_decode(file_get_contents(dirname(__DIR__) . '/plugin.json'), true);

        $this->assertSame([$meta['name'], $meta['version']], [$manifest['plugin'], $manifest['version']]);
        $this->assertSame($manifest['version'], $plugin->getPluginVersion());
    }

    /** Catches: a renamed, missing or left-over handler. McpServer drops the whole manifest for a missing one. */
    public function testEveryHandlerExistsAndIsUsed(): void
    {
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $declared = [];
        foreach ($this->manifest()['tools'] as $tool) {
            $declared = [...$declared, ...array_column($tool['actions'], 'handler')];
        }
        $this->assertEqualsCanonicalizing($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(Closure::class, $handlers);
    }

    public function testToolsFollowTheNamingAndDescriptionRules(): void
    {
        $manifest = $this->manifest();
        $this->assertLessThanOrEqual(3, count($manifest['tools']));
        foreach ($manifest['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/^' . strtolower($manifest['plugin']) . '_[a-z]+$/', $name);
            $this->assertLessThanOrEqual(32, strlen($name));
            $this->assertMatchesRegularExpression('/^[A-Z][a-z]+( [a-z]+)+$/', $tool['title'], "$name title");
            $this->assertLessThanOrEqual(64, strlen($tool['title']));

            $text = $tool['description'];
            $sentences = preg_split('/(?<=\.)\s+/', $text);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, mb_strlen($sentences[0]), "$name first sentence");
            $this->assertGreaterThanOrEqual(200, mb_strlen($text), $name);
            $this->assertLessThanOrEqual(600, mb_strlen($text), $name);
            $this->assertStringContainsString($manifest['plugin'], $text, $name);
            $this->assertStringNotContainsString('—', json_encode($tool, JSON_UNESCAPED_UNICODE));

            $this->assertLessThanOrEqual(8, count($tool['actions']));
            foreach ($tool['actions'] as $action) {
                $this->assertMatchesRegularExpression('/\b' . $action['name'] . '\b/i', $text, "$name must name {$action['name']}");
            }
        }
    }

    public function testArgumentsAreDeclaredFlatAndWithinTheSchemaBudget(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $usage = [];
            foreach ($tool['actions'] as $action) {
                foreach (['required', 'optional'] as $kind) {
                    foreach ($action['params'][$kind] as $argument) {
                        $usage[$argument][] = "{$action['name']} ($kind)";
                    }
                }
            }
            $this->assertEqualsCanonicalizing(array_keys($usage), array_keys($tool['argumentSchemas']), $tool['name']);

            // As McpServer publishes it: with the action argument and its "Used by" text.
            $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertContains($schema['type'], ['string', 'integer', 'number', 'boolean', 'array'], $argument);
                $this->assertLessThanOrEqual(160, mb_strlen($schema['description'] ?? ''), $argument);
                $schema['description'] = trim(($schema['description'] ?? '') . ' Used by ' . implode(', ', $usage[$argument]) . '.');
                $properties[$argument] = $schema;
            }
            $published = json_encode(['type' => 'object', 'properties' => $properties, 'required' => ['action']]);
            $this->assertLessThan(5000, strlen($published), $tool['name']);
        }
    }

    /** Catches: a write tool open to read-only tokens, or a read tool closed to them. */
    public function testOnlyReadToolsAreOpenToReadOnlyTokens(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $this->assertSame($tool['annotations']['readOnlyHint'], $tool['readTokens'] ?? false, $tool['name']);
        }
    }

    public function testMcpServerIsRecommendedNotRequired(): void
    {
        $meta = json_decode(file_get_contents(dirname(__DIR__) . '/plugin.json'), true);
        $this->assertSame('0.7.0', array_column($meta['recommends'], 'min_version', 'plugin')['McpServer'] ?? null);
        $this->assertNotContains('McpServer', array_column($meta['requires'] ?? [], 'plugin'));
    }
}
