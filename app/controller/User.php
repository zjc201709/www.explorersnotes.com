<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

class User extends BaseController
{
    /** 个人中心 */
    public function index()
    {
        $this->needLogin();
        $me = current_user();

        $topics = Db::name('topics')->alias('t')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.*,b.name as board_name,b.color as board_color')
            ->where('t.user_id', $me['id'])->order('t.id desc')->limit(20)->select()->toArray();

        $replies = Db::name('replies')->alias('r')
            ->leftJoin('topics t', 't.id = r.topic_id')
            ->field('r.*,t.title as topic_title')
            ->where('r.user_id', $me['id'])->order('r.id desc')->limit(20)->select()->toArray();

        $comments = Db::name('comments')->alias('c')
            ->leftJoin('articles a', 'a.id = c.article_id')
            ->field('c.*,a.title as article_title')
            ->where('c.user_id', $me['id'])->order('c.id desc')->limit(20)->select()->toArray();

        $cnt = [
            'topics'   => (int) Db::name('topics')->where('user_id', $me['id'])->count(),
            'replies'  => (int) Db::name('replies')->where('user_id', $me['id'])->count(),
            'comments' => (int) Db::name('comments')->where('user_id', $me['id'])->count(),
            'articles' => (int) Db::name('articles')->where('user_id', $me['id'])->count(),
        ];

        return view('user/index', [
            'user'     => $me,
            'topics'   => $topics,
            'replies'  => $replies,
            'comments' => $comments,
            'cnt'      => $cnt,
            'prefs'    => notify_prefs($me),
            'mailOn'   => mail_enabled(),
            'events'   => notify_events(),
            'active'   => '',
        ]);
    }

    /** 修改资料 */
    public function update()
    {
        $this->needLogin();
        $me = current_user();

        $nickname = trim((string) $this->request->post('nickname'));
        $bio      = trim((string) $this->request->post('bio'));
        $avatar   = trim((string) $this->request->post('avatar'));

        if ($nickname === '' || mb_strlen($nickname) > 20) {
            return redirect(back_url())->with('error', '昵称不能为空且不超过 20 字');
        }
        // 昵称与用户名、昵称都不能重复
        $dupNick = Db::name('users')->where('nickname', $nickname)->where('id', '<>', $me['id'])->find();
        if ($dupNick) {
            return redirect(back_url())->with('error', '该昵称已被其他用户使用，换一个吧');
        }
        $dupUser = Db::name('users')->where('username', $nickname)->where('id', '<>', $me['id'])->find();
        if ($dupUser) {
            return redirect(back_url())->with('error', '该昵称与已有用户名重复，换一个吧');
        }

        Db::name('users')->where('id', $me['id'])->update([
            'nickname' => $nickname,
            'bio'      => mb_substr($bio, 0, 100),
            'avatar'   => $avatar,
        ]);

        return redirect('/user')->with('success', '资料已更新');
    }

    /** 修改密码 */
    public function password()
    {
        $this->needLogin();
        $me = current_user();

        $old     = (string) $this->request->post('old_password');
        $new     = (string) $this->request->post('new_password');
        $confirm = (string) $this->request->post('new_password_confirm');

        if (!password_verify($old, $me['password'])) {
            return redirect(back_url())->with('error', '原密码不正确');
        }
        if (strlen($new) < 6) {
            return redirect(back_url())->with('error', '新密码至少 6 位');
        }
        if ($new !== $confirm) {
            return redirect(back_url())->with('error', '两次输入的新密码不一致');
        }

        Db::name('users')->where('id', $me['id'])->update([
            'password' => password_hash($new, PASSWORD_DEFAULT),
        ]);

        // 改密码必须留一条站内消息（不可关闭）
        notification_add((int) $me['id'], 0, 'security', [
            'excerpt' => '你的账号密码已于 ' . date('Y-m-d H:i:s') . ' 修改。如非本人操作，请立即联系站长。',
            'url'     => '/user',
        ]);

        return redirect('/user')->with('success', '密码已修改');
    }

    /** 保存通知偏好（站内消息 / 邮件） */
    public function notify()
    {
        $this->needLogin();
        $me = current_user();

        $events = array_keys(notify_events());
        $prefs = ['site' => [], 'mail' => []];
        foreach ($events as $k) {
            $prefs['site'][$k] = (bool) $this->request->post('site_' . $k);
            $prefs['mail'][$k] = (bool) $this->request->post('mail_' . $k);
        }
        // 安全问题不可关闭
        $prefs['site']['security'] = true;

        Db::name('users')->where('id', $me['id'])->update([
            'notify_prefs' => json_encode($prefs, JSON_UNESCAPED_UNICODE),
        ]);

        return redirect('/user')->with('success', '通知设置已保存');
    }
}