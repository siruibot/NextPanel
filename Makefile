# =========================================================================
# NextPanel Heavy — 运维与质量入口
#
# 统一把「安装 / 升级 / 卸载 / 扩展 PHP / 静态校验」收敛到 make 目标，
# 底层仍调用仓库内的同名脚本，保持与手工执行完全一致的行为。
# =========================================================================
SHELL := /bin/bash
ARGS  ?=

.DEFAULT_GOAL := help
.PHONY: help install upgrade uninstall add-php backup lint shellcheck php-lint php-test php8-audit sql-audit exec-audit compose-config os-test dns-test kangle-test platform-test ui-test security-test security security-apply security-preset bbr bbr-revert cdn status reconcile smoke smoke-up doctor test auto-update auto-update-check auto-update-status auto-update-schedule site-sync site-sync-check site-sync-status

.PHONY: browser-test admin-browser-test backup-roundtrip-test
browser-test: ## Chromium 站点和数据库交互回归（需 Playwright、MariaDB）
	python3 tests/browser/site.py
	python3 tests/browser/database.py

admin-browser-test: ## 本地授权实例只读检查（需 NP_ADMIN_PORT、NP_ADMIN_USER、NP_ADMIN_PASSWORD）
	python3 tests/browser/admin.py

backup-roundtrip-test: ## 临时站点文件备份恢复（需 7z）
	php tests/php/web_backup_roundtrip_test.php

help: ## 显示可用目标
	@grep -E '^[a-zA-Z0-9_-]+:.*?## .*$$' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

install: ## 一键安装（透传参数：make install ARGS="--auto"）
	./install.sh $(ARGS)

upgrade: ## 数据安全升级（make upgrade ARGS="--yes"）
	./upgrade.sh $(ARGS)

uninstall: ## 卸载（make uninstall ARGS="--yes"）
	./uninstall.sh $(ARGS)

add-php: ## 接入额外 PHP 版本（make add-php PHP=8.4）
	@test -n "$(PHP)" || { echo "用法: make add-php PHP=8.4"; exit 1; }
	./add_php.sh $(PHP)

