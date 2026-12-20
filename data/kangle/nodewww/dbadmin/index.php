<?php
/**
 * phpMyAdmin 入口重定向（修复问题[2]）
 *
 * 内置 _dbadmin vhost 的 doc_root 为 nodewww/dbadmin，phpMyAdmin 内置位于
 * nodewww/dbadmin/mysql；安全补丁自动同步后新版会落在独立运行目录
 * nodewww/dbadmin/runtime（不修改 git 跟踪的 mysql 目录）。这里优先跳转到
 * runtime/，不存在时回退 mysql/。easypanel 后台“mysql管理”按钮链接到
 * :3313/ 根路径，此文件让 :3313/ 与 :3313/index.php 正确 302 到 phpMyAdmin。
 *
 * 注意：必须原样透传查询字符串（如 easypanel 下发的 pma_token 单点登录令牌）。
 * 否则令牌会在此 302 跳转中被丢弃，导致 phpMyAdmin 无法完成自动登录（回退到
 * SignonURL 形成重定向死循环）。
 */
$qs = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== ''
    ? '?' . $_SERVER['QUERY_STRING']
    : '';
$pmaDir = is_file(__DIR__ . '/runtime/index.php') ? 'runtime/' : 'mysql/';
if ($pmaDir === 'runtime/' && !is_file(__DIR__ . '/runtime/libraries/classes/Version.php')) {
	$pmaDir = 'mysql/';
}
header('Location: ' . $pmaDir . $qs);
exit;
