<?php
function sys_linux()
{
	if (false === ($str = @file('/proc/uptime'))) {
		return false;
	}

	/* /proc/uptime 在裁剪容器/异常内核下可能为空：拆分为空时返回 false，
	 * 避免直接取 $str[0] 产生 PHP 8 未定义下标告警。 */
	$parts = preg_split('/\s+/', trim(implode('', $str)));

	if (!is_array($parts) || !isset($parts[0]) || $parts[0] === '') {
		return false;
	}

	$min = floatval($parts[0]) / 60;
	$hours = $min / 60;
	$days = floor($hours / 24);
	$hours = floor($hours - $days * 24);
	$min = floor($min - $days * 60 * 24 - $hours * 60);
	// 开机不足 1 小时时 days/hours 都为 0，下面直接 .= 会读写未定义变量；
	// 预先初始化，短运行时间的机器不再产生 PHP 8 告警。
	$res = array('uptime' => '');

	if ($days != 0) {
		$res['uptime'] = $days . '天';
	}

	if ($hours != 0) {
		$res['uptime'] .= $hours . '小时';
	}

	$res['uptime'] .= $min . '分钟';

	if (false === ($str = @file('/proc/meminfo'))) {
		return false;
	}

	$str = implode('', $str);
	preg_match_all('/MemTotal\\s{0,}\\:+\\s{0,}([\\d\\.]+).+?MemFree\\s{0,}\\:+\\s{0,}([\\d\\.]+).+?Cached\\s{0,}\\:+\\s{0,}([\\d\\.]+).+?SwapTotal\\s{0,}\\:+\\s{0,}([\\d\\.]+).+?SwapFree\\s{0,}\\:+\\s{0,}([\\d\\.]+)/s', $str, $buf);
	preg_match_all('/Buffers\\s{0,}\\:+\\s{0,}([\\d\\.]+)/s', $str, $buffers);
	/* /proc/meminfo 字段在极老内核/裁剪容器可能缺项；逐项兜底为 0，避免 PHP 8
	 * 未定义下标告警，且 memCachedPercent 除零（memTotal=0）不再抛 DivisionByZeroError。 */
	$res['memTotal'] = isset($buf[1][0]) ? round($buf[1][0] / 1024, 2) : 0;
	$res['memFree'] = isset($buf[2][0]) ? round($buf[2][0] / 1024, 2) : 0;
	$res['memBuffers'] = isset($buffers[1][0]) ? round($buffers[1][0] / 1024, 2) : 0;
	$res['memCached'] = isset($buf[3][0]) ? round($buf[3][0] / 1024, 2) : 0;
	$res['memUsed'] = $res['memTotal'] - $res['memFree'];
	$res['memPercent'] = floatval($res['memTotal']) != 0 ? round($res['memUsed'] / $res['memTotal'] * 100, 2) : 0;
	$res['memRealUsed'] = $res['memTotal'] - $res['memFree'] - $res['memCached'] - $res['memBuffers'];
	$res['memRealFree'] = $res['memTotal'] - $res['memRealUsed'];
	$res['memRealPercent'] = floatval($res['memTotal']) != 0 ? round($res['memRealUsed'] / $res['memTotal'] * 100, 2) : 0;
	$res['memCachedPercent'] = floatval($res['memTotal']) != 0 ? round($res['memCached'] / $res['memTotal'] * 100, 2) : 0;
	$res['swapTotal'] = isset($buf[4][0]) ? round($buf[4][0] / 1024, 2) : 0;
	$res['swapFree'] = isset($buf[5][0]) ? round($buf[5][0] / 1024, 2) : 0;
	$res['swapUsed'] = round($res['swapTotal'] - $res['swapFree'], 2);
	$res['swapPercent'] = floatval($res['swapTotal']) != 0 ? round($res['swapUsed'] / $res['swapTotal'] * 100, 2) : 0;

	if (false === ($str = @file('/proc/loadavg'))) {
		return false;
	}

	$parts = preg_split('/\s+/', trim(implode('', $str)));

	if (!is_array($parts) || count($parts) === 0 || $parts[0] === '') {
		$res['loadAvg'] = '';
	}
	else {
		$chunks = array_chunk($parts, 4);
		$res['loadAvg'] = isset($chunks[0]) ? implode(' ', $chunks[0]) : '';
	}

	// disk usage (root filesystem)
	$diskTotal = @disk_total_space('/');
	$diskFree = @disk_free_space('/');
	if ($diskTotal !== false && $diskFree !== false && $diskTotal > 0) {
		$diskUsed = $diskTotal - $diskFree;
		$res['diskTotal'] = round($diskTotal / 1024 / 1024, 2);
		$res['diskFree'] = round($diskFree / 1024 / 1024, 2);
		$res['diskUsed'] = round($diskUsed / 1024 / 1024, 2);
		$res['diskPct'] = round($diskUsed / $diskTotal * 100, 2);
	}
	else {
		$res['diskTotal'] = 0;
		$res['diskFree'] = 0;
		$res['diskUsed'] = 0;
		$res['diskPct'] = 0;
	}

	return $res;
}

