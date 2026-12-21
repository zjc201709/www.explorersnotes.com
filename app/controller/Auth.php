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

        if (!$user || !pwd_verify($password, (string) $user['password'])) {
            $fails++;
            session('login_fails', $fails);
            session('login_fail_flash', $fails);
            if ($limitOn && $fails >= $maxFails) {
                session('login_until', time() + $lockMin * 60);
                return $this->back('尝试次数过多，请 ' . $lockMin . ' 分钟后再试');
            }
            if ($limitOn) {
                session('login_until', time() + $lockMin * 60);
            }
            $msg = $fails >= 3 ? '密码已连续错误 ' . $fails . ' 次，建议立即重置密码' : '账号或密码不正确';
            // 弹窗登录：错误直接回传前端；普通表单提交：只靠密码框下方那次提示，不再顶部重复
            if ($this->request->isAjax()) {
                return json(['code' => 1, 'msg' => $msg, 'fails' => $fails]);
            }
            return redirect(back_url('/login'));
        }
        if (!(int) $user['status']) {
            return $this->back('账号已被禁用，请联系站长');
        }

        // 密码哈希算法 / 密钥升级：登录成功后静默重算
        if (pwd_needs_rehash((string) $user['password'])) {
            Db::name('users')->where('id', $user['id'])->update(['password' => pwd_hash($password)]);
        }

        session('login_fails', 0);
        session('login_until', null);
        session('user_id', $user['id']);
        \think\facade\Session::regenerate();

        // 记住登录：勾选「保持登录」长期有效（10 年，活跃自动续期）；未勾选保持 7 天
        $remember = (string) $this->request->post('remember', '') !== '';
        remember_login_set((int) $user['id'], (string) $user['password'], $remember ? 3650 : 7);

        // 异地 / 新设备登录检测：先用旧记录比对，再写回本次信息
        $ip     = (string) $this->request->ip();
        $ua     = (string) $this->request->header('user-agent', '');
        $prevIp = (string) ($user['last_login_ip'] ?? '');
        $prevUa = (string) ($user['last_login_ua'] ?? '');
        $now    = date('Y-m-d H:i:s');

        Db::name('users')->where('id', $user['id'])->update([
            'last_active_at' => $now,
            'last_login_ip'  => $ip,
            'last_login_ua'  => mb_substr($ua, 0, 255),
            'last_login_at'  => $now,
        ]);

        // 首次记录不提醒，避免每个人第一次登录都收一封；之后 IP 或设备变了才提醒
        if ($prevIp !== '' && ($prevIp !== $ip || login_device($prevUa) !== login_device($ua))) {
            try {
                notify_login_alert((int) $user['id'], $ip, $ua, $prevIp);
            } catch (\Throwable $e) {
                \think\facade\Log::record('[login-alert] ' . $e->getMessage(), 'warning');
            }
        }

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

    /** 注册时的实时查重：?field=username|nickname|email&value=xxx */
    public function checkUnique()
    {
        $field = (string) $this->request->param('field', '');
        $value = trim((string) $this->request->param('value', ''));
        if ($value === '') {
            return json(['code' => 1, 'ok' => false, 'msg' => '请输入内容']);
        }

        if ($field === 'username') {
            if (!preg_match('/^[a-zA-Z0-9_]{3,20}$/', $value)) {
                return json(['code' => 0, 'ok' => false, 'msg' => '3–20 位字母、数字或下划线']);
            }
            $err = identity_conflict('username', $value);
            return json(['code' => 0, 'ok' => $err === '', 'msg' => $err !== '' ? $err : '用户名可用']);
        }

        if ($field === 'nickname') {
            if (mb_strlen($value) > 20) {
                return json(['code' => 0, 'ok' => false, 'msg' => '昵称不超过 20 字']);
            }
            $err = identity_conflict('nickname', $value);
            return json(['code' => 0, 'ok' => $err === '', 'msg' => $err !== '' ? $err : '昵称可用']);
        }

        if ($field === 'email') {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return json(['code' => 0, 'ok' => false, 'msg' => '邮箱格式不正确']);
            }
            $err = identity_conflict('email', $value);
            return json(['code' => 0, 'ok' => $err === '', 'msg' => $err !== '' ? $err : '邮箱可用']);
        }

        return json(['code' => 1, 'ok' => false, 'msg' => '参数不正确']);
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
        if ($email === '') {
            return $this->back('请填写邮箱，注册后需要验证激活');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->back('邮箱格式不正确');
        }
        if (strlen($password) < 6) {
            return $this->back('密码至少 6 位');
        }
        if ($password !== $confirm) {
            return $this->back('两次输入的密码不一致');
        }
        // 用户名 / 昵称 / 邮箱 三者互不重复
        if (($err = identity_conflict('username', $username)) !== '') {
            return $this->back($err . '，换一个试试');
        }
        if (($err = identity_conflict('nickname', $nickname)) !== '') {
            return $this->back($err . '，换一个试试');
        }
        if (($err = identity_conflict('email', $email)) !== '') {
            return $this->back($err . '，换一个邮箱试试');
        }

        $now   = date('Y-m-d H:i:s');
        $token = bin2hex(random_bytes(20));
        $id = Db::name('users')->insertGetId([
            'username'       => $username,
            'nickname'       => $nickname,
            'email'          => $email,
            'email_verified' => 0,
            'verify_token'   => $token,
            'verify_sent_at' => $now,
            'password'       => pwd_hash($password),
            'role'           => 'user',
            'status'         => 1,
            'bio'            => '',
            'created_at'     => $now,
            'last_active_at' => $now,
        ]);

        // 新用户按平均分轮询分配到定向广告（无定向广告时不绑定）
        ad_assign_user($id);

        session('user_id', $id);
        session('verify_uid', $id);
        \think\facade\Session::regenerate();

        $user = Db::name('users')->where('id', $id)->find();
        $sent = send_verify_mail($user);
        session('verify_mail_sent', $sent ? 1 : 0);

        return redirect('/verify/pending');
    }

    /** 待激活提示页 */
    public function verifyPending()
    {
        $me = current_user();
        if (!$me) {
            return redirect('/login');
        }
        if (email_ok($me)) {
            return redirect('/d');
        }
        return view('auth/verify_pending', [
            'active' => '',
            'email'  => (string) $me['email'],
            'sent'   => (int) session('verify_mail_sent'),
            // 本地没有 SMTP 时，直接把激活链接给用户，方便自己先跑通流程
            'link'   => (string) $me['verify_token'] ? email_verify_link($me) : '',
        ]);
    }

    /** 重新发送激活邮件 */
    public function verifyResend()
    {
        $me = current_user();
        if (!$me) {
            return redirect('/login');
        }
        $token = (string) ($me['verify_token'] ?? '');
        if ($token === '') {
            $token = bin2hex(random_bytes(20));
        }
        Db::name('users')->where('id', $me['id'])->update([
            'verify_token'   => $token,
            'verify_sent_at' => date('Y-m-d H:i:s'),
        ]);
        $user = Db::name('users')->where('id', $me['id'])->find();
        $sent = send_verify_mail($user);
        session('verify_mail_sent', $sent ? 1 : 0);
        session('success', $sent ? '激活邮件已重新发送' : '邮件服务未配置，可点下方链接直接激活');

        return redirect('/verify/pending');
    }

    /** 忘记密码：填邮箱 */
    public function forgot()
    {
        if (current_user()) {
            return redirect('/');
        }
        return view('auth/forgot', ['active' => '']);
    }

    /** 忘记密码：发重置邮件 */
    public function doForgot()
    {
        $account = trim((string) $this->request->post('account', ''));
        if ($account === '') {
            return $this->back('请填写注册时使用的邮箱或用户名');
        }
        if (!mail_enabled()) {
            return $this->back('站点暂未开启邮件服务，请联系站长重置密码');
        }

        $u = Db::name('users')->where('email', $account)->whereOr('username', $account)->find();
        // 不暴露账号是否存在
        if (!$u || empty($u['email']) || (int) $u['status'] !== 1) {
            session('success', '如果该账号存在，重置邮件已发送，请注意查收');
            return redirect('/forgot');
        }

        $ttl = max(5, min(10080, (int) setting('mail_reset_ttl', '30')));
        [$token, $expires] = issue_reset_token((int) $u['id'], $ttl);
        $expText = date('Y-m-d H:i', strtotime($expires));
        $link = reset_link($token);
        $site = (string) setting('site_name', '探索者笔记');
        $name = (string) ($u['nickname'] ?: $u['username']);

        $html = mail_html(
            '重置你的登录密码',
            '<p>' . e($name) . '，你好：</p>'
            . '<p>我们收到了找回密码的请求。点击下面的按钮设置新密码，链接 ' . e($expText) . ' 前有效。</p>'
            . '<p style="color:#8b949e;font-size:12.5px;">如果不是你本人操作，忽略这封邮件即可，原密码不会被修改。</p>',
            '设置新密码',
            $link
        );
        $ok = send_mail((string) $u['email'], '【' . $site . '】重置你的登录密码', $html);
        session($ok ? 'success' : 'error', $ok
            ? '重置邮件已发送，请在 ' . $expText . ' 前完成操作'
            : '邮件发送失败，请稍后重试或联系站长');

        return redirect('/forgot');
    }

    /** 重置密码页 */
    public function reset(string $token = '')
    {
        $u = reset_token_ok($token);
        if (!$u) {
            return view('auth/reset', ['active' => '', 'token' => '', 'invalid' => true, 'name' => '']);
        }
        return view('auth/reset', ['active' => '', 'token' => $token, 'invalid' => false, 'name' => (string) ($u['nickname'] ?: $u['username'])]);
    }

    /** 重置密码：提交 */
    public function doReset()
    {
        $token   = trim((string) $this->request->post('token', ''));
        $new     = (string) $this->request->post('password', '');
        $confirm = (string) $this->request->post('password_confirm', '');

        $u = reset_token_ok($token);
        if (!$u) {
            return redirect('/forgot')->with('error', '重置链接已失效，请重新发起');
        }
        if (strlen($new) < 6) {
            return $this->back('新密码至少 6 位');
        }
        if ($new !== $confirm) {
            return $this->back('两次输入的密码不一致');
        }

        Db::name('users')->where('id', $u['id'])->update([
            'password'      => pwd_hash($new),
            'reset_token'   => '',
            'reset_expires' => '',
        ]);

        notification_add((int) $u['id'], 0, 'security', [
            'excerpt' => '你的账号密码已通过「忘记密码」重置，如非本人操作请立即联系站长。',
            'url'     => '/user',
        ]);

        return redirect('/login')->with('success', '密码已重置，请用新密码登录');
    }

    /** 点邮件里的链接：激活 */
    public function verify(string $token = '')
    {
        $token = trim($token);
        if ($token === '') {
            abort(404, '激活链接无效');
        }
        $user = Db::name('users')->where('verify_token', $token)->find();
        if (!$user) {
            return view('auth/verify_done', ['ok' => false, 'active' => '']);
        }
        Db::name('users')->where('id', $user['id'])->update([
            'email_verified' => 1,
            'verify_token'   => '',
            'last_active_at' => date('Y-m-d H:i:s'),
        ]);

        return view('auth/verify_done', ['ok' => true, 'active' => '']);
    }

    public function logout()
    {
        remember_login_clear();
        session('user_id', null);
        session('_csrf', null);
        return redirect('/');
    }

    private function back(string $msg, array $extra = [])
    {
        // 弹窗登录时把错误直接返回给前端
        if ($this->request->isAjax()) {
            return json(array_merge(['code' => 1, 'msg' => $msg], $extra));
        }
        session('error', $msg);
        return redirect(back_url('/login'));
    }
}