backup: ## 离线一致性备份（短暂停机 + 完整性校验）
	@mkdir -p backups
	@chmod 700 backups 2>/dev/null || true
	@set -e; \
	command -v flock >/dev/null 2>&1 || { echo "缺少 flock，无法保证备份互斥，已取消备份"; exit 1; }; \
	exec 9>>backups/.manual.lock; \
	flock -n 9 || { echo "无法获取手动备份锁，请确认是否已有备份运行"; exit 1; }; \
	ts=$$(date '+%Y%m%d-%H%M%S'); f="backups/manual-backup-$$ts.tar.gz"; \
	if [ -e "$$f" ] || [ -e "$$f.sha256" ]; then echo "同名备份或校验文件已存在，取消备份: $$f"; exit 1; fi; \
	if docker compose version >/dev/null 2>&1; then dc="docker compose"; \
	elif command -v docker-compose >/dev/null 2>&1; then dc="docker-compose"; \
	else echo "未找到 docker compose"; exit 1; fi; \
	co="docker-compose.yml"; \
	if [ "$$(cat .install_mode 2>/dev/null | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')" = "cdn" ]; then co="docker-compose.cdn.yml"; \
	elif [ "$$(/bin/bash -c '. ./lib/common.sh >/dev/null 2>&1; dotenv_get KANGLE_MODE .env' 2>/dev/null | tr '[:upper:]' '[:lower:]')" = "cdn" ]; then co="docker-compose.cdn.yml"; fi; \
	files="-f $$co"; \
	if [ "$$co" = "docker-compose.yml" ] && [ -f docker-compose.override.yml ]; then files="$$files -f docker-compose.override.yml"; fi; \
	if command -v sha256sum >/dev/null 2>&1; then digest=sha256sum; \
	elif command -v shasum >/dev/null 2>&1; then digest="shasum -a 256"; \
	else echo "未找到 SHA-256 校验工具，已取消备份"; exit 1; fi; \
	stage=$$(mktemp -d backups/.manual.XXXXXXXX); tmp="$$stage/$$f"; \
	cleanup() { if [ "$$tmp.sha256" -ef "$$f.sha256" ] && ! [ "$$tmp" -ef "$$f" ]; then rm -f "$$f.sha256"; fi; rm -rf "$$stage"; }; \
	trap cleanup EXIT; \
	mkdir "$$stage/backups"; \
	probe="$$stage/backups/.probe"; \
	if ! : > "$$probe" || ! ln -T "$$probe" "$$stage/.link" || ! [ "$$probe" -ef "$$stage/.link" ]; then \
		echo "备份目录硬链接探测失败，请检查 ln -T 和文件系统支持，已取消备份" >&2; exit 1; \
	fi; \
	rm -f "$$probe" "$$stage/.link"; \
	echo "短暂停机以获取一致性备份..."; \
	trap 'echo "尝试恢复服务..."; $$dc $$files up -d || echo "服务恢复失败，请手动执行: $$dc $$files up -d"; cleanup' EXIT; \
	if ! $$dc $$files down --remove-orphans >/dev/null 2>&1; then \
		echo "无法确认容器已停止，已放弃备份（避免生成不一致快照）"; exit 1; \
	fi; \
	rc=0; \
	targets=""; \
	for d in data/kangle data/mysql data/homeftp data/acme; do \
		if [ -d "$$d" ]; then targets="$$targets $$d"; fi; \
	done; \
	if [ -f .env ]; then targets="$$targets .env"; fi; \
	if [ -f docker-compose.override.yml ]; then targets="$$targets docker-compose.override.yml"; fi; \
	if [ -f .install_mode ]; then targets="$$targets .install_mode"; fi; \
	if [ -z "$$targets" ]; then echo "未发现可备份内容（未生成备份）"; rc=1; else \
		( umask 077; tar -czf "$$tmp" $$targets ) || rc=1; \
	fi; \
	up_rc=0; echo "恢复服务..."; \
	$$dc $$files up -d || up_rc=$$?; \
	trap cleanup EXIT; \
	if [ "$$up_rc" -ne 0 ]; then echo "服务恢复失败，请手动执行: $$dc $$files up -d"; fi; \
	if [ -n "$$targets" ]; then \
		if [ "$$rc" -eq 0 ] && tar -tzf "$$tmp" >/dev/null && \
			( umask 077; cd "$$stage" && $$digest "$$f" > "$$f.sha256" ) && test -s "$$tmp.sha256" && \
			ln -T "$$tmp.sha256" "$$f.sha256" && ln -T "$$tmp" "$$f"; then \
			echo "备份完成并已校验: $$f"; \
		else echo "打包、校验或发布失败（未生成可用备份）"; rc=1; fi; \
	fi; \
	if [ "$$up_rc" -ne 0 ]; then exit 1; fi; \
	restored=0; i=0; \
	while [ "$$i" -lt 15 ]; do \
		ids=$$($$dc $$files ps -a -q 2>/dev/null) || ids=; \
		if [ -z "$$ids" ]; then i=$$((i+1)); sleep 2; continue; fi; \
		all_up=1; \
		for cid in $$ids; do \
			r=$$(docker inspect -f '{{.State.Status}}' "$$cid" 2>/dev/null) || r=unknown; \
			if [ "$$r" != "running" ]; then all_up=0; fi; \
		done; \
		if [ "$$all_up" -eq 1 ]; then restored=1; break; fi; \
		i=$$((i+1)); sleep 2; \
	done; \
	if [ "$$restored" -ne 1 ]; then \
		echo "服务未能恢复运行；请执行: $$dc $$files ps 查看"; \
		exit 1; \
	fi; \
	echo "服务已恢复运行"; \
	if [ "$$rc" -eq 0 ]; then \
		if ! [ -f .env ] || ! keep=$$(LC_ALL=C awk ' \
			/^[[:space:]]*BACKUP_KEEP[[:space:]]*=/ { \
				sub(/^[^=]*=[[:space:]]*/, ""); sub(/[[:space:]]*#.*$$/, ""); sub(/[[:space:]]+$$/, ""); \
				if (/^"[[:space:]]*[0-9]+[[:space:]]*"$$/ || /^\047[[:space:]]*[0-9]+[[:space:]]*\047$$/) gsub(/[^0-9]/, ""); \
				value = $$0; \
			} \
			END { if (value !~ /^[0-9]+$$/) value = "5"; sub(/^0+/, "", value); print (length(value) ? value : "0") }' .env); then \
			echo "无法读取 BACKUP_KEEP，跳过手动备份轮转" >&2; keep=0; \
		fi; \
		if [[ $$keep =~ ^[1-9][0-9]{0,17}$$ ]]; then \
			ls -1t backups/manual-backup-*.tar.gz 2>/dev/null | grep -Fxv -- "$$f" | tail -n +"$$keep" | while read -r old; do rm -f "$$old" "$$old.sha256"; done; \
		fi; \
	fi; \
	if [ "$$rc" -ne 0 ]; then echo "make backup 失败：备份未完成，请检查磁盘空间与权限"; exit 1; fi

