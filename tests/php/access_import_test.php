<?php
/**
 * 管理端过滤关键字导入（access::readFile）安全 / 可靠性 / 并发回归。
 *
 * 旧实现：
 *   1. 没有 require_post()：虽然后台 CSRF 守卫只校验 POST，方法自身仍应显式
 *      拒绝 GET（防御纵深，与其它导入/写操作一致）。
 *   2. 建表/建链与逐关键词 insertResponse() 均会调用 WHM，导入文件大时长时间
 *      持有文件会话锁，阻塞同一管理员其它页面请求。
 *   3. insertResponse() 返回 false（数据库或访问链写入异常）被完全忽略，
 *      仍跳回列表页，用户看不到失败条目，误以为整批导入成功。
 */
$root = dirname(__DIR__, 2);
$src = (string) @file_get_contents($root . '/data/kangle/nodewww/webftp/admin/control/access.ctl.php');

function access_import_extract_body($src, $method)
{
	$needle = 'function ' . $method . '(';
	$pos = strpos($src, $needle);
	if ($pos === false) {
		return null;
	}
	$start = strpos($src, '{', $pos);
	if ($start === false) {
		return null;
	}
	$depth = 0;
	$len = strlen($src);
	for ($i = $start; $i < $len; ++$i) {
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
	return null;
}

$pass = 0;
$fail = 0;
function access_import_check($label, $actual, $expected = true)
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

$body = access_import_extract_body($src, 'readFile');
access_import_check('提取 readFile() 方法体', $body !== null);
if ($body !== null) {
	$post_pos = strpos($body, 'require_post()');
	$upload_pos = strpos($body, 'is_uploaded_file(');
	access_import_check('readFile 强制 POST', $post_pos !== false);
	access_import_check('require_post 先于上传来源校验',
		$post_pos !== false && $upload_pos !== false && $post_pos < $upload_pos);

	$rel_pos = strpos($body, 'ep_session_release_lock()');
	$filter_pos = strpos($body, '$this->filterr()');
	$apply_pos = strpos($body, '$this->applyFilterChanges($values)');
	access_import_check('readFile 释放文件会话锁', $rel_pos !== false);
	access_import_check('释放锁先于 filterr/applyFilterChanges 慢调用',
		$rel_pos !== false && $filter_pos !== false && $apply_pos !== false
		&& $rel_pos < $filter_pos && $rel_pos < $apply_pos);

	access_import_check('readFile 检查 applyFilterChanges 失败返回值且不再逐条 insertResponse',
		strpos($body, 'if ($this->applyFilterChanges($values)) {') !== false
		&& strpos($body, '$this->insertResponse(') === false);
	access_import_check('readFile 失败时提示用户（不部分生效）',
		strpos($body, '导入失败：共 ') !== false
		&& strpos($body, "'msg.html'") !== false);
}

printf("\nPHP access_import_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
