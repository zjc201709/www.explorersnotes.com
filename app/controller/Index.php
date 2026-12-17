<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Cache;
use think\facade\Db;

class Index extends BaseController
{
    /** 博客首页（文章流） */
    public function index()
    {
        $page = max(1, (int) $this->request->param('page', 1));
        $per  = 8;

        $total = Db::name('articles')->where('status', 1)->count();

        $list = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->leftJoin('users u', 'u.id = a.user_id')
            ->field('a.*,c.name as category_name,c.slug as category_slug,u.nickname as author_name,u.username as author_username,u.avatar as author_avatar')
            ->where('a.status', 1)
            ->order('a.is_top desc,a.created_at desc,a.id desc')
            ->page($page, $per)
            ->select()->toArray();

        $hot = Cache::remember('home_hot_6', function () {
            return Db::name('articles')->where('status', 1)->order('views desc')->limit(6)->select()->toArray();
        }, 60) ?: [];

        $latestComments = Cache::remember('home_latest_comments', function () {
            return Db::name('comments')->alias('c')
                ->leftJoin('users u', 'u.id = c.user_id')
                ->leftJoin('articles a', 'a.id = c.article_id')
                ->field('c.*,u.nickname,u.avatar,a.title as article_title')
                ->where('c.status', 1)
                ->order('c.id desc')->limit(5)->select()->toArray();
        }, 60) ?: [];

        // 「加载更多」：只回传卡片片段
        if ($this->request->param('_partial')) {
            return json([
                'html'    => \think\facade\View::fetch('index/_cards', ['list' => $list]),
                'hasMore' => $page * $per < $total,
            ]);
        }

        $catNames = (array) Db::name('categories')->order('sort asc,id asc')->limit(5)->column('name');
        // 首页描述优先用后台「站点设置 → 网站描述」，没填才自动拼
        $seoDesc = trim((string) setting('site_desc', ''));
        if ($seoDesc === '') {
            $seoDesc = seo_desc(
                setting('site_name', '探索者笔记') . '（explorersnotes.com）'
                . (setting('site_slogan', '') !== '' ? '，' . setting('site_slogan', '') : '')
                . '。'
                . ($catNames ? '栏目涵盖' . implode('、', $catNames) . '，' : '')
                . '提供手艺人作品、实操教程与问答讨论',
                ['网站内容持续更新，欢迎参与讨论与投稿']
            );
        }

        return view('index/index', [
            'list'           => $list,
            'seoDesc'        => $seoDesc,
            'seoKeywords'    => '',
            'total'          => $total,
            'page'           => $page,
            'per'            => $per,
            'moreUrl'        => '/?page=' . ($page + 1),
            'pager'          => pager($page, $total, $per, '/'),
            'hot'            => $hot,
            'latestComments' => $latestComments,
            'category'       => null,
            'active'         => 'blog',
        ]);
    }

    /** 分类列表 */
    public function category(string $slug = '')
    {
        $category = Db::name('categories')->where('slug', $slug)->find();
        if (!$category) {
            abort(404, '分类不存在');
        }

        $page  = max(1, (int) $this->request->param('page', 1));
        $per   = 8;
        $where = [['a.status', '=', 1], ['a.category_id', '=', $category['id']]];
        $total = Db::name('articles')->alias('a')->where($where)->count();

        $list = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->leftJoin('users u', 'u.id = a.user_id')
            ->field('a.*,c.name as category_name,c.slug as category_slug,u.nickname as author_name,u.username as author_username,u.avatar as author_avatar')
            ->where($where)
            ->order('a.top_in_category desc,a.is_top desc,a.created_at desc')
            ->page($page, $per)->select()->toArray();

        $hot = Cache::remember('home_hot_6', function () {
            return Db::name('articles')->where('status', 1)->order('views desc')->limit(6)->select()->toArray();
        }, 60) ?: [];

        if ($this->request->param('_partial')) {
            return json([
                'html'    => \think\facade\View::fetch('index/_cards', ['list' => $list]),
                'hasMore' => $page * $per < $total,
            ]);
        }

        $catDesc = trim((string) ($category['description'] ?? ''));
        $seoDesc = trim((string) ($category['meta_desc'] ?? ''));
        if ($seoDesc === '') {
            $seoDesc = seo_desc(
                '「' . $category['name'] . '」分类'
                . ($catDesc !== '' ? '：' . rtrim($catDesc, '。，, ') : '')
                . '。共 ' . $total . ' 篇，来自 ' . setting('site_name', '探索者笔记'),
                ['这里汇总同主题的实操记录、经验分享与读者讨论，可按发布时间浏览最新内容',
                    '想加入讨论可在站内注册账号，或在论坛对应板块发帖交流'],
                90
            );
        }
        $seoKeywords = trim((string) ($category['meta_keywords'] ?? ''));

        return view('index/index', [
            'list'           => $list,
            'seoDesc'        => $seoDesc,
            'seoKeywords'    => $seoKeywords,
            'total'          => $total,
            'page'           => $page,
            'per'            => $per,
            'moreUrl'        => '/archives/category/' . $category['slug'] . '?page=' . ($page + 1),
            'pager'          => pager($page, $total, $per, '/archives/category/' . $category['slug']),
            'hot'            => $hot,
            'latestComments' => [],
            'category'       => $category,
            'active'         => 'blog',
        ]);
    }

