<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

class Article extends BaseController
{
    /** 文章详情 */
    public function detail($id)
    {
        $article = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->leftJoin('users u', 'u.id = a.user_id')
            ->field('a.*,c.name as category_name,c.slug as category_slug,c.description as category_desc,u.nickname as author_name,u.username as author_username,u.avatar as author_avatar,u.bio as author_bio')
            ->where('a.id', (int) $id)->find();

        if (!$article || (!(int) $article['status'] && !can_see_hidden())) {
            abort(404, '文章不存在或已下线');
        }
        // 被举报处理过（status=0）的文章仅管理员可见
        $adminView = can_see_hidden();
        $article['is_hidden'] = (int) $article['status'] !== 1;

        // 阅读数按后台规则去重（每天/每小时/每12小时一次，或每次都记）；已隐藏的文章不计数
        if (!$article['is_hidden'] && view_should_count('articles', (int) $article['id'])) {
            Db::name('articles')->where('id', $article['id'])->inc('views')->update();
        }

        $cmtQ = Db::name('comments')->alias('c')
            ->leftJoin('users u', 'u.id = c.user_id')
            ->field('c.*,u.nickname,u.avatar,u.role')
            ->where('c.article_id', $article['id']);
        if ($adminView) {
            $cmtQ->whereIn('c.status', [0, 1]);
        } else {
            $cmtQ->where('c.status', 1);
        }
        $comments = $cmtQ->order('c.id asc')->select()->toArray();
        foreach ($comments as &$cm) {
            $cm['is_hidden'] = (int) ($cm['status'] ?? 1) !== 1;
        }
        unset($cm);

        // 组装两级评论
        $tree = [];
        foreach ($comments as $c) {
            if ((int) $c['parent_id'] === 0) {
                $c['children'] = [];
                $tree[$c['id']] = $c;
            }
        }
        foreach ($comments as $c) {
            if ((int) $c['parent_id'] > 0 && isset($tree[$c['parent_id']])) {
                $tree[$c['parent_id']]['children'][] = $c;
            }
        }

        $related = Db::name('articles')
            ->where('category_id', $article['category_id'])
            ->where('id', '<>', $article['id'])
            ->where('status', 1)
            ->order('views desc')->limit(4)->select()->toArray();

        $prev = Db::name('articles')->where('status', 1)->where('id', '<', $article['id'])->order('id desc')->find();
        $next = Db::name('articles')->where('status', 1)->where('id', '>', $article['id'])->order('id asc')->find();

        // 正文字数与预计阅读时长
        $plain = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $article['content'])));
        $article['chars']    = mb_strlen($plain);
        $article['read_min'] = max(1, (int) ceil($article['chars'] / 400));

        // SEO：标题 / 描述 / 关键词 / 是否禁止索引
        // 文章没单独填关键词、介绍时，一律回落到后台「站点设置」里的网站关键词 / 网站描述
        $siteKeywords = trim((string) setting('site_keywords', ''));
        $siteDesc     = trim((string) setting('site_desc', ''));
        $article['meta_title']    = trim((string) ($article['seo_title'] ?? '')) ?: $article['title'];
        // 标题过短（SEO 判定 <20 字）时补上分类名，让 <title> 更有信息量
        if (mb_strlen($article['meta_title']) < 16 && !empty($article['category_name'])) {
            $article['meta_title'] .= ' - ' . $article['category_name'];
        }
        $article['meta_keywords'] = trim((string) ($article['seo_keywords'] ?? '')) ?: $siteKeywords;
        // 优先用文章单独填的描述；没填就用正文摘要（每页唯一，SEO 更友好）；正文也空才退回网站描述
        $article['meta_desc']     = trim((string) ($article['seo_desc'] ?? ''))
            ?: (excerpt_of(trim((string) ($article['excerpt'] ?? '')) ?: $plain, 150) ?: $siteDesc);
        $article['meta_desc']  = excerpt_of($article['meta_desc'], 160);
        $article['canonical']  = (string) request()->domain() . '/archives/' . $article['id'];

        // 标签
        $articleTags = Db::name('article_tags')->alias('at')
            ->join('tags t', 't.id = at.tag_id')
            ->where('at.article_id', $article['id'])->column('t.name');

        // 评论仅作者可见：作者本人与管理员可看
        $meUser = current_user();
        $canSeeAllComments = true;
        if ((int) ($article['comment_author_only'] ?? 0) === 1) {
            $isOwner = $meUser && (int) $meUser['id'] === (int) $article['user_id'];
            $canSeeAllComments = $isOwner || is_admin();
        }
        $article['og_image']   = '';
        if (!empty($article['cover'])) {
            $article['og_image'] = str_starts_with((string) $article['cover'], 'http')
                ? (string) $article['cover']
                : (string) request()->domain() . '/' . ltrim((string) $article['cover'], '/');
        }

        // 右侧作者卡片：文章数 / 总阅读 / 收到评论
        $authorStats = ['articles' => 0, 'views' => 0, 'comments' => 0];
        if (!empty($article['user_id'])) {
            $authorStats['articles'] = (int) Db::name('articles')->where('user_id', $article['user_id'])->where('status', 1)->count();
            $authorStats['views']    = (int) Db::name('articles')->where('user_id', $article['user_id'])->where('status', 1)->sum('views');
            $authorStats['comments'] = (int) Db::name('comments')->alias('c')
                ->join('articles a', 'a.id = c.article_id')
                ->where('a.user_id', $article['user_id'])
                ->where('c.status', 1)
                ->count();
        }

        return view('article/detail', [
            'article'     => $article,
            'authorStats' => $authorStats,
            'comments'    => $canSeeAllComments ? array_values($tree) : [],
            'articleTags' => $articleTags,
            'canSeeAllComments' => $canSeeAllComments,
            'related'     => $related,
            'prev'        => $prev,
            'next'        => $next,
            'active'      => 'blog',
        ]);
    }

    /** 作者专题页 */
    public function author($username = '')
    {
        $username = trim((string) $username);
        if ($username === '') {
            abort(404, '作者不存在');
        }

        $user = Db::name('users')->where('username', $username)->find();
        if (!$user || !(int) $user['status']) {
            abort(404, '作者不存在或已停用');
        }

        $page = max(1, (int) $this->request->param('page', 1));
        $per  = 8;

        $base = Db::name('articles')->where('user_id', $user['id'])->where('status', 1);
        $total = (clone $base)->count();

        $articles = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->field('a.*,c.name as category_name,c.slug as category_slug')
            ->where('a.user_id', $user['id'])->where('a.status', 1)
            ->order('a.id desc')->page($page, $per)->select()->toArray();

        $stats = [
            'articles' => $total,
            'views'    => (int) Db::name('articles')->where('user_id', $user['id'])->where('status', 1)->sum('views'),
            'comments' => (int) Db::name('comments')->alias('c')
                ->join('articles a', 'a.id = c.article_id')
                ->where('a.user_id', $user['id'])->where('c.status', 1)->count(),
            'topics'   => (int) Db::name('topics')->where('user_id', $user['id'])->where('status', 1)->count(),
            'replies'  => (int) Db::name('replies')->where('user_id', $user['id'])->where('status', 1)->count(),
        ];

        // 分类分布
        $catDist = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->field('c.id,c.name,c.slug,COUNT(a.id) as cnt')
            ->where('a.user_id', $user['id'])->where('a.status', 1)
            ->group('c.id')->order('cnt desc')->select()->toArray();

        $hotArticles = Db::name('articles')
            ->where('user_id', $user['id'])->where('status', 1)
            ->order('views desc,id desc')->limit(5)->select()->toArray();

        $topics = Db::name('topics')->alias('t')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.id,t.title,t.replies,t.created_at,b.name as board_name,b.color as board_color')
            ->where('t.user_id', $user['id'])->where('t.status', 1)
            ->order('t.id desc')->limit(5)->select()->toArray();

        $user['display'] = $user['nickname'] !== '' ? $user['nickname'] : $user['username'];

        return view('article/author', [
            'author'      => $user,
            'stats'       => $stats,
            'articles'    => $articles,
            'catDist'     => $catDist,
            'hotArticles' => $hotArticles,
            'topics'      => $topics,
            'pager'       => pager($page, $total, $per, '/archives/author/' . $user['username']),
            'active'      => 'blog',
            'pageTitle'   => ($user['nickname'] ?: $user['username']) . ' 的主页',
        ]);
    }

    /** 发表评论 */
    public function comment()
    {
        $this->needLogin();
        $me = current_user();
        if (!email_ok($me)) {
            return $this->back('请先激活邮箱后再评论');
        }

        $id      = (int) $this->request->post('article_id');
        $content = trim((string) $this->request->post('content'));
        $parent  = (int) $this->request->post('parent_id', 0);

        $article = Db::name('articles')->where('id', $id)->find();
        if (!$article) {
            return $this->fail('文章不存在');
        }
        if ($content === '' || mb_strlen($content) > 1000) {
            return $this->fail('评论内容需在 1–1000 字之间');
        }

        Db::name('comments')->insert([
            'article_id' => $id,
            'user_id'    => $me['id'],
            'parent_id'  => $parent,
            'content'    => $content,
            'status'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        Db::name('articles')->where('id', $id)->inc('comments')->update();
        Db::name('users')->where('id', $me['id'])->inc('replies')->update();

        // 作者收到评论通知 + @ 提及通知
        $excerpt = mb_substr(trim(strip_tags($content)), 0, 100);
        notification_add((int) $article['user_id'], (int) $me['id'], 'comment', [
            'article_id' => $id,
            'excerpt'    => $excerpt,
            'url'        => '/archives/' . $id . '#comments',
        ]);
        notify_mentions((int) $me['id'], $content, [
            'article_id' => $id,
            'excerpt'    => $excerpt,
            'url'        => '/archives/' . $id . '#comments',
        ]);
        recent_touch((int) $me['id'], (int) $article['user_id'], 'comment');

        return redirect('/archives/' . $id . '#comments');
    }

    private function fail(string $msg)
    {
        if ($this->request->isAjax()) {
            return $this->api(1, $msg);
        }
        return redirect(back_url())->with('error', $msg);
    }
}