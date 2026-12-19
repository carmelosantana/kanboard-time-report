// timereport_hours against the Time Report page: same people, same dates, same numbers. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const {manager, member, agent} = seed.users;
const range = {project_id: seed.project, start_date: '2026-03-01', end_date: '2026-03-31'};

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return (await res.json());
}
async function call(as, args) {
    const {result, error} = await rpc(as, 'tools/call', {name: 'timereport_hours', arguments: {action: 'report', ...args}});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}

// A signed-in web session, without a browser.
const unescape = text => text.replace(/&(lt|gt|quot|amp|#0?39);/g, (_, name) => ({lt: '<', gt: '>', quot: '"', amp: '&'})[name] ?? "'");
async function signIn(name) {
    const jar = {};
    const go = async (url, options = {}) => {
        const res = await fetch(new URL(url, origin), {redirect: 'manual', ...options,
            headers: {...options.headers, Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const res = await go('/?controller=AuthController&action=check', {
        method: 'POST', body: new URLSearchParams({csrf_token, username: name, password: seed.users[name].password})
    });
    assert.equal(res.status, 302, name + ' did not sign in');
    return go;
}
async function page(session, args) {
    const query = new URLSearchParams({controller: 'TimeReportController', action: 'generate', plugin: 'TimeReport', ...range, ...args.query});
    for (const id of args.user_ids ?? []) query.append('user_ids[]', id);
    const res = await session('/?' + query);
    assert.equal(res.status, 200, 'report page HTTP ' + res.status);
    const html = await res.text();
    const table = html.match(/<table class="table-fixed tr-breakdown">.*?<tbody>(.*?)<\/tbody>/s)?.[1] ?? '';
    return {
        total: Number(html.match(/Total hours.*?data-tr-copyval="([^"]+)"/s)[1]),
        rows: [...table.matchAll(/<tr>(.*?)<\/tr>/gs)].map(([, row]) => {
            const cells = [...row.matchAll(/<td[^>]*>(.*?)<\/td>/gs)].map(([, cell]) => unescape(cell.replace(/<[^>]+>/g, '')).trim());
            return {label: cells[0], tracked: Number(cells[1]), manual: Number(cells[2]), hours: Number(cells[3])};
        }),
    };
}

const {result: {tools}} = await rpc('reader', 'tools/list');
const tool = tools.find(({name}) => name === 'timereport_hours');
assert.ok(tool, 'the read-only token does not see the tool');
assert.equal(tool.annotations.title, 'Time report hours');
const bytes = JSON.stringify(tool.inputSchema).length;
assert.ok(bytes < 5000);
console.log('PASS tools/list with a read-only token:', tool.name, '- schema', bytes, 'bytes');

const web = await signIn('manager');
let compared = 0;
for (const group_by of ['user', 'day', 'week', 'task', 'total']) {
    const humans = [manager.id, member.id];
    for (const [tool, site] of [
        [{}, {user_ids: humans}], [{scope: 'humans'}, {user_ids: humans}], [{scope: 'all'}, {query: {scope: 'all'}}],
        [{scope: 'self'}, {query: {scope: 'self'}}], [{user_ids: [member.id]}, {user_ids: [member.id]}], [{user_ids: [agent.id]}, {user_ids: [agent.id]}],
    ]) {
        const mcp = await call('reader', {...range, group_by, ...tool});
        const shown = await page(web, {...site, query: {...site.query, granularity: group_by}});
        const about = JSON.stringify({group_by, ...tool});
        assert.equal(mcp.total_hours, shown.total, about);
        assert.ok(shown.rows.length > 0, about);
        assert.equal(mcp.rows.length, shown.rows.length, about);
        mcp.rows.forEach((row, i) => {
            const cell = shown.rows[i];
            assert.ok(cell.label.endsWith(row.label), about + ' ' + cell.label + ' / ' + row.label);
            assert.deepEqual([row.tracked_hours, row.manual_hours, row.hours], [cell.tracked, cell.manual, cell.hours], about + ' ' + row.label);
            ++compared;
        });
    }
}
console.log('PASS 30 reports equal the web page,', compared, 'rows compared');

const humans = await call('manager', range);
const all = await call('manager', {...range, scope: 'all'});
assert.deepEqual([humans.total_hours, humans.timezone, humans.agents_excluded], [12.83, 'America/New_York', {people: 1, hours: 12.25}]);
assert.equal(all.total_hours, 25.08);
assert.equal(all.total_hours, Number((humans.total_hours + humans.agents_excluded.hours).toFixed(2)));
assert.equal(humans.undated.hours, 7);
const days = await call('manager', {...range, group_by: 'day'});
assert.equal(days.rows.at(-1).key, '2026-03-31', '02:30 UTC on 1 April is 31 March in New York');
const perTask = await call('manager', {...range, group_by: 'task'});
const paged = [];
for (let offset = 0; offset !== null;) {
    const part = await call('manager', {...range, group_by: 'task', limit: 2, offset});
    assert.equal(part.total_hours, humans.total_hours);
    paged.push(...part.rows);
    offset = part.next_offset;
}
assert.deepEqual(paged, perTask.rows);
console.log('PASS humans', humans.total_hours, '+ agents', humans.agents_excluded.hours, '= all', all.total_hours, '- New York day, undated 7 h apart, pages of 2 keep the total');

for (const args of [{}, {scope: 'all'}, {user_ids: [manager.id]}]) {
    assert.match((await call('member', {...range, ...args})).error, /Use scope=self/);
}
assert.equal((await call('member', {...range, scope: 'self'})).total_hours, 6.08);
assert.equal((await call('agent', {...range, scope: 'self'})).total_hours, 12.25);
assert.deepEqual(await call('stranger', {...range, scope: 'self'}), {error: 'Access denied'});
assert.deepEqual(await call('manager', {...range, project_id: 99999}), {error: 'Access denied'});
for (const args of [{start_date: '2026-02-31'}, {start_date: '2026-04-01'}, {end_date: ''}, {limit: 201}, {scope: 'team'}, {user_ids: []}]) {
    assert.ok((await call('manager', {...range, ...args})).error, JSON.stringify(args));
}
console.log('PASS member refused for others and allowed for self, stranger and unknown project denied, 6 bad arguments refused');

const year = {project_id: seed.large, start_date: '2026-01-01', end_date: '2026-12-31'};
const started = performance.now();
const large = await call('manager', year);
const ms = Math.round(performance.now() - started);
assert.equal(large.total_hours, 5000);
assert.ok(ms < 5000, 'the largest report took ' + ms + ' ms');
console.log('PASS 20,000 timer rows reported in', ms, 'ms');
