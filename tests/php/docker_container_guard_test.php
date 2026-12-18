<?php
/**
 * Docker 容器管理接口访问边界回归（安全 / 可靠性）。
 *
 * 发现的两个防护失效：
 *  1. doOpContainer() 用 `inspect -f '{{json .Config.Labels}}'` + stripos 匹配
 *     'com.nextpanel.role=infra'，而 JSON 实际是 {"com.nextpanel.role":"infra"}，
 *     基础设施容器（kangle/mysql/phpfpm）二次防护恒失效，管理员接口可直接启停；
 *  2. 排除面板自身容器写成 `strpos($id, $self) === 0`（方向反了）：Docker 允许
 *     用短 ID（12 位）指代容器，短 ID 永远不是 64 位自身 ID 的前缀，可绕过
 *     「禁止操作面板自身容器」重启面板导致失联。
 * 现改为 JSON Labels 精确解析 + 双向前缀比较（/etc/hostname 兜底短 ID），
 * 并在列表过滤中同步复用同一判定。
 */
error_reporting(E_ALL);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/lib/whm.lib.php';
require_once $web . '/framework/api/docker.api.php';
require_once $web . '/framework/api/nodes.api.php';

$GLOBALS['dcg_audits'] = array();

function audit($category, $action, $object, $result, $detail = array())
{
	$GLOBALS['dcg_audits'][] = array(
		'category' => $category,
		'action' => $action,
		'object' => $object,
		'result' => $result,
		'detail' => $detail,
	);
}

class DockerProbe extends DockerApi
{
	public $self = '';
	public $queue = array();
	public $commands = array();

	protected function selfId()
	{
		return $this->self;
	}

	protected function run($args, $seconds = 300)
	{
		$this->commands[] = $args;

		if (count($this->queue) === 0) {
			return array('code' => 0, 'output' => '');
		}

		$next = array_shift($this->queue);
		return array('code' => $next['code'], 'output' => $next['output']);
	}

	public function reset($self, $queue = array())
	{
		$this->self = $self;
		$this->queue = $queue;
		$this->commands = array();
	}
}

$pass = 0;
$fail = 0;
function dcg_check($label, $actual, $expected = true)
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

$self = str_repeat('a', 64);
$short = substr($self, 0, 12);
$probe = new DockerProbe();

/* ── 1. 面板自身容器：完整 ID / 短 ID / 大写均应拒绝 ─────────────────── */
foreach (array('完整 ID' => $self, '短 ID' => $short, '大写短 ID' => strtoupper($short)) as $label => $id) {
	$probe->reset($self);
	$r = $probe->startContainer($id);
	dcg_check('拒绝操作面板自身容器（' . $label . '）',
		$r['success'] === false && strpos($r['msg'], '禁止操作面板自身容器') !== false
		&& count($probe->commands) === 0);
}

/* ── 2. 业务容器：inspect 通过后按白名单执行动作并精确 escapeshellarg ── */
$probe->reset($self, array(
	array('code' => 0, 'output' => '{"com.nextpanel.role":"app","com.example":"1"}'),
	array('code' => 0, 'output' => ''),
));
$r = $probe->startContainer('nginx_web');
dcg_check('业务容器可启动且返回成功',
	$r['success'] === true && strpos($r['msg'], '启动') !== false);
dcg_check('先 inspect JSON Labels 再执行 start，参数经 escapeshellarg',
	count($probe->commands) === 2
	&& strpos($probe->commands[0], 'inspect -f') === 0
	&& strpos($probe->commands[0], "'{{json .Config.Labels}}'") !== false
	&& $probe->commands[0] === "inspect -f '{{json .Config.Labels}}' 'nginx_web'"
	&& $probe->commands[1] === "start 'nginx_web'");

$probe->reset($self, array(
	array('code' => 0, 'output' => 'null'),
	array('code' => 0, 'output' => ''),
));
$r = $probe->restartContainer('web2');
dcg_check('无标签（null）业务容器允许重启',
	$r['success'] === true && count($probe->commands) === 2
	&& $probe->commands[1] === "restart 'web2'");

