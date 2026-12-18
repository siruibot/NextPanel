<?php
/**
 * 备份分卷大小 / FTP 端口设置注入防护回归（安全性 / 可靠性）。
 *
 * 1) backup.api 的 7z 命令由 setting.volumn_size 拼出 `-v<N>m`，backup.ctl
 *    保存时原样入库：后台表单值含 `;`/`$()`/换行即可注入 root 执行的备份命令。
 *    新增 ep_backup_volume_size() 只放行 1..102400 纯数字，实现与接线双重校验。
 * 2) nodes.api 生成 /etc/init.d/pureftpd 时把 setting.ftp_port /
 *    ftp_pasv_port 原样拼进启动脚本命令行：换行/分号/命令替换可注入 root
 *    脚本。新增 ep_ftp_normalize_pasv_range() 并让保存入口与生成入口都归一化。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');

$pass = 0;
$fail = 0;
function bfg_check($label, $actual, $expected = true)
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

function bfg_extract_fn($src, $name)
{
	$start = strpos($src, 'function ' . $name . '(');

	if ($start === false) {
		return '';
	}

	$open = strpos($src, '{', $start);

	if ($open === false) {
		return '';
	}

	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}

	return '';
}

$vol_fn = bfg_extract_fn($runtime, 'ep_backup_volume_size');
$pasv_fn = bfg_extract_fn($runtime, 'ep_ftp_normalize_pasv_range');
bfg_check('runtime 定义 ep_backup_volume_size()', $vol_fn !== '');
bfg_check('runtime 定义 ep_ftp_normalize_pasv_range()', $pasv_fn !== '');

if ($vol_fn !== '') {
	eval($vol_fn);
	bfg_check('卷大小 200 原样保留', ep_backup_volume_size('200') === '200');
	bfg_check('卷大小 650/1800 保留', ep_backup_volume_size('650') === '650' && ep_backup_volume_size('1800') === '1800');
	bfg_check('卷大小前后空白归一', ep_backup_volume_size(' 500 ') === '500');
	bfg_check('卷大小 0/负数回落 200', ep_backup_volume_size('0') === '200' && ep_backup_volume_size('-1') === '200');
	bfg_check('卷大小带单位/分号被拒', ep_backup_volume_size('200m') === '200' && ep_backup_volume_size('200;id') === '200');
	bfg_check('卷大小命令替换被拒', ep_backup_volume_size('$(id)') === '200' && ep_backup_volume_size('200`id`') === '200');
	bfg_check('卷大小换行/数组被拒', ep_backup_volume_size("200\nrm -rf /") === '200' && ep_backup_volume_size(array('200')) === '200');
	bfg_check('卷大小超上界回落', ep_backup_volume_size('999999') === '200');
	bfg_check('卷大小支持自定义默认', ep_backup_volume_size('bad', 300) === '300');
}

if ($pasv_fn !== '') {
	eval($pasv_fn);
	bfg_check('passive 范围 min:max 保留', ep_ftp_normalize_pasv_range('30000:50000') === '30000:50000');
	bfg_check('passive 单端口保留', ep_ftp_normalize_pasv_range('65535') === '65535');
	bfg_check('passive 边界 1:65535 保留', ep_ftp_normalize_pasv_range('1:65535') === '1:65535');
	bfg_check('passive 0 端口被拒', ep_ftp_normalize_pasv_range('0:100') === '');
	bfg_check('passive 反序范围被拒', ep_ftp_normalize_pasv_range('50000:30000') === '');
	bfg_check('passive 超上界被拒', ep_ftp_normalize_pasv_range('65536') === '');
	bfg_check('passive 注入载荷被拒',
		ep_ftp_normalize_pasv_range('30000:50000;id') === ''
		&& ep_ftp_normalize_pasv_range('30000:50000$(id)') === ''
		&& ep_ftp_normalize_pasv_range("30000:50000\nreboot") === '');
	bfg_check('passive 非数字/数组被拒',
		ep_ftp_normalize_pasv_range('abc:def') === '' && ep_ftp_normalize_pasv_range(array('1:2')) === '');
	bfg_check('passive 换行包裹可 trim 为合法值', ep_ftp_normalize_pasv_range("30000:50000\n") === '30000:50000');
	bfg_check('passive 支持自定义默认', ep_ftp_normalize_pasv_range('bad', '30000:40000') === '30000:40000');
}

$backupCtl = (string) @file_get_contents($web . '/admin/control/backup.ctl.php');
$backupApi = (string) @file_get_contents($web . '/framework/api/backup.api.php');
$nodesCtl = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
$nodesApi = (string) @file_get_contents($web . '/framework/api/nodes.api.php');

bfg_check('backup.ctl 保存卷大小先经 ep_backup_volume_size',
	strpos($backupCtl, "ep_backup_volume_size(ep_request_str('volumn_size'))") !== false);
bfg_check('backup.api 三处 7z 命令均经 ep_backup_volume_size 归一化',
	substr_count($backupApi, 'ep_backup_volume_size(') >= 3
	&& strpos($backupApi, "' -v' . \$this->setting['volumn_size']") === false);
bfg_check('nodes.ctl 保存 FTP 端口与被动范围先归一化',
	strpos($nodesCtl, "ep_ftp_normalize_port(ep_request_str('ftp_port'), 21)") !== false
	&& strpos($nodesCtl, "ep_ftp_normalize_pasv_range(ep_request_str('ftp_pasv_port'))") !== false);
bfg_check('nodes.api 生成 pureftpd/linxftp 配置前归一化端口',
	strpos($nodesApi, 'ep_ftp_normalize_port($ftp_port_raw, 21)') !== false
	&& strpos($nodesApi, 'ep_ftp_normalize_pasv_range(') !== false
	&& strpos($nodesApi, "' --bind *,' . \$ftp_port_safe") !== false
	&& strpos($nodesApi, "' --passiveportrange ' . \$ftp_pasv_safe") !== false
	&& strpos($nodesApi, "' --bind *,' . \$setting['ftp_port']") === false);

printf("\nPHP backup_ftp_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
