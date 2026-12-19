<?php
/**
 * DockerApi — 容器管理（列表 / 启动 / 停止）
 *
 * 仅面向“业务容器”：通过 label 过滤掉基础设施容器（kangle / mysql / php-fpm 等，
 * 均带 com.nextpanel.role=infra），并额外排除面板自身容器，避免误操作导致面板失联。
 *
 * 前置：kangle 容器需挂载宿主 /var/run/docker.sock（只读即可），且镜像内已安装
 * docker CLI（见 kangle/Dockerfile）。所有命令经 docker CLI 直连宿主 Docker 守护进程。
 */
class DockerApi extends API
{
	private $docker_bin = '/usr/bin/docker';
	private $infra_label = 'com.nextpanel.role=infra';

	/**
	 * 取得当前面板所在容器 ID（用于二次排除自身）。
	 * 依次从 /etc/hostname（容器内默认即短 ID）、/proc/self/cgroup、
	 * /proc/self/mountinfo 解析。
	 */
	protected function selfId()
	{
		$id = '';

		/* 容器内 /etc/hostname 默认就是容器 ID（短 ID，12 位十六进制）。 */
		if (is_readable('/etc/hostname')) {
			$h = trim((string) @file_get_contents('/etc/hostname'));

			if (preg_match('/^[0-9a-f]{12,64}$/i', $h)) {
				$id = strtolower($h);
			}
		}

		if ($id === '' && is_readable('/proc/self/cgroup')) {
			$c = @file_get_contents('/proc/self/cgroup');
			if ($c && preg_match('/docker[\/\-]([0-9a-f]{64})/i', $c, $m)) {
				$id = strtolower($m[1]);
			}
		}

		if ($id === '' && is_readable('/proc/self/mountinfo')) {
			$c = @file_get_contents('/proc/self/mountinfo');

			/* 只接受被斜杠包住的 64 位 hex 段（/docker/containers/<id>/ 挂载路径）。
			 * 原实现裸匹配任意 64 位 hex，容易命中镜像层等无关 ID 而误排除正常容器。 */
			if ($c && preg_match('/\/([0-9a-f]{64})\//i', $c, $m)) {
				$id = strtolower($m[1]);
			}
		}

		return $id;
	}

	/**
	 * 执行 docker CLI，返回 ['code'=>int, 'output'=>string]
	 *
	 * Docker 守护进程假死时 docker CLI 会无限期阻塞，进而占死一个 FPM worker；
	 * 这里加 OS 级超时兜底（Linux 有 coreutils timeout 时生效），
	 * 可用 EP_DOCKER_TIMEOUT 覆盖秒数。
	 */
	protected function run($args, $seconds = 300)
	{
		$cmd = ep_cmd_timeout($this->docker_bin . ' ' . $args . ' 2>&1', $seconds, 'EP_DOCKER_TIMEOUT');
		exec($cmd, $out, $code);
		return array('code' => (int)$code, 'output' => implode("\n", $out));
	}

	private function clean($s)
	{
		return trim(preg_replace('/\s+/', ' ', (string)$s));
	}

	/**
	 * 容器 ID 是否指向面板自身容器。
	 *
	 * Docker 允许用唯一前缀（短 ID，如 12 位）指代容器，原实现
	 * `strpos($id, $self) === 0` 方向写反：短 ID 永远不是完整自身 ID 的前缀，
	 * 传短 ID 即可绕过「禁止操作面板自身容器」。这里双向按前缀比较。
	 */
	private function isSelfContainer($id, $self)
	{
		$id = strtolower(trim(is_scalar($id) ? strval($id) : ''));
		$self = strtolower(trim(is_scalar($self) ? strval($self) : ''));

		if ($id === '' || $self === '') {
			return false;
		}

		return strpos($self, $id) === 0 || strpos($id, $self) === 0;
	}

