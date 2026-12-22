<?php
/**
 * 远程 URL 安全校验（urlguard）
 *
 * 无外部依赖的纯函数库，专供 PHP 单元测试直接覆盖（tests/php/url_test.php）。
 * 面板把站点下载、应用安装等地址转发给节点执行真实网络请求，若不收敛协议与
 * 目标网段，站点用户可借 `file://` 读取节点本地文件，或访问 127.0.0.1、
 * 169.254.169.254 等内部服务（SSRF）。此处统一判定「是否允许发起请求」。
 */

/**
 * 判定一组解析结果是否全部为公网地址（纯函数，供离线单测直接覆盖）。
 *
 * 为什么单独抽出来：原实现只在 A 记录为空时才查 AAAA。若域名同时有公网 A
 * 记录与私网 AAAA 记录（如 10.0.0.1 的 IPv6 映射或内网服务），校验只看到
 * 公网 A 就放行；而 curl 默认优先使用 AAAA，实际连接会落到内网，构成 SSRF
 * 绕过。这里要求「所有」解析结果都是公网才允许，调用方负责把 A 与 AAAA
 * 一并收集进来。
 *
 * @param array $ips 解析出的 IP 列表（IPv4 / IPv6 混合）
 * @return bool
 */
function ep_url_ips_are_public(array $ips)
{
	if (count($ips) === 0) {
		return false;
	}

	foreach ($ips as $ip) {
		if (!ep_ip_is_public($ip)) {
			return false;
		}
	}

	return true;
}

/**
 * 单个 IP 是否公网（IPv4 / IPv6 统一判定，纯函数）。
 *
 * PHP 的 FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE 只看 IPv6 字面量本身，
 * 不会解析「内嵌 IPv4」的过渡前缀。实测 `[64:ff9b::a00:1]`（NAT64 →
 * 10.0.0.1）、`[::7f00:1]`（IPv4-compatible → 127.0.0.1）、
 * `[2002:c0a8:101::1]`（6to4 → 192.168.1.1）都会被放行，构成 SSRF 绕过。
 * 这里先做前缀过滤，再把内嵌的 IPv4 解出来按 IPv4 规则复核。
 *
 * @param mixed $ip
 * @return bool
 */
function ep_ip_is_public($ip)
{
	if (!is_string($ip) || $ip === '') {
		return false;
	}

	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
		return false;
	}

	$bin = @inet_pton($ip);

	if ($bin === false) {
		return false;
	}

	if (strlen($bin) === 4) {
		return ep_ipv4_bin_is_public($bin);
	}

	if (strlen($bin) !== 16) {
		return false;
	}

	/* 特殊用途 IPv6 前缀（PHP FILTER_FLAG_NO_RES_RANGE 在部分版本未覆盖）：
	 *   ff00::/8    组播（可被用于组播/放大探测）
	 *   2001:db8::/32 文档示例地址（不可达但常被误配）
	 *   100::/64    丢弃前缀（RFC 6666，不可路由）
	 * 直接拒绝，避免 SSRF 校验把非公网地址当公网放行。 */
	if ($bin[0] === "\xff") {
		return false;
	}

	if (substr($bin, 0, 4) === "\x20\x01\x0d\xb8") {
		return false;
	}

	if (substr($bin, 0, 8) === "\x01" . str_repeat("\0", 7)) {
		return false;
	}

	$embedded = ep_ipv6_embedded_ipv4($bin);

	// false = 不含内嵌 IPv4，普通公网 IPv6；null = 无法安全解码，直接拒绝。
	if ($embedded === false) {
		return true;
	}

	if ($embedded === null) {
		return false;
	}

	return ep_ipv4_bin_is_public($embedded);
}

/**
 * 解出 IPv6 地址中内嵌的 IPv4（4 字节二进制）。
 *
 * @param string $bin inet_pton 的 16 字节结果
 * @return string|false|null 4 字节 = 内嵌 IPv4；false = 无内嵌；null = 无法解码应拒绝
 */
