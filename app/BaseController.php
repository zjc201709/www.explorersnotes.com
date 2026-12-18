<?php
declare (strict_types = 1);

namespace app;

use think\App;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\View;
use think\Validate;

/**
 * 控制器基础类
 */
abstract class BaseController
{
    protected $request;
    protected $app;
    protected $batchValidate = false;
    protected $middleware = [];

    public function __construct(App $app)
    {
        $this->app     = $app;
        $this->request = $this->app->request;
        $this->initialize();
    }

    protected function initialize()
    {
        $me = current_user();

        $categories = Db::name('categories')->order('sort asc,id asc')->select()->toArray();
        foreach ($categories as &$c) {
            $c['count'] = Db::name('articles')->where('category_id', $c['id'])->where('status', 1)->count();
        }
        unset($c);

        $boards = Db::name('boards')->order('sort asc,id asc')->select()->toArray();
        foreach ($boards as &$b) {
            $b['count'] = Db::name('topics')->where('board_id', $b['id'])->where('status', 1)->count();
        }
        unset($b);

        // 一次性提示信息
        $flash = ['error' => '', 'success' => ''];
        foreach (['success', 'error'] as $key) {
            $value = session($key);
            if ($value) {
                $flash[$key] = $value;
                session($key, null);
            }
        }

        // 登录失败次数（用于登录页密码框下提示，取一次即清）
        $loginFails = (int) session('login_fail_flash');
        if ($loginFails) {
            session('login_fail_flash', null);
        }

        // 顶部导航（后台「外观 - 导航菜单」可编辑）
        $navs = [];
        try {
            $list = Db::name('navs')->where('status', 1)->order('sort asc,id asc')->select()->toArray();
            $role = $me ? ((($me['role'] ?? '') === 'admin') ? 'admin' : 'user') : 'guest';
            $rank = ['all' => 0, 'guest' => 1, 'user' => 2, 'admin' => 3];
            // 勾了「顶部显示」的那一项只在 logo 后面显示，不再出现在导航菜单里，两处只显示一个
            $topId = (int) (nav_top_entry()['id'] ?? 0);
            foreach ($list as $item) {
                if ($topId && (int) $item['id'] === $topId) {
                    continue;
                }
                $need = (string) ($item['role'] ?: 'all');
                if ($need === 'all' || $need === $role || ($role === 'admin' && $need === 'user')) {
                    $navs[] = $item;
                }
            }
        } catch (\Throwable $e) {
            $navs = [];
        }

        View::assign([
            'me'         => $me,
            'flash'      => $flash,
            'loginFails' => $loginFails,
            'navs'       => $navs,
            'navCategories' => $categories,
            'navBoards'  => $boards,
            'site'       => [
                'name'     => setting('site_name', '手艺人'),
                'slogan'   => setting('site_slogan', '倡导健康、开放地探索新玩法'),
                'forum'    => setting('forum_name', '探索论坛'),
                'icp'      => setting('site_icp', ''),
                'notice'   => setting('site_notice', ''),
                'keywords' => trim((string) setting('site_keywords', '')),
                'desc'     => trim((string) setting('site_desc', '')),
                'breadcrumb' => setting('breadcrumb_on', '1') === '1',
                'archives'   => setting('archives_on', '1') === '1',
            ],
            'noticeModal' => [
                'on'        => setting('notice_modal_enable', '0') === '1',
                'title'     => setting('notice_modal_title', ''),
                'body'      => setting('notice_modal_body', ''),
                'body_html' => strpos((string) setting('notice_modal_body', ''), '<') !== false,
                'freq'      => setting('notice_modal_freq', 'day') ?: 'day',
            ],
        ]);
    }

    protected function validate(array $data, string|array $validate, array $message = [], bool $batch = false)
    {
        if (is_array($validate)) {
            $v = new Validate();
            $v->rule($validate);
        } else {
            if (strpos($validate, '.')) {
                [$validate, $scene] = explode('.', $validate);
            }
            $class = false !== strpos($validate, '\\') ? $validate : $this->app->parseClass('validate', $validate);
            $v     = new $class();
            if (!empty($scene)) {
                $v->scene($scene);
            }
        }

        $v->message($message);

        if ($batch || $this->batchValidate) {
            $v->batch(true);
        }

        return $v->failException(true)->check($data);
    }

    /** 统一 JSON 返回 */
    protected function api(int $code = 0, string $msg = 'ok', $data = null)
    {
        return json(['code' => $code, 'msg' => $msg, 'data' => $data]);
    }

    /** 需要登录 */
    protected function needLogin()
    {
        if (!current_user()) {
            if ($this->request->isAjax()) {
                throw new \think\exception\HttpResponseException($this->api(401, '请先登录')->code(401));
            }
            // 回到当前页并让前台自动弹出登录框
            $back = back_url('/');
            $back .= (str_contains($back, '?') ? '&' : '?') . 'login=1';
            throw new \think\exception\HttpResponseException(redirect($back));
        }
    }
}