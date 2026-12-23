<?php
needRole('vhost');
class FlowControl extends Control
{
	/**
	 * 数据库提取流量，
	 * t (day,month,year)
	 */
	public function viewFlow()
	{
		// 流量查询需等待 SQLite 读取，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$name = getRole('vhost');
		$t_type = filterParam(isset($_REQUEST['t']) ? $_REQUEST['t'] : '', 'word');

		switch ($t_type) {
		case 'day':
			$t = date('YmdH', time() - 86400);
			$table = 'flow_hour';
			$date = '小时';
			$datename = '日';
			break;

		case 'month':
			$t = date('Ymd', time() - 31 * 86400);
			$table = 'flow_day';
			$date = '日';
			$datename = '月';
			break;

		case 'year':
			$t = date('Ym');
			$table = 'flow_month';
			$date = '月';
			$datename = '年';
			break;

		default:
			exit('No this time for flow');
		}

		$flow = 'name: \'总流量\', data: [';
		$flow_cache = 'name: \'缓存流量\', data: [';
		$cate = '';
		$flow_total = 0;
		$flow_cache_total = 0;
		$flows = apicall('flow', 'getFlow', array($table, $name, $t));

		if (is_array($flows)) {
			$flows = array_reverse($flows);

			foreach ($flows as $f) {
				if (!is_array($f)) {
					continue;
				}

				// 数据库中的流量列理论上为整数，仍统一取整，避免空值 / 非数字
				// 直接拼进 JS 造成语法错误或把「合计」算成 NaN
				$v = isset($f['flow']) ? intval($f['flow']) : 0;
				$c = isset($f['flow_cache']) ? intval($f['flow_cache']) : 0;
				$t_val = isset($f['t']) && is_scalar($f['t']) ? strval($f['t']) : '';
				$flow_total += $v;
				$flow_cache_total += $c;
				$flow .= $v . ',';
				$flow_cache .= $c . ',';
				$cate .= '\'' . intval(substr($t_val, 0 - 2));

				switch ($t_type) {
				case 'day':
					$cate .= ':00';
					break;

				case 'month':
					$cate .= '日';
					break;

				case 'year':
					$cate .= '月';
					break;

				default:
					break;
				}

				$cate .= '\',';
			}
		}

		$cate = trim($cate, ',');
		$flow .= ']';
		$flow_cache .= ']';
		// 缓存命中率：以总流量为分母，无流量时固定 0，避免除零
		$cache_rate = $flow_total > 0 ? round($flow_cache_total * 100 / $flow_total, 1) : 0;
		if (!is_array($flows)) {
			$flow_total = $flow_cache_total = $cache_rate = null;
		}
		$this->_tpl->assign('datename', $datename);
		$this->_tpl->assign('date', $date);
		$this->_tpl->assign('flow', $flow);
		$this->_tpl->assign('flow_cache', $flow_cache);
		$this->_tpl->assign('cate', $cate);
		$this->_tpl->assign('flow_total', $flow_total);
		$this->_tpl->assign('flow_cache_total', $flow_cache_total);
		$this->_tpl->assign('cache_rate', $cache_rate);
		return $this->_tpl->fetch('flow/index.html');
	}
}

?>