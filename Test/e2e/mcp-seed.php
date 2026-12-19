<?php
// Fixture for mcp.sh: people, an agent and every kind of hours. Prints ids, passwords and tokens as JSON.
require '/var/www/app/app/common.php';

$db = $container['db'];
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($db);
$out = ['users' => [], 'tokens' => []];
$project = $out['project'] = (int) $container['projectModel']->create(['name' => 'Acme & Sons']);
foreach (['manager' => ['project-manager', 'America/New_York'], 'member' => ['project-member', 'UTC'], 'agent' => ['project-member', 'UTC'], 'stranger' => ['', 'UTC']] as $name => [$role, $timezone]) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'name' => ucfirst($name), 'password' => $password, 'timezone' => $timezone]);
    if ($role !== '') {
        $container['projectUserRoleModel']->addUser($project, $id, $role);
    }
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name . ':' . $tokens->issue($id, 'live', 'write', null)['token'];
}
$ids = array_column($out['users'], 'id');
[$manager, $member, $agent] = $ids;
$out['tokens']['reader'] = 'manager:' . $tokens->issue($manager, 'read', 'read', null)['token'];
$db->table('agents')->insert(['owner_user_id' => $manager, 'agent_user_id' => $agent, 'kind' => 'claude', 'created_at' => time()]);

$task = static fn (int $owner, string $title, int $in = 0): int => (int) $container['taskCreationModel']->create(['project_id' => $in ?: $project, 'title' => $title, 'owner_id' => $owner]);
$subtask = static fn (int $task, int $user): int => (int) $container['subtaskModel']->create(['task_id' => $task, 'title' => 'S', 'user_id' => $user]);
$track = static function (int $subtask, int $user, float $hours, string $when) use ($db): void {
    $start = strtotime($when . ' UTC');
    $db->table('subtask_time_tracking')->insert(['user_id' => $user, 'subtask_id' => $subtask, 'start' => $start, 'end' => $start + (int) ($hours * 3600), 'time_spent' => $hours]);
};
$manual = static function (int $user, float $hours, int $when) use ($db, $task, $subtask): void {
    $id = $subtask($task($user, 'Manual ' . $hours), $user);
    $db->table('subtasks')->eq('id', $id)->update(['time_spent' => $hours]);
    $db->table('timereport_manual_time')->insert(['subtask_id' => $id, 'user_id' => $user, 'hours' => $hours, 'entered_at' => $when]);
};

$shared = $task($manager, 'Shared <b>work</b> & more');
$track($subtask($shared, $manager), $manager, 1.5, '2026-03-02 15:00');
$track($subtask($shared, $member), $member, 2.25, '2026-03-02 16:00');
$track($subtask($task($member, 'Thirds'), $member), $member, 0.33, '2026-03-09 16:00');
$track($subtask($task($manager, 'Late in New York'), $manager), $manager, 1.25, '2026-04-01 02:30');
$track($subtask($task($manager, 'April'), $manager), $manager, 9.0, '2026-04-01 12:00');
$track($subtask($task($agent, 'Agent work'), $agent), $agent, 12.25, '2026-03-10 16:00');
$manual($member, 3.5, strtotime('2026-03-12 16:00 UTC'));
$manual($manager, 7.0, 0);
$done = $task($manager, 'Closed with plain hours');
$db->table('tasks')->eq('id', $done)->update(['time_spent' => 4.0, 'is_active' => 0, 'date_completed' => strtotime('2026-03-20 16:00 UTC')]);

// A long history, to time the report: 2,000 tasks with 10 timer rows each.
$large = $out['large'] = (int) $container['projectModel']->create(['name' => 'Large']);
$container['projectUserRoleModel']->addUser($large, $manager, 'project-manager');
$container['projectUserRoleModel']->addUser($large, $member, 'project-member');
$first = $task($member, 'Large 0', $large);
$row = $db->table('tasks')->eq('id', $first)->findOne();
$db->startTransaction();
for ($i = 1; $i <= 2000; $i++) {
    $db->table('tasks')->insert(['id' => $first + $i, 'title' => 'Large ' . $i] + $row);
    $db->table('subtasks')->insert(['title' => 'S', 'status' => 0, 'task_id' => $first + $i, 'user_id' => $member]);
    $id = $db->getLastId();
    for ($n = 0; $n < 10; $n++) {
        $start = strtotime('2026-01-02 UTC') + ($i * 10 + $n) * 1200;
        $db->table('subtask_time_tracking')->insert(['user_id' => $n % 2 ? $manager : $member, 'subtask_id' => $id, 'start' => $start, 'end' => $start + 900, 'time_spent' => 0.25]);
    }
}
$db->closeTransaction();

echo json_encode($out);
