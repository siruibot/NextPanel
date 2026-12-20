<?php
needRole('vhost');
define('BEGIN', 'BEGIN');
define('TABLENAME', '!anticc');
define('ACTION', 'table:!anticc');
class AnticcControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function anticcFrom()
	{
		// 读取抗 CC 规则链与建表需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$user = daocall('vhost', 'getVhost', array(getRole('vhost')));
		// 站点行缺失时 doc_root 会退化为空串，进而读取根目录下的 access.xml。
		$user = is_array($user) ? $user : array();
		$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';

		$this->anticcAddTable();

		if ($this->access->findChain(BEGIN, TABLENAME)) {
			$this->_tpl->assign('at', 1);
		}

		$result = $this->access->listChain(TABLENAME);

		/* access.xml 与链路结构无关：提到循环外只读一次，避免每条 chain
		 * 都重复读盘（大站点 access.xml 可能较大）。
		 *
		 * 该文件位于站点用户可写目录，而本读取由面板进程（通常是 root）执行：
		 *   - 站点用户可把它换成指向 /dev/zero 或其它 root 文件的软链，让面板
		 *     每次打开页面都把任意文件读进内存，造成面板 worker OOM/跨租户 DoS；
		 *   - 指向其它站点 access.xml 时，还能把对方的 CC 模式解析进本页表单。
		 * 只接受「站点目录下、非软链的普通文件」，并限制读取上限。 */
		$access_xml = '';
		$access_file = $doc_root . '/access.xml';

		if ($doc_root !== '') {
			$access_size = @filesize($access_file);

			if ($access_size !== false && $access_size <= 8388608
				&& !is_link($access_file) && is_file($access_file)) {
				$raw = @file_get_contents($access_file, false, null, 0, 8388608);
				$access_xml = $raw === false ? '' : $raw;
			}
		}

		$white_urls = [];
		if ($result) {
			foreach ($result->children() as $chain) {
				foreach ($chain->children() as $name=>$ch) {
					if($name == 'mark_anti_cc'){
						preg_match("/<html id=\'anticc_(.*?)\'>/", $access_xml, $match);
						// access.xml 缺失/不可读时 $match[1] 未定义，原实现会告警并
						// 把 null 当成模式写回，保存后 CC 模式变成空。
						$mode = isset($match[1]) ? $match[1] : '';
						$cc = array('request' => (string) $ch['request'], 'second' => (string) $ch['second'], 'wl' => (string) $ch['wl'], 'flush' => (string) $ch['flush'], 'fix_url' => (string) $ch['fix_url'], 'skip_cache' => (string) $ch['skip_cache'], 'mode' => $mode);

						$this->_tpl->assign('cc', $cc);
					}elseif($name == 'acl_srcs'){
						$this->_tpl->assign('whiteip', str_replace('|',"\r\n",$ch));
					}elseif($name == 'acl_file_ext'){
						$this->_tpl->assign('whiteext', $ch);
					}elseif($name == 'acl_url'){
						$white_urls[] = $ch;
					}
				}
			}
		}

		$mode_list = $this->anticc_mode();
		$modes = [];
		foreach($mode_list as $key => $item){
			if($item['show']){
				$modes[$key] = $item['name'];
			}
		}
		$this->_tpl->assign('modes', $modes);
		$this->_tpl->assign('whiteurl', implode("\r\n", $white_urls));

		return $this->_tpl->fetch('anticc/anticcfrom.html');
	}

	private function anticc_mode(){
		$mode_list = [
			'redirect' => [
				'name' => '普通跳转模式',
				'html' => "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nConnection: keep-alive\r\nCache-Control: no-cache,no-store\r\n\r\n<html id='anticc_redirect'><body><script language='javascript'>{{revert:cbk_var}};cbk_defender_{{session_key}}=cbk_var;cbk_var='';window.location=cbk_defender_{{session_key}};</script></body></html>",
				'show' => true
			],
			'timeout' => [
				'name' => '延时跳转模式',
				'html' => "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nConnection: keep-alive\r\nCache-Control: no-cache,no-store\r\n\r\n<!DOCTYPE html><html id='anticc_timeout'><head><title></title><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1,minimum-scale=1,maximum-scale=1,user-scalable=no\"><meta name=\"renderer\" content=\"webkit\"><meta http-equiv=\"x-ua-compatible\" content=\"IE=edge,chrome=1\"><style>*{box-sizing:border-box}html{color-scheme:light dark}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',sans-serif;background:linear-gradient(160deg,#eef2ff,#f8fafc);color:#1e293b}.box{width:100%;max-width:420px;padding:32px 28px;border:1px solid rgba(99,102,241,.18);border-radius:20px;background:rgba(255,255,255,.92);box-shadow:0 24px 60px -30px rgba(30,41,59,.35);text-align:center}.logo{font-size:40px;line-height:1;margin-bottom:12px}.hd{font-size:15px;line-height:1.8;margin-bottom:22px;color:#334155}.btn{min-height:44px;padding:10px 28px;border:0;border-radius:12px;background:#4f46e5;color:#fff;font:inherit;font-size:15px;font-weight:600;cursor:pointer;box-shadow:0 10px 24px -16px #4f46e5}.btn:hover{background:#4338ca}.btn:focus-visible{outline:2px solid #4f46e5;outline-offset:2px}.btn:disabled{background:#94a3b8;cursor:default;box-shadow:none}.tip{min-height:18px;margin-top:14px;color:#64748b;font-size:12px;line-height:1.5}.track{position:relative;width:100%;max-width:280px;height:44px;margin:0 auto;overflow:hidden;border-radius:12px;background:#e2e8f0;-webkit-user-select:none;user-select:none;touch-action:none}.fill{position:absolute;left:0;top:0;height:100%;width:0;background:#c7d2fe}.label{position:absolute;left:0;top:0;width:100%;height:44px;line-height:44px;color:#475569;font-size:13px}.handle{position:absolute;left:0;top:0;width:44px;height:44px;line-height:44px;border-radius:12px;background:#fff;color:#4f46e5;font-size:20px;font-weight:700;box-shadow:0 2px 8px rgba(15,23,42,.18);cursor:grab}.ok .fill{background:#bbf7d0}.ok .handle{color:#15803d}.q{margin-bottom:16px;color:#0f172a;font-size:22px;font-weight:700;letter-spacing:2px}.ipt{width:120px;height:40px;padding:0 10px;border:1px solid #94a3b8;border-radius:10px;text-align:center;font:inherit;font-size:16px;color:#0f172a;background:#fff}.ipt:focus{outline:none;border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.16)}.progress{height:8px;margin-top:18px;overflow:hidden;border-radius:999px;background:#e2e8f0}.progress-bar{height:100%;width:0;background:linear-gradient(90deg,#6366f1,#8b5cf6);transition:width .4s ease}@media (max-width:480px){body{padding:14px}.box{padding:24px 18px;border-radius:16px}}@media (prefers-color-scheme:dark){body{background:linear-gradient(160deg,#0f172a,#111827);color:#e2e8f0}.box{border-color:rgba(129,140,248,.28);background:rgba(30,41,59,.92);box-shadow:0 24px 60px -30px #000}.hd{color:#cbd5e1}.tip{color:#94a3b8}.track{background:#334155}.label{color:#cbd5e1}.fill{background:#4f46e5}.handle{background:#e2e8f0}.q{color:#f8fafc}.ipt{border-color:#475569;background:#0f172a;color:#f8fafc}.progress{background:#334155}}@media (prefers-reduced-motion:reduce){.progress-bar{transition:none}}</style></head><body><div class=\"box\"><div class=\"logo\"><div style='font-size:40px'>🛡️</div></div><div class=\"tip\"><small><div>当前网站访问人数较多</div><div>系统正在自动为您分配最快的服务器</div></small></div><div class=\"progress\"><div id=\"progress-bar\" class=\"progress-bar progress-bar-success\" role=\"progressbar\" aria-valuemin=\"0\" aria-valuemax=\"100\" style=\"width:0%\"></div></div></div><script>{{revert:caihong_defender_tmp}};caihong_defender_{{session_key}}=caihong_defender_tmp;caihong_defender_tmp='';function progress(p){document.getElementById(\"progress-bar\").style.width=p+\"%\"}setTimeout(function(){progress(\"5\");setTimeout(function(){progress(\"60\");setTimeout(function(){progress(\"95\");window.location.href=caihong_defender_{{session_key}};},500);},500);},300);</script></body></html>",
				'show' => true
			],
			'click' => [
				'name' => '点击验证模式',
				'html' => "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nConnection: keep-alive\r\nCache-Control: no-cache,no-store\r\n\r\n<!DOCTYPE html><html id='anticc_click'><head><meta charset='utf-8'><title>请进行安全验证</title><meta name='viewport' content='width=device-width,initial-scale=1'><style>*{box-sizing:border-box}html{color-scheme:light dark}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',sans-serif;background:linear-gradient(160deg,#eef2ff,#f8fafc);color:#1e293b}.box{width:100%;max-width:420px;padding:32px 28px;border:1px solid rgba(99,102,241,.18);border-radius:20px;background:rgba(255,255,255,.92);box-shadow:0 24px 60px -30px rgba(30,41,59,.35);text-align:center}.logo{font-size:40px;line-height:1;margin-bottom:12px}.hd{font-size:15px;line-height:1.8;margin-bottom:22px;color:#334155}.btn{min-height:44px;padding:10px 28px;border:0;border-radius:12px;background:#4f46e5;color:#fff;font:inherit;font-size:15px;font-weight:600;cursor:pointer;box-shadow:0 10px 24px -16px #4f46e5}.btn:hover{background:#4338ca}.btn:focus-visible{outline:2px solid #4f46e5;outline-offset:2px}.btn:disabled{background:#94a3b8;cursor:default;box-shadow:none}.tip{min-height:18px;margin-top:14px;color:#64748b;font-size:12px;line-height:1.5}.track{position:relative;width:100%;max-width:280px;height:44px;margin:0 auto;overflow:hidden;border-radius:12px;background:#e2e8f0;-webkit-user-select:none;user-select:none;touch-action:none}.fill{position:absolute;left:0;top:0;height:100%;width:0;background:#c7d2fe}.label{position:absolute;left:0;top:0;width:100%;height:44px;line-height:44px;color:#475569;font-size:13px}.handle{position:absolute;left:0;top:0;width:44px;height:44px;line-height:44px;border-radius:12px;background:#fff;color:#4f46e5;font-size:20px;font-weight:700;box-shadow:0 2px 8px rgba(15,23,42,.18);cursor:grab}.ok .fill{background:#bbf7d0}.ok .handle{color:#15803d}.q{margin-bottom:16px;color:#0f172a;font-size:22px;font-weight:700;letter-spacing:2px}.ipt{width:120px;height:40px;padding:0 10px;border:1px solid #94a3b8;border-radius:10px;text-align:center;font:inherit;font-size:16px;color:#0f172a;background:#fff}.ipt:focus{outline:none;border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.16)}.progress{height:8px;margin-top:18px;overflow:hidden;border-radius:999px;background:#e2e8f0}.progress-bar{height:100%;width:0;background:linear-gradient(90deg,#6366f1,#8b5cf6);transition:width .4s ease}@media (max-width:480px){body{padding:14px}.box{padding:24px 18px;border-radius:16px}}@media (prefers-color-scheme:dark){body{background:linear-gradient(160deg,#0f172a,#111827);color:#e2e8f0}.box{border-color:rgba(129,140,248,.28);background:rgba(30,41,59,.92);box-shadow:0 24px 60px -30px #000}.hd{color:#cbd5e1}.tip{color:#94a3b8}.track{background:#334155}.label{color:#cbd5e1}.fill{background:#4f46e5}.handle{background:#e2e8f0}.q{color:#f8fafc}.ipt{border-color:#475569;background:#0f172a;color:#f8fafc}.progress{background:#334155}}@media (prefers-reduced-motion:reduce){.progress-bar{transition:none}}</style></head><body><div class='box'><div class='logo'>&#128737;</div><div class='hd'>很抱歉，当前访问人数过多，请完成<strong>安全验证</strong>后继续访问</div><button type='button' id='anticc_btn' class='btn'>点击验证并继续</button><div class='tip' id='anticc_tip'></div></div><script>{{revert:cbk_var}}cbk_defender_{{session_key}}=cbk_var;cbk_var='';(function(){var b=document.getElementById('anticc_btn');b.addEventListener('click',function(){b.disabled=true;b.innerHTML='验证成功，正在跳转...';document.getElementById('anticc_tip').innerHTML='若长时间未跳转，请刷新页面重试';location.href=cbk_defender_{{session_key}};});})();</script></body></html>",
				'show' => true
			],
			'slideverify' => [
				'name' => '滑动验证码模式',
				'html' => "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nConnection: keep-alive\r\nCache-Control: no-cache,no-store\r\n\r\n<!DOCTYPE html><html id='anticc_slideverify'><head><meta charset='utf-8'><title>请进行安全验证</title><meta name='viewport' content='width=device-width,initial-scale=1,user-scalable=no'><style>*{box-sizing:border-box}html{color-scheme:light dark}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',sans-serif;background:linear-gradient(160deg,#eef2ff,#f8fafc);color:#1e293b}.box{width:100%;max-width:420px;padding:32px 28px;border:1px solid rgba(99,102,241,.18);border-radius:20px;background:rgba(255,255,255,.92);box-shadow:0 24px 60px -30px rgba(30,41,59,.35);text-align:center}.logo{font-size:40px;line-height:1;margin-bottom:12px}.hd{font-size:15px;line-height:1.8;margin-bottom:22px;color:#334155}.btn{min-height:44px;padding:10px 28px;border:0;border-radius:12px;background:#4f46e5;color:#fff;font:inherit;font-size:15px;font-weight:600;cursor:pointer;box-shadow:0 10px 24px -16px #4f46e5}.btn:hover{background:#4338ca}.btn:focus-visible{outline:2px solid #4f46e5;outline-offset:2px}.btn:disabled{background:#94a3b8;cursor:default;box-shadow:none}.tip{min-height:18px;margin-top:14px;color:#64748b;font-size:12px;line-height:1.5}.track{position:relative;width:100%;max-width:280px;height:44px;margin:0 auto;overflow:hidden;border-radius:12px;background:#e2e8f0;-webkit-user-select:none;user-select:none;touch-action:none}.fill{position:absolute;left:0;top:0;height:100%;width:0;background:#c7d2fe}.label{position:absolute;left:0;top:0;width:100%;height:44px;line-height:44px;color:#475569;font-size:13px}.handle{position:absolute;left:0;top:0;width:44px;height:44px;line-height:44px;border-radius:12px;background:#fff;color:#4f46e5;font-size:20px;font-weight:700;box-shadow:0 2px 8px rgba(15,23,42,.18);cursor:grab}.ok .fill{background:#bbf7d0}.ok .handle{color:#15803d}.q{margin-bottom:16px;color:#0f172a;font-size:22px;font-weight:700;letter-spacing:2px}.ipt{width:120px;height:40px;padding:0 10px;border:1px solid #94a3b8;border-radius:10px;text-align:center;font:inherit;font-size:16px;color:#0f172a;background:#fff}.ipt:focus{outline:none;border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.16)}.progress{height:8px;margin-top:18px;overflow:hidden;border-radius:999px;background:#e2e8f0}.progress-bar{height:100%;width:0;background:linear-gradient(90deg,#6366f1,#8b5cf6);transition:width .4s ease}@media (max-width:480px){body{padding:14px}.box{padding:24px 18px;border-radius:16px}}@media (prefers-color-scheme:dark){body{background:linear-gradient(160deg,#0f172a,#111827);color:#e2e8f0}.box{border-color:rgba(129,140,248,.28);background:rgba(30,41,59,.92);box-shadow:0 24px 60px -30px #000}.hd{color:#cbd5e1}.tip{color:#94a3b8}.track{background:#334155}.label{color:#cbd5e1}.fill{background:#4f46e5}.handle{background:#e2e8f0}.q{color:#f8fafc}.ipt{border-color:#475569;background:#0f172a;color:#f8fafc}.progress{background:#334155}}@media (prefers-reduced-motion:reduce){.progress-bar{transition:none}}</style></head><body><div class='box'><div class='logo'>&#128737;</div><div class='hd'>网站当前访问量较大，请拖动滑块完成验证后继续访问</div><div class='track' id='sv_track'><div class='fill' id='sv_fill'></div><div class='label' id='sv_label'>请按住滑块拖到最右侧</div><div class='handle' id='sv_handle'>&raquo;</div></div></div><script>{{revert:caihong_defender_tmp}};caihong_defender__{{session_key}}=caihong_defender_tmp;caihong_defender_tmp='';(function(){var t=document.getElementById('sv_track'),h=document.getElementById('sv_handle'),f=document.getElementById('sv_fill'),l=document.getElementById('sv_label'),dragging=false,off=0,done=false;function px(e){return (e.touches&&e.touches.length)?e.touches[0].clientX:e.clientX;}function mx(){return t.offsetWidth-h.offsetWidth;}function start(e){if(done)return;dragging=true;off=px(e)-h.offsetLeft;}function move(e){if(!dragging||done)return;if(e.cancelable)e.preventDefault();var x=px(e)-off,m=mx();if(x<0)x=0;if(x>m)x=m;h.style.left=x+'px';f.style.width=(x+h.offsetWidth)+'px';if(x>=m-1){done=true;dragging=false;t.className='track ok';h.innerHTML='&#10003;';l.innerHTML='验证通过，正在跳转...';location.href=caihong_defender__{{session_key}};}}function end(){if(done||!dragging)return;dragging=false;h.style.left='0px';f.style.width='0px';}h.addEventListener('mousedown',start);h.addEventListener('touchstart',start);document.addEventListener('mousemove',move);document.addEventListener('touchmove',move,{passive:false});document.addEventListener('mouseup',end);document.addEventListener('touchend',end);})();</script></body></html>",
				'show' => true
			],
			'captcha' => [
				'name' => '算术验证模式',
				'html' => "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nConnection: keep-alive\r\nCache-Control: no-cache,no-store\r\n\r\n<!DOCTYPE html><html id='anticc_captcha'><head><meta charset='utf-8'><title>请进行安全验证</title><meta name='viewport' content='width=device-width,initial-scale=1,user-scalable=no'><style>*{box-sizing:border-box}html{color-scheme:light dark}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',sans-serif;background:linear-gradient(160deg,#eef2ff,#f8fafc);color:#1e293b}.box{width:100%;max-width:420px;padding:32px 28px;border:1px solid rgba(99,102,241,.18);border-radius:20px;background:rgba(255,255,255,.92);box-shadow:0 24px 60px -30px rgba(30,41,59,.35);text-align:center}.logo{font-size:40px;line-height:1;margin-bottom:12px}.hd{font-size:15px;line-height:1.8;margin-bottom:22px;color:#334155}.btn{min-height:44px;padding:10px 28px;border:0;border-radius:12px;background:#4f46e5;color:#fff;font:inherit;font-size:15px;font-weight:600;cursor:pointer;box-shadow:0 10px 24px -16px #4f46e5}.btn:hover{background:#4338ca}.btn:focus-visible{outline:2px solid #4f46e5;outline-offset:2px}.btn:disabled{background:#94a3b8;cursor:default;box-shadow:none}.tip{min-height:18px;margin-top:14px;color:#64748b;font-size:12px;line-height:1.5}.track{position:relative;width:100%;max-width:280px;height:44px;margin:0 auto;overflow:hidden;border-radius:12px;background:#e2e8f0;-webkit-user-select:none;user-select:none;touch-action:none}.fill{position:absolute;left:0;top:0;height:100%;width:0;background:#c7d2fe}.label{position:absolute;left:0;top:0;width:100%;height:44px;line-height:44px;color:#475569;font-size:13px}.handle{position:absolute;left:0;top:0;width:44px;height:44px;line-height:44px;border-radius:12px;background:#fff;color:#4f46e5;font-size:20px;font-weight:700;box-shadow:0 2px 8px rgba(15,23,42,.18);cursor:grab}.ok .fill{background:#bbf7d0}.ok .handle{color:#15803d}.q{margin-bottom:16px;color:#0f172a;font-size:22px;font-weight:700;letter-spacing:2px}.ipt{width:120px;height:40px;padding:0 10px;border:1px solid #94a3b8;border-radius:10px;text-align:center;font:inherit;font-size:16px;color:#0f172a;background:#fff}.ipt:focus{outline:none;border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.16)}.progress{height:8px;margin-top:18px;overflow:hidden;border-radius:999px;background:#e2e8f0}.progress-bar{height:100%;width:0;background:linear-gradient(90deg,#6366f1,#8b5cf6);transition:width .4s ease}@media (max-width:480px){body{padding:14px}.box{padding:24px 18px;border-radius:16px}}@media (prefers-color-scheme:dark){body{background:linear-gradient(160deg,#0f172a,#111827);color:#e2e8f0}.box{border-color:rgba(129,140,248,.28);background:rgba(30,41,59,.92);box-shadow:0 24px 60px -30px #000}.hd{color:#cbd5e1}.tip{color:#94a3b8}.track{background:#334155}.label{color:#cbd5e1}.fill{background:#4f46e5}.handle{background:#e2e8f0}.q{color:#f8fafc}.ipt{border-color:#475569;background:#0f172a;color:#f8fafc}.progress{background:#334155}}@media (prefers-reduced-motion:reduce){.progress-bar{transition:none}}</style></head><body><div class='box'><div class='logo'>&#128737;</div><div class='hd'>很抱歉，当前访问人数过多，请回答下面的问题后继续访问</div><div class='q' id='ac_q'></div><div><input type='text' id='ac_ans' class='ipt' inputmode='numeric' autocomplete='off' placeholder='请输入答案'> <button type='button' id='ac_ok' class='btn'>验证</button></div><div class='tip' id='ac_msg'></div></div><script>{{revert:cbk_var}}cbk_defender_{{session_key}}=cbk_var;cbk_var='';(function(){var a=Math.floor(Math.random()*8)+2,b=Math.floor(Math.random()*8)+2,ans=a+b;document.getElementById('ac_q').innerHTML=a+' + '+b+' = ?';var i=document.getElementById('ac_ans'),k=document.getElementById('ac_ok'),m=document.getElementById('ac_msg');function go(){if(parseInt(i.value,10)===ans){m.style.color='#16a34a';m.innerHTML='验证通过，正在跳转...';k.disabled=true;location.href=cbk_defender_{{session_key}};}else{m.style.color='#dc2626';m.innerHTML='答案不正确，请重试';i.value='';i.focus();}}k.addEventListener('click',go);i.addEventListener('keydown',function(e){if(e.keyCode===13){e.preventDefault();go();}});try{i.focus();}catch(err){}})();</script></body></html>",
				'show' => true
			],
			'vcode' => [
				'name' => '图形验证码模式',
				'html' => "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nConnection: keep-alive\r\nCache-Control: no-cache,no-store\r\n\r\n<!DOCTYPE html><html id='anticc_vcode'><head><title>访问验证</title><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><style>*{box-sizing:border-box}html,body{width:100%;min-height:100vh}body{display:flex;justify-content:center;align-items:center;margin:0;padding:20px;text-align:center;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',sans-serif;font-size:14px;background:linear-gradient(160deg,#eef2ff,#f8fafc);color:#334155}.main{width:100%;max-width:456px;padding:28px 24px;border:1px solid rgba(99,102,241,.18);border-radius:20px;background:rgba(255,255,255,.94);box-shadow:0 24px 60px -30px rgba(30,41,59,.35)}.warncontenter{height:auto;min-height:240px;margin:0;padding-top:10px}.captcha-text{width:auto;height:auto;margin:0 0 8px;font-size:20px;font-weight:700;color:#0f172a;line-height:1.4}.visit-ip{text-align:center;margin:0 0 18px;line-height:1.7;color:#475569}.capture-img{float:none;margin:0 0 14px;width:auto}.capture-img span{margin:0;line-height:40px}.capture-img span img{max-width:100%;width:160px;border-radius:8px;vertical-align:middle}.capture-input{display:flex;flex-wrap:wrap;gap:10px;justify-content:center;align-items:center}.code-input{width:min(180px,100%);height:40px;margin:0;padding:0 12px;border:1px solid #94a3b8;border-radius:10px;font:inherit;font-size:16px;color:#0f172a;background:#fff;outline:none}.code-input:focus{border-color:#4f46e5;box-shadow:0 0 0 3px rgba(79,70,229,.16)}.code-btn{width:auto;min-width:120px;height:40px;line-height:40px;margin:0;padding:0 22px;border:0;border-radius:10px;background:#4f46e5;color:#fff;font:inherit;font-weight:600;cursor:pointer}.code-btn:hover{background:#4338ca}@media (max-width:480px){body{padding:14px}.main{padding:22px 16px;border-radius:16px}}@media (prefers-color-scheme:dark){body{background:linear-gradient(160deg,#0f172a,#111827);color:#cbd5e1}.main{border-color:rgba(129,140,248,.28);background:rgba(30,41,59,.94);box-shadow:0 24px 60px -30px #000}.captcha-text{color:#f8fafc}.visit-ip{color:#cbd5e1}.code-input{border-color:#475569;background:#0f172a;color:#f8fafc}.code-btn{background:#6366f1}}</style></head><body><div class=\"main\"><div class=\"warncontenter\"><div class=\"captcha-text\">验证码访问</div><div class=\"visit-ip\">当前网站访问量过大，请输入验证码继续浏览</div><div class=\"form\" style=\"margin-top:40px\"><form action=\"/KANGLE_CCIMG.php\" method=\"GET\"><input name='k' value='{{session_key}}' type='hidden'><div class=\"captcha\"><div class=\"capture-img\"><span><img src=\"/KANGLE_CCIMG.php?k={{session_key}}\" alt=\"验证码\"></span></div><div class=\"capture-input\"><input type=\"text\" name=\"v\" class=\"code-input\" placeholder=\"输入验证码\" autocomplete=\"off\"><input type=\"submit\" value=\"确定\" class=\"code-btn\"></div></div></form></div></div></div></body></html>",
				'show' => true
			],
		];
		if(!file_exists('/var/run/cdnbest.pid')){
			unset($mode_list['vcode']);
		}
		return $mode_list;
	}

	public function anticcAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$check_result = apicall('access', 'checkAccess', array('ent'));

		if ($check_result !== true) {
			exit($check_result);
		}

		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$mode = ep_request_str('mode');
		$mode_list = $this->anticc_mode();
		if(!array_key_exists($mode, $mode_list))exit('未知防护模式');
		$msg = $mode_list[$mode]['html'];

		// 负数写入 mark_anti_cc 属性语义未定义，归一为 0（0,0 表示首次请求验证）
		$request = max(0, intval(ep_request_str('request')));
		$second = max(0, intval(ep_request_str('second')));
		$whiteip = ep_request_str('whiteip', '', null, false);
		$whiteurl = ep_request_str('whiteurl', '', null, false);
		$whiteext = ep_request_str('whiteext', '', null, false);
		$ipdata = '';

		if(trim($whiteip) !== ''){
			$ips = $this->normalizeWhiteIps($whiteip);

			if($ips === false){
				exit('白名单IP格式不合法：一行一个，支持 IP、CIDR 网段、起止 IP 段或 IPv4 通配，最多 100 条');
			}

			$ipdata = implode('|', $ips);
		}

		$wl = 1;
		$fix_url = 1;
		$skip_cache = 1;
		$arr['action'] = 'continue';
		$arr['name'] = TABLENAME;
		if($ipdata !== ''){
			/* acl_srcs 的 v 与 acl_file_ext 同属「元素文本」模型，kangle 原样落盘
			 * 不转义 < > &：IP 条目必须严格校验语义/字符集，避免闭合节点注入代理链。 */
			$modeles['acl_srcs'] = array('revers' => 1, 'split' => '|', 'v' => $ipdata);
		}
		if(trim($whiteurl) !== ''){
			$whiteurl = str_replace(array("\r\n", "\r"), "\n", $whiteurl);
			$arrs = explode("\n", $whiteurl);
			$i=0;
			foreach($arrs as $url){
				$url = trim($url);
				if($url === '')continue;

				/* 每条 URL 都会多一个 acl_url 模型：限制条数与长度，避免一个表单
				 * 把整份 access.xml 撑大拖慢节点重载；控制字符/]]> 会破坏 CDATA。 */
				if($i >= 200){
					exit('白名单URL数量过多（最多 200 条）');
				}

				if(strlen($url) > 2048){
					exit('白名单URL过长（单条最多 2048 字节）');
				}

				if(preg_match('/[\x00-\x1F\x7F]/', $url) || strpos($url, ']]>') !== false){
					exit('白名单URL包含非法字符或终止符');
				}

				$modeles['acl_url#'.$i++] = array('revers' => 1, 'nc' => 1, 'url' => $url);
			}
		}
		if(!empty($whiteext)){
			/* 白名单后缀最终进入 acl_file_ext 的元素文本
			 * （<acl_file_ext split='|'>V</acl_file_ext>），真实 kangle 3.5.21.16
			 * 不转义 < > &：带 </acl_file_ext></chain><chain action='proxy'> 的
			 * 载荷会闭合当前节点，在 root 加载的 access.xml 里新增代理链，把节点
			 * 回源指向回环或内网服务。入口只接受后缀字符（含 | 与换行分隔）。 */
			$exts = array();
			foreach(preg_split('/[\r\n|]+/', $whiteext) as $ext){
				$ext = trim($ext);
				if($ext === '')continue;
				if(!preg_match('/^[A-Za-z0-9._+~-]{1,64}$/', $ext) || count($exts) >= 100){
					exit('文件后缀不合法：只能包含字母、数字与 . _ + ~ -，多个后缀用 | 分隔');
				}
				$exts[] = $ext;
			}
			if(!empty($exts)){
				$modeles['acl_file_ext'] = array('revers' => 1, 'icase' => 1, 'split' => '|', 'v' => implode('|', $exts));
			}
		}
		$modeles['mark_anti_cc'] = array('request' => $request, 'second' => $second, 'wl' => $wl, 'fix_url' => $fix_url, 'skip_cache' => $skip_cache, 'msg' => $msg);

		// 重配前先清旧链。原实现忽略删除结果：删除失败又追加新链时，
		// 新旧两套 CC 阈值会同时生效，实际拦截强度与页面设置不一致。
		// 删除必须放在全部参数校验之后：原顺序对非法后缀也会先清链再报错，
		// 一次被拒绝的保存就把站点既有 CC 防护静默关掉。
		if ($this->access->findChain(TABLENAME, TABLENAME)
			&& !$this->access->delChainByName(TABLENAME, TABLENAME)) {
			exit('清除旧防护规则失败，请重试');
		}

		$result = $this->access->addChain(TABLENAME, $arr, $modeles);

		if (!$result) {
			exit('保存设置失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	/**
	 * 白名单 IP 列表归一：支持 IPv4/IPv6、CIDR、起止 IP 段与 IPv4 通配。
	 * 返回合法条目数组（去重保序）；格式非法或超过 100 条返回 false。
	 */
	private function normalizeWhiteIps($raw)
	{
		$raw = is_scalar($raw) ? strval($raw) : '';

		/* 原始文本与行数设上限：避免超长空白/重复行在逐行 trim + in_array 中
		 * 放大 CPU 与内存，同时保证写入 access.xml 的规则数量有界。 */
		if(strlen($raw) > 20000) return false;

		$lines = preg_split('/[\r\n|]+/', $raw);

		if(!is_array($lines)) return array();

		$out = array();
		$processed = 0;

		foreach($lines as $line){
			$line = trim(strval($line));
			if($line === '') continue;

			if(++$processed > 200 || count($out) >= 100) return false;
			if(!$this->validWhiteIpEntry($line)) return false;
			if(!in_array($line, $out, true)) $out[] = $line;
		}

		return $out;
	}

	/**
	 * 单个白名单 IP 规则校验：只接受 IP/CIDR/起止段/IPv4 通配。
	 * 通过后字符串仅含十六进制数字、点、冒号、斜杠、横线与星号，可安全写入
	 * kangle acl_srcs 元素文本（内核不转义 < > &）。
	 */
	private function validWhiteIpEntry($entry)
	{
		$entry = is_scalar($entry) ? trim(strval($entry)) : '';

		if($entry === '' || strlen($entry) > 128) return false;

		if(filter_var($entry, FILTER_VALIDATE_IP)) return true;

		// CIDR：IPv4 前缀 0-32，IPv6 前缀 0-128
		if(strpos($entry, '/') !== false){
			$parts = explode('/', $entry, 2);

			if(count($parts) !== 2 || $parts[0] === '' || $parts[1] === ''
				|| !ctype_digit($parts[1]) || strlen($parts[1]) > 3){
				return false;
			}

			$is_v4 = filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
			$is_v6 = filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

			if(!$is_v4 && !$is_v6) return false;

			return intval($parts[1]) <= ($is_v4 ? 32 : 128);
		}

		// 起止 IP 段：两端必须同族且起点不大于终点
		if(strpos($entry, '-') !== false){
			$parts = explode('-', $entry, 2);

			if(count($parts) !== 2 || $parts[0] === '' || $parts[1] === ''){
				return false;
			}

			$is_v4_a = filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
			$is_v4_b = filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

			if(!filter_var($parts[0], FILTER_VALIDATE_IP) || !filter_var($parts[1], FILTER_VALIDATE_IP)
				|| $is_v4_a !== $is_v4_b){
				return false;
			}

			$bin_a = @inet_pton($parts[0]);
			$bin_b = @inet_pton($parts[1]);

			if($bin_a === false || $bin_b === false) return false;

			return strcmp($bin_a, $bin_b) <= 0;
		}

		// IPv4 通配：1-4 段，每段 0-255 或 *（至少含一个 * 或满 4 段）
		$segs = explode('.', $entry);
		$count = count($segs);

		if($count < 1 || $count > 4) return false;

		$has_star = false;

		foreach($segs as $seg){
			if($seg === '*'){
				$has_star = true;
				continue;
			}

			if($seg === '' || !ctype_digit($seg) || strlen($seg) > 3 || intval($seg) > 255){
				return false;
			}
		}

		return $has_star || $count === 4;
	}

	/**
	 * 开关
	 * Enter description here ...
	 */
	public function anticcCheckOn()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));
		$chain_ok = true;

		switch ($status) {
		case '2':
			$chain_ok = $this->access->delChainByName(BEGIN, TABLENAME);
			break;

		case '1':
			$arr = array('action' => ACTION, 'name' => TABLENAME);
			// addChain 失败时原实现仍提示「成功」，防 CC 规则实际未启用。
			$chain_ok = $this->access->addChain(BEGIN, $arr);
			break;

		default:
			// 原实现非法 status 什么都不做却返回成功，调用方误以为开关已切换。
			exit('参数错误');
		}

		if (!$chain_ok) {
			exit('设置失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function anticcDel()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		if ($this->access->delChainByName(TABLENAME, TABLENAME)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('删除失败');
	}

	private function anticcAddChain()
	{
		if ($this->access->findChain(BEGIN, TABLENAME)) {
			return true;
		}

		$arr = array('action' => ACTION, 'name' => TABLENAME);
		$this->access->addChain(BEGIN, $arr);
	}

	/**
	 * 创建表
	 * Enter description here ...
	 */
	private function anticcAddTable()
	{
		$tables = $this->access->listTable();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == TABLENAME) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$this->access->addTable(TABLENAME)) {
				return $this->show_msg('不能增加表');
			}
		}
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>