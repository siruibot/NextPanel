<?php
/**
 * 文件管理属主继承与解压覆盖回滚回归（可靠性 / 可用性 / 稳定性）。
 *
 * 面板文件管理以 root 运行：move_uploaded_file / fopen / 7z 解压 / mkdir / copy
 * 产生的新文件默认属主 root（上传临时文件还常为 0600），站点 PHP-FPM/FTP 以
 * 站点 uid 运行会读不到或改不了。现统一 adoptMeta/adoptTreeMeta 继承旧目标或
 * 父目录属主；解压搬移先备份旧项，失败逆序删除新项并恢复旧项，避免半途覆盖。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$src = (string) @file_get_contents($web . '/framework/api/filemanager.api.php');

$pass = 0;
$fail = 0;
function fmown_check($label, $actual, $expected = true)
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

function fmown_extract_method($src, $name)
{
	$start = strpos($src, 'private function ' . $name . '(');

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
				$body = substr($src, $start, $i - $start + 1);
				return preg_replace('/^\s*private\s+function/', 'public function', $body, 1);
			}
		}
	}

	return '';
}

$adopt = fmown_extract_method($src, 'adoptMeta');
fmown_check('filemanager 提供 adoptMeta()', $adopt !== '');

if ($adopt !== '') {
	eval('class FmAdoptProbe { ' . $adopt . ' }');
	$p = new FmAdoptProbe();

	$tmp = sys_get_temp_dir() . '/ep_fmown_' . getmypid() . '_' . bin2hex(random_bytes(4));
	@mkdir($tmp, 0700, true);
	$ref = $tmp . '/ref';
	$file = $tmp . '/file.txt';
	@mkdir($ref, 0755, true);
	@file_put_contents($file, 'hello');
	@chmod($file, 0600);
	$p->adoptMeta($file, $ref, 0644);
	fmown_check('adoptMeta 按参考权限设置 0644', (@fileperms($file) & 0777) === 0644);
	fmown_check('adoptMeta 不改文件内容', (string) @file_get_contents($file) === 'hello');

	@chmod($file, 0604);
	$p->adoptMeta($file, $ref, null);
	fmown_check('adoptMeta 不传权限时保留原权限', (@fileperms($file) & 0777) === 0604);

	$target = $tmp . '/target.txt';
	$link = $tmp . '/link.txt';
	@file_put_contents($target, 't');
	@chmod($target, 0644);
	@symlink($target, $link);
	$p->adoptMeta($link, $ref, 0600);
	fmown_check('adoptMeta 拒绝跟随符号链接改权限', (@fileperms($target) & 0777) === 0644);

	$p->adoptMeta($tmp . '/missing.txt', $ref, 0644);
	fmown_check('adoptMeta 目标不存在时安全跳过', !file_exists($tmp . '/missing.txt'));

	$tree_fn = fmown_extract_method($src, 'adoptTreeMeta');
	if ($tree_fn !== '') {
		eval('class FmAdoptTreeProbe { ' . $tree_fn . ' }');

		try {
			$tp = new FmAdoptTreeProbe();
			fmown_check('adoptTreeMeta 提取可实例化', true);
		}
		catch (Throwable $e) {
			// adoptTreeMeta 内部调用 $this->adoptMeta，这里仅验证源码接线。
			fmown_check('adoptTreeMeta 依赖 adoptMeta 接线', strpos($src, 'private function adoptMeta(') !== false);
		}
	}

	@unlink($link);
	@unlink($target);
	@unlink($file);
	@rmdir($ref);
	@rmdir($tmp);
}

fmown_check('提供 adoptTreeMeta() 与 removeEntry()',
	strpos($src, 'private function adoptTreeMeta(') !== false
	&& strpos($src, 'private function removeEntry(') !== false);

fmown_check('writeFile 覆盖沿用旧属主/新建继承父目录属主',
	strpos($src, '$meta_ref = dirname($target);') !== false
	&& strpos($src, '$this->adoptMeta($tmp, $meta_ref, $old_mode);') !== false
	&& strpos($src, '@chown($tmp, $uid);') === false);

fmown_check('上传单分片与合并落盘均继承属主与权限',
	substr_count($src, '$this->adoptMeta($target, $meta_ref, $meta_mode);') >= 2
	&& strpos($src, "return \$this->fail('保存失败：'") !== false);

fmown_check('mkdir/compress/copy 均继承站点属主',
	strpos($src, '$this->adoptMeta($target, dirname($target));') !== false
	&& strpos($src, '$this->adoptMeta($out, dirname($out), 0644);') !== false
	&& strpos($src, '$this->adoptTreeMeta($dst, $src);') !== false
	&& strpos($src, '$this->adoptMeta($dst, $src, $perms !== false ? ($perms & 0777) : 0644);') !== false);

fmown_check('解压搬移先备份旧目标、失败逆序删除新项并恢复旧项',
	strpos($src, '$prevDir = $tmp . \'/.ep_prev_\' . $this->randToken();') !== false
	&& strpos($src, '$this->adoptTreeMeta($to, $meta_ref);') !== false
	&& strpos($src, '$this->removeEntry($m[\'to\']);') !== false
	&& strpos($src, '@rename($m[\'prev\'], $m[\'to\']);') !== false);

fmown_check('解压临时目录优先建在 root 拥有的 ROOT（防止站点用户调包符号链接）',
	strpos($src, '$stage_base = self::ROOT;') !== false
	&& strpos($src, '$root_perms & 0022') !== false
	&& strpos($src, "\$tmp = \$stage_base . '/.ep_extract_' . \$this->randToken();") !== false);

fmown_check('分片上传残留清理按小时节流（避免每片全量 glob）',
	strpos($src, "\$marker = \$base . '/.last_sweep';") !== false
	&& strpos($src, '($now - $last) < 3600') !== false
	&& strpos($src, '@ep_write_file_atomic($marker, strval($now), 0644);') !== false);

printf("\nPHP filemanager_owner_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
