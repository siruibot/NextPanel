<?php
/**
 * 高频 AJAX 轮询 / 慢动作接口的会话锁释放回归（高并发）。
 *
 * 这些接口被前端定时轮询（1s-5s 一次）或同步等待远端响应，且只读取会话做鉴权，
 * 之后不再写会话；若一直持有文件会话的独占锁，同一浏览器的其它标签页/请求都会
 * 被串行阻塞。必须在慢调用之前释放锁：
 *   - vhost capability::capabilityGet (5s)
 *   - vhost shell::query (2s，长任务执行期间)
 *   - vhost webapp::ajaxCheckAppinstall (2-3s，卸载/安装状态)
 *   - admin migrate::whmQuery (1s，迁移任务执行期间)
 *   - admin health::testOne / checkNow（探测目标 / 全量探测，受超时约束）
 *   - admin backupremote::testRemote（远端存储连通测试，含网络等待）
 *   - admin host::setSshPort / toggleSsh / changeRootPassword（宿主命令，可含镜像拉取）
 *   - admin docker::start / stop / restart（容器操作，受 300s 超时约束）
 *   - admin slave::checkSlave（远端 DNS 连通测试）
 *   - admin certdeploy::runNow（立即跑一轮证书分发）
 *   - admin manynode::testNode / sync / syncAll / syncRegion / checkVersions /
 *     upgradeNodes / upgradeNode / checkResolution（多节点网络同步与解析检查）
 *   - admin nodes::testDnsdun / checkEnt / ajaxCheckNode / reboot（远端检测/重启）
 *     admin security::ssl、vhost admin::resync（重载/重同步）
 *     vhost index::rebootProcess、webapp::uninstall / ajaxInstall、domain::add / del
 *     admin migrate::migrateWeb / migrateSql / migrateWebRestore / migrateSqlRestore /
 *     migrateWebWget / migrateSqlWget / migrateComplete（跨机迁移远端调用）
 *   - admin acmessl::dnsconfigTest / dnsList / dnsRecordDel / apply / renew / remove /
 *     applyToVhost（外部 DNS/CA 请求与证书部署）
 *   - admin backup::restore / testFtp / check_mysql、restore::restoreForm（FTP/MySQL 网络等待）
 *   - admin views::viewsSync、bind::bindInit / bindInstall / init（BIND 配置与重建）
 *   - admin nodes::editForm（WHM 磁盘探测最长 10s）、index::main（首页巡检/WHM）
 *   - admin docker::pageList、host::index（容器列表与宿主 SSH 状态）
 *   - admin record::domainDig、servers::dig（dig 子进程）
 *   - vhost webapp::browse / install step=0（WHM 域名信息）
 *   - admin access::readFile（按关键词重建访问链）、certdeploy::retry（同步推送证书）、
 *     notify::testSend（远端通知）、vhostproduct::ajaxListSubTemplete / ajaxListTemplete
 *     （节点模板列表 WHM 5s）
 *   - vhost connection::connectionGet（WHM 连接信息）、phpset::phpset / edit / reset
 *     （fpm 容器探测最长 10s、重启最长 30s）、webftp::upsave / rm / parse / compress /
 *     decompress（大文件/大目录/节点打包）、ssl::sslForm / ssl（check_ssl/重载引擎）
 *
 * 特例：webapp::ajaxCheckDownload 在下载期间每 2 秒轮询、单次远程查询最长 10 秒，
 * 必须在远程查询前释放会话锁避免阻塞同浏览器其它请求；完成时短暂重开会话清理
 * 下载标记后立即关闭，因此不能简单按「不释放」处理。
 * webapp::install step>=1 现改为远程调用前释放会话锁、写入下载标记前重开并写后关闭；
 * step=0 仅渲染表单，直接整体释放。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

function polling_extract_body($src, $method)
{
	$needle = 'function ' . $method . '(';
	$pos = strpos($src, $needle);
	if ($pos === false) {
		return null;
	}
	$start = strpos($src, '{', $pos);
	if ($start === false) {
		return null;
	}
	$depth = 0;
	$len = strlen($src);
	for ($i = $start; $i < $len; $i++) {
		if ($src[$i] === '{') {
			$depth++;
		}
		else if ($src[$i] === '}') {
			$depth--;
			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}
	return null;
}

$cases = array(
	array('vhost/control/capability.ctl.php', 'capabilityGet', '$this->whm->call'),
	array('vhost/control/shell.ctl.php', 'query', "apicall('shell'"),
	array('vhost/control/shell.ctl.php', 'wget', '$this->whmshell('),
	array('vhost/control/webapp.ctl.php', 'ajaxCheckAppinstall', '$whm->call'),
	array('admin/control/migrate.ctl.php', 'whmQuery', '$this->callWhm'),
	array('admin/control/health.ctl.php', 'testOne', "apicall('healthprobe', 'checkTarget'"),
	array('admin/control/health.ctl.php', 'checkNow', "apicall('healthprobe', 'run'"),
	array('admin/control/backupremote.ctl.php', 'testRemote', "apicall('remotestorage', 'testRemote'"),
	array('admin/control/host.ctl.php', 'setSshPort', "apicall('host', 'setSshPort'"),
	array('admin/control/host.ctl.php', 'toggleSsh', "apicall('host', 'setSshEnabled'"),
	array('admin/control/host.ctl.php', 'changeRootPassword', "apicall('host', 'changeRootPassword'"),
	array('admin/control/docker.ctl.php', 'start', "apicall('docker', 'startContainer'"),
	array('admin/control/docker.ctl.php', 'stop', "apicall('docker', 'stopContainer'"),
	array('admin/control/docker.ctl.php', 'restart', "apicall('docker', 'restartContainer'"),
	array('admin/control/slave.ctl.php', 'checkSlave', "apicall('dnssync', 'test_dns'"),
	array('admin/control/certdeploy.ctl.php', 'runNow', "apicall('certtask', 'runOnce'"),
	array('admin/control/manynode.ctl.php', 'testNode', "apicall('cdn', 'test_node'"),
	array('admin/control/manynode.ctl.php', 'sync', "apicall('cdnPrimary', 'sync_node'"),
	array('admin/control/manynode.ctl.php', 'syncAll', "apicall('cdnPrimary', 'sync_all'"),
	array('admin/control/manynode.ctl.php', 'syncRegion', "apicall('cdnPrimary', 'sync_region'"),
	array('admin/control/manynode.ctl.php', 'checkVersions', "apicall('cdnPrimary', 'check_versions'"),
	array('admin/control/manynode.ctl.php', 'upgradeNodes', "apicall('cdnPrimary', 'upgrade_nodes'"),
	array('admin/control/manynode.ctl.php', 'upgradeNode', "apicall('cdnPrimary', 'upgrade_node'"),
	array('admin/control/manynode.ctl.php', 'checkResolution', 'resolveHostIps($host)'),
	array('admin/control/nodes.ctl.php', 'testDnsdun', "apicall('record', 'test'"),
	array('admin/control/nodes.ctl.php', 'checkEnt', "apicall('access', 'checkEntAccess'"),
	array('admin/control/nodes.ctl.php', 'ajaxCheckNode', "apicall('nodes', 'checkNode'"),
	array('admin/control/nodes.ctl.php', 'reboot', "apicall('nodes', 'reboot'"),
	array('admin/control/security.ctl.php', 'ssl', "apicall('nodes', 'reboot'"),
	array('admin/control/vhost.ctl.php', 'resync', "apicall('vhost', 'resync'"),
	array('vhost/control/index.ctl.php', 'rebootProcess', "apicall('vhost', 'rebootProcess'"),
	array('vhost/control/webapp.ctl.php', 'uninstall', "WhmCall('webapp.whm', 'uninstall'"),
	array('vhost/control/webapp.ctl.php', 'ajaxInstall', "WhmCall('webapp.whm', 'install'"),
	array('vhost/control/domain.ctl.php', 'add', '$this->addOneRow('),
	array('vhost/control/domain.ctl.php', 'addBatch', '$this->addOneRow('),
	array('vhost/control/domain.ctl.php', 'del', "apicall('record', 'delDnsdunRecord'"),
	array('admin/control/migrate.ctl.php', 'migrateWeb', "\$this->callWhm('migrate_domain'"),
	array('admin/control/migrate.ctl.php', 'migrateSql', "\$this->callWhm('migrate_hello_vh_sql'"),
	array('admin/control/migrate.ctl.php', 'migrateWebRestore', "apicall('shell', 'whmshell'"),
	array('admin/control/migrate.ctl.php', 'migrateSqlRestore', "apicall('shell', 'whmshell'"),
	array('admin/control/migrate.ctl.php', 'migrateWebWget', "\$this->migrateWget(\$vh, WEB_FILE_EXT)"),
	array('admin/control/migrate.ctl.php', 'migrateSqlWget', "\$this->migrateWget(\$vh, MYSQL_FILE_EXT)"),
	array('admin/control/migrate.ctl.php', 'migrateComplete', "\$this->callWhm('migrate_complete'"),
	array('admin/control/acmessl.ctl.php', 'dnsconfigTest', "apicall('dnsapi', 'testCredential'"),
	array('admin/control/acmessl.ctl.php', 'dnsList', "apicall('dnsapi', 'listRecords'"),
	array('admin/control/acmessl.ctl.php', 'dnsRecordDel', "apicall('dnsapi', 'deleteRecord'"),
	array('admin/control/acmessl.ctl.php', 'apply', "apicall('acmethrottle', 'guard'"),
	array('admin/control/acmessl.ctl.php', 'renew', "apicall('acmethrottle', 'guard'"),
	array('admin/control/acmessl.ctl.php', 'remove', '$this->execAcme('),
	array('admin/control/acmessl.ctl.php', 'applyToVhost', '$this->deployCertToVhost('),
	array('admin/control/backup.ctl.php', 'restore', "apicall('restore', 'listFtpDirFile'"),
	array('admin/control/backup.ctl.php', 'testFtp', 'ftp_connect($host'),
	array('admin/control/backup.ctl.php', 'check_mysql', 'new PDO($dsn'),
	array('admin/control/restore.ctl.php', 'restoreForm', "apicall('restore', 'listFtpDirFile'"),
	array('admin/control/views.ctl.php', 'viewsSync', "apicall('dnssync', 'syncViewAndIp'"),
	array('admin/control/bind.ctl.php', 'bindInit', "apicall('bind', 'bindInit'"),
	array('admin/control/bind.ctl.php', 'bindInstall', '@exec($cmd, $out, $code)'),
	array('admin/control/bind.ctl.php', 'init', "apicall('bind', 'rundViewKey'"),
	array('admin/control/nodes.ctl.php', 'editForm', '$whm->call($whmCall, 10)'),
	array('vhost/control/webapp.ctl.php', 'browse', "apicall('webapp', 'getDomainInfo'"),
	array('vhost/control/webapp.ctl.php', 'install', "apicall('webapp', 'getDomainInfo'"),
	array('admin/control/record.ctl.php', 'domainDig', "apicall('bind', 'domainDig'"),
	array('admin/control/servers.ctl.php', 'dig', "apicall('bind', 'domainDig'"),
	array('admin/control/docker.ctl.php', 'pageList', "apicall('docker', 'listContainers'"),
	array('admin/control/host.ctl.php', 'index', "apicall('host', 'getSshPort'"),
	array('admin/control/index.ctl.php', 'main', "apicall('nodes', 'getKangleInfo'"),
	array('admin/control/index.ctl.php', 'getSysInfo', '$sysinfo = sys_info()'),
	array('admin/control/index.ctl.php', 'checkBind', "apicall('bind', 'checkBind'"),
	array('admin/control/access.ctl.php', 'readFile', '$this->filterr()'),
	array('admin/control/certdeploy.ctl.php', 'retry', "apicall('certtask', 'manualRetry'"),
	array('admin/control/notify.ctl.php', 'testSend', "apicall('notify', 'testSend'"),
	array('admin/control/vhostproduct.ctl.php', 'ajaxListSubTemplete', "apicall('nodes', 'listSubTemplete'"),
	array('admin/control/vhostproduct.ctl.php', 'ajaxListTemplete', "apicall('nodes', 'listTemplete'"),
	array('vhost/control/connection.ctl.php', 'connectionGet', '$whm->call($whmCall)'),
	array('vhost/control/phpset.ctl.php', 'phpset', '$this->parse_php_ini()'),
	array('vhost/control/phpset.ctl.php', 'edit', '$this->parse_php_ini()'),
	array('vhost/control/phpset.ctl.php', 'reset', '$this->restartFpmContainer('),
	array('vhost/control/webftp.ctl.php', 'upsave', "my_copy_upfile(\$file['tmp_name'], \$dest)"),
	array('vhost/control/webftp.ctl.php', 'rm', 'myrmdir($filename'),
	array('vhost/control/webftp.ctl.php', 'parse', 'mycopydir($oldfile'),
	array('vhost/control/webftp.ctl.php', 'compress', "\$this->whmopfile('compress'"),
	array('vhost/control/webftp.ctl.php', 'decompress', "\$this->whmopfile('decompress'"),
	array('vhost/control/ssl.ctl.php', 'sslForm', "apicall('vhost', 'check_ssl'"),
	array('vhost/control/ssl.ctl.php', 'ssl', "apicall('vhost', 'noticeChange'"),
	array('admin/control/filemanager.ctl.php', 'upload', "apicall('filemanager', 'upload'"),
	array('admin/control/filemanager.ctl.php', 'copy', "apicall('filemanager', 'copy'"),
	array('admin/control/filemanager.ctl.php', 'delete', "apicall('filemanager', 'delete'"),
	array('admin/control/filemanager.ctl.php', 'batchDelete', "apicall('filemanager', 'batchDelete'"),
	array('admin/control/filemanager.ctl.php', 'compress', "apicall('filemanager', 'compress'"),
	array('admin/control/filemanager.ctl.php', 'extract', "apicall('filemanager', 'extract'"),
	array('admin/control/func.ctl.php', 'syncVhost', "apicall('utils', 'syncVhost'"),
	array('admin/control/access.ctl.php', 'addfilter', '$this->filterr()'),
	array('vhost/control/cacheclean.ctl.php', 'cacheclean', "apicall('vhost', 'cleanCache'"),
	array('vhost/control/ssl.ctl.php', 'sslRewrite', '$this->access->findChain('),
	array('vhost/control/ssl.ctl.php', 'domainSsl', "apicall('vhost', 'noticeChange'"),
	array('vhost/control/ssl.ctl.php', 'domainSslRewrite', '$this->access->findChain('),
	array('vhost/control/ssl.ctl.php', 'http2', "apicall('vhost', 'noticeChange'"),
	array('admin/control/vhost.ctl.php', 'randPassword', "apicall('vhost', 'changePassword'"),
	array('admin/control/vhost.ctl.php', 'randDbPassword', '$db->password('),
	array('vhost/control/index.ctl.php', 'refreshDbUsed', "apicall('nodes', 'makeDbProduct'"),
	array('vhost/control/webftp.ctl.php', 'readonly', '$this->getphyfile($file)'),
	array('vhost/control/webftp.ctl.php', 'fileaccess', '$fa = new FileAccess()'),
	array('vhost/control/webftp.ctl.php', 'syncaccess', '$fa->sync()'),
	array('admin/control/product.ctl.php', 'syncProductAllVhost', "daocall('vhost', 'updateVhost'"),
	array('vhost/control/certledger.ctl.php', 'list', '$this->syncLiveCerts($vhost)'),
	array('vhost/control/http3.ctl.php', 'save', "apicall('http3', 'supportsHttp3'"),
	array('vhost/control/http3.ctl.php', 'recheck', "apicall('http3', 'supportsHttp3'"),
	array('vhost/control/webwaf.ctl.php', 'recheck', "apicall('webwaf', 'probe', array(true))"),
	array('vhost/control/webwaf.ctl.php', 'webwafSwitch', "apicall('access', 'checkAccess'"),
	array('vhost/control/geoip.ctl.php', 'checkSource', '$this->status($refresh)'),
	array('vhost/control/hsts.ctl.php', 'setHsts', "apicall('hsts', 'checkSslPort'"),
	array('vhost/control/hsts.ctl.php', 'setDomainHsts', "apicall('hsts', 'checkDomainOwned'"),
	array('admin/control/manynode.ctl.php', 'add', "apicall('cdnPrimary', 'sync_node'"),
	array('admin/control/dns.ctl.php', 'domainAdd', "apicall('bind', 'domainAdd'"),
	array('admin/control/dnsdomain.ctl.php', 'domainAdd', "apicall('domain', 'domainAdd'"),
	array('admin/control/dnsdomain.ctl.php', 'domainInit', "apicall('bind', 'writeZoneFile'"),
	array('admin/control/dnsdomain.ctl.php', 'domainDel', "apicall('domain', 'domainDel'"),
	array('admin/control/vhostproduct.ctl.php', 'refreshTemplete', "apicall('whm', 'refreshTemplete'"),
	array('admin/control/record.ctl.php', 'recordDel', "apicall('record', 'recordDel'"),
	array('admin/control/servers.ctl.php', 'serverUpdate', "apicall('server', 'serverUpdate'"),
	array('admin/control/servers.ctl.php', 'serverDel', "apicall('server', 'serverDel'"),
	array('vhost/control/cron.ctl.php', 'add', "apicall('cron', 'add'"),
	array('vhost/control/cron.ctl.php', 'del', "apicall('cron', 'del'"),
	array('vhost/control/cron.ctl.php', 'sync', "apicall('cron', 'sync'"),
	array('admin/control/func.ctl.php', 'changeLoghandle', "apicall('vhost', 'updateAll'"),
	array('admin/control/func.ctl.php', 'changeFtp', "apicall('vhost', 'updateAll'"),
	array('admin/control/func.ctl.php', 'changeFtpConnect', "apicall('vhost', 'updateAll'"),
	array('admin/control/func.ctl.php', 'changeFtpusl', "apicall('vhost', 'updateAll'"),
	array('admin/control/func.ctl.php', 'changeFtpdsl', "apicall('vhost', 'updateAll'"),
	array('admin/control/func.ctl.php', 'changeHtaccess', "apicall('vhost', 'updateAll'"),
	array('admin/control/func.ctl.php', 'resetCrontab', "apicall('cron', 'system_del'"),
	array('admin/control/func.ctl.php', 'delSmartyCache', "apicall('utils', 'delTempleteFile'"),
	array('admin/control/product.ctl.php', 'sell', "apicall('vhost', 'addVhost'"),
	array('admin/control/product.ctl.php', 'syncCdn', 'notice_cdn_changed('),
	array('admin/control/product.ctl.php', 'test', "apicall('shell', 'check_flow'"),
	array('admin/control/manynode.ctl.php', 'syncDelNodeCdn', "apicall('cdn', 'del_node'"),
	array('admin/control/manynode.ctl.php', 'del', "apicall('cdn', 'del_node'"),
	array('admin/control/slave.ctl.php', 'slaveUpdate', "apicall('slave', 'slaveUpdate'"),
	array('admin/control/vhost.ctl.php', 'del', "apicall('vhost', 'del'"),
	array('admin/control/vhost.ctl.php', 'setStatus', "apicall('vhost', 'changeStatus'"),
	array('admin/control/nodes.ctl.php', 'edit', "apicall('utils', 'fixPriv'"),
	array('vhost/control/httpauth.ctl.php', 'add', "apicall('httpauth', 'add'"),
	array('vhost/control/httpauth.ctl.php', 'del', "apicall('httpauth', 'del'"),
	array('vhost/control/httpauth.ctl.php', 'changePassword', "apicall('httpauth', 'changePassword'"),
	array('vhost/control/httpauth.ctl.php', 'sync', "apicall('httpauth', 'sync'"),
	array('vhost/control/anticc.ctl.php', 'anticcAdd', "apicall('access', 'checkAccess'"),
	array('vhost/control/anticc.ctl.php', 'anticcCheckOn', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/anticc.ctl.php', 'anticcDel', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/antisql.ctl.php', 'antisqlAdd', "apicall('access', 'checkAccess'"),
	array('vhost/control/antisql.ctl.php', 'antisqlDel', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/antisql.ctl.php', 'antisqlCheckOn', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/antiupload.ctl.php', 'antiuploadAdd', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/antiupload.ctl.php', 'antiuploadEmpty', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/antiupload.ctl.php', 'antiuploadStart', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'switchIp', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'addBanip', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'addBanipBatch', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'delBanip', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'delBanipAll', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'switchUrl', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'addBanurl', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'delBanurl', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/banip.ctl.php', 'delBanurlAll', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/cache.ctl.php', 'cacheAdd', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/cache.ctl.php', 'cacheCheckOn', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/cache.ctl.php', 'cacheDel', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/cdn.ctl.php', 'switchIp', "new Access"),
	array('vhost/control/cdn.ctl.php', 'addBanip', "new Access"),
	array('vhost/control/cdn.ctl.php', 'delBanip', "new Access"),
	array('vhost/control/geoip.ctl.php', 'switchGeo', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/geoip.ctl.php', 'addRegion', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/geoip.ctl.php', 'addPreset', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/geoip.ctl.php', 'delRegion', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/geoip.ctl.php', 'delRegionAll', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/indexfile.ctl.php', 'indexfileAdd', "apicall('vhost', 'addInfo'"),
	array('vhost/control/indexfile.ctl.php', 'indexfileDel', "apicall('vhost', 'delInfo'"),
	array('vhost/control/info.ctl.php', 'addErrorPage', "apicall('vhost', 'addInfo'"),
	array('vhost/control/info.ctl.php', 'delErrorPage', "apicall('vhost', 'delInfo'"),
	array('vhost/control/mime.ctl.php', 'mimeAdd', "apicall('vhost', 'addInfo'"),
	array('vhost/control/mime.ctl.php', 'mimeDel', "apicall('vhost', 'delInfo'"),
	array('vhost/control/mime.ctl.php', 'mimeUpdate', "apicall('vhost', 'updateInfo'"),
	array('vhost/control/phpset.ctl.php', 'change', "apicall('vhost', 'updateInfo'"),
	array('vhost/control/protection.ctl.php', 'delPath', "new Access"),
	array('vhost/control/protection.ctl.php', 'addPath', "new Access"),
	array('vhost/control/protection.ctl.php', 'emptyAllSettin', "new Access"),
	array('vhost/control/protection.ctl.php', 'startHotlinking', "new Access"),
	array('vhost/control/realip.ctl.php', 'save', "apicall('access', 'checkAccess'"),
	array('vhost/control/response.ctl.php', 'addGzip', "new Access"),
	array('vhost/control/response.ctl.php', 'delGzip', "new Access"),
	array('vhost/control/rewrite.ctl.php', 'rewriteAdd', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/rewrite.ctl.php', 'rewriteDel', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/rewrite.ctl.php', 'rewriteCheckOn', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/speed.ctl.php', 'speedAdd', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/speed.ctl.php', 'speedDel', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/speed.ctl.php', 'speedCheckOn', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/ssi.ctl.php', 'add', "apicall('vhost', 'addInfo'"),
	array('vhost/control/ssi.ctl.php', 'del', "apicall('vhost', 'delInfo'"),
	array('vhost/control/whitelist.ctl.php', 'switchIp', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'addBanip', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'addBanipBatch', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'delBanip', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'delBanipAll', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'switchUrl', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'addBanurl', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'delBanurl', "apicall('vhost', 'updateVhostSyncseq'"),
	array('vhost/control/whitelist.ctl.php', 'delBanurlAll', "apicall('vhost', 'updateVhostSyncseq'"),
	array('admin/control/access.ctl.php', 'emptyFilter', "new Access"),
	array('admin/control/access.ctl.php', 'startFilter', "new Access"),
	array('admin/control/access.ctl.php', 'addip', "new Access"),
	array('admin/control/access.ctl.php', 'delip', "new Access"),
	array('admin/control/hostcdn.ctl.php', 'addHostcdn', "new Access"),
	array('admin/control/hostcdn.ctl.php', 'delHostcdn', "new Access"),
	array('admin/control/response.ctl.php', 'addGzip', "new Access"),
	array('admin/control/response.ctl.php', 'delGzip', "new Access"),
	array('admin/control/security.ctl.php', 'applyCdnPreset', "apicall('cdnpreset', 'apply'"),
	array('admin/control/security.ctl.php', 'applyDnsPreset', "apicall('dnspreset', 'apply'"),
	array('admin/control/security.ctl.php', 'applyFullPreset', "apicall('secpreset', 'applyAll'"),
	array('admin/control/security.ctl.php', 'toggleAutoPatch', "apicall('host', 'setAutoPatch'"),
	array('vhost/control/index.ctl.php', 'dbadmin', 'ensurePmaSso'),
	array('vhost/control/index.ctl.php', 'phpset', "apicall('vhost', 'updateInfo'"),
	array('vhost/control/index.ctl.php', 'changeSubtemplete', "apicall('vhost', 'changeSubtemplete'"),
	array('vhost/control/index.ctl.php', 'ftp', "daocall('vhost', 'updateFtp'"),
	array('vhost/control/tplenv.ctl.php', 'setEnv', "apicall('tplenv', 'setEnv'"),
	array('vhost/control/shell.ctl.php', 'mysqldumpout', '$this->whmshell('),
	array('vhost/control/shell.ctl.php', 'remotemysqldumpin', '$this->whmshell('),
	array('vhost/control/shell.ctl.php', 'mysqldumpin', '$this->whmshell('),
	array('vhost/control/shell.ctl.php', 'bakupweb', '$this->whmshell('),
	array('vhost/control/shell.ctl.php', 'restoreweb', '$this->whmshell('),
	array('admin/control/session.ctl.php', 'changePassword', "apicall('nodes', 'changeAdminInfo'"),
	array('admin/control/index.ctl.php', 'rebootSystem', "apicall('utils', 'reboot_system'"),
);

$pass = 0;
$fail = 0;
function polling_check($label, $actual, $expected = true)
{
	global $pass, $fail;
	if ($actual === $expected) {
		++$pass;
		echo "[PASS] $label\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . ' expected=' . var_export($expected, true)
			. ' actual=' . var_export($actual, true) . "\n";
	}
}

foreach ($cases as $case) {
	list($rel, $method, $slow_marker) = $case;
	$src = (string) @file_get_contents($web . '/' . $rel);
	$body = polling_extract_body($src, $method);

	$has_release = $body !== null && strpos($body, 'ep_session_release_lock()') !== false;
	$release_pos = $has_release ? strpos($body, 'ep_session_release_lock()') : -1;
	$slow_pos = ($body !== null) ? strpos($body, $slow_marker) : false;

	polling_check($rel . '::' . $method . ' 调用 ep_session_release_lock()', $has_release);
	polling_check($rel . '::' . $method . ' 在慢调用之前释放会话锁',
		$release_pos !== -1 && $slow_pos !== false && $release_pos < $slow_pos);
}

$dl_src = (string) @file_get_contents($web . '/vhost/control/webapp.ctl.php');
$dl_body = polling_extract_body($dl_src, 'ajaxCheckDownload');
$dl_rel = $dl_body !== null ? strpos($dl_body, 'ep_session_release_lock()') : false;
$dl_call = $dl_body !== null ? strpos($dl_body, "new WhmCall('shell.whm', 'query')") : false;
$dl_reopen = $dl_body !== null ? strpos($dl_body, "if (function_exists('ep_session_start') && ep_session_start()) {") : false;
$dl_close = $dl_body !== null ? strpos($dl_body, 'session_write_close();') : false;
polling_check('webapp::ajaxCheckDownload 远程查询前释放锁、完成后短暂重开会话清理下载标记',
	$dl_body !== null && $dl_rel !== false && $dl_call !== false && $dl_rel < $dl_call
	&& strpos($dl_body, 'ep_session_release_lock()') !== false
	&& $dl_reopen !== false && $dl_close !== false);

$inst_body = polling_extract_body($dl_src, 'install');
$inst_post = $inst_body !== null ? strpos($inst_body, '$this->require_post()') : false;
$inst_rel = $inst_body !== null ? strpos($inst_body, 'ep_session_release_lock()') : false;
$inst_get = $inst_body !== null ? strpos($inst_body, "apicall('vhost', 'getNode'") : false;
$inst_reopen = $inst_body !== null ? strpos($inst_body, "function_exists('ep_session_start') && ep_session_start()") : false;
$inst_write = $inst_body !== null ? strpos($inst_body, "\$_SESSION['webapp_download'][getRole('vhost')") : false;
$inst_close = $inst_body !== null ? strpos($inst_body, 'session_write_close();') : false;
polling_check('webapp::install step>=1 远程调用前释放锁、写下载标记前重开会话并写后关闭',
	$inst_body !== null && $inst_post !== false && $inst_rel !== false && $inst_get !== false
	&& $inst_rel < $inst_get && $inst_reopen !== false && $inst_write !== false
	&& $inst_reopen < $inst_write && $inst_close !== false && $inst_write < $inst_close);

$acme_src = (string) @file_get_contents($web . '/admin/control/acmessl.ctl.php');
$test_body = polling_extract_body($acme_src, 'dnsconfigTest');
$post_pos = $test_body !== null ? strpos($test_body, 'require_post()') : false;
$probe_pos = $test_body !== null ? strpos($test_body, "apicall('dnsapi', 'testCredential'") : false;
polling_check('acmessl::dnsconfigTest 强制 POST（防 GET CSRF 触发外部 DNS 探测）',
	$post_pos !== false);
polling_check('acmessl::dnsconfigTest 先 require_post 再发外部请求',
	$post_pos !== false && $probe_pos !== false && $post_pos < $probe_pos);

printf("\nPHP polling_session_lock_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
