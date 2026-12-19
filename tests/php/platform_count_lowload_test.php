<?php
/**
 * 平台状态计数低负载与导入/修复路径参数边界回归（低负载 / 安全 / 可靠性）。
 *
 * 1) crontab/platform_ctl.php::platform_status() 旧实现把 vhost 全行、DNS 全表
 *    domains/records 读进 PHP 只为 count()（status/health 由监控与 reconcile 周期
 *    调用，记录量大时放大内存/IO）；现改 SQL COUNT(*) 聚合（platform_count 容错），
 *    并修正 vhosts.cdn 之前因 listCdnVhost(null) 无过滤恒等于 total 的错误；
 * 2) crontab/cdn_ctl.php::status 的 local_vhosts 同样改 COUNT(*)；
 * 3) admin/control/dns.ctl.php::domainAdd「重建全部 zone」补上无记录空域名
 *    （原只遍历 records.domain，空 zone 域名被漏建）；
 * 4) framework/api/utils.api.php::syncVhost/fixPriv 对 db_host/db_name/port 做
 *    DSN/连接目标白名单校验，syncVhost 输出站点名转义、passwd 写 SQL NULL。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

$GLOBALS['pcl_daocall_calls'] = 0;
$GLOBALS['pcl_daocall_ret'] = 5;

function daocall($mod, $func, $args = array())
{
	$GLOBALS['pcl_daocall_calls']++;

	if ($GLOBALS['pcl_daocall_ret'] === 'throw') {
		throw new RuntimeException('db down');
	}

	return $GLOBALS['pcl_daocall_ret'];
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/utils.api.php';
require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/vhost.dao.php';
require_once $web . '/framework/dao/domains.dao.php';
require_once $web . '/framework/dao/records.dao.php';

$pass = 0;
$fail = 0;
function pcl_check($label, $actual, $expected = true)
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

class PclCountVhostDAO extends VhostDAO
{
	public $last_sql = '';
	public $ret = array('count' => 7);

	public function executex($sql, $type = 'result')
	{
		$this->last_sql = $sql;
		return $this->ret;
	}
}

class PclCountDomainsDAO extends DomainsDAO
{
	public $last_sql = '';
	public $ret = array('count' => 5);

	public function executex($sql, $type = 'result')
	{
		$this->last_sql = $sql;
		return $this->ret;
	}
}

class PclCountRecordsDAO extends RecordsDAO
{
	public $last_sql = '';
	public $ret = array('count' => 9);

	public function executex($sql, $type = 'result')
	{
		$this->last_sql = $sql;
		return $this->ret;
	}
}

/* ── 1. DAO COUNT(*) 聚合方法 ──────────────────────────────────────── */
$vdao = new PclCountVhostDAO();
pcl_check('countCdnVhost 使用单行 COUNT(*) 统计 @ 前缀并返回整数',
	$vdao->countCdnVhost('@') === 7
	&& stripos($vdao->last_sql, 'SELECT COUNT(*)') !== false
	&& strpos($vdao->last_sql, "substr(`name`,0,1)='@'") !== false);
$vdao->ret = false;
pcl_check('countCdnVhost 查询失败返回 0', $vdao->countCdnVhost('@') === 0);

$vdao->ret = array('count' => 3);
$vdao->countCdnVhost("@m1_' OR '1'='1");
pcl_check('countCdnVhost 前缀 daddslashes 转义',
	strpos($vdao->last_sql, "''") !== false
	&& strpos($vdao->last_sql, "' OR '1'='1") === false);

$vdao->ret = array('count' => 4);
pcl_check('countVhostNotCdn 使用 != 统计非 CDN 站点',
	$vdao->countVhostNotCdn('@') === 4
	&& stripos($vdao->last_sql, 'SELECT COUNT(*)') !== false
	&& strpos($vdao->last_sql, "substr(`name`,0,1)!='@'") !== false);
$vdao->ret = false;
pcl_check('countVhostNotCdn 查询失败返回 0', $vdao->countVhostNotCdn('@') === 0);

$ddao = new PclCountDomainsDAO();
pcl_check('domainCount 返回域名总数聚合值', $ddao->domainCount() === 5
	&& stripos($ddao->last_sql, 'SELECT COUNT(*)') !== false);
$ddao->ret = false;
pcl_check('domainCount 查询失败返回 false', $ddao->domainCount() === false);

$rdao = new PclCountRecordsDAO();
pcl_check('recordCount 返回解析记录总数聚合值', $rdao->recordCount() === 9
	&& stripos($rdao->last_sql, 'SELECT COUNT(*)') !== false);
$rdao->ret = false;
pcl_check('recordCount 查询失败返回 false', $rdao->recordCount() === false);

/* ── 2. platform_count() 行为（提取真实函数执行） ──────────────────── */
$pf_src = (string) @file_get_contents($web . '/crontab/platform_ctl.php');
$start = strpos($pf_src, 'function platform_count(');
$fn_ok = false;