/* ── 3. infra 标签：JSON 形态必须准确拦截（旧实现恒漏） ─────────────── */
foreach (array(
	'纯 infra' => '{"com.nextpanel.role":"infra"}',
	'带其它标签' => '{"com.docker.compose.service":"php74","com.nextpanel.role":"infra"}',
	'大小写' => '{"com.nextpanel.role":"Infra"}',
) as $label => $json) {
	$probe->reset($self, array(array('code' => 0, 'output' => $json)));
	$before = count($GLOBALS['dcg_audits']);
	$r = $probe->stopContainer('phpfpm-php74');
	dcg_check('infra 容器被拒绝停止（' . $label . '）',
		$r['success'] === false && strpos($r['msg'], '基础设施') !== false
		&& count($probe->commands) === 1
		&& count($GLOBALS['dcg_audits']) === $before + 1
		&& $GLOBALS['dcg_audits'][$before]['result'] === 'error');
}

$probe->reset($self, array(
	array('code' => 0, 'output' => '{"com.nextpanel.role":"infrastructure"}'),
	array('code' => 0, 'output' => ''),
));
$r = $probe->startContainer('app-x');
dcg_check('标签值 infra* 但非 infra 的业务容器不误伤',
	$r['success'] === true && count($probe->commands) === 2);

/* ── 4. inspect 失败 / 非法标识 ─────────────────────────────────────── */
$probe->reset($self, array(array('code' => 1, 'output' => 'Error: No such container: ghost')));
$r = $probe->startContainer('ghost');
dcg_check('inspect 失败返回容器不存在且不执行动作',
	$r['success'] === false && strpos($r['msg'], '容器不存在或无法访问') !== false
	&& count($probe->commands) === 1);

foreach (array('空串' => '', '路径穿越' => '../etc/passwd', '命令分隔' => 'web;rm -rf /', '斜杠' => 'a/b') as $label => $bad) {
	$probe->reset($self);
	$r = $probe->stopContainer($bad);
	dcg_check('非法容器标识被拒绝（' . $label . '）',
		$r['success'] === false && strpos($r['msg'], '非法的容器标识') !== false
		&& count($probe->commands) === 0);
}

/* ── 5. 列表过滤：infra / 自身短 ID / 标签子串不误伤 ─────────────────── */
$self2 = 'bbbbbbbbbbbb' . str_repeat('c', 52);
$ps = implode("\n", array(
	"aaaaaaaaaaaa\tkangle\tkangle\tUp\tRunning\t2024-01-01\tcom.nextpanel.role=infra",
	"bbbbbbbbbbbb\tnextpanel\tpanel\tUp\tRunning\t2024-01-01\tcom.example=panel",
	"dddddddddddd\tweb\tnginx\tUp\tRunning\t2024-01-01\tcom.example=web,tier=front",
	"eeeeeeeeeeee\tinfra2\tnginx\tUp\tRunning\t2024-01-01\tcom.nextpanel.role=infra2",
	"ffffffffffff\tnolabel\tnginx\tUp\tRunning\t2024-01-01",
	"short\tbad",
));
$probe->reset($self2, array(array('code' => 0, 'output' => $ps)));
$list = $probe->listContainers();
$names = array();

if (!empty($list['list']) && is_array($list['list'])) {
	foreach ($list['list'] as $row) {
		$names[] = $row['name'];
	}
}

sort($names);
dcg_check('列表隐藏 infra 容器与面板自身（短 ID 命中），业务容器正常展示',
	$list['success'] === true && $names === array('infra2', 'nolabel', 'web'));
dcg_check('列表命令为 docker ps -a 且仅调用一次', count($probe->commands) === 1
	&& strpos($probe->commands[0], 'ps -a --format') === 0);

/* ── 6. 源码接线断言（防回归） ──────────────────────────────────────── */
$src = (string) @file_get_contents($web . '/framework/api/docker.api.php');
$mn = (string) @file_get_contents($web . '/admin/control/manynode.ctl.php');

dcg_check('DockerApi 自身识别支持 /etc/hostname 短 ID 且不再反向匹配',
	strpos($src, "is_readable('/etc/hostname')") !== false
	&& strpos($src, '/\/([0-9a-f]{64})\//i') !== false
	&& strpos($src, "if (\$self !== '' && strpos(\$id, \$self) === 0)") === false
	&& strpos($src, 'private function isSelfContainer($id, $self)') !== false
	&& strpos($src, 'strpos($self, $id) === 0 || strpos($id, $self) === 0') !== false);
