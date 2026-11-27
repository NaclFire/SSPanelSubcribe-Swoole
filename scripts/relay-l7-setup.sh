#!/usr/bin/env bash
#
# relay-l7-setup.sh
#
# 把中转机上的 gost L4 端口转发替换成 nginx L7 反向代理，
# 并在转发时写入 X-Real-IP / X-Forwarded-For，供后端订阅服务记录真实用户 IP。
#
# 在每台中转机上以 root 执行：
#   bash relay-l7-setup.sh \
#     --backend subserver.xindedizhi.com:9543 \
#     --ports 9543,19543 \
#     --replace-gost
#
# 参数：
#   --backend HOST:PORT    后端订阅服务地址，默认 subserver.xindedizhi.com:9543
#   --ports  P1,P2         中转机监听端口，逗号或空格分隔，默认 9543,19543
#   --tls-cert FILE        可选：如果客户端走 HTTPS 且在中转机终止 TLS
#   --tls-key  FILE        可选：与 --tls-cert 同时使用
#   --replace-gost         自动停止占用目标端口的 gost（systemd 服务会 disable --now）
#   --open-firewall        自动用 ufw/firewalld 放行端口（云安全组仍需手动放行）
#   --force                允许停止非 gost 的端口占用进程（谨慎使用）
#   -h, --help             显示帮助
#
# 批量部署（在你自己的电脑上执行，relays.txt 每行一个 IP/域名）：
#   while read -r h; do
#     [ -z "$h" ] && continue
#     ssh "root@$h" "bash -s -- --backend subserver.xindedizhi.com:9543 --ports 9543,19543 --replace-gost" \
#       < relay-l7-setup.sh
#   done < relays.txt
#
set -Eeuo pipefail

if [[ -z "${BASH_VERSION:-}" ]]; then
    echo "请用 bash 运行本脚本：bash $0 ..." >&2
    exit 1
fi

# 非交互式 SSH 环境的 PATH 可能缺少 sbin
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:${PATH}"

BACKEND="${BACKEND:-subserver.xindedizhi.com:9543}"
PORTS="${PORTS:-9543 19543}"
TLS_CERT="${TLS_CERT:-}"
TLS_KEY="${TLS_KEY:-}"
OPEN_FIREWALL="${OPEN_FIREWALL:-0}"
REPLACE_GOST="${REPLACE_GOST:-0}"
FORCE="${FORCE:-0}"

CONF_NAME="subscribe-relay.conf"
NGINX_LOG_DIR="/var/log/nginx"
NGINX_ACCESS_LOG="${NGINX_LOG_DIR}/subscribe-relay.access.log"
NGINX_ERROR_LOG="${NGINX_LOG_DIR}/subscribe-relay.error.log"

# 安装 nginx 时临时创建 policy-rc.d，防止包管理器自动启动 nginx；
# 脚本异常退出时也要清理掉，避免以后其他服务无法启动。
POLICY_RC_CREATED=0
cleanup_policy_rc() {
    if [[ "${POLICY_RC_CREATED:-0}" -eq 1 ]]; then
        rm -f /usr/sbin/policy-rc.d
    fi
}
trap cleanup_policy_rc EXIT

log()  { printf '\033[1;32m[+]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[!]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[x]\033[0m %s\n' "$*" >&2; exit 1; }

usage() {
    sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'
}

have() { command -v "$1" >/dev/null 2>&1; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --backend)       BACKEND="${2:?缺少 --backend 的值}"; shift 2 ;;
        --ports)         PORTS="${2:?缺少 --ports 的值}"; PORTS="${PORTS//,/ }"; shift 2 ;;
        --tls-cert)      TLS_CERT="${2:?缺少 --tls-cert 的值}"; shift 2 ;;
        --tls-key)       TLS_KEY="${2:?缺少 --tls-key 的值}"; shift 2 ;;
        --replace-gost)  REPLACE_GOST=1; shift ;;
        --open-firewall) OPEN_FIREWALL=1; shift ;;
        --force)         FORCE=1; shift ;;
        -h|--help)       usage; exit 0 ;;
        *)               die "未知参数: $1（用 --help 查看用法）" ;;
    esac
done

[[ $EUID -eq 0 ]] || die "请用 root 运行：sudo bash $0 ..."
[[ -n "$BACKEND" ]] || die "必须指定 --backend HOST:PORT"
[[ -n "$PORTS" ]]   || die "必须指定 --ports"

