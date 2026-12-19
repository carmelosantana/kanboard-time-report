<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\TimeReport\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $project = $this->container['projectModel']->create(['name' => 'Replay']);
        $task = $this->container['taskCreationModel']->create(['project_id' => $project, 'title' => 'Work']);
        $this->container['subtaskModel']->create(['task_id' => $task, 'title' => 'Done', 'status' => 2, 'time_spent' => 3]);
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\TimeReport\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $this->container['projectMetadataModel']->save($project, ['timereport_ai_agg' => 'new']);

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame(1, $db->table('timereport_manual_time')->count());
        $this->assertSame(1, $db->table('timereport_subtask_completions')->count());
        $this->assertSame('new', $db->table('project_has_metadata')->eq('name', 'timereport_ai_agg')->findOneColumn('value'));
    }
}
