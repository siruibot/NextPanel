#!/bin/bash
# kangle/healthcheck.sh
#
# 容器健康判定（供 Dockerfile HEALTHCHECK / compose healthcheck 调用）：
#   1) kangle 进程存在；
#   2) 管理端口 3311 与站点端口 80 能建立 HTTP 连接（任何状态码都算通，
#      因为没有站点时 404/400 也是正常响应）；
#   3) config.xml 仍是良构 XML；
#   4) 运行时会话/临时目录可写。
#
# 退出码：0 健康，1 不健康。输出保持简短，避免刷爆 docker events。
set -u

fail=0

proc_running()
{
    local f comm
    for f in /proc/[0-9]*/comm; do
        IFS= read -r comm 2>/dev/null < "$f" || continue
        [ "$comm" = "kangle" ] && return 0
    done
    return 1
}

http_ok()
{
    local url="$1" code
    if command -v curl >/dev/null 2>&1; then
        code="$(curl -sS -m 3 -o /dev/null -w '%{http_code}' "$url" 2>/dev/null)" || code="000"
        [ "$code" != "000" ]
        return
    fi
    # 无 curl 时不能直接判健康（旧实现 || return 0 会让端口挂了也报健康）。
    # 用 bash 内置 /dev/tcp 做 TCP 连通性兜底：能建连即认为端口在监听。
    local host="${url#*://}"
    host="${host%%/*}"
    local port="${host##*:}"
    [ "$port" = "$host" ] && port=80
    host="${host%:*}"
    [ -z "$host" ] && host=127.0.0.1
    if (exec 3<>"/dev/tcp/$host/$port") 2>/dev/null; then
        return 0
    fi
    return 1
}

if ! proc_running; then
    echo "kangle process not running"
    fail=1
fi

if ! http_ok "http://127.0.0.1:3311/"; then
    echo "management port 3311 not reachable"
    fail=1
fi

if ! http_ok "http://127.0.0.1/"; then
    echo "http port 80 not reachable"
    fail=1
fi

cfg="/vhs/kangle/etc/config.xml"
if [ -s "$cfg" ]; then
    php_bin=""
    for cand in /usr/bin/php74 /usr/bin/php; do
        if [ -x "$cand" ]; then php_bin="$cand"; break; fi
    done
    # 先确认 simplexml 扩展可用：缺失时 php -r 会致命中止（非 0），
    # 旧写法会把「扩展没装」误报成「config.xml 不是良构 XML」，触发无意义重启。
    if [ -n "$php_bin" ] && "$php_bin" -r 'exit(function_exists("simplexml_load_file") ? 0 : 1);' >/dev/null 2>&1; then
        if ! "$php_bin" -r 'libxml_use_internal_errors(true); exit(simplexml_load_file($argv[1]) ? 0 : 1);' "$cfg"; then
            echo "config.xml is not well-formed"
            fail=1
        fi
    elif [ -n "$php_bin" ]; then
        echo "php simplexml extension unavailable, skip config.xml check"
    fi
fi

for d in /vhs/kangle/nodewww/tmp /vhs/kangle/sessions /vhs/kangle/var; do
    if [ -d "$d" ] && [ ! -w "$d" ]; then
        echo "directory not writable: $d"
        fail=1
    fi
done

if [ "$fail" -eq 0 ]; then
    echo "ok"
    exit 0
fi

exit 1
