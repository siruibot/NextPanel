<?php
/**
 * 节点配置模板注入防护 + 首页数据库巡检缓存回归（安全性 / 可用性 / 低负载）。
 *
 * 1) node_cfg.dev 会进入 kangle XML 属性、linxftp.conf 与 db_config.php 生成的
 *    SQL：原实现只判非空，引号/换行/尖括号可破坏配置甚至注入 PHP/配置行。
 *    新增 ep_node_dev_normalize() 并让保存入口与生成入口统一收敛。
 * 2) db_config.conf 的 PHP 单引号字面量（db host/user/passwd/dbname、skey）与
 *    双引号 SQL 内的 dev 原先原样插值，凭据含引号/反斜杠会破坏生成的 PHP。
 *    模板改用预转义变量（db_php/skey_php/dev_php），linxftp 用的 db 字段剔除换行。
 * 3) 首页每次加载都执行 PRAGMA integrity_check(1)：增加 60 秒私有缓存减少扫库。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');

$pass = 0;
$fail = 0;
function ncg_check($label, $actual, $expected = true)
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

$fn = '';
$start = strpos($runtime, 'function ep_node_dev_normalize(');

if ($start !== false) {
	$open = strpos($runtime, '{', $start);

	if ($open !== false) {
		$depth = 0;
		$len = strlen($runtime);

		for ($i = $open; $i < $len; ++$i) {
			if ($runtime[$i] === '{') {
				++$depth;
			}
			else if ($runtime[$i] === '}') {
				--$depth;

				if ($depth === 0) {
					$fn = substr($runtime, $start, $i - $start + 1);
					break;
				}
			}
		}
	}
}

ncg_check('runtime 定义 ep_node_dev_normalize()', $fn !== '');

if ($fn !== '') {
	eval($fn);
	ncg_check('Linux 站点根 /home/ftp/ 保留', ep_node_dev_normalize('/home/ftp/') === '/home/ftp/');
	ncg_check('Windows 盘符 C:/www/ 保留', ep_node_dev_normalize('C:/www/') === 'C:/www/');
	ncg_check('Windows 反斜杠路径保留', ep_node_dev_normalize('C:\\www\\') === 'C:\\www\\');
	ncg_check('含空格路径保留', ep_node_dev_normalize('/var/www site/') === '/var/www site/');
	ncg_check('空值/数组返回空串', ep_node_dev_normalize('') === '' && ep_node_dev_normalize(array('x')) === '');
	ncg_check('引号/尖括号被拒',
		ep_node_dev_normalize("a'b") === '' && ep_node_dev_normalize('a"b') === ''
		&& ep_node_dev_normalize('a<b') === '' && ep_node_dev_normalize('a>b') === '' && ep_node_dev_normalize('a&b') === '');
	ncg_check('换行/分号/命令替换被拒',
		ep_node_dev_normalize("a\nb") === '' && ep_node_dev_normalize('a;b') === ''
		&& ep_node_dev_normalize('$(id)') === '' && ep_node_dev_normalize('a`id`') === '');
	ncg_check('.. 穿越与超长值被拒',
		ep_node_dev_normalize('/home/ftp/../..') === '' && ep_node_dev_normalize(str_repeat('a', 256)) === '');
}

$nodesCtl = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
$nodesApi = (string) @file_get_contents($web . '/framework/api/nodes.api.php');
$dbTpl = (string) @file_get_contents($web . '/admin/template_config/db_config.conf');
$indexCtl = (string) @file_get_contents($web . '/admin/control/index.ctl.php');

ncg_check('nodes.ctl 保存 dev 前归一化并写回归一化值',
	strpos($nodesCtl, "ep_node_dev_normalize(ep_request_str('dev'))") !== false
	&& strpos($nodesCtl, "\$GLOBALS['node_cfg'][\$name]['dev'] = \$dev;") !== false
	&& strpos($nodesCtl, "\$GLOBALS['node_cfg'][\$name]['dev'] = ep_request_str('dev');") === false);
ncg_check('nodes.api 模板生成前转义 PHP 字面量并收敛 dev/logs_day/db',
	strpos($nodesApi, '$php_escape = function ($v)') !== false
	&& strpos($nodesApi, "\$tpl->assign('skey_php', \$php_escape(\$skey_val))") !== false
	&& strpos($nodesApi, "\$tpl->assign('db_php', \$db_php)") !== false
	&& strpos($nodesApi, "\$tpl->assign('dev_php', \$php_escape(\$dev_safe))") !== false
	&& strpos($nodesApi, "\$setting['logs_day'] = intval(") !== false
	&& strpos($nodesApi, "ep_node_dev_normalize(isset(\$node_cfg['dev'])") !== false
	&& strpos($nodesApi, "str_replace(array(\"\\r\", \"\\n\", \"\\0\"), ''") !== false);
ncg_check('db_config.conf 使用 skey_php 且不残留裸插值',
	strpos($dbTpl, '{{$skey_php}}') !== false
	&& strpos($dbTpl, '{{$skey}}') === false);
ncg_check('db_config.conf 使用 db_php 与 dev_php',
	strpos($dbTpl, 'db_php.host') !== false
	&& strpos($dbTpl, 'db_php.port') !== false
	&& strpos($dbTpl, 'db_php.user') !== false
	&& strpos($dbTpl, 'db_php.passwd') !== false
	&& strpos($dbTpl, 'db_php.dbname') !== false
	&& strpos($dbTpl, 'dev_php') !== false
	&& strpos($dbTpl, '{{$db.') === false
	&& strpos($dbTpl, '{{$skey}}') === false
	&& strpos($dbTpl, '{{$dev}}') === false);
ncg_check('首页数据库巡检增加 60 秒缓存',
	strpos($indexCtl, 'db_integrity.cache') !== false
	&& strpos($indexCtl, '$mtime >= $now - 60') !== false
	&& strpos($indexCtl, 'ep_write_file_atomic($cache_file') !== false);

printf("\nPHP node_config_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
