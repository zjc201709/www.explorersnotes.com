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
     * Render an exception into an HTTP response.
     *
     * @access public
     * @param \think\Request   $request
     * @param Throwable $e
     * @return Response
     */
    public function render($request, Throwable $e): Response
    {
        // 404 / 403 用站内页面呈现，不暴露堆栈
        if ($e instanceof HttpException) {
            $code = $e->getStatusCode();
            if ($code === 404) {
                $page = $this->renderFriendly('error/404', $e->getMessage() ?: '页面不存在', $code);
                if ($page) {
                    return $page;
                }
            }
        }

        // 其他错误交给系统处理
        return parent::render($request, $e);
    }

    /** 渲染带站点外壳的错误页，失败时返回 null 交回系统处理 */
    protected function renderFriendly(string $template, string $message, int $code): ?Response
    {
        try {
            View::assign([
                'active'        => 'blog',
                'me'            => current_user(),
                'flash'         => ['error' => '', 'success' => ''],
                'navCategories' => Db::name('categories')->order('sort asc,id asc')->select()->toArray(),
                'navBoards'     => Db::name('boards')->order('sort asc,id asc')->select()->toArray(),
                'msg'           => $message,
                'site'          => [
                    'name'   => setting('site_name', '手艺人'),
                    'slogan' => setting('site_slogan', '倡导健康、开放地探索新玩法'),
                    'forum'  => setting('forum_name', '探索论坛'),
                    'icp'    => setting('site_icp', ''),
                    'notice' => setting('site_notice', ''),
                    'keywords' => trim((string) setting('site_keywords', '')),
                    'desc'   => trim((string) setting('site_desc', '')),
                ],
            ]);

            return Response::create(View::fetch($template), 'html', $code);
        } catch (Throwable $ignore) {
            return null;
        }
    }
}
