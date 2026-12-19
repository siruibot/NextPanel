<?php
needRole('admin');
class DnsControl extends Control
{
	public function domainAdd()
	{
		$this->require_post();
		// 重建全部域名 zone 文件（逐域调用 BIND）可能耗时较长，只读会话：先释放会话锁。
		ep_session_release_lock();
		/* 重建范围以 domains 表为主：旧实现只遍历 records 的 domain 列，
		 * 没有任何解析记录的空域名（刚创建/清空后）会被漏掉、重建后仍缺 zone 文件；
		 * 同时并入 records 中出现的域名，兼容历史孤儿记录。 */
		$domains = array();
		$domain_rows = daocall('domains', 'domainList', array(null, array('name')));

		if (is_array($domain_rows)) {
			foreach ($domain_rows as $dr) {
				$d = (isset($dr['name']) && is_scalar($dr['name'])) ? trim(strval($dr['name'])) : '';
				if ($d !== '') {
					$domains[$d] = true;
				}
			}
		}

		$records = daocall('records', 'recordList', array());

		// DAO 失败返回 false；且原实现把整行记录数组传给 domainAdd(string)，
		// PHP 8 下 trim(array) 直接 TypeError，该「重建全部 zone」入口完全不可用。
		if (!is_array($records)) {
			$records = array();
		}

		foreach ($records as $re) {
			$d = (isset($re['domain']) && is_scalar($re['domain'])) ? trim(strval($re['domain'])) : '';
			if ($d !== '') {
				$domains[$d] = true;
			}
		}

		$ok = 0;
		$failed = array();

		foreach (array_keys($domains) as $domain) {
			if (apicall('bind', 'domainAdd', array($domain)) === false) {
				$failed[] = $domain;
			}
			else {
				++$ok;
			}
		}

		header('Content-Type: text/plain; charset=utf-8');
		echo '重建完成：成功 ' . $ok . ' 个域名';

		if ($failed) {
			echo '，失败 ' . count($failed) . ' 个：' . implode(', ', array_slice($failed, 0, 20));
		}

		echo "\n";
	}
}

?>