lint: shellcheck php-lint php8-audit sql-audit exec-audit compose-config ## 全量静态校验

shellcheck: ## Shell 语法与静态检查（仅 error 级阻断）
	@check=0; if command -v shellcheck >/dev/null 2>&1; then check=1; \
	else echo "shellcheck 未安装，仅运行 bash -n"; fi; \
	for f in install.sh upgrade.sh uninstall.sh add_php.sh mirror.sh dns.sh cdn.sh np.sh security.sh np-auto-update.sh site-sync.sh lib/*.sh tools/*.sh tests/*.sh mysql/init/*.sh kangle/entrypoint.sh kangle/healthcheck.sh php-fpm/np-entrypoint.sh php-fpm/90-np-opt.sh; do \
		bash -n "$$f" || exit 1; \
		if [ "$$check" = 1 ]; then shellcheck -x -S error "$$f" || { rc=$$?; echo "ShellCheck 失败：$$f（退出码 $$rc）" >&2; exit "$$rc"; }; fi; \
	done

php-lint: ## 面板 PHP 语法检查
	@set -o pipefail; if command -v php >/dev/null 2>&1; then \
		if ! find data/kangle/nodewww/webftp tests/php -name '*.php' -print0 \
			| xargs -0 -n1 -P4 php -l > /dev/null; then \
			echo "PHP 语法检查失败（见上方错误）"; exit 1; \
		fi; \
		echo "PHP 语法检查通过"; \
	else echo "php 未安装，已跳过"; fi

compose-config: ## 校验标准版、CDN 版及 socket-proxy 合并编排
	@set -e; if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then \
		envf=".env"; [ -f "$$envf" ] || envf=".env.example"; \
		docker compose --env-file "$$envf" -f docker-compose.yml config > /dev/null; \
		docker compose --env-file "$$envf" -f docker-compose.cdn.yml config > /dev/null; \
		docker compose --env-file "$$envf" -f docker-compose.yml -f docker-compose.socket-proxy.yml config > /dev/null; \
		echo "compose 编排校验通过"; \
	else echo "docker compose 不可用，已跳过"; fi

php8-audit: ## PHP 8 兼容性审计（高危项阻断）
	@tools/php8-audit.sh --strict

sql-audit: ## SQL 注入面静态审计（高危项阻断）
	@tools/sql-audit.sh --strict

exec-audit: ## 命令/文件/反序列化攻击面审计（高危项阻断）
	@tools/exec-audit.sh --strict

os-test: ## 发行版识别与版本门禁夹具测试
	@tests/os-detect.sh

dns-test: ## DNS 预设/校验/渲染夹具测试（不修改系统）
	@tests/dns-test.sh

kangle-test: ## 引擎核心入口/健康检查/凭据注入回归（离线）
	@tests/kangle-test.sh

platform-test: ## 平台聚合状态/控制面回归（离线）
	@tests/platform-test.sh

ui-test: ## UI 主题/静态资源/轻量图表回归（离线）
	@tests/ui-test.sh

security-test: ## 安全基线 / BBR 自适应夹具测试（离线）
	@tests/security-test.sh

# 显式命令链同时用于执行和核对测试注册，保留原顺序。
PHP_TEST_CHAIN = \
		php tests/php/path_test.php && php tests/php/url_test.php && \
		php tests/php/mysqlcnf_test.php && php tests/php/safe_cron_test.php && \
		php tests/php/safe_webapp_test.php && php tests/php/da_api_test.php && php tests/php/session_logout_test.php && php tests/php/sso_session_test.php && php tests/php/acme_output_test.php && \
		php tests/php/phpset_ini_test.php && php tests/php/session_lock_test.php && \
		php tests/php/logout_csrf_test.php && php tests/php/upgrade_guard_test.php && \
		php tests/php/setting_cache_test.php && php tests/php/session_dir_mode_test.php && \
		php tests/php/polling_session_lock_test.php && \
		php tests/php/cert_resolve_vhost_test.php && php tests/php/certtask_scan_test.php && \
		php tests/php/setting_set_atomic_test.php && php tests/php/api_nonce_reuse_test.php && \
		php tests/php/flow_schema_version_test.php && php tests/php/ftp_port_test.php && \
		php tests/php/access_import_test.php && php tests/php/vhost_count_test.php && \
		php tests/php/isolate_test.php && php tests/php/assetver_test.php && \
		php tests/php/smarty_test.php && \
		php tests/php/admin_render_test.php && php tests/php/operations_render_test.php && \
		php tests/php/product_render_test.php && php tests/php/vhost_render_test.php && \
		php tests/php/sso_redirect_test.php && php tests/php/dns_db_permissions_test.php && \
		php tests/php/dao_update_test.php && php tests/php/api_body_limit_test.php && \
		php tests/php/certledger_sync_test.php && \
		php tests/php/dnsapi_hook_scope_test.php && php tests/php/vhostinfo_getinfo_test.php && \
		php tests/php/acmethrottle_race_test.php && php tests/php/refresh_probe_post_test.php && \
		php tests/php/certdeploy_vhost_test.php && \
		php tests/php/setting_add_many_test.php && php tests/php/dns_dao_query_test.php && \
		php tests/php/geo_cache_test.php && php tests/php/migrate_php_guard_test.php && php tests/php/webftp_upload_atomic_test.php && \
		php tests/php/dns_views_atomic_test.php && php tests/php/cert_pair_atomic_test.php && \
		php tests/php/backup_ftp_guard_test.php && php tests/php/backup_controller_test.php && php tests/php/restore_dispatch_test.php && php tests/php/vhostinfo_addbind_test.php && \
		php tests/php/domain_binding_integration_test.php && \
		php tests/php/certtask_sqlite_test.php && \
		php tests/php/node_config_guard_test.php && php tests/php/certtask_deltask_test.php && \
		php tests/php/dns_credential_tx_test.php && php tests/php/filemanager_owner_test.php && php tests/php/template_cache_guard_test.php && \
		php tests/php/vhost_delete_guard_test.php && php tests/php/dns_index_test.php && php tests/php/record_rollback_test.php && php tests/php/domain_delete_rollback_test.php && php tests/php/domain_update_rollback_test.php && \
		php tests/php/dns_empty_publish_test.php && php tests/php/filter_batch_chain_test.php && \
		php tests/php/admincron_sync_guard_test.php && php tests/php/healthprobe_guard_test.php && php tests/php/notify_template_guard_test.php && \
		php tests/php/remotestorage_path_guard_test.php && \
		php tests/php/config_input_guard_test.php && php tests/php/audit_schema_test.php && \
		php tests/php/daemon_shell_guard_test.php && php tests/php/cdn_xml_guard_test.php && php tests/php/checkflow_batch_test.php && php tests/php/vhost_index_cache_test.php && \
		php tests/php/cron_control_feedback_test.php && php tests/php/admin_dns_js_escape_test.php && \
		php tests/php/atomic_write_test.php && php tests/php/httpauth_feedback_test.php && \
		php tests/php/vhostproduct_ref_test.php && php tests/php/notify_protocol_test.php && \
		php tests/php/security_preset_test.php && php tests/php/security_preset_ctl_test.php && \
		php tests/php/security_preset_ext_test.php && php tests/php/security_preset_full_ctl_test.php && \
		php tests/php/cdn_sync_consistency_test.php && \
		php tests/php/docker_container_guard_test.php && \
		php tests/php/dnsacme_lowload_guard_test.php && \
		php tests/php/dns_bind_guard_test.php && \
		php tests/php/platform_count_lowload_test.php && \
		php tests/php/access_chain_cron_test.php && \
		php tests/php/cache_views_certtask_test.php && \
		php tests/php/cdn_slave_backupremote_test.php && \
		php tests/php/cdn_vhost_sync_hardening_test.php && \
		php tests/php/anticc_notify_certinfo_test.php && \
		php tests/php/transport_ssl_node_guard_test.php && \
		php tests/php/ftp_whitelist_import_guard_test.php && \
		php tests/php/phpswitch_antisql_upload_bind_test.php && \
		php tests/php/webapp_pagination_guard_test.php && \
		php tests/php/ini_utf8_hsts_sysinfo_test.php && \
		php tests/php/cron_dns_cdn_guard_test.php && \
		php tests/php/tplenv_realip_guard_test.php && \
		php tests/php/acme_shell_guard_test.php && \
		php tests/php/product_cron_guard_test.php && \
		php tests/php/vhost_read_guard_test.php && \
		php tests/php/vhost_render_ssl_guard_test.php && \
		php tests/php/admin_health_servers_guard_test.php && \
		php tests/php/admin_notify_slave_guard_test.php && \
		php tests/php/admin_access_manynode_guard_test.php && \
		php tests/php/admin_migrate_nodes_session_guard_test.php && \
		php tests/php/vhost_whitelist_banip_flow_guard_test.php && \
		php tests/php/vhost_geoip_anticc_cdn_guard_test.php && \
		php tests/php/vhost_rewrites_filemanager_acme_guard_test.php && \
		php tests/php/api_webapp_docker_guard_test.php && \
		php tests/php/api_throttle_webwaf_http3_guard_test.php && \
		php tests/php/admin_security_mime_dnsdomain_shell_guard_test.php && \
		php tests/php/httpauth_restore_guard_test.php && \
		php tests/php/realip_host_guard_test.php && \
		php tests/php/vhost_readonly_msg_domain_test.php && \
		php tests/php/vhost_cron_setting_guard_test.php && \
		php tests/php/notify_dirty_guard_test.php && \
		php tests/php/dns_cred_remote_guard_test.php && \
		php tests/php/security_deep_hardening_test.php && \
		php tests/php/admin_cron_backup_cdn_guard_test.php && \
		php tests/php/certledger_index_info_guard_test.php && \
		php tests/php/health_certtask_lowload_guard_test.php && \
		php tests/php/nonce_dns_lowload_guard_test.php && \
		php tests/php/preset_phpcgi_proxy_reliability_test.php && \
		php tests/php/security_auto_patch_test.php && \
		php tests/php/mtls_reliability_r128_test.php && \
		php tests/php/round129_temp_cache_test.php && \
		php tests/php/round130_pma_selfheal_test.php && \
		php tests/php/round131_rollback_pearcmd_test.php && \
		php tests/php/round132_bind_temp_guard_test.php && \
		php tests/php/round133_patch_stability_test.php && \
		php tests/php/round134_ui_security_runtime_test.php && \
		php tests/php/round135_audit_hardening_test.php && \
		php tests/php/round136_audit_hardening_test.php && \
		php tests/php/round137_audit_hardening_test.php && \
		php tests/php/round138_audit_hardening_test.php && \
		php tests/php/round139_audit_hardening_test.php && \
		php tests/php/round140_audit_hardening_test.php && \
		php tests/php/round141_audit_hardening_test.php && \
		php tests/php/round142_audit_hardening_test.php && \
		php tests/php/round143_audit_hardening_test.php && \
		php tests/php/round144_audit_hardening_test.php && \
		php tests/php/round145_audit_hardening_test.php && \
		php tests/php/round146_audit_hardening_test.php && \
		php tests/php/round147_audit_hardening_test.php && \
		php tests/php/round148_audit_hardening_test.php && \
		php tests/php/round149_audit_hardening_test.php && \
		php tests/php/round150_audit_hardening_test.php && \
		php tests/php/round152_quota_test.php && \
		php tests/php/process_test.php

# 只接受「php 文件 && php 文件」；先双向核对，再按同一份清单执行。
# 仅用 Bash 内建命令，保证隔离夹具中 PATH 只有替身 php 时也能检查。
.PHONY: php-test-list
php-test-list: ## 校验并按执行顺序列出默认 PHP 回归（不执行）
php-test: ## PHP 离线回归（首个失败即退出，非 0）
php-test php-test-list:
	@if [[ '$@' == php-test ]] && ! command -v php >/dev/null 2>&1; then \
		echo '缺少 php，无法运行 php-test' >&2; exit 1; \
	fi; \
	read -r -a files <<< '$(filter tests/php/%,$(PHP_TEST_CHAIN))'; \
	chain=''; \
	for f in "$${files[@]}"; do \
		[[ $$f =~ ^tests/php/[a-zA-Z0-9_-]+_test\.php$$ && -f $$f && $$f != tests/php/web_backup_roundtrip_test.php ]] || \
			{ echo "php-test 注册无效：$$f" >&2; exit 1; }; \
		[[ " $$chain " != *" php $$f "* ]] || { echo "php-test 重复注册：$$f" >&2; exit 1; }; \
		chain+="$${chain:+ && }php $$f"; \
	done; \
	[[ -n $$chain && $$chain == '$(strip $(PHP_TEST_CHAIN))' ]] || \
		{ echo 'PHP_TEST_CHAIN 命令格式错误（仅允许 php 文件，以 && 连接）' >&2; exit 1; }; \
	for f in tests/php/*_test.php; do \
		[[ $$f == tests/php/web_backup_roundtrip_test.php ]] && continue; \
		[[ " $$chain " == *" php $$f "* ]] || { echo "php-test 未注册：$$f" >&2; exit 1; }; \
	done; \
	if [[ '$@' == php-test-list ]]; then printf '%s\n' "$${files[@]}"; exit $$?; fi; \
	for f in "$${files[@]}"; do \
		rc=0; \
		if [[ $$f == tests/php/process_test.php ]] && command -v timeout >/dev/null 2>&1; then \
			timeout 60 php "$$f" || rc=$$?; \
		else php "$$f" || rc=$$?; fi; \
		if (( rc != 0 )); then \
			printf 'NP_PHP_FAIL %s exit=%d\n' "$$f" "$$rc" >&2; \
			exit "$$rc"; \
		fi; \
		if [[ $${GITHUB_ACTIONS:-} == true ]]; then printf 'NP_PHP_OK %s\n' "$$f" >&2; fi; \
	done

security: ## 服务器安全体检（只读：安全基线 / BBR / fail2ban / SSH）
	@./security.sh

security-apply: ## 一键安全加固（sysctl + BBR 自动优化 + fail2ban）
	@./security.sh --apply $(ARGS)

security-preset: ## 一键严格防御预设（DDoS/CC 内核基线 + BBR + fail2ban，默认 strict）
	@./security.sh --apply --preset strict $(ARGS)

bbr: ## BBR 自动检测与优化
	@./security.sh --bbr

bbr-revert: ## 回滚 BBR（恢复首次优化前参数）
	@./security.sh --bbr --revert

status: ## 平台聚合状态（人类可读）
	@./np.sh status

reconcile: ## 幂等收敛 cron / 自动更新 / 健康
	@./np.sh reconcile

cdn: ## CDN 运维（make cdn ARGS="status --json"）
	@./cdn.sh $(ARGS)

smoke: ## 静态冒烟（无 Docker 也可跑）
	@tests/smoke.sh --static

smoke-up: ## 真实起容器冒烟（构建 + 健康 + HTTP + SQLite）
	@tests/smoke.sh --up

doctor: ## 只读部署体检（容器 / 端口 / 磁盘 / 备份）
	@tools/doctor.sh

auto-update: ## 立即检查并同步 origin 最新代码
	@./np-auto-update.sh

auto-update-check: ## 只检查是否有更新
	@./np-auto-update.sh --check

auto-update-status: ## 查看自动更新调度与最近结果
	@./np-auto-update.sh --status

auto-update-schedule: ## 安装 / 更新每日定时任务
	@./np-auto-update.sh --install-schedule

site-sync: ## 发布官网静态页到 SITE_SYNC_TARGET（make site-sync ARGS="--check"）
	@./site-sync.sh $(ARGS)

site-sync-check: ## 只检查官网与目标目录差异（不改动文件）
	@./site-sync.sh --check $(ARGS)

site-sync-status: ## 查看最近一次官网发布结果
	@./site-sync.sh --status

test: lint php-test os-test dns-test kangle-test platform-test ui-test security-test smoke ## 完整回归（lint + 全部离线测试 + 静态冒烟）