    /** 作者页 */
    public function author(string $username = '')
    {
        $user = Db::name('users')->where('username', $username)->find();
        if (!$user) {
            abort(404, '用户不存在');
        }

        $page  = max(1, (int) $this->request->param('page', 1));
        $per   = 8;
        $where = [['a.status', '=', 1], ['a.user_id', '=', $user['id']]];
        $total = Db::name('articles')->alias('a')->where($where)->count();

        $list = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->field('a.*,c.name as category_name,c.slug as category_slug')
            ->where($where)->order('a.created_at desc')
            ->page($page, $per)->select()->toArray();

        $hot = Cache::remember('home_hot_6', function () {
            return Db::name('articles')->where('status', 1)->order('views desc')->limit(6)->select()->toArray();
        }, 60) ?: [];

        return view('index/author', [
            'author' => $user,
            'list'   => $list,
            'pager'    => pager($page, $total, $per, '/archives/author/' . $user['username']),
            'hot'      => $hot,
            'category' => null,
            'active'   => 'blog',
        ]);
    }

    /** 全站搜索（文章 + 帖子） */
    public function search()
    {
        $kw    = trim((string) $this->request->param('q', ''));
        $scope = (string) $this->request->param('scope', 'both');
        if (!in_array($scope, ['post', 'forum', 'both'], true)) {
            $scope = 'both';
        }
        $page = max(1, (int) $this->request->param('page', 1));
        $per  = 8;

        $articles = [];
        $topics   = [];
        $total    = 0;

        if ($kw !== '') {
            $like = '%' . $kw . '%';

            if ($scope !== 'forum') {
                $total = Db::name('articles')->alias('a')
                    ->where('a.title|a.excerpt|a.content', 'like', $like)
                    ->where('a.status', 1)->count();

                $articles = Db::name('articles')->alias('a')
                    ->leftJoin('categories c', 'c.id = a.category_id')
                    ->leftJoin('users u', 'u.id = a.user_id')
                    ->field('a.*,c.name as category_name,c.slug as category_slug,u.nickname as author_name,u.username as author_username,u.avatar as author_avatar')
                    ->where('a.title|a.excerpt|a.content', 'like', $like)
                    ->where('a.status', 1)
                    ->order('a.created_at desc')->page($page, $per)->select()->toArray();
            }

            if ($scope !== 'post') {
                $topics = Db::name('topics')->alias('t')
                    ->leftJoin('users u', 'u.id = t.user_id')
                    ->leftJoin('boards b', 'b.id = t.board_id')
                    ->field('t.*,u.nickname,u.avatar,b.name as board_name,b.slug as board_slug,b.color as board_color')
                    ->where('t.title|t.content', 'like', $like)
                    ->where('t.status', 1)
                    ->order('t.created_at desc')->limit(8)->select()->toArray();
            }
        }

        $qs = '?q=' . urlencode($kw) . ($scope !== 'both' ? '&scope=' . $scope : '');

        return view('index/search', [
            'kw'       => $kw,
            'scope'    => $scope,
            'articles' => $articles,
            'topics'   => $topics,
            'topicCount' => count($topics),
            'pager'    => pager($page, $total, $per, '/search' . $qs),
            'category' => null,
            'active'   => 'blog',
        ]);
    }
}