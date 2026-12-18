<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

/**
 * 统一用户主页：论坛与博客共用同一个页面
 * /d/u/:id 与 /archives/author/:username 都落到这里
 */
class Profile extends BaseController
{
    public function show($id = 0)
    {
        $user = Db::name('users')->where('id', (int) $id)->find();
        if (!$user) {
            abort(404, '用户不存在');
        }
        // 公开主页统一放在博客侧：/archives/author/:username
        $tab = (string) $this->request->param('tab', '');
        $url = author_url(['username' => $user['username'], 'id' => $user['id']], 0, $tab);

        return redirect($url, 301);
    }

    public function byName(string $username = '')
    {
        $username = trim($username);
        // 地址里用用户 ID（/archives/author/30），不对外暴露账号（username）
        if ($username !== '' && ctype_digit($username)) {
            $user = Db::name('users')->where('id', (int) $username)->find();
        } else {
            $user = $username === '' ? null
                : Db::name('users')->where('username', $username)->find();
            if (!$user) {
                $user = Db::name('users')->where('nickname', $username)->find();
            }
            if ($user) {
                // 老地址（带账号/昵称）一律 301 到 ID 地址
                return redirect(author_url(['id' => $user['id']], 0, (string) $this->request->param('tab', '')), 301);
            }
        }
        if (!$user || !(int) $user['status']) {
            abort(404, '用户不存在或已停用');
        }
        if ($me = current_user()) {
            recent_touch((int) $me['id'], (int) $user['id'], 'visit');
        }

        return $this->renderProfile($user);
    }

    private function renderProfile(array $user)
    {
        $uid  = (int) $user['id'];
        $tab  = (string) $this->request->param('tab', 'articles');
        if (!in_array($tab, ['articles', 'topics', 'replies', 'comments'], true)) {
            $tab = 'articles';
        }
        $page = max(1, (int) $this->request->param('page', 1));

        // ---------- 统计 ----------
        $stats = [
            'articles' => (int) Db::name('articles')->where('user_id', $uid)->where('status', 1)->count(),
            'views'    => (int) Db::name('articles')->where('user_id', $uid)->where('status', 1)->sum('views'),
            'topics'   => (int) Db::name('topics')->where('user_id', $uid)->where('status', 1)->count(),
            'replies'  => (int) Db::name('replies')->where('user_id', $uid)->where('status', 1)->count(),
            // comments = 这个人写出去的评论（和下方列表口径一致）
            'comments' => (int) Db::name('comments')->where('user_id', $uid)->where('status', 1)->count(),
            // received = 别人在他文章下的评论
            'received' => (int) Db::name('comments')->alias('c')->join('articles a', 'a.id = c.article_id')
                ->where('a.user_id', $uid)->where('c.status', 1)->where('c.user_id', '<>', $uid)->count(),
            'board_posts' => (int) Db::name('topics')->where('user_id', $uid)->where('status', 1)->sum('replies'),
        ];

        // ---------- 当前标签页数据 ----------
        $articles = $topics = $replies = $comments = [];
        $pager = '';
        $per = 10;

        if ($tab === 'articles') {
            $total = $stats['articles'];
            $articles = Db::name('articles')->alias('a')
                ->leftJoin('categories c', 'c.id = a.category_id')
                ->field('a.*,c.name as category_name,c.slug as category_slug')
                ->where('a.user_id', $uid)->where('a.status', 1)
                ->order('a.id desc')->page($page, $per)->select()->toArray();
            $pager = pager($page, $total, $per, author_url($user, 0, 'articles') . '&');
        } elseif ($tab === 'topics') {
            $total = $stats['topics'];
            $topics = Db::name('topics')->alias('t')
                ->leftJoin('boards b', 'b.id = t.board_id')
                ->field('t.id,t.title,t.replies,t.views,t.created_at,t.last_reply_at,b.name as board_name,b.color as board_color')
                ->where('t.user_id', $uid)->where('t.status', 1)
                ->order('t.id desc')->page($page, $per)->select()->toArray();
            $pager = pager($page, $total, $per, author_url($user, 0, 'topics') . '&');
        } elseif ($tab === 'replies') {
            $total = $stats['replies'];
            $replies = Db::name('replies')->alias('r')
                ->leftJoin('topics t', 't.id = r.topic_id')
                ->field('r.id,r.topic_id,r.content,r.created_at,t.title as topic_title')
                ->where('r.user_id', $uid)->where('r.status', 1)
                ->order('r.id desc')->page($page, $per)->select()->toArray();
            $pager = pager($page, $total, $per, author_url($user, 0, 'replies') . '&');
        } else {
            $total = $stats['comments'];
            $comments = Db::name('comments')->alias('c')
                ->leftJoin('articles a', 'a.id = c.article_id')
                ->field('c.id,c.article_id,c.content,c.created_at,a.title as article_title')
                ->where('c.user_id', $uid)->where('c.status', 1)
                ->order('c.id desc')->page($page, $per)->select()->toArray();
            $pager = pager($page, $total, $per, author_url($user, 0, 'comments') . '&');
        }

        // ---------- 侧栏 ----------
        $catDist = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->field('c.id,c.name,c.slug,COUNT(a.id) as cnt')
            ->where('a.user_id', $uid)->where('a.status', 1)
            ->group('c.id')->order('cnt desc')->limit(6)->select()->toArray();

        $hotArticles = Db::name('articles')->where('user_id', $uid)->where('status', 1)
            ->order('views desc,id desc')->limit(5)->select()->toArray();

        $hotTopics = Db::name('topics')->alias('t')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.id,t.title,t.replies,b.name as board_name,b.color as board_color')
            ->where('t.user_id', $uid)->where('t.status', 1)
            ->order('t.replies desc,id desc')->limit(5)->select()->toArray();

        $user['display'] = $user['nickname'] !== '' ? $user['nickname'] : $user['username'];

        return view('user/profile', [
            'author'      => $user,
            'stats'       => $stats,
            'tab'         => $tab,
            'articles'    => $articles,
            'topics'      => $topics,
            'replies'     => $replies,
            'comments'    => $comments,
            'catDist'     => $catDist,
            'hotArticles' => $hotArticles,
            'hotTopics'   => $hotTopics,
            'pager'       => $pager,
            'active'      => '',
            'pageTitle'   => $user['display'] . ' 的主页',
        ]);
    }
}

