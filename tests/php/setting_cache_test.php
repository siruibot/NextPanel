<?php
/**
 * SettingDAO 请求级缓存：一次请求内多次 get() 只应产生 1 次 SELECT。
 *
 * 旧实现 get($name) 每次直接 SELECT 单行，只有先调用 getAll() 才启用
 * all_cache；而典型后台/站点页面会先后读取 view_dir、title、geo 缓存、
 * 登录图开关等多个键，等于每请求多出数次 SQLite 查询。改为首次 get()
 * 用一次全表读取填充 all_cache，后续 get()/getAll() 直接命中内存。
 * add()/_setStackValue() 仍必须清空缓存，保证写后读一致。
 */
$root = dirname(__DIR__, 2);

if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

if (!defined('DBPRE')) {
	define('DBPRE', '');
}

require_once $root . '/data/kangle/nodewww/webftp/framework/dao.php';
require_once $root . '/data/kangle/nodewww/webftp/framework/dao/setting.dao.php';

class CountingSettingDAO extends SettingDAO
{
	public $rows = array();
	public $queries = array();

	protected function executex($sql, $type = 'result')
	{
		$sql = trim($sql);
		$this->queries[] = $sql;

		if (stripos($sql, 'select') === 0) {
			if (stripos($sql, ' where ') !== false && preg_match("/`?name`?\\s*=\\s*'([^']*)'/i", $sql, $m)) {
				foreach ($this->rows as $row) {
					if ($row['name'] === $m[1]) {
						return $row;
					}
				}

				return false;
			}

			return $this->rows;
		}

		if (stripos($sql, 'insert or ignore into') === 0) {
			if (preg_match("/values \\('([^']*)',\\s*0\\)/i", $sql, $m)) {
				$exists = false;
				foreach ($this->rows as $row) {
					if ($row['name'] === $m[1]) {
						$exists = true;
						break;
					}
				}
				if (!$exists) {
					$this->rows[] = array('name' => $m[1], 'value' => '0');
				}
			}
			return true;
		}

		if (stripos($sql, 'update ') === 0) {
			if (preg_match("/set `value`=`value`\\+(\\d+) where name='([^']*)'/i", $sql, $m)) {
				foreach ($this->rows as $i => $row) {
					if ($row['name'] === $m[2]) {
						$this->rows[$i]['value'] = strval(intval($row['value']) + intval($m[1]));
						break;
					}
				}
			}
			return true;
		}

		return true;
	}

	public function selectCount()
	{
		$n = 0;

		foreach ($this->queries as $sql) {
			if (stripos($sql, 'select') === 0) {
				++$n;
			}
		}

		return $n;
	}
}

function reset_setting_cache()
{
	$prop = new ReflectionProperty('SettingDAO', 'all_cache');
	$prop->setAccessible(true);
	$prop->setValue(null, null);
}

$pass = 0;
$fail = 0;
function setting_check($label, $actual, $expected = true)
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

reset_setting_cache();

$dao = new CountingSettingDAO();
$dao->rows = array(
	array('name' => 'a', 'value' => '1'),
	array('name' => 'b', 'value' => ''),
	array('name' => 'view_dir', 'value' => 'default'),
);

setting_check('get 普通键返回值', $dao->get('a'), '1');
setting_check('get 空字符串值仍返回空串', $dao->get('b'), '');
setting_check('get 不存在的键返回 null', $dao->get('missing'), null);
setting_check('连续 3 次 get 只发出 1 次 SELECT', $dao->selectCount(), 1);

$all = $dao->getAll();
setting_check('getAll 命中同一缓存且数据完整',
	is_array($all) && isset($all['a'], $all['b'], $all['view_dir']) && $all['view_dir'] === 'default');
setting_check('getAll 后不额外发 SELECT', $dao->selectCount(), 1);

$dao->rows[] = array('name' => 'c', 'value' => '3');
setting_check('add 写入仍返回成功', $dao->add('c', '3'), true);
setting_check('add 清空缓存，下一次 get 重新读取', $dao->get('c'), '3');
setting_check('写后读产生第 2 次 SELECT（而非沿用旧缓存）', $dao->selectCount(), 2);

$dao->rows[0] = array('name' => 'a', 'value' => '1');
$q_before = count($dao->queries);
setting_check('_setStackValue 正常执行', $dao->_setStackValue('a', 1), true);
$stack_queries = array_slice($dao->queries, $q_before);
setting_check('_setStackValue 使用 INSERT OR IGNORE + UPDATE 原子自增（无 SELECT 读改写竞态）',
	count($stack_queries) === 2
	&& stripos($stack_queries[0], 'insert or ignore into') === 0
	&& stripos($stack_queries[1], 'update ') === 0
	&& strpos($stack_queries[1], '`value`=`value`+1') !== false);
setting_check('_setStackValue 同样清空缓存', $dao->get('a'), '2');
setting_check('_setStackValue 后重新查询', $dao->selectCount(), 3);
setting_check('_setStackValue 对新键自动建行并累加', $dao->_setStackValue('new_counter', 3), true);
setting_check('新键累加结果正确', $dao->get('new_counter'), '3');

printf("\nPHP setting_cache_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
