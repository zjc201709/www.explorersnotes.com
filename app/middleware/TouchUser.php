<?php
declare (strict_types = 1);

namespace app\middleware;

use think\facade\Db;

/**
 * 记录当前登录用户的最后活跃时间（10 分钟节流）
 */
class TouchUser
{
    public function handle($request, \Closure $next)
    {
        $id = session('user_id');
        if ($id) {
            $last = session('touch_at', 0);
            if (time() - (int) $last > 600) {
                try {
                    Db::name('users')->where('id', $id)->update(['last_active_at' => date('Y-m-d H:i:s')]);
                } catch (\Throwable $e) {
                }
                session('touch_at', time());
            }
        }

        return $next($request);
    }
}