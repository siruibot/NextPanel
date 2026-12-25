<?php
/**
 * tests/php/smarty_test.php —— 模板引擎升级回归
 *
 * 直接加载面板 TPL 配置，编译 admin / vhost 的全部真实模板，并渲染一份
 * 覆盖分隔符、include、条件、循环、转义和自定义修饰器的夹具。
 */

$root = dirname(__DIR__, 2);
define('SYS_ROOT', $root . '/data/kangle/nodewww/webftp/framework');
define('APPLICATON_ROOT', $root . '/data/kangle/nodewww/webftp/admin');

function daocall($module, $method, $args)
{
	return 'default';
}

function getRoles()
{
	return array('name' => 'admin');
}

function ep_json_for_script($value)
{
	return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/**
 * 与 runtime.php 的 ep_js_source 同义：把引擎返回的 JS 源码里的 "</"
 * 改写成 "<\/"，让 HTML 解析器看不到 script 结束标签。
 */
function ep_js_source($value)
{
	return str_replace('</', '<\\/', (string) $value);
}

function is_https()
{
	return false;
}

require_once SYS_ROOT . '/tpl.php';

$pass = 0;
$fail = 0;

function smarty_test_check($label, $condition, $detail = '')
{
	global $pass, $fail;
	if ($condition) {
		$pass++;
		printf("[PASS] %s\n", $label);
	} else {
		$fail++;
		printf("[FAIL] %s\n%s\n", $label, $detail === '' ? '' : '  ' . $detail);
	}
}

function smarty_test_remove($path)
{
	if (!is_dir($path)) {
		@unlink($path);
		return;
	}
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($items as $item) {
		if ($item->isDir()) {
			@rmdir($item->getPathname());
		} else {
			@unlink($item->getPathname());
		}
	}
	@rmdir($path);
}

$tmp = sys_get_temp_dir() . '/np-smarty-test-' . getmypid();
smarty_test_remove($tmp);
mkdir($tmp, 0700, true);
date_default_timezone_set('UTC');

$smarty_class = class_exists('Smarty\\Smarty') ? 'Smarty\\Smarty' : 'Smarty';
$smarty_version = constant($smarty_class . '::SMARTY_VERSION');
smarty_test_check('Smarty 升级到 5.9.1', $smarty_version === '5.9.1', $smarty_version);
smarty_test_check('Smarty 5 使用命名空间类', $smarty_class === 'Smarty\\Smarty', $smarty_class);
smarty_test_check('Smarty 5 所需 mbstring 函数可用', function_exists('mb_strlen') && function_exists('mb_strtoupper'));

foreach (array('admin', 'vhost') as $app) {
	$view = $root . '/data/kangle/nodewww/webftp/' . $app . '/view/default/';
	$expected = 0;
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($view, FilesystemIterator::SKIP_DOTS));
	foreach ($files as $file) {
		if ($file->isFile() && substr($file->getFilename(), -5) === '.html') {
			$expected++;
		}
	}

	$smarty = TPL::template_config($view);
	$smarty->setCompileDir($tmp . '/compiled-' . $app);
	$issues = array();
	$count = -1;
	$output = '';
	set_error_handler(function ($severity, $message, $file, $line) use (&$issues) {
		$issues[] = $message . ' at ' . $file . ':' . $line;
		return true;
	});
	ob_start();
	try {
		$count = $smarty->compileAllTemplates('.html', true);
	} catch (Throwable $e) {
		$issues[] = get_class($e) . ': ' . $e->getMessage();
	} finally {
		$output = ob_get_clean();
		restore_error_handler();
	}
	$plain = strip_tags(preg_replace('/<br\s*\/?\s*>/i', "\n", $output));
	foreach (preg_split('/[\r\n]+/', $plain) as $line) {
		if (strpos($line, 'Error:') !== false) {
			$issues[] = trim($line);
		}
	}
	smarty_test_check(
		$app . ' 全部 ' . $expected . ' 个真实模板无错误/弃用告警编译',
		$count === $expected && count($issues) === 0,
		'compiled=' . $count . ' expected=' . $expected . "\n  " . implode("\n  ", array_slice($issues, 0, 12))
	);
	smarty_test_check(
		$app . ' 保留双大括号分隔符并关闭逐请求编译检查',
		$smarty->getLeftDelimiter() === '{{' && $smarty->getRightDelimiter() === '}}' && !$smarty->getCompileCheck()
	);
	$savedGet = $_GET;
	$smarty->assign(array('STATIC' => '/view/default/', 'role' => array('admin' => 'demo'), 'user' => array('name' => 'demo')));
	foreach (array(
		'默认入口' => array(array(), 'common/head.html', '?c=index&amp;a=main" class="active"'),
		'仅控制器' => array(array('c' => 'session'), 'common/head.html', 'aria-label="Toggle menu"'),
		'账户导航' => array(array('c' => 'session', 'a' => 'changePasswordForm'), 'common/head.html', '?c=session&amp;a=changePasswordForm" class="active"'),
		'登录' => array(array('c' => 'session', 'a' => 'loginForm'), 'login.html', 'name="passwd"'),
		'登录失败' => array(array('c' => 'session', 'a' => 'login'), $app === 'admin' ? 'login_error.html' : 'loginerror.html', 'Incorrect username or password.'),
	) as $label => $case) {
		list($_GET, $template, $marker) = $case;
		$issues = array();
		set_error_handler(function ($severity, $message) use (&$issues) {
			$issues[] = $message;
			return true;
		});
		try {
			$html = $smarty->fetch($template);
		} finally {
			restore_error_handler();
			$_GET = $savedGet;
		}
		smarty_test_check($app . ' ' . $label . ' 无告警且内容正确', !$issues && strpos($html, $marker) !== false, implode('; ', array_unique($issues)));
	}
	if ($app === 'admin') {
		// Parse the actual navigation URLs, including HTML entity and query decoding.
		$archives = array('20260101f', '20260102.01');
		foreach (array(
			array('单站', 'shop-1.test', false, ''),
			array('单站旧备份已失效', 'shop-1.test', false, '过期'),
			array('数字站点', '2', false, ''),
			array('无效选择', '', true, '无效'),
			array('全站', '', false, ''),
		) as $scope) {
			list($label, $site, $invalid, $error) = $scope;
			$smarty->assign(array('dir' => '', 'cmd' => '', 'listdir' => $archives,
				'restore_site' => $site, 'restore_invalid_site' => $invalid, 'restore_error' => $error,
				'backup_dir' => '/backup/', 'backup_save_place' => 'l'));
			$html = $smarty->fetch('backup/restore.html');
			preg_match_all('~<a\s+href=["\x27]([^"\x27]+)["\x27]~i', $html, $links);
			$targets = array();
			$reset = false;
			foreach ($links[1] as $link) {
				$query = parse_url(html_entity_decode($link, ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY);
				if (!is_string($query)) continue;
				parse_str($query, $params);
				if (($params['c'] ?? '') !== 'backup' || ($params['a'] ?? '') !== 'restore') continue;
				if (isset($params['dir'])) {
					$targets[] = array($params['dir'], $params['vhost'] ?? null);
				} elseif (!isset($params['vhost'])) {
					$reset = true;
				}
			}
			$expected = array();
			if (!$invalid) foreach ($archives as $archive) $expected[] = array($archive, $site === '' ? null : $site);
			smarty_test_check('恢复切换：' . $label, $targets === $expected
				&& (!$invalid && $site === '' || $reset), json_encode($targets));
		}
		// Render the production wizard in successive states, not just its compiled form.
		foreach (array(
			array('全站', 'restore demo', '', '', '恢复范围：全部网站', '恢复单个网站：'),
			array('单站', 'restore demo shop-1', 'shop-1', '', '恢复单个网站：shop-1', '恢复范围：全部网站'),
			array('读取失败', '', '', '目录读取失败', '目录读取失败', '暂无备份文件'),
			array('无备份', '', '', '', '暂无备份文件', '恢复范围：全部网站'),
		) as $state) {
			list($label, $command, $site, $message, $visible, $absent) = $state;
			$smarty->assign(array('cmd' => $command, 'restore_site' => $site, 'restore_error' => $message,
				'dir' => $command ? '20260101f' : '', 'listdir' => $command ? array('20260101f') : array(),
				'backup_dir' => '/backup/', 'backup_save_place' => 'l'));
			$issues = array();
			set_error_handler(function ($level, $message) use (&$issues) {
				$issues[] = $message;
				return true;
			});
			try {
				$html = $smarty->fetch('backup/restore.html');
			} finally {
				restore_error_handler();
			}
			smarty_test_check('恢复向导：' . $label, !$issues && strpos($html, $visible) !== false
				&& strpos($html, $absent) === false
				&& (strpos($html, 'id="restore_pick_site"') !== false) === ($command !== '')
				&& (strpos($html, '<code>restore demo') !== false) === ($command !== ''),
				implode('; ', array_unique($issues)));
		}
	}
	$smarty->assign('lang', array('header_menu_toggle' => '<Menu>', 'role_vhost_user' => '<User>'));
	$html = $smarty->fetch('common/head.html');
	smarty_test_check($app . ' 菜单和角色备用文案转义', strpos($html, 'aria-label="&lt;Menu&gt;"') !== false
		&& ($app !== 'vhost' || strpos($html, '&lt;User&gt;') !== false));
}

$fixture = $tmp . '/fixture';
mkdir($fixture, 0700, true);
file_put_contents($fixture . '/partial.html', '{{$name|escape}}');
file_put_contents($fixture . '/fixture.html', <<<'SMARTY'
{{include file='partial.html'}}
{{if is_https()}}HTTPS{{else}}HTTP{{/if}}
{{$payload|ep_json_for_script}}
{{$rqs|ep_js_source}}
{{number_format(12345.6,1)}}
{{substr(md5('nextpanel'),0,6)}}
{{foreach from=$rows item=row}}{{$row|upper}};{{/foreach}}
SMARTY
);
$smarty = TPL::template_config($fixture . '/');
$smarty->setCompileDir($tmp . '/compiled-fixture');
$smarty->assign('name', '<Next & "Panel">');
$smarty->assign('payload', array('html' => '</script><script>alert(1)</script>'));
$smarty->assign('rqs', 'rqs=[["/?x=</script><script>alert(1)</script>"]];');
$smarty->assign('rows', array('next', 'panel'));
$html = '';
try {
	$html = $smarty->fetch('fixture.html');
} catch (Throwable $e) {
	smarty_test_check('夹具渲染不抛异常', false, get_class($e) . ': ' . $e->getMessage());
}
smarty_test_check('include 与 HTML 转义正常', strpos($html, '&lt;Next &amp; &quot;Panel&quot;&gt;') !== false, $html);
smarty_test_check('条件函数经白名单正常执行', strpos($html, 'HTTP') !== false && strpos($html, 'HTTPS') === false, $html);
smarty_test_check('JSON 修饰器阻止 script 逃逸', strpos($html, '</script><script>') === false && strpos($html, '\u003C') !== false, $html);
smarty_test_check('JS 源码修饰器阻止 script 逃逸',
	strpos($html, '</script') === false && strpos($html, '<\\/script><script>alert(1)<\\/script>') !== false, $html);
smarty_test_check('内置函数、循环与 upper 修饰器正常', strpos($html, '12,345.6') !== false
	&& strpos($html, substr(md5('nextpanel'), 0, 6)) !== false
	&& strpos($html, 'NEXT;PANEL;') !== false, $html);

$_SERVER['SCRIPT_NAME'] = '/admin/index.php';
$singleton = TPL::singleton();
$singleton->setTemplateDir($fixture . '/');
$singleton->setCompileDir($tmp . '/compiled-singleton');
$singleton->assign('name', '<Next & "Panel">');
$singleton->assign('payload', array('html' => '</script><script>alert(1)</script>'));
$singleton->assign('rows', array('next', 'panel'));
$issues = array();
set_error_handler(function ($severity, $message, $file, $line) use (&$issues) {
	$issues[] = $message . ' at ' . $file . ':' . $line;
	return true;
});
try {
	$singleton_html = $singleton->fetch('fixture.html');
} catch (Throwable $e) {
	$singleton_html = '';
	$issues[] = get_class($e) . ': ' . $e->getMessage();
} finally {
	restore_error_handler();
}
smarty_test_check('后台单例使用同一模板实例', TPL::singleton() === $singleton);
smarty_test_check('后台单例注册同一函数白名单且渲染无弃用告警', count($issues) === 0
	&& strpos($singleton_html, 'HTTP') !== false
	&& strpos($singleton_html, '\u003C') !== false, implode("\n  ", $issues));

smarty_test_remove($tmp);
printf("\nPASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