dcg_check('DockerApi infra 判定改为 JSON Labels 精确解析',
	strpos($src, 'private function hasInfraLabelJson($output)') !== false
	&& strpos($src, 'json_decode($output, true)') !== false
	&& strpos($src, "=== 'infra'") !== false
	&& strpos($src, 'private function hasInfraLabelText($labels)') !== false
	&& strpos($src, "\$this->hasInfraLabelText(\$labels)") !== false
	&& strpos($src, "\$this->hasInfraLabelJson(\$inspect['output'])") !== false);

dcg_check('manynode 校验主节点 host 格式与端口范围',
	strpos($mn, "if (!preg_match('/^[A-Za-z0-9_.\\-:]{1,253}$/', \$host))") !== false
	&& strpos($mn, '节点 IP 或域名格式不正确') !== false
	&& strpos($mn, "if (\$port <= 0 || \$port > 65535) {") !== false
	&& strpos($mn, '$port = 3312;') !== false);
dcg_check('manynode toggle 统计删除失败并如实提示',
	strpos($mn, '以下节点删除失败：') !== false
	&& strpos($mn, '$deleted = ($node_name !== \'\') && daocall($this->daoname, \'del\', array($node_name));') !== false
	&& strpos($mn, "\$removed++;") !== false);

/* ── 7. NodesAPI::makeEpanelWhm 节点 URL 构造校验（纵深防御） ───────── */
$nodes_api = new NodesAPI();
$whm4 = @$nodes_api->makeEpanelWhm('127.0.0.1', 3312, 'skey123');
dcg_check('makeEpanelWhm 合法 IPv4 构造 WhmClient',
	is_object($whm4) && $whm4->whm_url === 'http://127.0.0.1:3312/' && $whm4->auth === 'skey123');
$whm6 = @$nodes_api->makeEpanelWhm('2001:db8::1', 3312, 'k');
dcg_check('makeEpanelWhm 裸 IPv6 自动加方括号',
	is_object($whm6) && $whm6->whm_url === 'http://[2001:db8::1]:3312/');
$whm0 = @$nodes_api->makeEpanelWhm('localhost', 0, 'k');
dcg_check('makeEpanelWhm localhost/非法端口回退 127.0.0.1:3312',
	is_object($whm0) && $whm0->whm_url === 'http://127.0.0.1:3312/');

foreach (array('app.com/path', '1.2.3.4 foo', 'user@host', '', "a\nb", 'a;rm') as $badhost) {
	$r = @$nodes_api->makeEpanelWhm($badhost, 3312, 'k');
	dcg_check('makeEpanelWhm 拒绝非法 host: ' . json_encode($badhost), $r === false);
}

$nodes_src = (string) @file_get_contents($web . '/framework/api/nodes.api.php');
$migrate_src = (string) @file_get_contents($web . '/admin/control/migrate.ctl.php');
$slave_src = (string) @file_get_contents($web . '/framework/api/slave.api.php');

dcg_check('NodesAPI makeEpanelWhm host/port 校验接线',
	strpos($nodes_src, "preg_match('/^[A-Za-z0-9_.\\-:]{1,253}$/', \$host)") !== false
	&& strpos($nodes_src, 'makeEpanelWhm invalid host') !== false
	&& strpos($nodes_src, "if (\$port <= 0 || \$port > 65535) {") !== false
	&& strpos($nodes_src, '$port = 3312;') !== false);
dcg_check('migrate.ctl callWhm 对 makeEpanelWhm 返回 false 判空',
	strpos($migrate_src, "makeEpanelWhm', array(\$this->migrate_host") !== false
	&& preg_match('/makeEpanelWhm.*?if \(!\$whm\) \{\s*return false;\s*\}/s', $migrate_src) === 1);
dcg_check('slave.api slaveUpdate 缺失 skey 字段按空串处理',
	strpos($slave_src, "if (!isset(\$arr['skey']) || !is_scalar(\$arr['skey'])) {") !== false);

printf("\nPHP docker_container_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