function ep_ipv6_embedded_ipv4($bin)
{
	if (!is_string($bin) || strlen($bin) !== 16) {
		return false;
	}

	// ::ffff:0:0/96（IPv4-mapped）
	if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
		return substr($bin, 12, 4);
	}

	// 64:ff9b::/96（NAT64 well-known prefix）
	if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
		return substr($bin, 12, 4);
	}

	// 64:ff9b:1::/48（RFC 8215 本地 NAT64）：IPv4 位不固定，无法安全解码。
	if (substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01") {
		return null;
	}

	// ::/96（IPv4-compatible，已废弃）：低 32 位即 IPv4。
	if (substr($bin, 0, 12) === str_repeat("\0", 12)) {
		return substr($bin, 12, 4);
	}

	// 2002::/16（6to4）：第 3-6 字节为 IPv4。
	if (substr($bin, 0, 2) === "\x20\x02") {
		return substr($bin, 2, 4);
	}

	// 2001:0::/32（Teredo）：内嵌地址需异或解码且实际已废弃，整体拒绝。
	if (substr($bin, 0, 4) === "\x20\x01\x00\x00") {
		return null;
	}

	return false;
}

/**
 * 4 字节二进制 IPv4 是否公网。
 *
 * @param mixed $bin
 * @return bool
 */
function ep_ipv4_bin_is_public($bin)
{
	if (!is_string($bin) || strlen($bin) !== 4) {
		return false;
	}

	$ip = @inet_ntop($bin);

	if ($ip === false) {
		return false;
	}

	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
		return false;
	}

	$long = ip2long($ip);

	if ($long === false) {
		return false;
	}

	// 100.64.0.0/10（运营商级 NAT）与 0.0.0.0/8 不在 PHP 的私有/保留段判定内。
	if (($long & 0xFFC00000) === 0x64400000 || ($long & 0xFF000000) === 0) {
		return false;
	}

	/* IETF 特殊用途网段（PHP 过滤器在部分版本未覆盖）：
	 *   192.0.0.0/24    协议分配
	 *   192.0.2.0/24    文档示例
	 *   192.88.99.0/24  6to4 中继（已废弃）
	 *   198.18.0.0/15   基准测试（RFC 2544，不可路由）
	 *   198.51.100.0/24 文档示例
	 *   203.0.113.0/24  文档示例
	 *   224.0.0.0/4     组播
	 *   240.0.0.0/4     保留（含广播） */
	$special_ranges = array(
		array(0xFFFFFF00, 0xC0000000),
		array(0xFFFFFF00, 0xC0000200),
		array(0xFFFFFF00, 0xC0586300),
		array(0xFFFE0000, 0xC6120000),
		array(0xFFFFFF00, 0xC6336400),
		array(0xFFFFFF00, 0xCB007100),
		array(0xF0000000, 0xE0000000),
		array(0xF0000000, 0xF0000000),
	);

	foreach ($special_ranges as $range) {
		if (($long & $range[0]) === $range[1]) {
			return false;
		}
	}

	return true;
}

/**
 * 解析 HTTP(S) URL，并生成可直接交给 curl --resolve 的固定目标。
 *
 * 校验与连接必须使用同一次解析结果：只返回 true/false 的旧接口会让 wget 随后
 * 再解析一次，攻击者可用 TTL=0 的 DNS 在两次解析间把公网 A 换成 127.0.0.1 或
 * 云元数据地址（DNS rebinding）。这里把已校验 IP 一并返回，传输层用 --resolve
 * 钉住它；URL 中的主机名保持不变，因此 TLS SNI 与证书主机名校验仍然有效。
 *
 * 第三个参数仅供离线测试注入解析结果；生产调用不得传入，避免绕过真实 DNS。
 * $public_only=false 用于管理员配置的节点间迁移（允许内网地址），但仍要求
 * HTTP(S)、无 userinfo、解析结果全部是合法 IP，并同样钉住首条结果。
 *
 * @param mixed      $url
 * @param bool       $public_only
 * @param array|null $resolved_ips
 * @return array|false url/host/port/ip/resolve；非法目标返回 false
 */
