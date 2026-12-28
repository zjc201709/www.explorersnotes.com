<?php
declare (strict_types = 1);

namespace app\middleware;

use think\facade\Db;

/**
 * 记录当前登录用户的最后访问时间（每次页面访问都更新）
 */
class TouchUser
{
    public function handle($request, \Closure $next)
    {
        $id = (int) session('user_id');
        if ($id > 0) {
            $now = date('Y-m-d H:i:s');
            if ((string) session('touch_at', '') !== $now) {
                try {
                    Db::name('users')->where('id', $id)->update(['last_active_at' => $now]);
                } catch (\Throwable $e) {
                }
                session('touch_at', $now);
            }
        }

        return $next($request);
    }
}