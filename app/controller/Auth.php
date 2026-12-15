<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

class Auth extends BaseController
{
    public function login()
    {
        if (current_user()) {
            return redirect('/');
        }
        return view('auth/login', ['active' => '', 'redirect' => (string) $this->request->param('redirect', '/')]);
    }

    public function doLogin()
    {
        $account  = trim((string) $this->request->post('account'));
        $password = (string) $this->request->post('password');
        $redirect = (string) $this->request->post('redirect', '/');

        // 登录失败次数限制（后台可开关，默认关闭）
        $limitOn  = (string) setting('login_limit_enable', '0') === '1';
        $maxFails = max(1, (int) setting('login_limit_times', '5'));
        $lockMin  = max(1, (int) setting('login_limit_minutes', '5'));

        $fails = (int) session('login_fails');
        $until = (int) session('login_until');
        if ($limitOn) {
            if ($fails >= $maxFails && time() < $until) {
                $left = max(1, (int) ceil(($until - time()) / 60));
                return $this->back('尝试次数过多，请 ' . $left . ' 分钟后再试');
            }
            // 锁定期已过，重新计数
            if ($fails >= $maxFails && time() >= $until) {
                $fails = 0;
                session('login_fails', 0);
            }
        }

        $user = Db::name('users')->where('username', $account)->whereOr('email', $account)->find();

        if (!$user || !password_verify($password, $user['password'])) {
            if ($limitOn) {
                $fails++;
                session('login_fails', $fails);
                session('login_until', time() + $lockMin * 60);
                if ($fails >= $maxFails) {
                    return $this->back('尝试次数过多，请 ' . $lockMin . ' 分钟后再试');
                }
                $left = $maxFails - $fails;
                return $this->back('账号或密码不正确，还可尝试 ' . $left . ' 次');
            }
            return $this->back('账号或密码不正确');
        }
        if (!(int) $user['status']) {
            return $this->back('账号已被禁用，请联系站长');
        }

        session('login_fails', 0);
        session('login_until', null);
        session('user_id', $user['id']);
        \think\facade\Session::regenerate();
        Db::name('users')->where('id', $user['id'])->update(['last_active_at' => date('Y-m-d H:i:s')]);

        // 只允许站内跳转
        if (!str_starts_with($redirect, '/') || str_starts_with($redirect, '//')) {
            $redirect = '/';
        }

        // 弹窗登录：返回 JSON，由前端跳转
        if ($this->request->isAjax()) {
            return json(['code' => 0, 'msg' => 'ok', 'redirect' => $redirect]);
        }

        return redirect($redirect);
    }

    public function register()
    {
        if (current_user()) {
            return redirect('/');
        }
        return view('auth/register', ['active' => '']);
    }

    public function doRegister()
    {
        $username = trim((string) $this->request->post('username'));
        $nickname = trim((string) $this->request->post('nickname'));
        $email    = trim((string) $this->request->post('email'));
        $password = (string) $this->request->post('password');
        $confirm  = (string) $this->request->post('password_confirm');

        if (!preg_match('/^[a-zA-Z0-9_]{3,20}$/', $username)) {
            return $this->back('用户名需为 3–20 位字母、数字或下划线');
        }
        if ($nickname === '' || mb_strlen($nickname) > 20) {
            return $this->back('昵称不能为空且不超过 20 字');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->back('邮箱格式不正确');
        }
        if (strlen($password) < 6) {
            return $this->back('密码至少 6 位');
        }
        if ($password !== $confirm) {
            return $this->back('两次输入的密码不一致');
        }
        if (Db::name('users')->where('username', $username)->find()) {
            return $this->back('该用户名已被占用');
        }
        if ($email !== '' && Db::name('users')->where('email', $email)->find()) {
            return $this->back('该邮箱已被注册');
        }

        $now = date('Y-m-d H:i:s');
        $id = Db::name('users')->insertGetId([
            'username'       => $username,
            'nickname'       => $nickname,
            'email'          => $email,
            'password'       => password_hash($password, PASSWORD_DEFAULT),
            'role'           => 'user',
            'status'         => 1,
            'bio'            => '',
            'created_at'     => $now,
            'last_active_at' => $now,
        ]);

        session('user_id', $id);
        \think\facade\Session::regenerate();

        return redirect('/bbs');
    }

    public function logout()
    {
        session('user_id', null);
        session('_csrf', null);
        return redirect('/');
    }

    private function back(string $msg)
    {
        // 弹窗登录时把错误直接返回给前端
        if ($this->request->isAjax()) {
            return json(['code' => 1, 'msg' => $msg]);
        }
        session('error', $msg);
        return redirect(back_url('/login'));
    }
}