	/**
	 * 解析 docker ps 的 Labels 列（逗号分隔 key=value）是否含 infra 标签。
	 */
	private function hasInfraLabelText($labels)
	{
		foreach (explode(',', strval($labels)) as $item) {
			if (strtolower(trim($item)) === $this->infra_label) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 解析 docker inspect 的 JSON Labels，准确判断 com.nextpanel.role=infra。
	 *
	 * 旧实现对 `inspect -f '{{json .Config.Labels}}'` 的输出直接
	 * stripos('com.nextpanel.role=infra')：JSON 实际是
	 * {"com.nextpanel.role":"infra"}，永不命中，导致基础设施容器二次防护恒失效。
	 */
	private function hasInfraLabelJson($output)
	{
		$output = trim(is_scalar($output) ? strval($output) : '');
		$labels = json_decode($output, true);

		if (is_array($labels)) {
			return isset($labels['com.nextpanel.role']) && is_scalar($labels['com.nextpanel.role'])
				&& strtolower(trim(strval($labels['com.nextpanel.role']))) === 'infra';
		}

		/* 非 JSON 输出（异常版本/错误文本）：兼容 key=value 与 JSON 两种形态兜底。 */
		return stripos($output, $this->infra_label) !== false
			|| stripos($output, '"com.nextpanel.role":"infra"') !== false;
	}

	/**
	 * 列出容器（已过滤基础设施容器与面板自身）。
	 */
	public function listContainers()
	{
		$self = $this->selfId();
		// 注意：Docker CLI 的 --filter 不接受 JSON 过滤串（如 {"label":["!x"]}），
		// 且 label 值含 "=" 时（com.nextpanel.role=infra）CLI 原生否定语法
		// label!=com.nextpanel.role=infra 会被按首个 "=" 切错而报 invalid filter。
		// 因此这里去掉 --filter，直接列出全部容器后在 PHP 侧按 label 排除基础设施容器，
		// 该做法跨 Docker 版本均可靠。
		$format = escapeshellarg('{{.ID}}\t{{.Names}}\t{{.Image}}\t{{.Status}}\t{{.State}}\t{{.CreatedAt}}\t{{.Labels}}');
		$r = $this->run('ps -a --format ' . $format);

		if ($r['code'] !== 0) {
			return array('success' => false, 'msg' => '获取容器列表失败：' . $this->clean($r['output']));
		}

		$list = array();
		foreach (explode("\n", $r['output']) as $line) {
			$line = trim($line);
			if ($line === '') {
				continue;
			}
			$f = explode("\t", $line);
			if (count($f) < 6) {
				continue;
			}
			$id = $f[0];
			// 排除基础设施容器（带 com.nextpanel.role=infra 标签）
			$labels = isset($f[6]) ? $f[6] : '';
			if ($this->hasInfraLabelText($labels)) {
				continue;
			}
			if ($self !== '' && $this->isSelfContainer($id, $self)) {
				continue;
			}
			$list[] = array(
				'id' => $id,
				'name' => $f[1],
				'image' => $f[2],
				'status' => $f[3],
				'state' => $f[4],
				'created' => isset($f[5]) ? $f[5] : '',
			);
		}
		return array('success' => true, 'list' => $list);
	}

	public function startContainer($id)
	{
		return $this->opContainer($id, 'start');
	}

	public function stopContainer($id)
	{
		return $this->opContainer($id, 'stop');
	}

	/**
	 * 重启容器（2-B）
	 *
	 * 复用 opContainer()，因此自动继承三重防护（标识白名单、禁操作自身、
	 * inspect 复查 infra label），不存在「新增动作绕过防护」的风险。
	 */
	public function restartContainer($id)
	{
		return $this->opContainer($id, 'restart');
	}

	/**
	 * 启动 / 停止 / 重启容器的统一出口：执行 + 审计。
	 *
	 * 把审计收在这里而不是分散到三个 public 方法，是为了杜绝
	 * 「新增一个动作却忘记写审计」——本类所有容器操作都必须经过它。
	 */
	private function opContainer($id, $op)
	{
		$id = is_scalar($id) ? trim(strval($id)) : '';
		$res = $this->doOpContainer($id, $op);

		// 2-C 审计：宿主级操作必须留痕。失败同样要记，
		// 否则事后无法区分「管理员没操作过」与「操作了但被拒绝/失败」。
		if (function_exists('audit')) {
			audit(
				'docker',
				$op,
				$id === '' ? '-' : $id,
				$res['success'] ? 'success' : 'error',
				array('msg' => isset($res['msg']) ? $res['msg'] : '')
			);
		}

		return $res;
	}

	/**
	 * 启动 / 停止 / 重启容器，含多重防护：非法标识、操作自身、操作基础设施容器均拒绝。
	 */
	private function doOpContainer($id, $op)
	{
		$id = is_scalar($id) ? trim(strval($id)) : '';
		if ($id === '' || !(preg_match('/^[0-9a-f]{1,64}$/i', $id) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]{1,127}$/', $id))) {
			return array('success' => false, 'msg' => '非法的容器标识');
		}

		$self = $this->selfId();
		if ($this->isSelfContainer($id, $self)) {
			return array('success' => false, 'msg' => '禁止操作面板自身容器');
		}

		// 二次防护：带 infra 标签的容器不允许被操作（JSON Labels 精确解析）
		$inspect = $this->run('inspect -f ' . escapeshellarg('{{json .Config.Labels}}') . ' ' . escapeshellarg($id));
		if ($inspect['code'] !== 0) {
			return array('success' => false, 'msg' => '容器不存在或无法访问：' . $this->clean($inspect['output']));
		}
		if ($this->hasInfraLabelJson($inspect['output'])) {
			return array('success' => false, 'msg' => '该容器属于基础设施，禁止操作');
		}

		$res = $this->run($op . ' ' . escapeshellarg($id));
		if ($res['code'] !== 0) {
			return array('success' => false, 'msg' => '操作失败：' . $this->clean($res['output']));
		}

		// 三种动作的中文提示：用显式映射而非三元表达式，
		// 新增动作时这里会返回带原名兜底，不会静默显示错动词。
		$verbs = array('start' => '启动', 'stop' => '停止', 'restart' => '重启');
		$verb = isset($verbs[$op]) ? $verbs[$op] : $op;

		return array('success' => true, 'msg' => '已' . $verb . '容器 ' . $id);
	}
}
?>
