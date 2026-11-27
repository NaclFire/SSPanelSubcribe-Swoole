#!/usr/bin/env bash
#
# deploy-relays.sh
#
# 从一台控制机批量把 relay-l7-setup.sh 推到多台中转机执行。
#
# 准备 relays.txt，每行一个 IP 或域名（# 开头为注释）：
#   1.2.3.4
#   5.6.7.8
#
# 用法：
#   BACKEND=subserver.xindedizhi.com:9543 PORTS=9543,19543 ./deploy-relays.sh
#
# 可选环境变量：
#   RELAYS_FILE=relays.txt
#   SSH_USER=root
#   SSH_PORT=22
#   EXTRA_ARGS="--replace-gost --open-firewall"
#
set -Eeuo pipefail

BACKEND="${BACKEND:-subserver.xindedizhi.com:9543}"
PORTS="${PORTS:-9543,19543}"
RELAYS_FILE="${RELAYS_FILE:-relays.txt}"
SSH_USER="${SSH_USER:-root}"
SSH_PORT="${SSH_PORT:-22}"
EXTRA_ARGS="${EXTRA_ARGS:---replace-gost}"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SETUP_SCRIPT="${SCRIPT_DIR}/relay-l7-setup.sh"

[[ -r "$SETUP_SCRIPT" ]] || { echo "找不到 $SETUP_SCRIPT" >&2; exit 1; }
[[ -r "$RELAYS_FILE" ]]  || { echo "找不到 $RELAYS_FILE" >&2; exit 1; }

fail=0
while IFS= read -r host || [[ -n "$host" ]]; do
    host="${host%%#*}"
    host="$(printf '%s' "$host" | tr -d '[:space:]')"
    [[ -z "$host" ]] && continue

    echo
    echo "==================== ${host} ===================="
    if ssh -p "$SSH_PORT" -o BatchMode=yes -o ConnectTimeout=10 "${SSH_USER}@${host}" \
        "bash -s -- --backend '${BACKEND}' --ports '${PORTS}' ${EXTRA_ARGS}" < "$SETUP_SCRIPT"; then
        echo "[ok] ${host}"
    else
        echo "[fail] ${host}" >&2
        fail=$((fail + 1))
    fi
done < "$RELAYS_FILE"

echo
if (( fail > 0 )); then
    echo "有 ${fail} 台失败，请单独登录检查。" >&2
    exit 1
fi
echo "全部完成。"
