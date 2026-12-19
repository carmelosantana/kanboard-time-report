#!/usr/bin/env bash
# This plugin's MCP tools over HTTP, checked against its web pages, on a throwaway Kanboard.
# Usage: bash Test/e2e/mcp.sh /path/to/McpServer /path/to/Agents   (KB_IMAGE and MCP_TEST_PORT are optional)
set -euo pipefail
cd "$(dirname "$0")/../.."
: "${1:?Pass a McpServer checkout}"
export MCP_TEST_PORT=${MCP_TEST_PORT:-18261}
plugin_name() { sed -nE 's/^namespace Kanboard\\Plugin\\([A-Za-z0-9]+);.*/\1/p' "$1/Plugin.php"; }
name=kb-mcp-$(plugin_name . | tr '[:upper:]' '[:lower:]')-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT

cat >"$work/entry.sh" <<'SH'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
SH
chmod -R a+rX "$work"
mounts=()
for path in "$PWD" "$@"; do
    mounts+=(-v "$(cd "$path" && pwd):/var/www/app/plugins/$(plugin_name "$path"):ro")
done
docker run --pull=never -d --name "$name" -p "127.0.0.1:$MCP_TEST_PORT:80" -e LOG_DRIVER=stderr \
    --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 \
    "${mounts[@]}" -v "$work/entry.sh:/tmp/entry.sh:ro" \
    --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
for i in {1..60}; do
    if curl -fs "http://127.0.0.1:$MCP_TEST_PORT/mcp/health" | grep '"status":"ok"'; then break; fi
    if [[ $i == 60 ]]; then docker logs "$name" | tail -20 >&2; exit 1; fi
    sleep 1
done

umask 077
docker exec -i -u nginx "$name" php <Test/e2e/mcp-seed.php >"$work/seed.json"
node Test/e2e/mcp.mjs "$work/seed.json"
if docker logs "$name" 2>&1 | grep -E 'refused provider|PHP (Warning|Fatal|Deprecated)|failed with'; then
    echo 'Unexpected lines in the server log' >&2
    exit 1
fi
echo 'PASS nothing refused and no PHP errors in the server log'
