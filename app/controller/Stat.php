<?php
declare (strict_types = 1);

namespace app\controller;

use app\service\Stat as StatService;
use think\facade\Log;
use think\Request;

/**
 * 统计上报接口（前台 JS 用 sendBeacon 打过来）
 * 不做 CSRF 校验（见 app/middleware/Csrf.php 白名单），只做频率限制和字段清洗。
 */
class Stat
{
    /** 采集入口：t=pv|stay|event */
    public function collect(Request $request)
    {
        if (!$request->isPost()) {
            return response('', 204);
        }

        // 真实访客 IP：站点在 Cloudflare 后面，REMOTE_ADDR 是 CDN 节点
        $ip = '';
        foreach (['cf-connecting-ip', 'x-real-ip', 'x-forwarded-for'] as $hk) {
            $v = (string) $request->header($hk, '');
            if (str_contains($v, ',')) {
                $v = explode(',', $v)[0];
            }
            $v = trim($v);
            if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $ip = $v;
                break;
            }
        }
        if ($ip === '') {
            $ip = (string) $request->ip();
        }

        // 手动排除：?notrack=1 打一次即写入 cookie，之后该浏览器所有访问都不计入统计
        if ((string) $request->param('notrack', '') === '1'
            || (string) $request->cookie('syr_notrack', '') === '1') {
            if ((string) $request->param('notrack', '') === '1' && !headers_sent()) {
                setcookie('syr_notrack', '1', ['expires' => time() + 86400 * 3650, 'path' => '/', 'samesite' => 'Lax']);
            }
            return response('', 204);
        }

        // 本机 / 内网 / localhost 的访问（含本地开发调试）一律不入库
        if (StatService::isLocalSource($ip, (string) $request->host())) {
            return response('', 204);
        }

        // 后台配置的排除 IP（测试机 / 公司出口 IP 等）
        if (StatService::isExcludedIp($ip)) {
            return response('', 204);
        }

        // 管理员自己的访问：默认不计入（后台「统计排除」里可打开）
        if ((string) setting('stat_track_admin', '0') !== '1') {
            $me = current_user();
            if ($me && (int) ($me['role_id'] ?? 0) === 1) {
                return response('', 204);
            }
        }

        if (StatService::rateLimited($ip)) {
            return response('', 429);
        }

        $ua = (string) $request->header('user-agent', '');
        if (StatService::isBot($ua)) {
            return response('', 204);
        }

        $type = (string) $request->post('t', 'pv');

        $vid = (string) $request->cookie('syr_vid', '');
        if (!preg_match('/^[a-z0-9]{16,32}$/', $vid)) {
            $vid = bin2hex(random_bytes(16));
        }
        $sid = (string) $request->cookie('syr_sid', '');
        $sidTs = (int) $request->cookie('syr_sid_ts', 0);
        if (!preg_match('/^[a-z0-9]{16,32}$/', $sid) || (time() - $sidTs) > StatService::SESSION_TTL) {
            $sid = bin2hex(random_bytes(16));
        }

        // 一年 / 30 分钟
        $expireVid = time() + 86400 * 365;
        $expireSid = time() + StatService::SESSION_TTL;
        if (!headers_sent()) {
            setcookie('syr_vid', $vid, ['expires' => $expireVid, 'path' => '/', 'samesite' => 'Lax']);
            setcookie('syr_sid', $sid, ['expires' => $expireSid, 'path' => '/', 'samesite' => 'Lax']);
            setcookie('syr_sid_ts', (string) time(), ['expires' => $expireSid, 'path' => '/', 'samesite' => 'Lax']);
        }

        $payload = [
            'vid'     => $vid,
            'sid'     => $sid,
            'url'     => mb_substr((string) $request->post('url', '/'), 0, 250),
            'title'   => mb_substr((string) $request->post('title', ''), 0, 200),
            'referer' => mb_substr((string) $request->post('ref', ''), 0, 250),
            'screen'  => mb_substr((string) $request->post('screen', ''), 0, 15),
            'utm'     => mb_substr((string) $request->post('utm', ''), 0, 40),
            'host'    => (string) $request->host(),
            'stay'    => (int) $request->post('stay', 0),
            'duration' => (int) $request->post('dur', 0),
            'name'    => (string) $request->post('name', ''),
            'params'  => (string) $request->post('params', ''),
        ];

        // 地理信息：Cloudflare 等 CDN 会带国家/城市头
        $headers = [
            'cf-ipcountry'  => (string) $request->header('cf-ipcountry', ''),
            'cf-region'     => (string) $request->header('cf-region', ''),
            'cf-ipcity'     => (string) $request->header('cf-ipcity', ''),
            'x-country-code' => (string) $request->header('x-country-code', ''),
            'x-region'      => (string) $request->header('x-region', ''),
            'x-city'        => (string) $request->header('x-city', ''),
        ];

        try {
            if ($type === 'stay') {
                StatService::stay($payload);
            } elseif ($type === 'event') {
                if (trim((string) $payload['name']) !== '') {
                    StatService::event($payload, $ip);
                }
            } else {
                StatService::visit($payload, $ip, $ua, $headers);
            }
        } catch (\Throwable $e) {
            Log::record('[stat] collect: ' . $e->getMessage(), 'warning');
        }

        return response('', 204);
    }
}