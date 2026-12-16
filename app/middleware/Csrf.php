<?php
declare (strict_types = 1);

namespace app\middleware;

use think\facade\Session;

/**
 * 轻量 CSRF：所有 POST 请求必须带 _token（表单隐藏域或 X-CSRF-Token 头）
 */
class Csrf
{
    public function handle($request, \Closure $next)
    {
        // 统计上报接口由前台 JS sendBeacon 直接打过来，没有页面 token
        if (in_array(trim($request->pathinfo(), '/'), ['stat/collect'], true)) {
            return $next($request);
        }
        if ($request->isPost()) {
            $token   = $request->post('_token', '') ?: $request->header('x-csrf-token', '');
            $session = Session::get('_csrf');

            if (!$session) {
                Session::set('_csrf', $token ?: bin2hex(random_bytes(16)));
            } elseif (!hash_equals((string) $session, (string) $token)) {
                if ($request->isAjax()) {
                    return json(['code' => 419, 'msg' => '页面已过期，请刷新后重试'], 419);
                }
                return response('页面已过期，请返回刷新后重试', 419);
            }
        }

        return $next($request);
    }
}