/**
 * 管理员配置类目标（自建 S3/MinIO、内网 WebDAV、集群节点等）的 URL 校验。
 *
 * 与 ep_http_target($url, true) 的区别：允许私网/回环地址（内网自建服务是
 * 真实部署场景），但拒绝云元数据地址 169.254.169.254 / fd00:ec2::254（云
 * 主机凭据端点，不能作为备份/同步目标）、userinfo 与非 HTTP(S) 协议，并保留
 * DNS 全量解析（A + AAAA 都要合法 IP）。返回与 ep_http_target 相同结构，
 * 供调用方把 --resolve 钉在第一跳上。
 *
 * @param mixed      $url
 * @param array|null $resolved_ips
 * @param bool       $allow_public_only 预留；true 时等同 ep_http_target
 * @return array|false
 */
function ep_admin_http_target($url, $resolved_ips = null)
{
	if (!is_string($url) || $url === '') {
		return false;
	}

	$parts = @parse_url($url);

	if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
		return false;
	}

	$scheme = strtolower($parts['scheme']);

	if ($scheme !== 'http' && $scheme !== 'https') {
		return false;
	}

	if (isset($parts['user']) || isset($parts['pass'])) {
		return false;
	}

	$host = $parts['host'];

	if (strlen($host) > 2 && $host[0] === '[' && substr($host, -1) === ']') {
		$host = substr($host, 1, -1);
	}

	if ($host === '' || strpos($host, "'") !== false || preg_match('/[\s\x00-\x1f\x7f]/', $host)) {
		return false;
	}

	$port = isset($parts['port']) ? intval($parts['port']) : ($scheme === 'https' ? 443 : 80);

	if ($port < 1 || $port > 65535) {
		return false;
	}

	if ($resolved_ips === null) {
		$ips = array();

		if (filter_var($host, FILTER_VALIDATE_IP)) {
			$ips[] = $host;
		}
		else {
			$resolved = @gethostbynamel($host);

			if (is_array($resolved)) {
				$ips = $resolved;
			}

			if (function_exists('dns_get_record')) {
				$aaaa = @dns_get_record($host, DNS_AAAA);

				if (is_array($aaaa)) {
					foreach ($aaaa as $record) {
						if (is_array($record) && isset($record['ipv6']) && $record['ipv6'] !== '') {
							$ips[] = $record['ipv6'];
						}
					}
				}
			}
		}
	}
	else {
		$ips = $resolved_ips;
	}

	$ips = array_values(array_unique($ips));

	if (count($ips) === 0) {
		return false;
	}

	foreach ($ips as $ip) {
		if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
			return false;
		}

		/* 云元数据地址永远拒绝（即使允许内网）。 */
		if ($ip === '169.254.169.254' || strtolower($ip) === 'fd00:ec2::254') {
			return false;
		}
	}

	$ip = $ips[0];
	$resolve_ip = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $ip . ']' : $ip;

	return array(
		'url' => $url,
		'host' => $host,
		'port' => $port,
		'ip' => $ip,
		'resolve' => $host . ':' . $port . ':' . $resolve_ip,
	);
}

/**
 * 管理员配置类 URL 是否可请求（允许内网，拒绝元数据/userinfo/非 HTTP(S)）。
 *
 * @param mixed $url
 * @return bool
 */
function ep_is_admin_http_url($url)
{
	return ep_admin_http_target($url) !== false;
}