function sys_windows()
{
	// Windows PHP 未安装 com_dotnet 或 WMI 服务不可用时，与 Linux 采集失败一致返回 false。
	if (!class_exists('COM', false)) {
		return false;
	}
	try {
		$objLocator = new COM('WbemScripting.SWbemLocator');
		$wmi = $objLocator->ConnectServer();
		$sysinfo = GetWMI($wmi, 'Win32_OperatingSystem', array('LastBootUpTime', 'TotalVisibleMemorySize', 'FreePhysicalMemory'));
		$loadinfo = GetWMI($wmi, 'Win32_Processor', array('LoadPercentage'));
	}
	catch (Throwable $e) {
		return false;
	}
	if (empty($sysinfo[0]['LastBootUpTime']) || !is_numeric($sysinfo[0]['TotalVisibleMemorySize'] ?? null)
		|| !is_numeric($sysinfo[0]['FreePhysicalMemory'] ?? null)) {
		return false;
	}
	$res['uptime'] = $sysinfo[0]['LastBootUpTime'];
	$sys_ticks = 3600 * 8 + time() - strtotime(substr($res['uptime'], 0, 14));
	$min = $sys_ticks / 60;
	$hours = $min / 60;
	$days = floor($hours / 24);
	$hours = floor($hours - $days * 24);
	$min = floor($min - $days * 60 * 24 - $hours * 60);
	// 与 sys_linux() 同款：开机不足 1 小时时 uptime 键尚未创建。
	$res = array('uptime' => '');

	if ($days != 0) {
		$res['uptime'] = $days . '天';
	}

	if ($hours != 0) {
		$res['uptime'] .= $hours . '小时';
	}

	$res['uptime'] .= $min . '分钟';
	$res['memTotal'] = round($sysinfo[0]['TotalVisibleMemorySize'] / 1024, 2);
	$res['memFree'] = round($sysinfo[0]['FreePhysicalMemory'] / 1024, 2);
	$res['memUsed'] = $res['memTotal'] - $res['memFree'];
	// WMI 查询失败/权限不足时 TotalVisibleMemorySize 可能缺失或为 0；
	// PHP 8 下整数除零抛 DivisionByZeroError（致命），与 sys_linux() 同款兜底。
	$res['memPercent'] = floatval($res['memTotal']) != 0 ? round($res['memUsed'] / $res['memTotal'] * 100, 2) : 0;
	$res['loadAvg'] = is_numeric($loadinfo[0]['LoadPercentage'] ?? null) ? $loadinfo[0]['LoadPercentage'] . '%' : '';
	return $res;
}

function GetWMI($wmi, $strClass, $strValue = array())
{
	$arrData = array();
	$objWEBM = $wmi->Get($strClass);
	$arrProp = $objWEBM->Properties_;
	$arrWEBMCol = $objWEBM->Instances_();

	foreach ($arrWEBMCol as $objItem) {
		$arrInstance = array();
		foreach ($arrProp as $propItem) {
			$name = $propItem->Name;
			if (!is_string($name) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)
				|| (!empty($strValue) && !in_array($name, $strValue, true))) {
				continue;
			}
			$value = $objItem->{$name};
			$arrInstance[$name] = is_scalar($value) ? trim(strval($value)) : '';
		}

		$arrData[] = $arrInstance;
	}

	return $arrData;
}

function sys_info()
{
	switch (PHP_OS) {
	case 'Linux':
		return sys_linux();
	case 'WINNT':
		return sys_windows();
	default:
		break;
	}

	// 未知平台没有 $sysInfo 变量，原实现返回未定义变量（PHP 8 告警 + null）。
	return false;
}


?>