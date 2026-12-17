<?php
namespace app;

use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\View;
use think\Response;
use Throwable;

/**
 * 应用异常处理类
 */
class ExceptionHandle extends Handle
{
    /**
     * 不需要记录信息（日志）的异常类列表
     * @var array
     */
    protected $ignoreReport = [
        HttpException::class,
        HttpResponseException::class,
        ModelNotFoundException::class,
        DataNotFoundException::class,
        ValidateException::class,
    ];

    /**
     * 记录异常信息（包括日志或者其它方式记录）
     *
     * @access public
     * @param  Throwable $exception
     * @return void
     */
    public function report(Throwable $exception): void
    {
        // 使用内置的方式记录异常日志
        parent::report($exception);
    }

    /**
     * 统一的站点错误页文案
     */
    protected function texts(int $code): array
    {
        $map = [
            400 => ['请求有误', '这个请求的参数不太对，换个方式再试试。'],
            401 => ['需要登录', '这个页面需要登录后才能访问，登录一下再回来。'],
            403 => ['无权访问', '当前账号没有访问这个页面的权限。'],
            404 => ['页面走丢了', '地址可能写错了，或者这条内容已经被删除、移动。'],
            405 => ['请求方式不支持', '这个地址不接受当前的请求方式，回到首页重新进入即可。'],
            419 => ['页面已过期', '页面停留时间过长，刷新一下再提交。'],
            429 => ['操作太频繁', '请求有点密集，稍等片刻再试。'],
            500 => ['服务暂时不可用', '服务器正在处理你的请求时遇到了问题，稍后刷新重试；如果一直这样，请联系站长。'],
            502 => ['网关异常', '上游服务暂时没有响应，稍后重试即可。'],
            503 => ['服务维护中', '系统正在维护升级，稍后再来看看。'],
        ];
        return $map[$code] ?? ['出了点问题', '页面暂时无法显示，稍后再试一次。'];
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @access public
     * @param \think\Request   $request
     * @param Throwable $e
     * @return Response
     */
    public function render($request, Throwable $e): Response
    {
        // 控制器里主动抛出的跳转/响应（redirect、json 等）必须原样返回，
        // 不能被当成 500 吃掉，否则后台未登录会直接报错而不是跳登录页
        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        // JSON 请求（接口 / AJAX）保持原样返回，方便前端处理
        if ($this->wantsJson($request)) {
            return parent::render($request, $e);
        }

        $code = 500;
        $detail = '';
        $customMsg = '';

        if ($e instanceof HttpException) {
            $code = $e->getStatusCode() ?: 500;
            $customMsg = trim((string) $e->getMessage());
        } elseif ($e instanceof DataNotFoundException || $e instanceof ModelNotFoundException) {
            $code = 404;
        }

        if ($code < 400 || $code > 599) {
            $code = 500;
        }

        // 404 一律给首页（地址不存在也显示站点首页，不让访客看到错误页）
        if ($code === 404) {
            $home = $this->renderHome($request);
            if ($home) {
                return $home;
            }
            return redirect('/');
        }

        // 调试模式才输出技术细节，且不含任何框架信息
        if (app()->isDebug() && $code >= 500) {
            $detail = '错误信息：' . $e->getMessage()
                . "\n位置：" . str_replace(root_path(), '', $e->getFile()) . ':' . $e->getLine();
        }

        $page = $this->renderFriendly($code, $customMsg, $detail);
        if ($page) {
            return $page;
        }

        // 模板也渲染不出来（例如数据库挂了）：直接吐内置页面，绝不回落到框架默认错误页
        return Response::create($this->fallbackHtml($code, $customMsg), 'html', $code);
    }

    /** 地址不存在时直接把首页渲染出来（后台与 POST 请求除外） */
    protected function renderHome($request): ?Response
    {
        $path = '/' . ltrim((string) $request->pathinfo(), '/');
        if ($request->isPost() || strpos($path, '/admin') === 0) {
            return null;
        }
        try {
            $html = app(\app\controller\Index::class)->index();
            if ($html instanceof Response) {
                return $html;
            }
            return Response::create($html, 'html', 200);
        } catch (Throwable $ignore) {
            return null;
        }
    }

    /** 是不是要 JSON */
    protected function wantsJson($request): bool
    {
        if ($request->isAjax()) {
            return true;
        }
        $accept = (string) $request->header('accept', '');
        $path   = '/' . ltrim((string) $request->pathinfo(), '/');
        return stripos($accept, 'application/json') !== false
            && !in_array($path, ['/', '/archives', '/bbs'], true);
    }

    /** 渲染带站点外壳的错误页，失败时返回 null */
    protected function renderFriendly(int $code, string $customMsg = '', string $detail = ''): ?Response
    {
        try {
            [$title, $msg] = $this->texts($code);
            if ($customMsg !== '' && $code >= 400 && $code < 500 && mb_strlen($customMsg) <= 60) {
                // 404 之类由业务抛出的中文提示可以直接用
                $msg = $customMsg;
            }

            View::assign([
                'code'   => $code,
                'title'  => $title,
                'msg'    => $msg,
                'detail' => $detail,
                'site'   => [
                    'name' => setting('site_name', '探索者笔记'),
                    'icp'  => setting('site_icp', ''),
                ],
            ]);

            return Response::create(View::fetch('error/page'), 'html', $code);
        } catch (Throwable $ignore) {
            return null;
        }
    }

    /** 兜底页面：不依赖视图与数据库 */
    protected function fallbackHtml(int $code, string $customMsg = ''): string
    {
        [$title, $msg] = $this->texts($code);
        if ($customMsg !== '' && $code < 500 && mb_strlen($customMsg) <= 60) {
            $msg = $customMsg;
        }
        $name = htmlspecialchars((string) setting('site_name', '探索者笔记'), ENT_QUOTES);
        $title = htmlspecialchars($title, ENT_QUOTES);
        $msg = htmlspecialchars($msg, ENT_QUOTES);

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>' . $code . ' · ' . $title . ' · ' . $name . '</title>'
            . '<style>'
            . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:-apple-system,"PingFang SC","Microsoft YaHei",sans-serif;color:#e8eef8;'
            . 'background:#0b1220;background-image:radial-gradient(680px 420px at 12% -8%,rgba(77,141,255,.3),transparent 62%),'
            . 'radial-gradient(600px 460px at 92% 6%,rgba(124,92,255,.26),transparent 60%);padding:32px 18px;text-align:center}'
            . '.c{max-width:640px;width:100%;background:linear-gradient(180deg,rgba(24,33,52,.85),rgba(15,22,38,.92));'
            . 'border:1px solid rgba(255,255,255,.08);border-radius:22px;padding:48px 26px;'
            . 'box-shadow:0 40px 120px -30px rgba(0,0,0,.85)}'
            . '.k{font-size:clamp(76px,17vw,120px);font-weight:800;line-height:.95;letter-spacing:-.04em;'
            . 'background:linear-gradient(135deg,#fff,#9fc0ff 50%,#8f7bff);-webkit-background-clip:text;background-clip:text;color:transparent}'
            . 'h1{font-size:21px;font-weight:600;margin:20px 0 10px}'
            . 'p{color:#8fa0b8;font-size:14.5px;line-height:1.85;margin:0 0 26px}'
            . 'a{display:inline-flex;align-items:center;justify-content:center;height:44px;padding:0 24px;border-radius:12px;'
            . 'background:linear-gradient(135deg,#4d8dff,#7c5cff);color:#fff;text-decoration:none;font-size:14px;margin:0 6px}'
            . '</style></head><body><div class="c"><div class="k">' . $code . '</div><h1>' . $title . '</h1>'
            . '<p>' . $msg . '</p><a href="/">返回首页</a><a href="/bbs">进入论坛</a></div></body></html>';
    }
}