function ep_http_target($url, $public_only = true, $resolved_ips = null)
{
	if (!is_string($url) || $url === '') {
		return false;
	}

	$parts = @parse_url($url);

	if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
		return false;
	}

	$scheme = strtolower($parts['scheme']);

	if (!in_array($scheme, array('http', 'https'), true)) {
		return false;
	}

	// user:pass@host 常用于混淆真实主机，下载与迁移均无此需求。
	if (isset($parts['user']) || isset($parts['pass'])) {
		return false;
	}

	$host = $parts['host'];

	/* parse_url 对 IPv6 字面量保留方括号（https://[2001:db8::1]/ 的 host
	 * 是 "[2001:db8::1]"），先去掉方括号再做 IP/DNS 校验。 */
	if (strlen($host) > 2 && $host[0] === '[' && substr($host, -1) === ']') {
		$host = substr($host, 1, -1);
	}

	if ($host === '' || strpos($host, "'") !== false || preg_match('/[\s\x00-\x1f\x7f]/', $host)) {
		return false;
	}

	$port = isset($parts['port']) ? intval($parts['port']) : ($scheme === 'https' ? 443 : 80);

	if ($port < 1 || $port > 65535) {
		return false;
	}

	if ($resolved_ips === null) {
		$ips = array();

		if (filter_var($host, FILTER_VALIDATE_IP)) {
			$ips[] = $host;
		}
		else {
			$resolved = @gethostbynamel($host);

			if (is_array($resolved)) {
				$ips = $resolved;
			}

			/* 无条件同时查 AAAA：只查 A 会漏掉「公网 A + 私网 AAAA」的混合
			 * 解析；而传输层可能优先走 AAAA，等于放行一次内网访问。 */
			if (function_exists('dns_get_record')) {
				$aaaa = @dns_get_record($host, DNS_AAAA);

				if (is_array($aaaa)) {
					foreach ($aaaa as $record) {
						if (is_array($record) && isset($record['ipv6']) && $record['ipv6'] !== '') {
							$ips[] = $record['ipv6'];
						}
					}
				}
			}
		}
	}
	else {
		$ips = $resolved_ips;
	}

	$ips = array_values(array_unique($ips));

	if (count($ips) === 0) {
		return false;
	}

	foreach ($ips as $ip) {
		if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
			return false;
		}
	}

	if ($public_only && !ep_url_ips_are_public($ips)) {
		return false;
	}

	$ip = $ips[0];
	$resolve_ip = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $ip . ']' : $ip;

	return array(
		'url' => $url,
		'host' => $host,
		'port' => $port,
		'ip' => $ip,
		'resolve' => $host . ':' . $port . ':' . $resolve_ip,
	);
}

/**
 * 是否为可安全请求的公网 HTTP(S) 地址。
 *
 * @param mixed $url
 * @return bool
 */
function ep_is_public_http_url($url)
{
	return ep_http_target($url, true) !== false;
}

/**
 * 是否为可安全请求的公网 HTTPS 地址。
 *
 * 用于「下载并安装远端软件包」这类必须保证完整性的场景：明文 HTTP 下中间人可
 * 同时替换下载地址与响应里自带的 md5，接收方拿同一份被篡改的数据做校验等于
 * 没有校验。因此这里在 ep_is_public_http_url() 的公网判定之上，额外要求协议
 * 必须是 https。
 *
 * @param mixed $url
 * @return bool
 */
function ep_is_public_https_url($url)
{
	if (!is_string($url) || $url === '') {
		return false;
	}

	$parts = @parse_url($url);

	if (!is_array($parts) || !isset($parts['scheme']) || strtolower($parts['scheme']) !== 'https') {
		return false;
	}

	return ep_is_public_http_url($url);
}

/**
 * 归一化应用商店地址，只接受 host[:port]。
 *
 * 设置项 webapp_url 历史上被当成裸主机名使用，但没有任何校验：写成
 * `http://host` 或 `host/path?x=` 时会被拼成明文/畸形 URL。这里统一收敛为
 * 纯主机名（可带端口），带协议、路径、查询、空白或用户信息的一律判为非法，
 * 由调用方拒绝而不是退回明文。
 *
 * @param mixed $raw
 * @return string 合法主机名；非法返回空串
 */
function ep_webapp_store_host($raw)
{
	$host = is_scalar($raw) ? trim(strval($raw)) : '';

	if ($host === '') {
		return 'webapp.kanglesoft.com';
	}

	if ($host === 'http' || $host === 'https') {
		return '';
	}

	/* 定界符 # 出现在字符组内也必须转义，否则 PCRE 报
	 * “Unknown modifier '@'”并返回 false，等于整条快速拒绝正则失效。 */
	if (preg_match('~[/\\\\?#@\s]~', $host)) {
		return '';
	}

	if (!preg_match('/^([A-Za-z0-9.\-]+)(?::([0-9]{1,5}))?$/', $host, $m)) {
		return '';
	}

	if (isset($m[2]) && $m[2] !== '' && (intval($m[2]) < 1 || intval($m[2]) > 65535)) {
		return '';
	}

	$name = $m[1];

	if (strlen($name) > 253 || strpos($name, '..') !== false) {
		return '';
	}

	foreach (explode('.', $name) as $label) {
		if ($label === '' || strlen($label) > 63 || $label[0] === '-' || substr($label, -1) === '-') {
			return '';
		}
	}

	return $host;
}