if [[ -n "$TLS_CERT$TLS_KEY" ]]; then
    [[ -n "$TLS_CERT" && -n "$TLS_KEY" ]] || die "--tls-cert 和 --tls-key 必须同时提供"
    [[ -r "$TLS_CERT" ]] || die "证书不可读: $TLS_CERT"
    [[ -r "$TLS_KEY"  ]] || die "私钥不可读: $TLS_KEY"
fi

read -r -a PORT_ARR <<< "$PORTS"
[[ ${#PORT_ARR[@]} -gt 0 ]] || die "端口列表为空"
for p in "${PORT_ARR[@]}"; do
    [[ "$p" =~ ^[0-9]+$ ]] && (( p > 0 && p < 65536 )) || die "非法端口: $p"
done

# 允许写成 http://host:port
BACKEND="${BACKEND#http://}"
[[ "$BACKEND" != */* ]] || die "backend 只支持 host:port，不要带路径: $BACKEND"

BACKEND_HOST="$BACKEND"
BACKEND_PORT=""
if [[ "$BACKEND" == *:* ]]; then
    BACKEND_HOST="${BACKEND%:*}"
    BACKEND_PORT="${BACKEND##*:}"
fi
[[ -n "$BACKEND_HOST" ]] || die "backend 格式错误: $BACKEND"
if [[ -n "$BACKEND_PORT" ]]; then
    [[ "$BACKEND_PORT" =~ ^[0-9]+$ ]] || die "backend 端口错误: $BACKEND_PORT"
fi

# ---------------------------------------------------------------------------
# 端口检测
# ---------------------------------------------------------------------------
port_listening() {
    local p="$1"
    if have ss; then
        ss -lntH 2>/dev/null | awk '{print $4}' | grep -Eq "[:.]${p}$"
    elif have netstat; then
        netstat -lnt 2>/dev/null | awk 'NR>2 {print $4}' | grep -Eq "[:.]${p}$"
    elif have fuser; then
        fuser -n tcp "$p" >/dev/null 2>&1
    else
        return 1
    fi
}

pids_for_port() {
    local p="$1" out=""

    if have ss; then
        out="$(ss -lntp 2>/dev/null \
            | awk -v port=":${p}" '$4 ~ port"$" {print}' \
            | grep -o 'pid=[0-9]*' | cut -d= -f2 | sort -u || true)"
    fi

    if [[ -z "$out" ]] && have fuser; then
        out="$(fuser -n tcp "$p" 2>/dev/null | tr ' ' '\n' | grep -E '^[0-9]+$' | sort -u || true)"
    fi

    if [[ -z "$out" ]] && have lsof; then
        out="$(lsof -t -iTCP:"$p" -sTCP:LISTEN 2>/dev/null | sort -u || true)"
    fi

    printf '%s\n' "$out"
}

pid_name() {
    ps -p "$1" -o comm= 2>/dev/null | tr -d '[:space:]' || true
}

GOST_PIDS=""
OTHER_PIDS=""

preflight_ports() {
    local p pid name found docker_hint
    for p in "${PORT_ARR[@]}"; do
        port_listening "$p" || continue
        found=0
        while IFS= read -r pid; do
            [[ -n "$pid" ]] || continue
            found=1
            name="$(pid_name "$pid")"
            case "$name" in
                *nginx*|*caddy*) ;;  # 已经是 L7 代理，允许重复执行
                *gost*)          GOST_PIDS+="$pid " ;;
                *)               OTHER_PIDS+="$pid($name) " ;;
            esac
        done < <(pids_for_port "$p")

        if (( found == 0 )); then
            OTHER_PIDS+="unknown($p) "
        fi

        docker_hint=""
        if have docker && docker ps --format '{{.Ports}}' 2>/dev/null | grep -q ":${p}->"; then
            docker_hint="（检测到 Docker 端口映射，请先 docker stop 对应容器）"
        fi
        warn "端口 $p 已被占用${docker_hint}"
    done

    # 去重
    GOST_PIDS="$(printf '%s\n' $GOST_PIDS | sed '/^$/d' | sort -u | tr '\n' ' ')"
    OTHER_PIDS="$(printf '%s\n' $OTHER_PIDS | sed '/^$/d' | sort -u | tr '\n' ' ')"

    if [[ -n "$GOST_PIDS$OTHER_PIDS" ]]; then
        if [[ -n "$OTHER_PIDS" && $FORCE -ne 1 ]]; then
            die "端口被非 gost 进程占用: $OTHER_PIDS
    如果确认可以停止这些进程，请加 --force；Docker 容器请先 docker stop。"
        fi
        if [[ -n "$GOST_PIDS" && $REPLACE_GOST -ne 1 ]]; then
            die "检测到 gost 占用端口（PID: $GOST_PIDS）。
    请先停止 gost，或加 --replace-gost 让脚本自动处理。"
        fi
    fi
}

stop_old_listeners() {
    local pid unit cg

    for pid in $GOST_PIDS; do
        cg="$(ps -p "$pid" -o cgroup= 2>/dev/null || true)"
        unit="$(printf '%s\n' "$cg" | grep -oE '[^/]+\.service' | head -n1 || true)"

        if [[ "$cg" == *docker* || "$cg" == *kubepods* ]]; then
            warn "PID $pid 运行在 Docker/K8s 中，直接 kill 可能被自动拉起；请优先 docker stop / kubectl delete 后再执行本脚本"
        fi

        if [[ -n "$unit" ]] && have systemctl && systemctl cat "$unit" >/dev/null 2>&1; then
            log "停止并禁用 systemd 服务: $unit"
            systemctl disable --now "$unit" >/dev/null 2>&1 || systemctl stop "$unit" || true
        else
            log "停止 gost 进程: $pid"
            kill "$pid" 2>/dev/null || true
        fi
    done

    if [[ $FORCE -eq 1 ]]; then
        for pid in $OTHER_PIDS; do
            pid="${pid%%(*}"
            [[ "$pid" =~ ^[0-9]+$ ]] || continue
            log "停止进程: $pid ($(pid_name "$pid"))"
            kill "$pid" 2>/dev/null || true
        done
    fi

    sleep 1

    # 仍然存活就强杀
    for pid in $GOST_PIDS $OTHER_PIDS; do
        pid="${pid%%(*}"
        [[ "$pid" =~ ^[0-9]+$ ]] || continue
        if kill -0 "$pid" 2>/dev/null; then
            warn "进程 $pid 未退出，强制结束"
            kill -9 "$pid" 2>/dev/null || true
        fi
    done
    sleep 1
}

# ---------------------------------------------------------------------------
# nginx 安装 / 配置 / 重载
# ---------------------------------------------------------------------------
detect_pm() {
    if have apt-get; then echo apt
    elif have dnf; then echo dnf
    elif have yum; then echo yum
    elif have apk; then echo apk
    elif have pacman; then echo pacman
    elif have zypper; then echo zypper
    else echo ""
    fi
}

install_nginx() {
    local pm
    pm="$(detect_pm)"
    [[ -n "$pm" ]] || return 1

    log "未检测到 nginx，使用 $pm 安装"
    case "$pm" in
        apt)
            # 安装时不要自动启动 nginx：部分机器禁用了 IPv6，
            # Debian 默认站点里的 listen [::]:80 会让 nginx 启动失败。
            if [[ ! -e /usr/sbin/policy-rc.d ]]; then
                printf '#!/bin/sh\nexit 101\n' > /usr/sbin/policy-rc.d
                chmod +x /usr/sbin/policy-rc.d
                POLICY_RC_CREATED=1
            fi
            apt-get update -y || warn "apt-get update 失败，继续尝试安装"
            DEBIAN_FRONTEND=noninteractive apt-get install -y nginx || true
            DEBIAN_FRONTEND=noninteractive dpkg --configure -a || true
            if (( POLICY_RC_CREATED )); then
                rm -f /usr/sbin/policy-rc.d
                POLICY_RC_CREATED=0
            fi
            ;;
        dnf)    dnf install -y nginx || true ;;
        yum)    yum install -y nginx || true ;;
        apk)    apk add --no-cache nginx || true ;;
        pacman) pacman -Sy --noconfirm nginx || true ;;
        zypper) zypper --non-interactive install nginx || true ;;
        *)      return 1 ;;
    esac
    have nginx
}

ipv6_disabled() {
    [[ ! -d /proc/sys/net/ipv6 ]] && return 0
    local v
    v="$(cat /proc/sys/net/ipv6/conf/all/disable_ipv6 2>/dev/null || echo 0)"
    [[ "$v" == "1" ]]
}

# 某些机器内核禁用了 IPv6，但 Debian 的 nginx 默认站点仍监听 [::]:80，
# 会导致 nginx 启动失败：socket() [::]:80 failed (97: Address family not supported by protocol)
fix_nginx_ipv6() {
    ipv6_disabled || return 0

    local f real stamp
    local -A seen=()
    stamp="$(date +%Y%m%d%H%M%S)"

    for f in /etc/nginx/nginx.conf /etc/nginx/conf.d/*.conf \
             /etc/nginx/sites-enabled/* /etc/nginx/http.d/*.conf; do
        [[ -e "$f" ]] || continue
        real="$(readlink -f "$f" 2>/dev/null || printf '%s' "$f")"
        [[ -n "${seen[$real]:-}" ]] && continue
        seen[$real]=1

        if grep -Eq '^[[:space:]]*listen[[:space:]]+\[::\]' "$real"; then
            cp -a "$real" "${real}.bak.ipv6.${stamp}"
            sed -i -r 's/^([[:space:]]*listen[[:space:]]+\[::\][^;]*;)/#\1/' "$real"
            log "IPv6 已禁用，已注释 $real 中的 listen [::] 行"
        fi
    done
}

nginx_conf_dir() {
    if [[ -f /etc/alpine-release && -d /etc/nginx/http.d ]]; then
        echo /etc/nginx/http.d
    elif [[ -d /etc/nginx/conf.d ]]; then
        echo /etc/nginx/conf.d
    elif [[ -d /etc/nginx/http.d ]]; then
        echo /etc/nginx/http.d
    else
        echo ""
    fi
}

nginx_reload() {
    if have systemctl && systemctl cat nginx.service >/dev/null 2>&1; then
        systemctl enable nginx >/dev/null 2>&1 || true
        if systemctl is-active --quiet nginx; then
            systemctl reload nginx && return 0
        fi
        systemctl restart nginx && return 0
        return 1
    fi

    if have rc-service; then
        if rc-service nginx status >/dev/null 2>&1; then
            rc-service nginx reload && return 0
        fi
        rc-service nginx restart && return 0
        return 1
    fi

    if have nginx; then
        nginx -s reload 2>/dev/null && return 0
        nginx && return 0
    fi
    return 1
}

write_nginx_config() {
    local dir conf bak listen_lines ssl_lines

    if ! have nginx; then
        install_nginx || die "nginx 安装失败。请手动安装 nginx 后重试，或改用 Caddy。"
    fi

    # 先处理内核禁用 IPv6 但默认站点监听 [::]:80 的情况
    fix_nginx_ipv6

    if have dpkg-query; then
        local nginx_status
        nginx_status="$(dpkg-query -W -f='${Status}' nginx 2>/dev/null || true)"
        if [[ "$nginx_status" == *"half-configured"* ]]; then
            warn "nginx 软件包处于 half-configured 状态；本脚本完成后可执行：dpkg --configure -a"
        fi
    fi

    dir="$(nginx_conf_dir)"
    [[ -n "$dir" ]] || die "找不到 nginx 配置目录（/etc/nginx/conf.d 或 /etc/nginx/http.d）"
    mkdir -p "$dir" "$NGINX_LOG_DIR"

    conf="$dir/$CONF_NAME"

    listen_lines=""
    for p in "${PORT_ARR[@]}"; do
        if [[ -n "$TLS_CERT" ]]; then
            listen_lines+="    listen ${p} ssl;"$'\n'
        else
            listen_lines+="    listen ${p};"$'\n'
        fi
    done

    ssl_lines=""
    if [[ -n "$TLS_CERT" ]]; then
        ssl_lines="    ssl_certificate     ${TLS_CERT};
    ssl_certificate_key ${TLS_KEY};
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_session_cache   shared:SSL:10m;
    ssl_session_timeout 10m;"$'\n'
    fi

    bak=""
    if [[ -f "$conf" ]]; then
        bak="${conf}.bak.$(date +%Y%m%d%H%M%S)"
        cp -a "$conf" "$bak"
        log "已备份旧配置: $bak"
    fi

    cat > "$conf" <<EOF
# Managed by relay-l7-setup.sh
# backend: ${BACKEND}
server {
${listen_lines}    server_name _;

${ssl_lines}    access_log ${NGINX_ACCESS_LOG};
    error_log  ${NGINX_ERROR_LOG} warn;

    location / {
        proxy_pass http://${BACKEND};
        proxy_http_version 1.1;

        # 覆盖客户端可能伪造的同名头，只让本机 nginx 写入真实来源
        proxy_set_header Host              \$http_host;
        proxy_set_header X-Real-IP         \$remote_addr;
        proxy_set_header X-Forwarded-For   \$remote_addr;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Connection        "";

        proxy_connect_timeout 10s;
        proxy_read_timeout    60s;
        proxy_send_timeout    60s;
    }
}
EOF

    if ! nginx -t; then
        if [[ -n "$bak" ]]; then
            cp -a "$bak" "$conf"
            warn "已恢复旧配置: $bak"
        else
            rm -f "$conf"
        fi
        die "nginx 配置检查失败"
    fi

    # CentOS/RHEL 的 SELinux 会阻止 nginx 连接后端
    if have getenforce && [[ "$(getenforce 2>/dev/null || true)" == "Enforcing" ]]; then
        if have setsebool; then
            log "SELinux 为 Enforcing，允许 nginx 访问网络"
            setsebool -P httpd_can_network_connect 1 || warn "setsebool 失败，如出现 502 请手动处理 SELinux"
        fi
    fi

    log "nginx 配置已写入: $conf"
}

# ---------------------------------------------------------------------------
# 防火墙
# ---------------------------------------------------------------------------
open_firewall() {
    local p
    if have ufw && ufw status 2>/dev/null | grep -q '^Status: active'; then
        for p in "${PORT_ARR[@]}"; do ufw allow "${p}/tcp" >/dev/null; done
        log "ufw 已放行: ${PORTS}"
    elif have firewall-cmd && firewall-cmd --state >/dev/null 2>&1; then
        for p in "${PORT_ARR[@]}"; do
            firewall-cmd --permanent --add-port="${p}/tcp" >/dev/null
        done
        firewall-cmd --reload >/dev/null
        log "firewalld 已放行: ${PORTS}"
    else
        warn "未检测到启用中的 ufw/firewalld，跳过防火墙配置；如有云安全组请手动放行"
    fi
}

# ---------------------------------------------------------------------------
# 自检
# ---------------------------------------------------------------------------
verify() {
    local p scheme code
    if ! have curl; then
        warn "未安装 curl，跳过 HTTP 自检"
        return 0
    fi

    scheme="http"
    [[ -n "$TLS_CERT" ]] && scheme="https"

    for p in "${PORT_ARR[@]}"; do
        code="$(curl -k -sS -o /dev/null -w '%{http_code}' --max-time 5 "${scheme}://127.0.0.1:${p}/" 2>/dev/null || true)"
        if [[ "$code" == "000" || -z "$code" ]]; then
            warn "端口 ${p}: 连接失败，请检查 nginx 日志 ${NGINX_ERROR_LOG}"
        else
            log "端口 ${p}: HTTP ${code}（能返回状态码说明已转发到后端）"
        fi
    done

    warn "真实 IP 是否生效，需要后端日志确认；后端还必须配置 trustedProxies 并读取 X-Real-IP/X-Forwarded-For。"
}

# ---------------------------------------------------------------------------
# main
# ---------------------------------------------------------------------------
log "后端: ${BACKEND}"
log "监听端口: ${PORTS}"

preflight_ports
write_nginx_config
stop_old_listeners

if ! nginx_reload; then
    die "nginx 启动/重载失败，请查看：journalctl -u nginx -n 50 --no-pager 或 ${NGINX_ERROR_LOG}"
fi

log "nginx 已生效"

if [[ $OPEN_FIREWALL -eq 1 ]]; then
    open_firewall
fi

verify

cat <<EOF

完成。中转机上的请求现在会带以下头到后端：
  X-Real-IP:        用户真实 IP
  X-Forwarded-For:  用户真实 IP
  X-Forwarded-Proto: http 或 https

后端还要做两件事：
  1. 在 SUB 配置中加入 trustedProxies（本机中转机 IP），例如：
       'trustedProxies' => ['1.2.3.4', '5.6.7.8'],
  2. 让 Links.php 的 getRemoteIP() 在来源为可信代理时读取
     X-Real-IP / X-Forwarded-For，而不是只读 connection_info。

如果端口前面还有 Cloudflare 等 CDN，需要额外配置 real_ip 信任 CDN 回源段，
否则 nginx 拿到的 $remote_addr 会是 CDN 节点 IP。
EOF
