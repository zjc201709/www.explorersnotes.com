<?php
declare (strict_types = 1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;

/**
 * 统一去掉地址末尾多余的斜杠
 * /about/ → 301 /about
 * /archives/cat/lgbtq/ → 301 /archives/cat/lgbtq
 * 只保留站点根地址的 "/"
 */
class TrimSlash
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = (string) $request->pathinfo();

        if ($path !== '' && substr($path, -1) === '/') {
            $target = '/' . rtrim($path, '/');
            if ($target === '/') {
                $target = '/';
            }
            $query = $request->get();
            if (is_array($query)) {
                // nginx 兼容模式会带 s=/path，这类路由参数不要带进新地址
                unset($query['s'], $query['_url']);
                $query = http_build_query($query);
            }
            if (!empty($query)) {
                $target .= '?' . $query;
            }
            $code = $request->isGet() ? 301 : 307;
            return redirect($target, $code);
        }

        return $next($request);
    }
}