if ($start !== false) {
	$open = strpos($pf_src, '{', $start);
	$depth = 0;
	$len = strlen($pf_src);

	for ($i = $open; $i < $len; ++$i) {
		if ($pf_src[$i] === '{') {
			++$depth;
		}
		else if ($pf_src[$i] === '}' && --$depth === 0) {
			eval(substr($pf_src, $start, $i - $start + 1));
			$fn_ok = true;
			break;
		}
	}
}

pcl_check('platform_ctl 定义 platform_count()', $fn_ok && function_exists('platform_count'));

if ($fn_ok) {
	$GLOBALS['pcl_daocall_ret'] = 12;
	pcl_check('platform_count 返回数字聚合结果', platform_count('vhost', 'countVhost') === 12);
	$GLOBALS['pcl_daocall_ret'] = false;
	pcl_check('platform_count 失败/非数字返回 0', platform_count('domains', 'domainCount') === 0);
	$GLOBALS['pcl_daocall_ret'] = 'throw';
	pcl_check('platform_count 异常时返回 0 不崩', platform_count('vhost', 'countVhost') === 0);
}

/* ── 3. UtilsAPI 导入/修复参数边界 ────────────────────────────────── */
$utils = new UtilsAPI();
$GLOBALS['pcl_daocall_calls'] = 0;
$GLOBALS['pcl_daocall_ret'] = true;

pcl_check('syncVhost 拒绝注入 DSN 的 db_host 且不查库',
	$utils->syncVhost('bad;dbname=evil', 'u', 'p', 'db', 'user') === false
	&& $GLOBALS['pcl_daocall_calls'] === 0);
pcl_check('syncVhost 拒绝 socket 路径/空白 host/bad dbname/越界端口',
	$utils->syncVhost('/var/run/mysqld.sock', 'u', 'p', 'db', 'user') === false
	&& $utils->syncVhost('1.2.3.4 foo', 'u', 'p', 'db', 'user') === false
	&& $utils->syncVhost('127.0.0.1', 'u', 'p', 'db;unix_socket=/tmp/x', 'user') === false
	&& $utils->syncVhost('127.0.0.1', 'u', 'p', 'db', 'user', '99999') === false
	&& $GLOBALS['pcl_daocall_calls'] === 0);

pcl_check('fixPriv 拒绝非法 db_host（连接目标注入）',
	$utils->fixPriv('evil;host', 'user', 'old', 'new') === false
	&& $utils->fixPriv('/tmp/sock', 'user', 'old', 'new') === false);

$utils_src = (string) @file_get_contents($web . '/framework/api/utils.api.php');
pcl_check('utils.api syncVhost 写 SQL NULL 且输出站点名 HTML 转义',
	strpos($utils_src, '$pdo->quote($name) . \',NULL,\' . $pdo->quote($doc_root)') !== false
	&& strpos($utils_src, '$safe_name = htmlspecialchars(is_scalar($name) ? strval($name) : \'\', ENT_QUOTES, \'UTF-8\');') !== false
	&& strpos($utils_src, "echo \$safe_name;") !== false);

/* ── 4. 源码接线断言 ───────────────────────────────────────────────── */
$cdn_src = (string) @file_get_contents($web . '/crontab/cdn_ctl.php');
$adns_src = (string) @file_get_contents($web . '/admin/control/dns.ctl.php');

pcl_check('platform_status 全部改为 SQL COUNT 聚合（不再全表读取）',
	strpos($pf_src, "platform_count('vhost', 'countVhost')") !== false
	&& strpos($pf_src, "platform_count('vhost', 'countCdnVhost', array('@'))") !== false
	&& strpos($pf_src, "platform_count('domains', 'domainCount')") !== false
	&& strpos($pf_src, "platform_count('records', 'recordCount')") !== false
	&& strpos($pf_src, "platform_rows('vhost', 'listVhost'") === false
	&& strpos($pf_src, "platform_rows('vhost', 'listCdnVhost'") === false
	&& strpos($pf_src, "platform_rows('domains', 'domainList'") === false
	&& strpos($pf_src, "platform_rows('records', 'recordList'") === false
	&& strpos($pf_src, "'total' => \$vhost_total, 'cdn' => \$cdn_vhost_total") !== false);

pcl_check('cdn_ctl status 用 countVhostNotCdn 替代 listVhostNotcdn',
	strpos($cdn_src, "daocall('vhost', 'countVhostNotCdn', array('@'))") !== false
	&& strpos($cdn_src, "'local_vhosts' => \$local_vhosts") !== false
	&& strpos($cdn_src, 'listVhostNotcdn') === false);

pcl_check('admin dns.ctl 重建全部 zone 并入 domains 表（覆盖空记录域名）',
	strpos($adns_src, "daocall('domains', 'domainList', array(null, array('name')))") !== false
	&& strpos($adns_src, '没有任何解析记录的空域名') !== false
	&& strpos($adns_src, '重建完成') !== false);

printf("\nPHP platform_count_lowload_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
