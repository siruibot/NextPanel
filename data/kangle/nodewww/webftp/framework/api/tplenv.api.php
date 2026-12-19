<?php
define('ENV_CHECK_FAILED', 0);
define('ENV_CHECK_SUCCESS', 1);
define('ENV_CHECK_NOT_FOUND', 2);
class TplenvAPI extends API
{
	public function __construct()
	{
		parent::__construct();
		@load_conf('pub:tplenv');
	}

	public function hasEnv($templete, $subtemplete)
	{
		/* tplenv.cfg.php 缺失（本仓库未随包发布该配置）或模板名不在配置里时，
		 * 下标取到 null；count(null) 在 PHP 8 抛 TypeError，站点面板首页
		 * （vhost/control/index.ctl.php::top）会整页 500。这里先归一为空数组。 */
		$env = (isset($GLOBALS['tplenv']) && is_array($GLOBALS['tplenv'])) ? $GLOBALS['tplenv'] : array();
		$templete = is_scalar($templete) ? strval($templete) : '';
		$subtemplete = is_scalar($subtemplete) ? strval($subtemplete) : '';

		if (!empty($env[$templete]) && is_array($env[$templete])) {
			return true;
		}

		$key = $templete . ':' . $subtemplete;

		if (!empty($env[$key]) && is_array($env[$key])) {
			return true;
		}

		return false;
	}

	public function getEnv($templete, $subtemplete)
	{
		$env = (isset($GLOBALS['tplenv']) && is_array($GLOBALS['tplenv'])) ? $GLOBALS['tplenv'] : array();
		$templete = is_scalar($templete) ? strval($templete) : '';
		$subtemplete = is_scalar($subtemplete) ? strval($subtemplete) : '';
		$key = $templete . ':' . $subtemplete;
		$base = isset($env[$templete]) && is_array($env[$templete]) ? $env[$templete] : array();
		$sub = isset($env[$key]) && is_array($env[$key]) ? $env[$key] : array();
		return array_merge($base, $sub);
	}

	public function setEnv($vhost, $templete, $subtemplete, $name, $value)
	{
		// tplenv.cfg.php 缺失或模板名不在配置里时，直接读 $GLOBALS['tplenv'][...]
		// 会产生 "Undefined global variable" 与 "Trying to access array offset on null"
		// 双重告警；与 getEnv()/hasEnv() 保持一致，先归一为空数组再取下标。
		$env = (isset($GLOBALS['tplenv']) && is_array($GLOBALS['tplenv'])) ? $GLOBALS['tplenv'] : array();
		$templete = is_scalar($templete) ? strval($templete) : '';
		$subtemplete = is_scalar($subtemplete) ? strval($subtemplete) : '';

		/* vhost/name/value 必须为标量：非标量会让 checkEnv 的 preg_match 在
		 * PHP 8 抛 TypeError，或把 "Array" 当环境变量值写入 vhostinfo。 */
		if (!is_scalar($vhost) || !is_scalar($name) || !is_scalar($value)) {
			return false;
		}

		$name = trim(strval($name));
		$value = strval($value);

		if ($name === '') {
			return false;
		}

		$key = $templete . ':' . $subtemplete;
		$ret = $this->checkEnv($name, $value, (array) (isset($env[$key]) ? $env[$key] : array()));

		if ($ret == ENV_CHECK_NOT_FOUND) {
			$ret = $this->checkEnv($name, $value, (array) (isset($env[$templete]) ? $env[$templete] : array()));
		}

		if ($ret != ENV_CHECK_SUCCESS) {
			// 不回显原始输入：数组/超长/换行文本会污染错误日志，只记录键名。
			trigger_error('环境变量参数值不合法：' . $name);
			return false;
		}

		return apicall('vhost', 'addInfo', array($vhost, $name, 100, $value, false));
	}

	public function checkEnv($name, $value, $arr)
	{
		$name = is_scalar($name) ? strval($name) : '';

		/* 调用方可能传入缺失的规则（settingrule 下标不存在）、非标量值或格式
		 * 不完整的配置：先逐层判空，避免 TypeError 与 Undefined index。 */
		if (!is_scalar($value) || !is_array($arr) || !isset($arr[$name]) || !is_array($arr[$name])) {
			return ENV_CHECK_NOT_FOUND;
		}

		$value = strval($value);

		$rule = $arr[$name];

		if (!isset($rule['value'][0])) {
			return ENV_CHECK_NOT_FOUND;
		}

		switch ($rule['value'][0]) {
		case 'TEXT':
			if (isset($rule['value'][1]) && is_string($rule['value'][1])
				&& @preg_match($rule['value'][1], $value)) {
				return ENV_CHECK_SUCCESS;
			}

			return ENV_CHECK_FAILED;
		case 'RADIO':
			$options = isset($rule['value'][1]) && is_array($rule['value'][1]) ? $rule['value'][1] : array();
			$n = 0;
			$count = count($options);

			while ($n < $count) {
				if (isset($options[$n][1]) && $value == $options[$n][1]) {
					return ENV_CHECK_SUCCESS;
				}

				++$n;
			}

			return ENV_CHECK_FAILED;
		default:
		}

		return ENV_CHECK_FAILED;
	}
}

?>