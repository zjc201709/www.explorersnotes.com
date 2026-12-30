<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use app\service\Stat as StatService;
use app\service\NewYear as NewYearService;
use think\facade\Db;

class Admin extends BaseController
{
    protected function initialize()
    {
        parent::initialize();
        // 未登录 → 跳登录页并记住来源；已登录非管理员 → 回首页
        if (!current_user()) {
            $target = '/login?redirect=' . urlencode($this->request->url());
            throw new \think\exception\HttpResponseException(redirect($target));
        }
        // 进入后台的准入：拥有「进入管理后台」(admin.access) 权限即可，不再只限超级管理员
        if (!can('admin.access')) {
            throw new \think\exception\HttpResponseException(redirect('/'));
        }
    }

    /** 仪表盘 */
    public function index()
    {
        // clean=1 时过滤掉仿站水军号（@explorersnotes.com 邮箱用户）及其产生的内容
        $clean = (int) $this->request->param('clean', 0) ? 1 : 0;

        $spamIds = Db::name('users')
            ->whereLike('email', '%@explorersnotes.com')
            ->column('id');
        $spamIds = array_map('intval', $spamIds ?: []);

        $q = function ($table) use ($clean, $spamIds) {
            $q = Db::name($table);
            if ($clean && $spamIds) {
                $q->whereNotIn('user_id', $spamIds);
            }
            return $q;
        };

        $stats = [
            'articles' => $q('articles')->count(),
            'views'    => $q('articles')->sum('views'),
            'topics'   => $q('topics')->count(),
            'replies'  => $q('replies')->count(),
            'comments' => $q('comments')->count(),
            'users'    => $clean && $spamIds
                ? Db::name('users')->whereNotIn('id', $spamIds)->count()
                : Db::name('users')->count(),
            'spam_users'     => count($spamIds),
            'spam_articles'  => $spamIds ? Db::name('articles')->whereIn('user_id', $spamIds)->count() : 0,
            'spam_topics'    => $spamIds ? Db::name('topics')->whereIn('user_id', $spamIds)->count() : 0,
            'spam_comments'  => $spamIds ? Db::name('comments')->whereIn('user_id', $spamIds)->count() : 0,
            'spam_replies'   => $spamIds ? Db::name('replies')->whereIn('user_id', $spamIds)->count() : 0,
        ];

        $recentArticles = $q('articles')->order('id desc')->limit(6)->select()->toArray();
        $recentTopics   = $q('topics')->order('id desc')->limit(6)->select()->toArray();
        $recentUsers    = $clean && $spamIds
            ? Db::name('users')->whereNotIn('id', $spamIds)->order('id desc')->limit(6)->select()->toArray()
            : Db::name('users')->order('id desc')->limit(6)->select()->toArray();

        return view('admin/index', [
            'stats'          => $stats,
            'recentArticles' => $recentArticles,
            'recentTopics'   => $recentTopics,
            'recentUsers'    => $recentUsers,
            'clean'          => $clean,
            'menu'           => 'dashboard',
        ]);
    }

    /** 文章列表 */
    public function articles()
    {
        $page = max(1, (int) $this->request->param('page', 1));
        $per  = 20;
        $kw   = trim((string) $this->request->param('kw', ''));

        $orderby = (string) $this->request->param('orderby', 'date');
        $order   = strtolower((string) $this->request->param('order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortField = $orderby === 'title' ? 'a.title' : 'a.id';

        $query = Db::name('articles')->alias('a')
            ->leftJoin('categories c', 'c.id = a.category_id')
            ->leftJoin('users u', 'u.id = a.user_id')
            ->field('a.*,c.name as category_name,u.nickname as author_name');
        if ($kw !== '') {
            $query->where('a.title', 'like', '%' . $kw . '%');
        }
        $total = (clone $query)->count();
        $list  = $query->order($sortField, $order)->page($page, $per)->select()->toArray();

        // 标签
        $tagMap = [];
        $ids = array_map('intval', array_column($list, 'id'));
        if ($ids) {
            $rows = Db::name('article_tags')->alias('at')
                ->join('tags t', 't.id = at.tag_id')
                ->whereIn('at.article_id', $ids)
                ->field('at.article_id,t.name')
                ->select()->toArray();
            foreach ($rows as $r) {
                $tagMap[(int) $r['article_id']][] = (string) $r['name'];
            }
        }
        foreach ($list as &$a) {
            $a['tag_list'] = $tagMap[(int) $a['id']] ?? [];
            $ts = $a['created_at'] ? strtotime((string) $a['created_at']) : 0;
            $a['date_label'] = $ts ? date('Y-m-d', $ts) : '—';
            $a['time_label'] = $ts ? (date('H', $ts) < 12 ? '上午' : '下午') . date('g:i', $ts) : '';
            $a['author_name'] = $a['author_name'] ?: '—';
        }
        unset($a);

        $qs = $kw !== '' ? '?kw=' . urlencode($kw) : '';
        $qs .= ($qs ? '&' : '?') . 'orderby=' . $orderby . '&order=' . $order;

        return view('admin/articles', [
            'list'    => $list,
            'kw'      => $kw,
            'orderby' => $orderby,
            'order'   => $order,
            'pager'   => pager($page, $total, $per, '/admin/articles' . $qs),
            'menu'    => 'articles',
        ]);
    }

    /** 文章编辑页 */
    public function articleEdit($id = 0)
    {
        $article = $id ? Db::name('articles')->where('id', (int) $id)->find() : null;

        // 已选标签
        $tagNames = [];
        if ($article) {
            $tagNames = Db::name('article_tags')->alias('at')
                ->join('tags t', 't.id = at.tag_id')
                ->where('at.article_id', $article['id'])->column('t.name');
        }

        return view('admin/article_edit', [
            'article'    => $article,
            'nickname'   => current_user()['nickname'] ?? '管理员',
            'tag_names'  => implode(',', $tagNames),
            'tags'       => Db::name('tags')->order('id asc')->select()->toArray(),
            'categories' => Db::name('categories')->order('sort asc,id asc')->select()->toArray(),
            'identities' => identity_options(),
            'menu'       => 'articles',
        ]);
    }

    /** 保存文章 */
    public function articleSave()
    {
        $me   = current_user();
        $id   = (int) $this->request->post('id');
        $data = [
            'category_id' => (int) $this->request->post('category_id'),
            'title'       => trim((string) $this->request->post('title')),
            'cover'       => trim((string) $this->request->post('cover')),
            'excerpt'     => trim((string) $this->request->post('excerpt')),
            'content'     => render_content((string) $this->request->post('content')),
            'status'      => (int) $this->request->post('status', 1),
            'is_top'      => (int) $this->request->post('is_top', 0),
            'need_login'  => (int) $this->request->post('need_login', 0) ? 1 : 0,
            'seo_title'    => mb_substr(trim((string) $this->request->post('seo_title')), 0, 200),
            'seo_desc'     => mb_substr(trim((string) $this->request->post('seo_desc')), 0, 300),
            'seo_keywords' => mb_substr(trim((string) $this->request->post('seo_keywords')), 0, 255),
            'seo_noindex'  => (int) $this->request->post('seo_noindex', 0) ? 1 : 0,
            'hide_sidebar'        => (int) $this->request->post('hide_sidebar', 0) ? 1 : 0,
            'comment_author_only' => (int) $this->request->post('comment_author_only', 0) ? 1 : 0,
            'top_in_category'     => (int) $this->request->post('top_in_category', 0) ? 1 : 0,
            'source_name'         => mb_substr(trim((string) $this->request->post('source_name')), 0, 120),
            'source_url'          => mb_substr(trim((string) $this->request->post('source_url')), 0, 255),
            'updated_at'  => date('Y-m-d H:i:s'),
        ];

        if ($data['title'] === '' || mb_strlen($data['title']) > 120) {
            return redirect(back_url())->with('error', '标题不能为空且不超过 120 字');
        }
        if (!$data['category_id']) {
            return redirect(back_url())->with('error', '请选择分类');
        }
        if ($data['excerpt'] === '') {
            $data['excerpt'] = excerpt_of($data['content'], 110);
        }

        if ($id > 0) {
            Db::name('articles')->where('id', $id)->update($data);
        } else {
            $as = resolve_identity($this->request->post('as_user_id', 0), $me);
            $data['user_id']    = $as['id'];
            $data['views']      = 0;
            $data['comments']   = 0;
            $data['created_at'] = date('Y-m-d H:i:s');
            $id = Db::name('articles')->insertGetId($data);
        }

        $this->saveArticleTags($id, (string) $this->request->post('tags', ''));

        return redirect('/admin/articles')->with('success', '已保存');
    }

    /** 同步文章标签（逗号分隔，缺失的标签自动创建） */
    private function saveArticleTags(int $articleId, string $raw): void
    {
        if ($articleId <= 0) {
            return;
        }
        $names = preg_split('/[,，、]+/u', $raw) ?: [];
        $names = array_values(array_unique(array_filter(array_map('trim', $names), fn($v) => $v !== '')));

        $tagIds = [];
        foreach (array_slice($names, 0, 20) as $name) {
            $name = mb_substr($name, 0, 50);
            $row  = Db::name('tags')->where('name', $name)->find();
            if ($row) {
                $tagIds[] = (int) $row['id'];
                continue;
            }
            $slug = 'atag' . substr(md5($name . microtime(true)), 0, 8);
            $tagIds[] = (int) Db::name('tags')->insertGetId([
                'name'       => $name,
                'slug'       => $slug,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        Db::name('article_tags')->where('article_id', $articleId)->delete();
        foreach ($tagIds as $tid) {
            Db::name('article_tags')->insert(['article_id' => $articleId, 'tag_id' => $tid]);
        }
    }

    /** 删除文章 */
    public function articleDelete()
    {
        $id = (int) $this->request->post('id');
        Db::name('articles')->where('id', $id)->delete();
        Db::name('comments')->where('article_id', $id)->delete();

        return redirect('/admin/articles')->with('success', '已删除');
    }

    /** 分类管理 */
    public function categories()
    {
        $list = Db::name('categories')->order('sort asc,id asc')->select()->toArray();
        foreach ($list as &$c) {
            $c['count'] = Db::name('articles')->where('category_id', $c['id'])->count();
        }
        unset($c);

        return view('admin/categories', ['list' => $list, 'menu' => 'categories']);
    }

    public function categorySave()
    {
        $id   = (int) $this->request->post('id');
        $name = trim((string) $this->request->post('name'));
        $slug = trim((string) $this->request->post('slug'));
        if ($name === '') {
            return redirect(back_url())->with('error', '分类名不能为空');
        }
        if ($slug === '') {
            $slug = 'c' . bin2hex(random_bytes(3));
        }
        $data = [
            'name'        => $name,
            'slug'        => $slug,
            'description' => trim((string) $this->request->post('description')),
            'sort'        => (int) $this->request->post('sort', 0),
        ];
        if (db_has_column('categories', 'meta_keywords')) {
            $data['meta_keywords'] = mb_substr(trim((string) $this->request->post('meta_keywords')), 0, 200);
            $data['meta_desc']     = mb_substr(trim((string) $this->request->post('meta_desc')), 0, 200);
        }
        if (db_has_column('categories', 'color')) {
            $color = role_color_normalize((string) $this->request->post('color'));
            if ($id) {
                // 留空则保留原色
                if ($color !== '') {
                    $data['color'] = $color;
                }
            } else {
                $data['color'] = $color;
            }
        }
        if ($id) {
            Db::name('categories')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            Db::name('categories')->insert($data);
        }

        return redirect('/admin/categories')->with('success', '已保存');
    }

    public function categoryDelete()
    {
        $id = (int) $this->request->post('id');
        if (Db::name('articles')->where('category_id', $id)->count() > 0) {
            return redirect('/admin/categories')->with('error', '该分类下还有文章，无法删除');
        }
        Db::name('categories')->where('id', $id)->delete();

        return redirect('/admin/categories')->with('success', '已删除');
    }

    /** 手动激活用户邮箱 */
    public function userVerify()
    {
        $id = (int) $this->request->post('id');
        Db::name('users')->where('id', $id)->update(['email_verified' => 1, 'verify_token' => '']);

        if ($this->request->isAjax() || $this->request->post('_ajax') === '1') {
            return json(['code' => 0, 'msg' => '已手动激活该用户邮箱']);
        }

        return redirect(back_url('/admin/users'))->with('success', '已手动激活该用户邮箱');
    }

    /** 版块已并入标签：旧入口直接跳标签管理 */
    public function boards()
    {
        return redirect('/admin/tags')->with('success', '版块已并入标签，请在这里管理标签');
    }

    public function boardSave()
    {
        $id   = (int) $this->request->post('id');
        $name = trim((string) $this->request->post('name'));
        $slug = trim((string) $this->request->post('slug'));
        if ($name === '') {
            return redirect(back_url())->with('error', '版块名不能为空');
        }
        if ($slug === '') {
            $slug = 'b' . bin2hex(random_bytes(3));
        }
        $data = [
            'name'        => $name,
            'slug'        => $slug,
            'description' => trim((string) $this->request->post('description')),
            'color'       => trim((string) $this->request->post('color', '#d9251d')),
            'sort'        => (int) $this->request->post('sort', 0),
            'hide_home'   => $this->request->post('hide_home') ? 1 : 0,
        ];
        if ($id) {
            Db::name('boards')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            Db::name('boards')->insert($data);
        }

        return redirect('/admin/boards')->with('success', '已保存');
    }

    public function boardDelete()
    {
        $id = (int) $this->request->post('id');
        if (Db::name('topics')->where('board_id', $id)->count() > 0) {
            return redirect('/admin/boards')->with('error', '该版块下还有主题，无法删除');
        }
        Db::name('boards')->where('id', $id)->delete();

        return redirect('/admin/boards')->with('success', '已删除');
    }

    /** 标签管理（Flarum 式：主标签 / 次标签 / 数量限制） */
    public function tags()
    {
        $kw = trim((string) $this->request->param('kw', ''));

        $query = Db::name('tags');
        if ($kw !== '') {
            $query->whereLike('name', '%' . $kw . '%');
        }
        $all = $query->order('sort asc,id asc')->select()->toArray();

        foreach ($all as &$t) {
            $t['topics']   = Db::name('topic_tags')->where('tag_id', $t['id'])->count();
            $t['articles'] = Db::name('article_tags')->where('tag_id', $t['id'])->count();
            $t['icon']     = $t['icon'] ?: board_icon($t['slug']);
            $t['color']    = $t['color'] ?: '#2f6fed';
            $t['icon_svg'] = tag_icon((string) $t['icon']);
        }
        unset($t);

        $primaries = [];
        $byParent  = [];
        foreach ($all as $t) {
            if ((int) $t['parent_id'] === 0) {
                $primaries[] = $t;
            } else {
                $byParent[(int) $t['parent_id']][] = $t;
            }
        }

        $empty = 0;
        foreach ($all as $t) {
            if ($t['topics'] === 0 && $t['articles'] === 0) {
                $empty++;
            }
        }

        return view('admin/tags', [
            'all'       => $all,
            'primaries' => $primaries,
            'byParent'  => $byParent,
            'kw'        => $kw,
            'total'     => count($all),
            'empty'     => $empty,
            'tagIcons'  => ['chat', 'flask', 'help', 'check', 'image', 'heart', 'shield', 'compass', 'tag', 'grid', 'camera', 'list', 'file', 'users', 'calendar', 'thumb'],
            'iconOptions' => [
                ['k' => 'fa-flask', 'n' => '实验'],
                ['k' => 'fa-circle-question', 'n' => '提问'],
                ['k' => 'fa-circle-check', 'n' => '完成'],
                ['k' => 'fa-image', 'n' => '图片'],
                ['k' => 'fa-comment', 'n' => '对话'],
                ['k' => 'fa-heart', 'n' => '心情'],
                ['k' => 'fa-shield-halved', 'n' => '安全'],
                ['k' => 'fa-compass', 'n' => '探索'],
                ['k' => 'fa-tag', 'n' => '标签'],
                ['k' => 'fa-table-cells-large', 'n' => '分类'],
                ['k' => 'fa-camera', 'n' => '摄影'],
                ['k' => 'fa-list', 'n' => '清单'],
                ['k' => 'fa-file-lines', 'n' => '文档'],
                ['k' => 'fa-users', 'n' => '人群'],
                ['k' => 'fa-calendar', 'n' => '日程'],
                ['k' => 'fa-thumbs-up', 'n' => '推荐'],
                ['k' => 'fa-fire', 'n' => '热门'],
                ['k' => 'fa-star', 'n' => '收藏'],
                ['k' => 'fa-bolt', 'n' => '动态'],
                ['k' => 'fa-rocket', 'n' => '发布'],
            ],
            'limits'    => [
                'pmin' => (int) setting('tag_primary_min', '1'),
                'pmax' => (int) setting('tag_primary_max', '1'),
                'smin' => (int) setting('tag_secondary_min', '0'),
                'smax' => (int) setting('tag_secondary_max', '3'),
            ],
            'menu'      => 'tags',
        ]);
    }

    /** 标签数量限制 */
    public function tagSettings()
    {
        $pmin = max(0, (int) $this->request->post('tag_primary_min', 1));
        $pmax = max($pmin, (int) $this->request->post('tag_primary_max', 1));
        $smin = max(0, (int) $this->request->post('tag_secondary_min', 0));
        $smax = max($smin, (int) $this->request->post('tag_secondary_max', 3));

        foreach (['tag_primary_min' => $pmin, 'tag_primary_max' => $pmax, 'tag_secondary_min' => $smin, 'tag_secondary_max' => $smax] as $k => $v) {
            $exists = Db::name('settings')->where('name', $k)->find();
            if ($exists) {
                Db::name('settings')->where('name', $k)->update(['value' => (string) $v]);
            } else {
                Db::name('settings')->insert(['name' => $k, 'value' => (string) $v]);
            }
        }

        return redirect('/admin/tags')->with('success', '标签数量限制已保存');
    }

    public function tagSave()
    {
        $id   = (int) $this->request->post('id');
        $name = trim((string) $this->request->post('name'));
        $slug = trim((string) $this->request->post('slug'));

        if ($name === '') {
            return redirect(back_url('/admin/tags'))->with('error', '标签名不能为空');
        }
        if (mb_strlen($name) > 20) {
            return redirect(back_url('/admin/tags'))->with('error', '标签名不超过 20 字');
        }
        $dup = Db::name('tags')->where('name', $name)->where('id', '<>', $id)->find();
        if ($dup) {
            return redirect(back_url('/admin/tags'))->with('error', '标签「' . $name . '」已存在');
        }
        if ($slug === '') {
            $slug = 'tag' . bin2hex(random_bytes(3));
        } else {
            $slug = preg_replace('/[^A-Za-z0-9_\-]/', '', $slug) ?: ('tag' . bin2hex(random_bytes(3)));
        }
        if (Db::name('tags')->where('slug', $slug)->where('id', '<>', $id)->find()) {
            return redirect(back_url('/admin/tags'))->with('error', '别名「' . $slug . '」已被占用');
        }

        $parentId = (int) $this->request->post('parent_id', 0);
        if ($parentId === $id && $id > 0) {
            $parentId = 0;
        }
        if ($parentId > 0) {
            if (!Db::name('tags')->where('id', $parentId)->find()) {
                return redirect(back_url('/admin/tags'))->with('error', '父标签不存在');
            }
            // 只能两级：父标签本身必须是一级标签
            $p = Db::name('tags')->where('id', $parentId)->find();
            if ((int) ($p['parent_id'] ?? 0) !== 0) {
                return redirect(back_url('/admin/tags'))->with('error', '只支持两级标签，请选择一级标签作为父标签');
            }
            if ($id > 0 && Db::name('tags')->where('parent_id', $id)->count() > 0) {
                return redirect(back_url('/admin/tags'))->with('error', '该标签下还有次标签，不能变成次标签');
            }
        }

        $iconNames = ['flask', 'help', 'check', 'image', 'chat', 'heart', 'shield', 'compass', 'tag', 'grid', 'camera', 'list', 'file', 'users', 'user', 'calendar', 'thumb'];
        $icon = trim((string) $this->request->post('icon', ''));
        if ($icon !== '') {
            // 只接受内置图标名或 FontAwesome class（如 fa-flask / fa-solid fa-flask）
            $icon = trim(preg_replace('/\s+/', ' ', $icon));
            if (preg_match('/^[a-zA-Z0-9\- ]{1,60}$/', $icon) !== 1) {
                $icon = '';
            } elseif (strpos($icon, 'fa-') !== false) {
                if (!preg_match('/\bfa[srlbdt]?\b/', $icon)) {
                    $icon = 'fa-solid ' . $icon;
                }
            } elseif (!in_array($icon, $iconNames, true)) {
                $icon = '';
            }
        }

        $data = [
            'name'        => $name,
            'slug'        => $slug,
            'color'       => trim((string) $this->request->post('color', '')),
            'sort'        => (int) $this->request->post('sort', 0),
            'hide_home'   => $this->request->post('hide_home') ? 1 : 0,
            'description' => trim((string) $this->request->post('description', '')),
            'parent_id'   => $parentId,
            'icon'        => $icon,
        ];
        if (db_has_column('tags', 'meta_keywords')) {
            $data['meta_keywords'] = mb_substr(trim((string) $this->request->post('meta_keywords')), 0, 200);
            $data['meta_desc']     = mb_substr(trim((string) $this->request->post('meta_desc')), 0, 200);
        }
        if ($data['color'] !== '' && !preg_match('/^#[0-9a-fA-F]{3,8}$/', $data['color'])) {
            return redirect(back_url('/admin/tags'))->with('error', '颜色请填 #RRGGBB 格式');
        }
        if (mb_strlen($data['description']) > 120) {
            return redirect(back_url('/admin/tags'))->with('error', '描述不超过 120 字');
        }
        if ($id) {
            Db::name('tags')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            Db::name('tags')->insert($data);
        }

        return redirect('/admin/tags')->with('success', '已保存');
    }

    public function tagDelete()
    {
        $id = (int) $this->request->post('id');

        $topics   = Db::name('topic_tags')->where('tag_id', $id)->count();
        $articles = Db::name('article_tags')->where('tag_id', $id)->count();
        if ($topics > 0 || $articles > 0) {
            $msg = '该标签下还有内容（帖子 ' . $topics . ' 篇 / 文章 ' . $articles . ' 篇），无法删除。请先把这些内容改到其他标签后再删除。';
            return redirect('/admin/tags')->with('error', $msg);
        }

        Db::name('topic_tags')->where('tag_id', $id)->delete();
        Db::name('article_tags')->where('tag_id', $id)->delete();
        Db::name('tags')->where('id', $id)->delete();

        return redirect('/admin/tags')->with('success', '已删除该标签');
    }

    /** 一键清理没有任何主题 / 文章的标签 */
    public function tagClean()
    {
        $ids = Db::name('tags')->column('id');
        $n = 0;
        foreach ($ids as $id) {
            $used = Db::name('topic_tags')->where('tag_id', $id)->count() + Db::name('article_tags')->where('tag_id', $id)->count();
            if ($used === 0) {
                Db::name('tags')->where('id', $id)->delete();
                $n++;
            }
        }

        return redirect('/admin/tags')->with('success', '已清理 ' . $n . ' 个空标签');
    }

    /** 帖子管理 */
    public function topics()
    {
        $page = max(1, (int) $this->request->param('page', 1));
        $per  = 20;
        $kw   = trim((string) $this->request->param('kw', ''));

        $query = Db::name('topics')->alias('t')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->leftJoin('users u', 'u.id = t.user_id')
            ->field('t.*,b.name as board_name,u.nickname');
        if ($kw !== '') {
            $query->where('t.title', 'like', '%' . $kw . '%');
        }
        $total = (clone $query)->count();
        $list  = $query->order('t.id desc')->page($page, $per)->select()->toArray();

        return view('admin/topics', [
            'list'  => $list,
            'kw'    => $kw,
            'pager' => pager($page, $total, $per, '/admin/topics' . ($kw ? '?kw=' . urlencode($kw) : '')),
            'menu'  => 'topics',
        ]);
    }

    public function topicToggle()
    {
        $id    = (int) $this->request->post('id');
        $field = (string) $this->request->post('field');
        if ($field === 'pin') {
            $scope = (int) $this->request->post('value', 0);
            if (!in_array($scope, [0, 1, 2], true)) {
                return redirect(back_url())->with('error', '置顶范围不正确');
            }
            if (!Db::name('topics')->where('id', $id)->find()) {
                return redirect(back_url())->with('error', '主题不存在');
            }
            Db::name('topics')->where('id', $id)->update([
                'is_top'    => $scope > 0 ? 1 : 0,
                'pin_scope' => $scope,
            ]);
            return redirect(back_url())->with('success', ['已取消置顶', '已设为仅本版块/标签置顶', '已设为全站置顶'][$scope]);
        }
        if (!in_array($field, ['is_top', 'is_closed', 'status'], true)) {
            return redirect(back_url())->with('error', '参数错误');
        }
        $row = Db::name('topics')->where('id', $id)->find();
        if (!$row) {
            return redirect(back_url())->with('error', '主题不存在');
        }
        Db::name('topics')->where('id', $id)->update([$field => (int) $row[$field] ? 0 : 1]);

        return redirect(back_url())->with('success', '已更新');
    }

    public function topicDelete()
    {
        $id = (int) $this->request->post('id');
        $topic = Db::name('topics')->field('id,user_id,title')->where('id', $id)->find();
        Db::name('topics')->where('id', $id)->delete();
        Db::name('replies')->where('topic_id', $id)->delete();
        if ($topic) {
            notification_add((int) $topic['user_id'], 0, 'deleted', [
                'topic_id' => $id,
                'excerpt'  => '你的主题《' . mb_substr((string) $topic['title'], 0, 40) . '》已被管理员删除',
                'url'      => '/d',
            ]);
        }

        return redirect('/admin/topics')->with('success', '已删除');
    }

    /** 举报处理 */
    public function reports()
    {
        $page  = max(1, (int) $this->request->param('page', 1));
        $per   = 20;
        $state = (string) $this->request->param('state', 'pending');

        $query = Db::name('reports')->alias('rp')
            ->leftJoin('users u', 'u.id = rp.reporter_id');

        if ($state === 'pending') {
            $query->where('rp.status', 0);
        } elseif ($state === 'done') {
            $query->where('rp.status', 1);
        } elseif ($state === 'ignored') {
            $query->where('rp.status', 2);
        }

        $total = (clone $query)->count();
        $list  = $query->field('rp.*,u.nickname as reporter_name,u.email as reporter_email')
            ->order('rp.status asc,rp.id desc')->page($page, $per)->select()->toArray();

        // 关联被举报内容
        $tableMap = ['topic' => 'topics', 'reply' => 'replies', 'article' => 'articles', 'comment' => 'comments'];
        $labelMap = ['topic' => '主题', 'reply' => '回复', 'article' => '文章', 'comment' => '评论'];
        foreach ($list as &$row) {
            $t     = (string) $row['target_type'];
            $table = $tableMap[$t] ?? '';
            $row['target_label'] = $labelMap[$t] ?? $t;
            $row['target_title'] = '';
            $row['target_text']  = '';
            $row['target_url']   = '';
            $row['target_author'] = '';
            $row['target_alive'] = 0;
            $row['target_hidden'] = 0;

            if ($table === '') {
                continue;
            }
            $c = Db::name($table)->alias('x')->leftJoin('users au', 'au.id = x.user_id')
                ->field('x.*,au.nickname as au_name')->where('x.id', $row['target_id'])->find();
            if (!$c) {
                continue;
            }
            $row['target_alive']  = 1;
            $row['target_author'] = (string) ($c['au_name'] ?? '');
            $row['target_text']   = excerpt_of((string) ($c['content'] ?? ''), 120);

            if ($t === 'topic') {
                $row['target_title']  = (string) $c['title'];
                $row['target_url']    = '/d/' . $c['id'];
                $row['target_hidden'] = (int) $c['status'] === 0 ? 1 : 0;
            } elseif ($t === 'reply') {
                $tp = Db::name('topics')->where('id', $c['topic_id'])->find();
                $row['target_title']  = $tp ? (string) $tp['title'] : '（帖子已删除）';
                $row['target_url']    = '/d/' . (int) $c['topic_id'] . '#reply-' . $c['id'];
                $row['target_hidden'] = (int) $c['status'] === 0 ? 1 : 0;
                $row['topic_id']      = (int) $c['topic_id'];
            } elseif ($t === 'article') {
                $row['target_title']  = (string) $c['title'];
                $row['target_url']    = '/archives/' . $c['id'];
                $row['target_hidden'] = (int) ($c['status'] ?? 1) === 0 ? 1 : 0;
            } else {
                $ar = Db::name('articles')->where('id', $c['article_id'])->find();
                $row['target_title']  = $ar ? (string) $ar['title'] : '（文章已删除）';
                $row['target_url']    = '/archives/' . (int) $c['article_id'] . '#comments';
                $row['target_hidden'] = 0;
            }
        }
        unset($row);

        $counts = [
            'pending' => Db::name('reports')->where('status', 0)->count(),
            'done'    => Db::name('reports')->where('status', 1)->count(),
            'ignored' => Db::name('reports')->where('status', 2)->count(),
        ];

        return view('admin/reports', [
            'list'   => $list,
            'state'  => $state,
            'counts' => $counts,
            'pager'  => pager($page, $total, $per, '/admin/reports?state=' . $state),
            'menu'   => 'reports',
        ]);
    }

    /** 处理 / 忽略举报；可同时隐藏被举报内容 */
    public function reportHandle()
    {
        $id    = (int) $this->request->post('id');
        $act   = (string) $this->request->post('act', 'done');
        $hide  = (int) $this->request->post('hide', 0);

        $row = Db::name('reports')->where('id', $id)->find();
        if (!$row) {
            return redirect(back_url())->with('error', '举报记录不存在');
        }

        if ($hide) {
            $this->hideReportedContent((string) $row['target_type'], (int) $row['target_id']);
        }

        Db::name('reports')->where('id', $id)->update([
            'status'     => $act === 'ignore' ? 2 : 1,
            'handler_id' => (int) (current_user()['id'] ?? 0),
            'handled_at' => date('Y-m-d H:i:s'),
        ]);

        // 通知举报人处理结果
        if ((int) $row['reporter_id'] > 0) {
            $labels = ['topic' => '主题', 'reply' => '回复', 'article' => '文章', 'comment' => '评论'];
            $label = $labels[(string) $row['target_type']] ?? '内容';
            $result = $act === 'ignore'
                ? '经核查未发现明显违规，暂不处理'
                : ($hide ? '已核实并删除 / 隐藏该' . $label : '已核实并处理');
            notification_add((int) $row['reporter_id'], 0, 'report', [
                'excerpt' => '你举报的' . $label . '：' . $result,
                'url'     => '/d',
            ]);
        }

        return redirect(back_url())->with('success', $act === 'ignore' ? '已忽略该举报' : '举报已处理');
    }

    /** 隐藏被举报内容（软删除） */
    private function hideReportedContent(string $type, int $id): void
    {
        if ($type === 'topic') {
            $row = Db::name('topics')->field('user_id,title')->where('id', $id)->find();
            Db::name('topics')->where('id', $id)->update(['status' => 0]);
            if ($row) {
                notification_add((int) $row['user_id'], 0, 'deleted', [
                    'topic_id' => $id,
                    'excerpt'  => '你的主题《' . mb_substr((string) $row['title'], 0, 40) . '》因违规已被隐藏',
                    'url'      => '/d',
                ]);
            }
        } elseif ($type === 'reply') {
            $row = Db::name('replies')->where('id', $id)->find();
            if ($row) {
                Db::name('replies')->where('id', $id)->update(['status' => 0]);
                $this->adminRecountTopic((int) $row['topic_id']);
                notification_add((int) $row['user_id'], 0, 'deleted', [
                    'topic_id' => (int) $row['topic_id'],
                    'reply_id' => $id,
                    'excerpt'  => '你在主题里的一条回复因违规已被隐藏',
                    'url'      => '/d/' . (int) $row['topic_id'],
                ]);
            }
        } elseif ($type === 'article') {
            $row = Db::name('articles')->field('user_id,title')->where('id', $id)->find();
            Db::name('articles')->where('id', $id)->where('status', '>', 0)->update(['status' => 0]);
            if ($row) {
                notification_add((int) $row['user_id'], 0, 'deleted', [
                    'article_id' => $id,
                    'excerpt'    => '你的文章《' . mb_substr((string) $row['title'], 0, 40) . '》因违规已被隐藏',
                    'url'        => '/archives/' . $id,
                ]);
            }
        } elseif ($type === 'comment') {
            $row = Db::name('comments')->where('id', $id)->find();
            if ($row) {
                Db::name('comments')->where('id', $id)->delete();
                Db::name('articles')->where('id', $row['article_id'])->where('comments', '>', 0)->dec('comments')->update();
                notification_add((int) $row['user_id'], 0, 'deleted', [
                    'article_id' => (int) $row['article_id'],
                    'excerpt'    => '你在文章下的一条评论因违规已被删除',
                    'url'        => '/archives/' . (int) $row['article_id'] . '#comments',
                ]);
            }
        }
    }

    /** 回复管理 */
    public function replies()
    {
        $page  = max(1, (int) $this->request->param('page', 1));
        $per   = 20;
        $kw    = trim((string) $this->request->param('kw', ''));
        $clean = (int) $this->request->param('clean', 0) ? 1 : 0;
        $only  = (string) $this->request->param('only', ''); // hidden = 只看已隐藏
        $tid   = (int) $this->request->param('topic_id', 0);

        $spamIds = Db::name('users')->whereLike('email', '%@explorersnotes.com')->column('id');
        $spamIds = array_map('intval', $spamIds ?: []);

        $build = function () use ($kw, $clean, $only, $tid, $spamIds) {
            $q = Db::name('replies')->alias('r')
                ->leftJoin('users u', 'u.id = r.user_id')
                ->leftJoin('topics t', 't.id = r.topic_id')
                ->leftJoin('boards b', 'b.id = t.board_id');
            if ($clean && $spamIds) {
                $q->whereNotIn('r.user_id', $spamIds);
            }
            if ($only === 'hidden') {
                $q->where('r.status', 0);
            }
            if ($tid > 0) {
                $q->where('r.topic_id', $tid);
            }
            if ($kw !== '') {
                $q->where(function ($w) use ($kw) {
                    $w->whereLike('r.content', '%' . $kw . '%')
                        ->whereOr('t.title', 'like', '%' . $kw . '%')
                        ->whereOr('u.nickname', 'like', '%' . $kw . '%');
                });
            }
            return $q;
        };

        $total = $build()->count();
        $list  = $build()
            ->field('r.*,u.nickname,u.email,t.title as topic_title,t.status as topic_status,b.name as board_name')
            ->order('r.id desc')->page($page, $per)->select()->toArray();

        foreach ($list as &$row) {
            $row['is_spam'] = $spamIds && in_array((int) $row['user_id'], $spamIds, true);
        }
        unset($row);

        $spamCount  = $spamIds ? Db::name('replies')->whereIn('user_id', $spamIds)->count() : 0;
        $hiddenCount = Db::name('replies')->where('status', 0)->count();

        $qs = [];
        if ($kw !== '') {
            $qs[] = 'kw=' . urlencode($kw);
        }
        if ($clean) {
            $qs[] = 'clean=1';
        }
        if ($only !== '') {
            $qs[] = 'only=' . $only;
        }
        if ($tid > 0) {
            $qs[] = 'topic_id=' . $tid;
        }

        return view('admin/replies', [
            'list'        => $list,
            'kw'          => $kw,
            'clean'       => $clean,
            'only'        => $only,
            'topicId'     => $tid,
            'topicRow'    => $tid > 0 ? Db::name('topics')->where('id', $tid)->find() : null,
            'spamCount'   => $spamCount,
            'hiddenCount' => $hiddenCount,
            'pager'       => pager($page, $total, $per, '/admin/replies' . ($qs ? '?' . implode('&', $qs) : '')),
            'menu'        => 'replies',
        ]);
    }

    /** 隐藏 / 恢复回复 */
    public function replyToggle()
    {
        $id  = (int) $this->request->post('id');
        $row = Db::name('replies')->where('id', $id)->find();
        if (!$row) {
            return redirect(back_url())->with('error', '回复不存在');
        }
        $v = (int) $row['status'] ? 0 : 1;
        Db::name('replies')->where('id', $id)->update(['status' => $v]);
        $this->adminRecountTopic((int) $row['topic_id']);

        return redirect(back_url())->with('success', $v ? '回复已恢复' : '回复已隐藏');
    }

    /** 删除回复 */
    public function replyDelete()
    {
        $id  = (int) $this->request->post('id');
        $row = Db::name('replies')->where('id', $id)->find();
        if (!$row) {
            return redirect(back_url())->with('error', '回复不存在');
        }
        Db::name('replies')->where('id', $id)->delete();
        if ((int) $row['status']) {
            Db::name('users')->where('id', $row['user_id'])->where('replies', '>', 0)->dec('replies')->update();
        }
        $this->adminRecountTopic((int) $row['topic_id']);

        return redirect(back_url())->with('success', '回复已删除');
    }

    /** 重算主题的回复数与最后回复人 */
    private function adminRecountTopic(int $topicId): void
    {
        $topic = Db::name('topics')->where('id', $topicId)->find();
        if (!$topic) {
            return;
        }
        $count = Db::name('replies')->where('topic_id', $topicId)->where('status', 1)->count();
        $last  = Db::name('replies')->where('topic_id', $topicId)->where('status', 1)
            ->order('id desc')->find();

        Db::name('topics')->where('id', $topicId)->update([
            'replies'        => $count,
            'last_reply_at'  => $last ? $last['created_at'] : $topic['created_at'],
            'last_reply_uid' => $last ? (int) $last['user_id'] : (int) $topic['user_id'],
        ]);
    }

    /** 评论管理 */
    public function comments()
    {
        $page  = max(1, (int) $this->request->param('page', 1));
        $per   = 20;
        $clean = (int) $this->request->param('clean', 0) ? 1 : 0;

        $spamIds = Db::name('users')->whereLike('email', '%@explorersnotes.com')->column('id');
        $spamIds = array_map('intval', $spamIds ?: []);

        $build = function () use ($clean, $spamIds) {
            $q = Db::name('comments')->alias('c')
                ->leftJoin('users u', 'u.id = c.user_id')
                ->leftJoin('articles a', 'a.id = c.article_id');
            if ($clean && $spamIds) {
                $q->whereNotIn('c.user_id', $spamIds);
            }
            return $q;
        };

        $total = $build()->count();
        $list  = $build()
            ->field('c.*,u.nickname,a.title as article_title')
            ->order('c.id desc')->page($page, $per)->select()->toArray();

        $spamCount = $spamIds ? Db::name('comments')->whereIn('user_id', $spamIds)->count() : 0;

        return view('admin/comments', [
            'list'      => $list,
            'pager'     => pager($page, $total, $per, '/admin/comments' . ($clean ? '?clean=1' : '')),
            'clean'     => $clean,
            'spamCount' => $spamCount,
            'menu'      => 'comments',
        ]);
    }

    public function commentDelete()
    {
        $id = (int) $this->request->post('id');
        $row = Db::name('comments')->where('id', $id)->find();
        if ($row) {
            Db::name('comments')->where('id', $id)->delete();
            Db::name('articles')->where('id', $row['article_id'])->where('comments', '>', 0)->dec('comments')->update();
        }

        return redirect(back_url())->with('success', '已删除');
    }

    /** 用户管理 */
    public function users()
    {
        $page = max(1, (int) $this->request->param('page', 1));
        $per  = 20;
        $kw   = trim((string) $this->request->param('kw', ''));
        $roleId = (int) $this->request->param('role_id', 0);
        $status = $this->request->param('status', '');
        $status = ($status === '0' || $status === '1') ? (int) $status : null;

        $build = function () use ($kw, $roleId, $status) {
            $q = Db::name('users');
            if ($kw !== '') {
                $q->where(function ($w) use ($kw) {
                    $w->whereLike('nickname', '%' . $kw . '%')
                      ->whereOr('username', 'like', '%' . $kw . '%')
                      ->whereOr('email', 'like', '%' . $kw . '%');
                });
            }
            if ($roleId > 0) {
                $q->where('role_id', $roleId);
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            return $q;
        };

        $total = $build()->count();
        $list  = $build()->order('id desc')->page($page, $per)->select()->toArray();

        $roleMap = [];
        $roles = Db::name('roles')->order('sort asc,id asc')->select()->toArray();
        foreach ($roles as $r) {
            $roleMap[$r['id']] = $r['name'];
        }
        foreach ($list as &$u) {
            $u['role_name'] = $roleMap[$u['role_id']] ?? ($u['role'] === 'admin' ? '管理员' : '普通用户');
            // 内容统计：博客（文章）/ 评论 / 帖子（主题）/ 回帖
            $u['n_articles'] = (int) Db::name('articles')->where('user_id', $u['id'])->count();
            $u['n_comments'] = (int) Db::name('comments')->where('user_id', $u['id'])->count();
            $u['n_topics']   = (int) Db::name('topics')->where('user_id', $u['id'])->count();
            $u['n_replies']  = (int) Db::name('replies')->where('user_id', $u['id'])->count();
        }
        unset($u);

        $qs = http_build_query(array_filter(['kw' => $kw, 'role_id' => $roleId ?: '', 'status' => $status === null ? '' : $status], function ($v) {
            return $v !== '' && $v !== null;
        }));

        return view('admin/users', [
            'list'    => $list,
            'roles'   => $roles,
            'kw'      => $kw,
            'roleId'  => $roleId,
            'status'  => $status,
            'total'   => $total,
            'pager'   => pager($page, $total, $per, '/admin/users' . ($qs ? '?' . $qs : '')),
            'menu'    => 'users',
        ]);
    }

    /** 用户列表数据（layui table 用） */
    public function usersData()
    {
        $page  = max(1, (int) $this->request->param('page', 1));
        $limit = (int) $this->request->param('limit', 20);
        $limit = min(100, max(5, $limit));

        $kw     = trim((string) $this->request->param('kw', ''));
        $roleId = (int) $this->request->param('role_id', 0);
        $status = $this->request->param('status', '');
        $status = ($status === '0' || $status === '1' || $status === 0 || $status === 1) && $status !== '' ? (int) $status : null;

        $sort = (string) $this->request->param('sort', 'created_at');
        $dir  = strtolower((string) $this->request->param('order', 'desc'));
        $dir  = in_array($dir, ['asc', 'desc'], true) ? $dir : 'desc';
        $allowSort = ['created_at', 'last_active_at', 'n_articles', 'n_comments', 'n_topics', 'n_replies'];
        if (!in_array($sort, $allowSort, true)) {
            $sort = 'created_at';
        }
        $countTables = [
            'n_articles' => 'articles',
            'n_comments'  => 'comments',
            'n_topics'   => 'topics',
            'n_replies'  => 'replies',
        ];

        $build = function () use ($kw, $roleId, $status) {
            $q = Db::name('users');
            if ($kw !== '') {
                $q->where(function ($w) use ($kw) {
                    $w->whereLike('nickname', '%' . $kw . '%')
                      ->whereOr('username', 'like', '%' . $kw . '%')
                      ->whereOr('email', 'like', '%' . $kw . '%');
                });
            }
            if ($roleId > 0) {
                $q->where('role_id', $roleId);
            }
            if ($status !== null) {
                $q->where('status', $status);
            }
            return $q;
        };

        $total = (int) $build()->count();

        $q = $build();
        if (isset($countTables[$sort])) {
            $tbl = $countTables[$sort];
            $q->orderRaw("(SELECT COUNT(*) FROM `{$tbl}` WHERE `user_id` = `users`.`id`) {$dir}");
        } else {
            $q->order($sort, $dir);
        }
        $list = $q->field('id,username,nickname,email,email_verified,avatar,role,role_id,status,created_at,last_active_at,last_login_at')
            ->page($page, $limit)->select()->toArray();

        $roleMap = [];
        $roleColor = [];
        foreach (Db::name('roles')->order('sort asc,id asc')->select()->toArray() as $r) {
            $roleMap[$r['id']]   = $r['name'];
            $roleColor[$r['id']] = role_color_of((int) $r['id'], (string) ($r['color'] ?? ''));
        }
        foreach ($list as &$u) {
            $u['role_name']      = $roleMap[$u['role_id']] ?? ($u['role'] === 'admin' ? '管理员' : '普通用户');
            $u['role_color']     = $roleColor[$u['role_id']] ?? role_color_of((int) $u['role_id']);
            $u['n_articles']     = (int) Db::name('articles')->where('user_id', $u['id'])->count();
            $u['n_comments']     = (int) Db::name('comments')->where('user_id', $u['id'])->count();
            $u['n_topics']       = (int) Db::name('topics')->where('user_id', $u['id'])->count();
            $u['n_replies']      = (int) Db::name('replies')->where('user_id', $u['id'])->count();
            $u['avatar']         = $u['avatar'] ?: '/assets/img/avatar.svg';
            $u['email_verified'] = (int) $u['email_verified'];
            $u['status']         = (int) $u['status'];
            $u['created_at']     = substr((string) $u['created_at'], 0, 10);
            $u['last_active_at'] = (string) ($u['last_active_at'] ?? '');
            $u['last_login_at']  = (string) ($u['last_login_at'] ?? '');
        }
        unset($u);

        return json(['code' => 0, 'msg' => '', 'count' => $total, 'data' => $list]);
    }

    /** 资料审核：用户提交的昵称 / 头像修改 */
    public function audits()
    {
        $page  = max(1, (int) $this->request->param('page', 1));
        $per   = 20;
        $total = (int) Db::name('users')->where('pending_at', '<>', '')->count();
        $list  = Db::name('users')->where('pending_at', '<>', '')
            ->field('id,username,nickname,avatar,email,pending_nickname,pending_avatar,pending_at')
            ->order('pending_at desc,id desc')->page($page, $per)->select()->toArray();

        return view('admin/audits', [
            'list'  => $list,
            'total' => $total,
            'pager' => pager($page, $total, $per, '/admin/audits'),
            'menu'  => 'audits',
        ]);
    }

    /** 通过 / 驳回资料审核 */
    public function auditHandle()
    {
        $id   = (int) $this->request->post('id');
        $act  = (string) $this->request->post('act', 'pass');
        $note = trim((string) $this->request->post('note', ''));

        $u = Db::name('users')->where('id', $id)->find();
        if (!$u || (string) $u['pending_at'] === '') {
            return redirect(back_url())->with('error', '该用户没有待审核的资料');
        }

        $newNick = (string) ($u['pending_nickname'] ?: $u['nickname']);
        $newAv   = (string) ($u['pending_avatar'] ?: $u['avatar']);

        if ($act === 'pass') {
            if ($newNick !== (string) $u['nickname']) {
                $dup = Db::name('users')->where('id', '<>', $id)->where('nickname', $newNick)->find();
                if ($dup) {
                    return redirect(back_url())->with('error', '昵称「' . $newNick . '」已被其他人使用，请驳回后让用户换一个');
                }
                if (Db::name('users')->where('id', '<>', $id)->where('username', $newNick)->find()) {
                    return redirect(back_url())->with('error', '昵称「' . $newNick . '」与已有用户名重复，请驳回后让用户换一个');
                }
            }
            Db::name('users')->where('id', $id)->update([
                'nickname'         => $newNick,
                'avatar'           => $newAv,
                'pending_nickname' => '',
                'pending_avatar'   => '',
                'pending_at'       => '',
            ]);
            notification_add($id, 0, 'audit', [
                'url'     => '/user',
                'excerpt' => '昵称 / 头像修改已通过审核，已更新为最新资料。' . ($note !== '' ? '管理员备注：' . $note : ''),
            ]);
            return redirect(back_url())->with('success', '已通过，用户资料已更新为「' . $newNick . '」');
        }

        Db::name('users')->where('id', $id)->update([
            'pending_nickname' => '',
            'pending_avatar'   => '',
            'pending_at'       => '',
        ]);
        notification_add($id, 0, 'audit', [
            'url'     => '/user',
            'excerpt' => '昵称 / 头像修改未通过审核。' . ($note !== '' ? '原因：' . $note : '可以修改后重新提交。'),
        ]);
        return redirect(back_url())->with('success', '已驳回');
    }

    public function userSave()
    {
        $ajax = $this->request->isAjax() || $this->request->post('_ajax') === '1';
        $fail = function ($msg) use ($ajax) {
            return $ajax ? json(['code' => 1, 'msg' => $msg]) : redirect(back_url())->with('error', $msg);
        };

        $me   = current_user();
        $id   = (int) $this->request->post('id');
        $user = Db::name('users')->where('id', $id)->find();
        if (!$user) {
            return $fail('用户不存在');
        }
        if ($id === (int) $me['id'] && (int) $this->request->post('status') === 0) {
            return $fail('不能禁用当前登录账号');
        }

        $role   = (string) $this->request->post('role', 'user');
        $status = (int) $this->request->post('status', 1);
        $pwd    = (string) $this->request->post('password');
        $roleId = (int) $this->request->post('role_id', 0);

        $data = [
            'role'    => $role === 'admin' ? 'admin' : 'user',
            'role_id' => $roleId > 0 ? $roleId : 3,
            'status'  => $status ? 1 : 0,
        ];

        // 昵称 / 用户名 / 邮箱：允许后台直接改，需保持唯一
        $nickname = trim((string) $this->request->post('nickname', ''));
        if ($nickname !== '') {
            if (mb_strlen($nickname) > 20) {
                return $fail('昵称不超过 20 字');
            }
            if (Db::name('users')->where('nickname', $nickname)->where('id', '<>', $id)->find()) {
                return $fail('昵称「' . $nickname . '」已被其他用户使用');
            }
            if (Db::name('users')->where('username', $nickname)->where('id', '<>', $id)->find()) {
                return $fail('昵称不能与已有用户名重复');
            }
            $data['nickname'] = $nickname;
        }

        $username = trim((string) $this->request->post('username', ''));
        if ($username !== '' && can('user.edit_account')) {
            if (!preg_match('/^[A-Za-z0-9_.-]{2,20}$/', $username)) {
                return $fail('用户名只能用字母、数字、下划线、点或短横，2-20 位');
            }
            if (Db::name('users')->where('username', $username)->where('id', '<>', $id)->find()) {
                return $fail('用户名「' . $username . '」已被占用');
            }
            if (Db::name('users')->where('nickname', $username)->where('id', '<>', $id)->find()) {
                return $fail('用户名不能与已有昵称重复');
            }
            $data['username'] = $username;
        }

        $email = trim((string) $this->request->post('email', ''));
        if ($email !== '' && can('user.edit_account')) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $fail('邮箱格式不正确');
            }
            if (Db::name('users')->where('email', $email)->where('id', '<>', $id)->find()) {
                return $fail('邮箱「' . $email . '」已被其他账号使用');
            }
            $data['email'] = $email;
        }
        if ($roleId > 0) {
            $data['role'] = $roleId === 1 ? 'admin' : 'user';
        }
        if ($pwd !== '') {
            if (strlen($pwd) < 6) {
                return $fail('密码至少 6 位');
            }
            $data['password'] = pwd_hash($pwd);
        }

        Db::name('users')->where('id', $id)->update($data);

        if ($ajax) {
            $row = Db::name('users')->where('id', $id)->find();
            $roleName  = '普通用户';
            $roleColor = role_color_of((int) $row['role_id']);
            if (!empty($row['role_id'])) {
                $r = Db::name('roles')->where('id', (int) $row['role_id'])->find();
                if ($r) {
                    $roleName  = $r['name'];
                    $roleColor = role_color_of((int) $r['id'], (string) ($r['color'] ?? ''));
                }
            }
            return json([
                'code' => 0,
                'msg'  => '已保存',
                'data' => [
                    'id'             => (int) $row['id'],
                    'nickname'       => $row['nickname'],
                    'username'       => $row['username'],
                    'email'          => $row['email'],
                    'email_verified' => (int) $row['email_verified'],
                    'role_id'        => (int) $row['role_id'],
                    'role_name'      => $roleName,
                    'status'         => (int) $row['status'],
                ],
            ]);
        }

        return redirect('/admin/users')->with('success', '已更新');
    }

    /** 站点图标（favicon）上传：支持 ico / png / svg / jpg，也可直接填外部地址 */
    public function settingFavicon()
    {
        $reset = (string) $this->request->post('reset', '');
        if ($reset === '1') {
            Db::name('settings')->where('name', 'site_favicon')->delete();
            return json(['code' => 0, 'url' => '/favicon.ico', 'msg' => '已恢复默认图标']);
        }

        $url = trim((string) $this->request->post('url', ''));
        $file = $this->request->file('file');
        if (!$file && $url === '') {
            return json(['code' => 1, 'msg' => '请选择图标文件或填写图片地址']);
        }

        $saved = '';
        if ($file) {
            $ext = strtolower($file->getOriginalExtension());
            if (!in_array($ext, ['ico', 'png', 'svg', 'jpg', 'jpeg', 'webp'], true)) {
                return json(['code' => 1, 'msg' => '只支持 ico / png / svg / jpg / webp']);
            }
            if ($file->getSize() > 1024 * 1024) {
                return json(['code' => 1, 'msg' => '图标文件不能超过 1MB']);
            }
            $size = (int) $file->getSize();
            $original = (string) $file->getOriginalName();
            $dir = public_path() . 'uploads' . DIRECTORY_SEPARATOR . 'site';
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $name = 'favicon-' . date('Ymd') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
            $file->move($dir, $name);
            $saved = '/uploads/site/' . $name;

            // 同步记进附件库，方便以后复用
            try {
                $me = current_user();
                Db::name('user_media')->insert([
                    'user_id'    => $me ? (int) $me['id'] : 0,
                    'kind'       => 'image',
                    'path'       => $saved,
                    'thumb'      => $saved,
                    'origin'     => mb_substr($original, 0, 200),
                    'source'     => 'user',
                    'filesize'   => $size,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
            }
        } else {
            if (!preg_match('#^(https?://|/)#i', $url)) {
                return json(['code' => 1, 'msg' => '地址需以 http(s):// 或 / 开头']);
            }
            $saved = $url;
        }

        $exists = Db::name('settings')->where('name', 'site_favicon')->find();
        if ($exists) {
            Db::name('settings')->where('name', 'site_favicon')->update(['value' => $saved]);
        } else {
            Db::name('settings')->insert(['name' => 'site_favicon', 'value' => $saved]);
        }

        return json(['code' => 0, 'url' => $saved, 'msg' => '图标已更新']);
    }

    /** 站点设置 */
    public function settings()
    {
        $settings = Db::name('settings')->select()->toArray();
        $map = [];
        foreach ($settings as $s) {
            $map[$s['name']] = $s['value'];
        }
        // 新加配置的默认值：避免首次进入设置页时模板取不到变量
        $map += [
            'view_rule'         => 'day',
            'breadcrumb_on'     => '1',
            'archives_on'       => '1',
            'about_title'       => '关于我们',
            'about_content'     => '',
            'watermark_enable'  => '0',
            'watermark_type'    => 'text',
            'watermark_text'    => '',
            'watermark_image'   => '',
            'watermark_pos'     => 'br',
            'watermark_size'    => '24',
            'watermark_opacity' => '60',
            'watermark_font'    => '',
            'stat_refresh_sec' => '10',
            'stat_exclude_ips' => '',
            'stat_track_admin' => '0',
        ];

        return view('admin/settings', [
            'settings' => $map,
            'runtime'  => [
                'think'  => \think\facade\App::version(),
                'php'    => PHP_VERSION,
                'driver' => config('database.default'),
                'tz'     => config('app.default_timezone'),
            ],
            'menu'     => 'settings',
        ]);
    }

    public function settingsSave()
    {
        $fields = ['site_name', 'site_slogan', 'forum_name', 'site_notice', 'site_icp',
                   'site_keywords', 'site_desc',
                   'about_title', 'about_contact', 'about_address', 'about_keywords', 'about_desc',
                   'notice_modal_body',
                   'list_mode_blog', 'list_mode_forum', 'forum_sort_style', 'reply_depth_max', 'reply_time_format'];
        foreach ($fields as $f) {
            // 只更新本次表单真正提交上来的字段，没提交的原样保留
            if (!$this->request->has($f, 'post')) {
                continue;
            }
            $value = trim((string) $this->request->post($f, ''));
            $exists = Db::name('settings')->where('name', $f)->find();
            if ($exists) {
                Db::name('settings')->where('name', $f)->update(['value' => $value]);
            } else {
                Db::name('settings')->insert(['name' => $f, 'value' => $value]);
            }
        }

        // 关于我们正文：保留 HTML，不 trim（编辑器会产出完整标签）
        if ($this->request->has('about_content', 'post')) {
            $aboutContent = (string) $this->request->post('about_content', '');
            if (Db::name('settings')->where('name', 'about_content')->find()) {
                Db::name('settings')->where('name', 'about_content')->update(['value' => $aboutContent]);
            } else {
                Db::name('settings')->insert(['name' => 'about_content', 'value' => $aboutContent]);
            }
        }

        // 前台开关：面包屑、文章目录页（默认都开）
        foreach (['breadcrumb_on', 'archives_on'] as $f) {
            if (!$this->request->has($f, 'post')) {
                continue;
            }
            $value = $this->request->post($f) ? '1' : '0';
            if (Db::name('settings')->where('name', $f)->find()) {
                Db::name('settings')->where('name', $f)->update(['value' => $value]);
            } else {
                Db::name('settings')->insert(['name' => $f, 'value' => $value]);
            }
        }

        // 阅读数统计规则：每次 / 每小时 / 每 12 小时 / 每天
        $viewRule = (string) $this->request->post('view_rule', 'day');
        $viewRule = in_array($viewRule, ['every', 'hour', 'h12', 'day'], true) ? $viewRule : 'day';
        if (Db::name('settings')->where('name', 'view_rule')->find()) {
            Db::name('settings')->where('name', 'view_rule')->update(['value' => $viewRule]);
        } else {
            Db::name('settings')->insert(['name' => 'view_rule', 'value' => $viewRule]);
        }

        // 统计页当天数据自动刷新间隔（秒），0 关闭
        if ($this->request->has('stat_refresh_sec', 'post')) {
            $sec = max(0, min(3600, (int) $this->request->post('stat_refresh_sec', 10)));
            if (Db::name('settings')->where('name', 'stat_refresh_sec')->find()) {
                Db::name('settings')->where('name', 'stat_refresh_sec')->update(['value' => (string) $sec]);
            } else {
                Db::name('settings')->insert(['name' => 'stat_refresh_sec', 'value' => (string) $sec]);
            }
        }

        // 统计排除：不计入统计的 IP + 是否统计管理员自己
        if ($this->request->has('stat_exclude_ips', 'post')) {
            $ips = (string) $this->request->post('stat_exclude_ips', '');
            $ips = trim(preg_replace('/[\s,，;；]+/', "\n", $ips));
            $map = [
                'stat_exclude_ips' => $ips,
                'stat_track_admin' => (string) $this->request->post('stat_track_admin', '0') === '1' ? '1' : '0',
            ];
            foreach ($map as $k => $v) {
                if (Db::name('settings')->where('name', $k)->find()) {
                    Db::name('settings')->where('name', $k)->update(['value' => $v]);
                } else {
                    Db::name('settings')->insert(['name' => $k, 'value' => $v]);
                }
            }
        }

        // 图片水印配置（仅当本次表单带水印字段时才写，避免别的表单把它清空）
        if ($this->request->has('watermark_enable', 'post')) {
            $wmPos = (string) $this->request->post('watermark_pos', 'br');
        $wmPos = in_array($wmPos, ['tl', 'tc', 'tr', 'ml', 'mc', 'mr', 'bl', 'bc', 'br'], true) ? $wmPos : 'br';
            $wmType = (string) $this->request->post('watermark_type', 'text') === 'image' ? 'image' : 'text';
            $wmSize = max(10, min(96, (int) $this->request->post('watermark_size', 24)));
            $wmOpacity = max(10, min(100, (int) $this->request->post('watermark_opacity', 60)));
            $wmMap = [
                'watermark_enable'  => $this->request->post('watermark_enable') ? '1' : '0',
                'watermark_type'    => $wmType,
                'watermark_pos'     => $wmPos,
                'watermark_size'    => (string) $wmSize,
                'watermark_opacity' => (string) $wmOpacity,
                'watermark_text'    => trim((string) $this->request->post('watermark_text', '')),
                'watermark_image'   => trim((string) $this->request->post('watermark_image', '')),
                'watermark_font'    => trim((string) $this->request->post('watermark_font', '')),
            ];
            foreach ($wmMap as $f => $value) {
                if (Db::name('settings')->where('name', $f)->find()) {
                    Db::name('settings')->where('name', $f)->update(['value' => $value]);
                } else {
                    Db::name('settings')->insert(['name' => $f, 'value' => $value]);
                }
            }
        }

        // 首页顶部公告：开关 + 重新显示频率（同样只在带这些字段的表单里写）
        if ($this->request->has('notice_modal_enable', 'post')) {
            $noticeEnable   = $this->request->post('notice_modal_enable') ? '1' : '0';
            $freq           = (string) $this->request->post('notice_modal_freq', 'day');
            $freq           = in_array($freq, ['day', 'month', 'year', 'once'], true) ? $freq : 'day';
            foreach (['notice_modal_enable' => $noticeEnable, 'notice_modal_freq' => $freq] as $f => $value) {
                $exists = Db::name('settings')->where('name', $f)->find();
                if ($exists) {
                    Db::name('settings')->where('name', $f)->update(['value' => $value]);
                } else {
                    Db::name('settings')->insert(['name' => $f, 'value' => $value]);
                }
            }
        }

        // 邮件服务配置只在「系统 → 邮件设置」里保存（见 mailSave），
        // 这里不能再写 mail_*：站点设置页没有这些输入框，会把已有配置覆盖成空。

        // 登录失败次数限制
        if ($this->request->has('login_limit_enable', 'post')) {
            $enable  = $this->request->post('login_limit_enable') ? '1' : '0';
            $times   = max(1, min(50, (int) $this->request->post('login_limit_times', 5)));
            $minutes = max(1, min(1440, (int) $this->request->post('login_limit_minutes', 5)));
            foreach (['login_limit_enable' => $enable, 'login_limit_times' => (string) $times, 'login_limit_minutes' => (string) $minutes] as $f => $value) {
                $exists = Db::name('settings')->where('name', $f)->find();
                if ($exists) {
                    Db::name('settings')->where('name', $f)->update(['value' => $value]);
                } else {
                    Db::name('settings')->insert(['name' => $f, 'value' => $value]);
                }
            }
        }

        return redirect('/admin/settings')->with('success', '设置已保存');
    }

    /** 邮件设置（系统 → 邮件设置：只放 SMTP 与找回密码有效期） */
    public function mail()
    {
        $rows = Db::name('settings')->select()->toArray();
        $map = [];
        foreach ($rows as $s) {
            $map[$s['name']] = $s['value'];
        }

        // 补齐默认键，避免视图首次进入时报未定义
        $defaults = [
            'mail_enable' => '0', 'mail_host' => '', 'mail_port' => '465',
            'mail_secure' => 'ssl', 'mail_user' => '', 'mail_pass' => '',
            'mail_from' => '', 'mail_from_name' => '', 'mail_reset_ttl' => '30',
            'mail_block_suffix' => '',
        ];
        foreach ($defaults as $k => $v) {
            $map[$k] = $map[$k] ?? $v;
        }

        return view('admin/mail', [
            'settings' => $map,
            'mailOn'   => mail_enabled(),
            'menu'     => 'mail',
        ]);
    }

    /** 邮件发送（系统 → 邮件发送：选模板 + 预览 + 批量发） */
    public function mailSend()
    {
        $base = Db::name('users')->where('status', 1)->where('email', '<>', '');
        // 与批量发送口径一致：屏蔽后缀的用户不计入可发人数
        foreach (mail_block_suffixes() as $suffix) {
            $base->whereRaw('LOWER(email) NOT LIKE ?', ['%@' . $suffix]);
        }
        $stats = [
            'all'        => (int) (clone $base)->count(),
            'verified'   => (int) (clone $base)->where('email_verified', 1)->count(),
            'unverified' => (int) (clone $base)->where('email_verified', 0)->count(),
        ];

        $roles = [];
        try {
            $roles = Db::name('roles')->field('id,name')->order('id asc')->select()->toArray();
        } catch (\Throwable $e) {
            $roles = [];
        }

        $templates = mail_templates();
        $curId = (int) $this->request->param('tpl', $templates[0]['id'] ?? 0);
        $cur = mail_template($curId) ?: ($templates[0] ?? null);

        $sceneKeys = array_keys(mail_scenes());
        $sceneVars = [];
        foreach ($sceneKeys as $k) {
            $sceneVars[$k] = mail_scene_vars($k);
        }

        return view('admin/mail_send', [
            'templates' => $templates,
            'cur'       => $cur,
            'scenes'    => mail_scenes(),
            'stats'     => $stats,
            'roles'     => $roles,
            'preview'   => $cur ? $this->mailPreviewHtml($cur) : '',
            'mailOn'    => mail_enabled(),
            'tplJson'   => json_encode([
                'templates' => $templates,
                'scenes'    => mail_scenes(),
                'sceneVars' => $sceneVars,
                'preview'   => $cur ? $this->mailPreviewHtml($cur) : '',
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'ttlDefault' => (int) setting('mail_reset_ttl', '30'),
            'blockSuffix' => mail_block_suffixes(),
            'blockSuffixText' => implode('、', mail_block_suffixes()),
            'autoUrl'    => rtrim((string) site_base(), '/') . '/mailtask/auto?key=' . \app\controller\MailTick::autoKey(
                strtolower((string) (parse_url((string) site_base(), PHP_URL_HOST) ?: ''))
            ),
            'menu'      => 'mail_send',
        ]);
    }

    /** 渲染一封示例邮件（预览用） */
    private function mailPreviewHtml(array $t, ?array $rec = null): string
    {
        $u = current_user() ?: ['username' => 'demo', 'nickname' => '示例用户', 'email' => 'demo@example.com'];
        $scene = (string) ($t['scene'] ?? 'notice');
        $demo = '0123456789abcdef0123456789abcdef01234567';
        $link = match ($scene) {
            'reset'    => site_base() . '/reset/' . $demo,
            'activate' => site_base() . '/verify/' . $demo,
            'login'    => site_base() . '/user',
            default    => site_base() . '/d',
        };
        // 「内容推荐」模板：没选内容时自动拿最新一篇文章当样例，保证预览有东西看
        if ($scene === 'recommend' && $rec === null) {
            try {
                $last = Db::name('articles')->order('id desc')->find();
                if ($last) {
                    $rec = mail_pick_content('article', (int) $last['id']);
                }
            } catch (\Throwable $e) {
                $rec = null;
            }
            if ($rec === null) {
                $rec = [
                    'type' => 'article', 'type_label' => '文章', 'id' => 0,
                    'title' => '示例文章标题：这里会显示你选中的文章或帖子标题',
                    'excerpt' => '这里会自动填入内容的摘要，最多显示两行左右，超出部分自动截断。',
                    'cover' => '', 'author' => '示例作者',
                    'meta' => '示例作者 · ' . date('Y-m-d') . ' · 128 阅读 · 6 评论',
                    'url' => site_base() . '/archives/1',
                ];
            }
        }
        if ($rec !== null && !empty($rec['url'])) {
            $link = (string) $rec['url'];
        }
        $site = (string) setting('site_name', '探索者笔记');
        $ttlDemo = max(5, (int) ($t['ttl'] ?? (int) setting('mail_reset_ttl', '30')));
        $vars = [
            'site'     => $site,
            'nickname' => (string) (($u['nickname'] ?? '') ?: ($u['username'] ?? '示例用户')),
            'username' => (string) ($u['username'] ?? 'demo'),
            'email'    => (string) ($u['email'] ?? 'demo@example.com'),
            'link'     => $link,
            'expires'  => date('Y-m-d H:i', time() + $ttlDemo * 60),
            'expires_in' => human_minutes($ttlDemo),
            'date'     => date('Y-m-d H:i:s'),
            'title'    => (string) ($t['name'] ?? ''),
            'actor'    => '林晚星',
            'excerpt'  => '这是一段示例内容，真实发送时会替换成对方回复的原文摘要，最多显示两行左右。',
            'ip'       => '203.0.113.42',
            'device'   => 'Windows · Chrome',
            'location' => '广东 · 珠海',
        ];
        if ($rec !== null) {
            $vars['rec_item'] = $rec;
        }
        return mail_compose($t, $vars, ['link' => $link])['html'];
    }

    /** 推荐内容搜索：文章 / 帖子 */
    public function mailContentSearch()
    {
        $type = (string) $this->request->param('type', 'article');
        $kw   = trim((string) $this->request->param('kw', ''));
        if (!in_array($type, ['article', 'topic'], true)) {
            $type = 'article';
        }
        $list = [];
        try {
            if ($type === 'topic') {
                $q = Db::name('topics')->alias('t')
                    ->leftJoin('users u', 'u.id = t.user_id')
                    ->field('t.id,t.title,t.content,t.views,t.replies,t.created_at,u.nickname,u.username')
                    ->where('t.status', 1);
                if ($kw !== '') {
                    $q->where('t.title', 'like', '%' . $kw . '%');
                }
                foreach ($q->order('t.id desc')->limit(20)->select()->toArray() as $r) {
                    $author = (string) (($r['nickname'] ?? '') ?: ($r['username'] ?? '匿名'));
                    $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $r['content'])));
                    $list[] = [
                        'type'       => 'topic',
                        'type_label' => '帖子',
                        'id'         => (int) $r['id'],
                        'title'      => (string) $r['title'],
                        'excerpt'    => excerpt_of($plain, 60),
                        'cover'      => '',
                        'meta'       => $author . ' · ' . mb_substr((string) $r['created_at'], 0, 10)
                            . ' · ' . (int) $r['views'] . ' 阅读 · ' . (int) $r['replies'] . ' 回复',
                        'url'        => site_base() . '/d/' . (int) $r['id'],
                    ];
                }
            } else {
                $q = Db::name('articles')->alias('a')
                    ->leftJoin('users u', 'u.id = a.user_id')
                    ->field('a.id,a.title,a.excerpt,a.content,a.cover,a.views,a.comments,a.created_at,u.nickname,u.username')
                    ->where('a.status', 1);
                if ($kw !== '') {
                    $q->where('a.title', 'like', '%' . $kw . '%');
                }
                foreach ($q->order('a.id desc')->limit(20)->select()->toArray() as $r) {
                    $author = (string) (($r['nickname'] ?? '') ?: ($r['username'] ?? '匿名'));
                    $excerpt = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $r['excerpt'])));
                    if ($excerpt === '') {
                        $excerpt = excerpt_of((string) preg_replace('/\s+/u', ' ', strip_tags((string) $r['content'])), 60);
                    }
                    $cover = trim((string) $r['cover']);
                    if ($cover !== '' && !preg_match('#^https?://#i', $cover) && strpos($cover, '//') !== 0) {
                        $cover = site_base() . '/' . ltrim($cover, '/');
                    }
                    $list[] = [
                        'type'       => 'article',
                        'type_label' => '文章',
                        'id'         => (int) $r['id'],
                        'title'      => (string) $r['title'],
                        'excerpt'    => $excerpt,
                        'cover'      => $cover,
                        'meta'       => $author . ' · ' . mb_substr((string) $r['created_at'], 0, 10)
                            . ' · ' . (int) $r['views'] . ' 阅读 · ' . (int) $r['comments'] . ' 评论',
                        'url'        => site_base() . '/archives/' . (int) $r['id'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => '查询失败：' . $e->getMessage()]);
        }
        return json(['code' => 0, 'list' => $list]);
    }

    /** 预览接口：返回整封邮件的 HTML */
    public function mailPreview()
    {
        $t = mail_template((int) $this->request->post('id', 0));
        if (!$t) {
            return json(['code' => 1, 'msg' => '模板不存在']);
        }
        // 预览时允许用当前输入的分钟数覆盖，保证截止时间所见即所得
        $ttl = (int) $this->request->post('ttl', 0);
        if ($ttl > 0) {
            $t['ttl'] = max(5, min(10080, $ttl));
        }
        $rec = null;
        $recId = (int) $this->request->post('rec_id', 0);
        if ($recId > 0) {
            $rec = mail_pick_content((string) $this->request->post('rec_type', 'article'), $recId);
        }
        return json(['code' => 0, 'html' => $this->mailPreviewHtml($t, $rec)]);
    }

    /** 新建 / 编辑模板（弹窗提交） */
    public function mailTplSave()
    {
        mail_template_seed();
        $id      = (int) $this->request->post('id', 0);
        $name    = trim((string) $this->request->post('name', ''));
        $scene   = (string) $this->request->post('scene', 'notice');
        $subject = trim((string) $this->request->post('subject', ''));
        $body    = (string) $this->request->post('body', '');
        $ttl     = max(5, min(10080, (int) $this->request->post('ttl', 30)));
        $btnText = trim((string) $this->request->post('btn_text', ''));

        if ($name === '') {
            return json(['code' => 1, 'msg' => '请填写模板名称']);
        }
        if (!isset(mail_scenes()[$scene])) {
            $scene = 'notice';
        }
        if (trim($subject) === '') {
            return json(['code' => 1, 'msg' => '请填写邮件主题']);
        }
        if (trim(strip_tags($body)) === '' && trim($body) === '') {
            return json(['code' => 1, 'msg' => '请填写邮件正文']);
        }

        $now = date('Y-m-d H:i:s');
        // 富文本编辑器保存的是 HTML 片段
        $format = str_contains($body, '<') ? 'html' : 'text';
        $data = [
            'name' => $name, 'scene' => $scene, 'subject' => $subject,
            'body' => $body, 'format' => $format, 'btn_text' => mb_substr($btnText, 0, 50),
            'ttl' => $ttl, 'updated_at' => $now,
        ];
        if ($id > 0) {
            Db::name('mail_templates')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = $now;
            $id = (int) Db::name('mail_templates')->insertGetId($data);
        }

        return json(['code' => 0, 'msg' => '模板已保存', 'id' => $id]);
    }

    /** 删除模板 */
    public function mailTplDelete()
    {
        $id = (int) $this->request->post('id', 0);
        if ($id <= 0) {
            return json(['code' => 1, 'msg' => '参数不正确']);
        }
        if (count(mail_templates()) <= 1) {
            return json(['code' => 1, 'msg' => '至少保留一个模板']);
        }
        Db::name('mail_templates')->where('id', $id)->delete();
        return json(['code' => 0, 'msg' => '已删除']);
    }

    /** 保存 SMTP 配置（只更新本次表单确实提交的字段，避免误清空已有配置） */
    public function mailSave()
    {
        $req = $this->request;
        $map = [];

        // 复选款未勾选时浏览器不提交该字段，用同表单的 mail_host 判断是否为邮件表单提交
        if ($req->has('mail_host', 'post')) {
            $map['mail_enable'] = $req->post('mail_enable') ? '1' : '0';
        }
        if ($req->has('mail_host', 'post')) {
            $map['mail_host'] = trim((string) $req->post('mail_host', ''));
        }
        if ($req->has('mail_port', 'post')) {
            $map['mail_port'] = (string) max(1, min(65535, (int) $req->post('mail_port', 465)));
        }
        if ($req->has('mail_secure', 'post')) {
            $secure = (string) $req->post('mail_secure', 'ssl');
            $map['mail_secure'] = in_array($secure, ['ssl', 'tls', 'none'], true) ? $secure : 'ssl';
        }
        if ($req->has('mail_user', 'post')) {
            $map['mail_user'] = trim((string) $req->post('mail_user', ''));
        }
        if ($req->has('mail_from', 'post')) {
            $map['mail_from'] = trim((string) $req->post('mail_from', ''));
        }
        if ($req->has('mail_from_name', 'post')) {
            $map['mail_from_name'] = trim((string) $req->post('mail_from_name', ''));
        }
        if ($req->has('mail_reset_ttl', 'post')) {
            $map['mail_reset_ttl'] = (string) max(5, min(10080, (int) $req->post('mail_reset_ttl', 30)));
        }
        if ($req->has('mail_block_suffix', 'post')) {
            $map['mail_block_suffix'] = mail_norm_suffixes((string) $req->post('mail_block_suffix', ''));
        }
        if ($req->has('mail_hour_limit', 'post')) {
            // 每小时最多发多少封：0 = 不限制；上限 500
            $map['mail_hour_limit'] = (string) max(0, min(500, (int) $req->post('mail_hour_limit', 45)));
        }

        $pass = (string) $req->post('mail_pass', '');
        if ($pass !== '') {
            $map['mail_pass'] = $pass;
        }

        if ($map) {
            $this->saveSettings($map);
        }

        return redirect('/admin/mail')->with('success', '邮件配置已保存');
    }

    /** 批量发信（前端分批发，一次一批） */
    public function mailBatch()
    {
        if (!mail_enabled()) {
            return json(['code' => 1, 'msg' => '邮件功能未开启，或 SMTP 配置不完整']);
        }

        $tpl = mail_template((int) $this->request->post('template_id', 0));
        if (!$tpl) {
            return json(['code' => 1, 'msg' => '请先选择邮件模板']);
        }
        $scene = (string) ($tpl['scene'] ?? 'notice');
        if (!isset(mail_scenes()[$scene])) {
            $scene = 'notice';
        }

        $offset   = max(0, (int) $this->request->post('offset', 0));
        $limit    = max(1, min(30, (int) $this->request->post('limit', 10)));
        $roleId   = (int) $this->request->post('role_id', 0);
        $verified = (string) $this->request->post('verified', 'all');
        $ttl      = max(5, min(10080, (int) $this->request->post('ttl', (int) ($tpl['ttl'] ?? 30))));
        $siteName = (string) setting('site_name', '探索者笔记');

        // 推荐内容（内容推荐类模板必须选）
        $recType = (string) $this->request->post('rec_type', 'article');
        $recId   = (int) $this->request->post('rec_id', 0);
        $rec = $recId > 0 ? mail_pick_content($recType, $recId) : null;
        if ($scene === 'recommend' && !$rec) {
            return json(['code' => 1, 'msg' => '请先选择要推荐的文章或帖子']);
        }
        if ($recId > 0 && !$rec) {
            return json(['code' => 1, 'msg' => '推荐内容不存在，请重新选择']);
        }

        $build = function () use ($roleId, $verified) {
            $q = Db::name('users')->where('status', 1)->where('email', '<>', '');
            if ($roleId > 0) {
                $q->where('role_id', $roleId);
            }
            if ($verified === 'verified') {
                $q->where('email_verified', 1);
            } elseif ($verified === 'unverified') {
                $q->where('email_verified', 0);
            }
            // 屏蔽的邮箱后缀（后台手动发信不投递到这些域名）
            foreach (mail_block_suffixes() as $suffix) {
                $q->whereRaw('LOWER(email) NOT LIKE ?', ['%@' . $suffix]);
            }
            return $q;
        };

        $retry   = (int) $this->request->post('retry', 0);
        $batchNo = mb_substr((string) $this->request->post('batch_no', ''), 0, 30);
        if ($batchNo === '') {
            $batchNo = date('YmdHis');
        }

        if ($retry) {
            // 只重发「最后一条日志是失败」的邮箱（近 30 天）
            mail_log_ensure();
            $emails = [];
            try {
                $rows = Db::query(
                    "SELECT l.`email` FROM `mail_logs` l
                     JOIN (SELECT `email`, MAX(`id`) AS mid FROM `mail_logs`
                           WHERE `created_at` >= ? GROUP BY `email`) x ON x.mid = l.`id`
                     WHERE l.`status` = 0
                       AND l.`email` NOT IN (SELECT `email` FROM `mail_logs` WHERE `batch_no` = ?)
                     ORDER BY l.`id` ASC LIMIT 5000",
                    [date('Y-m-d H:i:s', time() - 86400 * 30), $batchNo]
                );
                foreach ($rows as $r) {
                    $e = (string) $r['email'];
                    if ($e === '' || mail_blocked($e)) {
                        continue;
                    }
                    $emails[] = $e;
                }
            } catch (\Throwable $e) {
            }
            $total = count($emails);
            $slice = $total > 0 ? array_slice($emails, $offset, $limit) : [];
            $users = [];
            if ($slice) {
                $found = Db::name('users')->whereIn('email', $slice)
                    ->field('id,username,nickname,email,email_verified,verify_token')
                    ->select()->toArray();
                $byEmail = [];
                foreach ($found as $f) {
                    $byEmail[strtolower((string) $f['email'])] = $f;
                }
                foreach ($slice as $e) {
                    $k = strtolower($e);
                    if (isset($byEmail[$k])) {
                        $users[] = $byEmail[$k];
                    } else {
                        $users[] = ['id' => 0, 'username' => '', 'nickname' => '', 'email' => $e,
                            'email_verified' => 0, 'verify_token' => ''];
                    }
                }
            }
        } else {
            $total = (int) $build()->count();
            $users = $build()->field('id,username,nickname,email,email_verified,verify_token')
                ->order('id asc')->limit($offset, $limit)->select()->toArray();
        }

        $sent = 0;
        $failed = 0;
        $errors = [];
        $lastError = '';
        $hardStop = false;
        $tried = 0;

        foreach ($users as $i => $u) {
            // 批内单封之间留 300ms，避免同一连接瞬间连发被 SMTP 判为垃圾邮件
            if ($i > 0) {
                usleep(300000);
            }
            // 双保险：命中屏蔽后缀的收件人一律不发
            if (mail_blocked((string) $u['email'])) {
                continue;
            }
            $nick = (string) ($u['nickname'] ?: $u['username']);
            $link = '';
            $expiresText = '';
            $expiresIn = '';

            if ($scene === 'reset') {
                [$token, $exp] = issue_reset_token((int) $u['id'], $ttl);
                $link = reset_link($token);
                $expiresText = date('Y-m-d H:i', strtotime($exp));
                $expiresIn = human_minutes($ttl);
            } elseif ($scene === 'activate') {
                $token = (string) ($u['verify_token'] ?? '');
                if ($token === '') {
                    $token = bin2hex(random_bytes(20));
                    Db::name('users')->where('id', $u['id'])->update([
                        'verify_token'   => $token,
                        'verify_sent_at' => date('Y-m-d H:i:s'),
                    ]);
                }
                $link = site_base() . '/verify/' . $token;
                $expiresText = date('Y-m-d H:i', time() + 86400 * 365);
                $expiresIn = '长期';
            }

            $vars = [
                'site'     => $siteName,
                'nickname' => $nick,
                'username' => (string) $u['username'],
                'email'    => (string) $u['email'],
                'link'     => $link,
                'expires'  => $expiresText,
                'expires_in' => $expiresIn,
                'date'     => date('Y-m-d H:i:s'),
                'title'    => (string) ($tpl['name'] ?? ''),
                'actor'    => $siteName,
                'excerpt'  => '',
            ];
            if ($rec) {
                $vars['rec_item'] = $rec;
                if ($link === '') {
                    $link = (string) ($rec['url'] ?? '');
                }
            }

            $mail = mail_compose($tpl, $vars, ['link' => $link]);

            [$ok, $why] = send_mail_detail((string) $u['email'], $mail['subject'], $mail['html']);
            $tried++;
            mail_log_add([
                'batch_no'    => $batchNo,
                'template_id' => (int) ($tpl['id'] ?? 0),
                'scene'       => $scene,
                'user_id'     => (int) $u['id'],
                'email'       => (string) $u['email'],
                'subject'     => (string) $mail['subject'],
                'ok'          => $ok,
                'error'       => $why,
            ]);
            if ($ok) {
                $sent++;
            } else {
                $failed++;
                if ($why !== '' && $lastError === '') {
                    $lastError = $why;
                }
                if (count($errors) < 6) {
                    $errors[] = (string) $u['email'];
                }
                // 配额/限流类错误：后面再发也是白打，立刻整轮停止
                if (preg_match('/quota|limit|exceed|too many|5\.4\.5|5\.7\.(1|0)|rate/i', $why)) {
                    $hardStop = true;
                    break;
                }
            }
        }

        $done = $offset + $tried;

        return json([
            'code'   => 0,
            'batch'  => $batchNo,
            'total'  => $total,
            'done'   => $done,
            'sent'   => $sent,
            'failed' => $failed,
            'errors' => $errors,
            'error'  => $lastError,
            'stop'   => $hardStop ? 1 : 0,
            'end'    => !$hardStop && ($done >= $total || count($users) === 0),
        ]);
    }

    /** 发信日志（每封一行的发送结果，可筛选、导出、重发失败） */
    public function mailLogs()
    {
        mail_log_ensure();
        $status = (string) $this->request->param('status', '');
        $kw     = trim((string) $this->request->param('kw', ''));
        $batch  = trim((string) $this->request->param('batch', ''));
        $kind   = (string) $this->request->param('kind', '');
        $scene  = (string) $this->request->param('scene', '');
        $page   = max(1, (int) $this->request->param('page', 1));
        $size   = 30;
        if (!array_key_exists($kind, mail_log_kind_text())) {
            $kind = '';
        }
        $sceneMap = mail_scenes();
        if (!isset($sceneMap[$scene])) {
            $scene = '';
        }

        $sort = (string) $this->request->param('sort', 'created_at');
        if (!in_array($sort, ['created_at', 'email', 'status', 'scene', 'batch_no'], true)) {
            $sort = 'created_at';
        }
        $dir = strtolower((string) $this->request->param('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $build = function () use ($status, $kw, $batch, $kind, $scene) {
            $q = Db::name('mail_logs');
            if ($status === 'ok') {
                $q->where('status', 1);
            } elseif ($status === 'fail') {
                $q->where('status', 0);
            }
            if ($kw !== '') {
                $q->whereLike('email', '%' . $kw . '%');
            }
            if ($batch !== '') {
                $q->where('batch_no', $batch);
            }
            if ($kind !== '') {
                $q->where('kind', $kind);
            }
            if ($scene !== '') {
                $q->where('scene', $scene);
            }
            return $q;
        };

        $q = $build();
        $total = (int) (clone $q)->count();
        $rows  = $q->order($sort . ' ' . $dir)->page($page, $size)->select()->toArray();
        $last  = max(1, (int) ceil($total / $size));
        foreach ($rows as &$r) {
            $k = (string) ($r['kind'] ?? '');
            $r['kind_text'] = (int) $r['status'] === 1 ? '—' : mail_log_kind_text($k);
            $r['retryable'] = (int) $r['status'] === 0 && mail_log_retryable($k);
            $s = (string) ($r['scene'] ?? '');
            $r['scene_text'] = $sceneMap[$s] ?? '其他';
        }
        unset($r);

        $stat = ['ok' => 0, 'fail' => 0, 'invalid' => 0, 'spam' => 0, 'quota' => 0, 'auth' => 0, 'network' => 0, 'other' => 0, 'retry' => 0];
        try {
            $stat['ok']   = (int) Db::name('mail_logs')->where('status', 1)->count();
            $stat['fail'] = (int) Db::name('mail_logs')->where('status', 0)->count();
            $g = Db::name('mail_logs')->where('status', 0)->field('kind, COUNT(*) c')->group('kind')->select()->toArray();
            foreach ($g as $x) {
                $k = (string) $x['kind'];
                if ($k === '' || !isset($stat[$k])) {
                    $k = 'other';
                }
                $stat[$k] += (int) $x['c'];
            }
            $stat['retry'] = $stat['quota'] + $stat['auth'] + $stat['network'] + $stat['other'];
        } catch (\Throwable $e) {
        }

        // 当前筛选条件下「可补发」的失败条数（给一键补发按钮用）
        $retryCount = (int) (clone $build())->where('status', 0)
            ->whereNotIn('kind', ['invalid', 'spam'])->count();

        $batches = [];
        try {
            $batches = Db::name('mail_logs')->field('batch_no, COUNT(*) c')
                ->group('batch_no')->order('batch_no desc')->limit(20)->select()->toArray();
        } catch (\Throwable $e) {
        }

        return view('admin/mail_logs', [
            'rows'       => $rows,
            'total'      => $total,
            'page'       => $page,
            'last'       => $last,
            'status'     => $status,
            'kw'         => $kw,
            'batch'      => $batch,
            'kind'       => $kind,
            'scene'      => $scene,
            'sceneMap'   => $sceneMap,
            'sort'       => $sort,
            'dir'        => $dir,
            'kindTexts'  => mail_log_kind_text(),
            'stat'       => $stat,
            'batches'    => $batches,
            'retryCount' => $retryCount,
            'rejectCount' => mail_reject_count(),
            'menu'       => 'mail_logs',
        ]);
    }

    /**
     * 手动补发失败记录：mode=ids（勾选的日志 id）/ mode=filter（当前筛选下全部可补发的失败）
     * 地址不存在、被拒收（invalid / spam）的不参与补发。
     */
    public function mailLogsResend()
    {
        mail_log_ensure();
        $mode = (string) $this->request->post('mode', 'ids');
        $batch = trim((string) $this->request->post('batch', ''));
        $emails = [];

        if ($mode === 'filter') {
            $kw    = trim((string) $this->request->post('kw', ''));
            $kind  = (string) $this->request->post('kind', '');
            $scene = (string) $this->request->post('scene', '');
            $q = Db::name('mail_logs')->where('status', 0)->whereNotIn('kind', ['invalid', 'spam']);
            if ($kw !== '') {
                $q->whereLike('email', '%' . $kw . '%');
            }
            if ($batch !== '') {
                $q->where('batch_no', $batch);
            }
            if ($kind !== '' && in_array($kind, ['quota', 'auth', 'network', 'other'], true)) {
                $q->where('kind', $kind);
            }
            if (isset(mail_scenes()[$scene])) {
                $q->where('scene', $scene);
            }
            $rows = $q->field('user_id,email')->order('id desc')->limit(3000)->select()->toArray();
            $seen = [];
            foreach ($rows as $r) {
                $e = strtolower(trim((string) $r['email']));
                if ($e === '' || isset($seen[$e]) || mail_blocked($e)) {
                    continue;
                }
                $seen[$e] = 1;
                $emails[] = ['user_id' => (int) $r['user_id'], 'email' => $e];
            }
        } else {
            $ids = $this->request->post('ids/a', []);
            $ids = array_values(array_filter(array_map('intval', is_array($ids) ? $ids : [])));
            if (!$ids) {
                return json(['code' => 1, 'msg' => '没有选中记录']);
            }
            $rows = Db::name('mail_logs')->whereIn('id', $ids)->field('user_id,email,kind,status')->select()->toArray();
            $seen = [];
            $skipped = 0;
            foreach ($rows as $r) {
                if ((int) $r['status'] !== 0) {
                    $skipped++;
                    continue;
                }
                if (!mail_log_retryable((string) $r['kind'])) {
                    $skipped++;
                    continue;
                }
                $e = strtolower(trim((string) $r['email']));
                if ($e === '' || isset($seen[$e]) || mail_blocked($e)) {
                    $skipped++;
                    continue;
                }
                $seen[$e] = 1;
                $emails[] = ['user_id' => (int) $r['user_id'], 'email' => $e];
            }
        }

        if (!$emails) {
            return json(['code' => 1, 'msg' => '这几条都不适合补发（地址不存在/被拒收/已成功）']);
        }

        // 这些日志若同属一个发送任务（batch_no = T<任务id>），直接在该任务内补发，不新建任务
        $candBatch = $batch;
        if ($mode === 'ids') {
            $bns = Db::name('mail_logs')->whereIn('id', $ids)->column('batch_no');
            $bns = array_values(array_unique(array_filter(array_map('strval', $bns))));
            $candBatch = count($bns) === 1 ? $bns[0] : '';
        }
        $candTask = preg_match('/^T(\d+)$/', $candBatch, $m) ? (int) $m[1] : 0;
        if ($candTask > 0) {
            $itemIds = Db::name('mail_task_items')->where('task_id', $candTask)
                ->whereIn('email', array_column($emails, 'email'))->whereIn('status', [2, 3])
                ->column('id');
            if ($itemIds) {
                [$ok, $ret] = \app\service\MailTask::retry($candTask, array_map('intval', $itemIds));
                if ($ok) {
                    $t = Db::name('mail_tasks')->where('id', $candTask)->find();
                    if ($t) {
                        $this->selfTick($candTask, (string) $t['secret']);
                    }
                    return json([
                        'code'  => 0,
                        'id'    => $candTask,
                        'count' => (int) $ret['count'],
                        'msg'   => '已在原任务 #' . $candTask . ' 内开始第 ' . (int) $ret['round'] . ' 轮补发（' . (int) $ret['count'] . ' 封）',
                    ]);
                }
            }
        }

        // 配置沿用最近一条记录里出现过的模板与场景
        $last = Db::name('mail_logs')->where('status', 0)->order('id desc')->find() ?: [];
        $tplId = (int) ($last['template_id'] ?? 0);
        $scene = (string) ($last['scene'] ?? '');
        if ($tplId <= 0) {
            $tpls = mail_templates();
            $tplId = (int) ($tpls[0]['id'] ?? 0);
        }
        if ($scene === '') {
            $scene = (string) (mail_template($tplId)['scene'] ?? 'notice');
        }

        [$ok, $ret] = \app\service\MailTask::create([
            'name'        => '日志补发 ' . date('m-d H:i'),
            'template_id' => $tplId,
            'scene'       => $scene,
            'interval_ms' => 10000,
            'emails'      => $emails,
        ]);
        if (!$ok) {
            return json(['code' => 1, 'msg' => (string) $ret]);
        }
        $task = Db::name('mail_tasks')->where('id', (int) $ret)->find();
        if ($task) {
            $this->selfTick((int) $ret, (string) $task['secret']);
        }
        return json([
            'code'  => 0,
            'id'    => (int) $ret,
            'count' => count($emails),
            'msg'   => '已创建补发任务 #' . (int) $ret . '（' . count($emails) . ' 封），后台开始发送',
        ]);
    }

    /** 导出日志为 CSV（按当前筛选） */
    public function mailLogsExport()
    {
        mail_log_ensure();
        $status = (string) $this->request->param('status', '');
        $kw     = trim((string) $this->request->param('kw', ''));
        $batch  = trim((string) $this->request->param('batch', ''));
        $kind   = (string) $this->request->param('kind', '');
        $scene  = (string) $this->request->param('scene', '');
        $sort   = (string) $this->request->param('sort', 'created_at');
        $dir    = strtolower((string) $this->request->param('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        if (!in_array($sort, ['created_at', 'email', 'status', 'scene', 'batch_no'], true)) {
            $sort = 'created_at';
        }
        $sceneMap = mail_scenes();
        if (!isset($sceneMap[$scene])) {
            $scene = '';
        }

        $q = Db::name('mail_logs');
        if ($status === 'ok') {
            $q->where('status', 1);
        } elseif ($status === 'fail') {
            $q->where('status', 0);
        }
        if ($kw !== '') {
            $q->whereLike('email', '%' . $kw . '%');
        }
        if ($batch !== '') {
            $q->where('batch_no', $batch);
        }
        if ($kind !== '') {
            $q->where('kind', $kind);
        }
        if ($scene !== '') {
            $q->where('scene', $scene);
        }
        $rows = $q->order($sort . ' ' . $dir)->limit(20000)->select()->toArray();

        $name = 'mail-logs-' . date('Ymd-His') . '.csv';
        $out = "\xEF\xBB\xBF" . "邮箱,邮件类型,状态,问题类型,失败原因,批次,模板ID,场景,时间\n";
        foreach ($rows as $r) {
            $s = (string) ($r['scene'] ?? '');
            $out .= '"' . str_replace('"', '""', (string) $r['email']) . '",'
                . '"' . str_replace('"', '""', $sceneMap[$s] ?? '其他') . '",'
                . ((int) $r['status'] === 1 ? '成功' : '失败') . ','
                . '"' . ((int) $r['status'] === 1 ? '—' : mail_log_kind_text((string) ($r['kind'] ?? ''))) . '",'
                . '"' . str_replace('"', '""', (string) $r['error']) . '",'
                . '"' . (string) $r['batch_no'] . '",'
                . (int) $r['template_id'] . ','
                . '"' . (string) $r['scene'] . '",'
                . '"' . (string) $r['created_at'] . '"' . "\n";
        }
        return response($out, 200, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }

    /** 清理日志：默认删除 7 天前的成功记录 */
    public function mailLogsClear()
    {
        mail_log_ensure();
        $days = max(0, (int) $this->request->post('days', 7));
        $all  = (int) $this->request->post('all', 0);
        try {
            if ($all) {
                Db::name('mail_logs')->where('1=1')->delete();
            } else {
                Db::name('mail_logs')->where('status', 1)
                    ->where('created_at', '<', date('Y-m-d H:i:s', time() - 86400 * $days))
                    ->delete();
            }
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => '清理失败：' . $e->getMessage()]);
        }
        return json(['code' => 0, 'msg' => '已清理']);
    }

    /** 新建发送任务（发起后即为后台任务，前端不必守着） */
    public function mailTaskCreate()
    {
        if (!mail_enabled()) {
            return json(['code' => 1, 'msg' => '邮件功能未开启，或 SMTP 配置不完整']);
        }
        $tpl = mail_template((int) $this->request->post('template_id', 0));
        if (!$tpl) {
            return json(['code' => 1, 'msg' => '请先选择邮件模板']);
        }
        $scene = (string) ($tpl['scene'] ?? 'notice');
        if (!isset(mail_scenes()[$scene])) {
            $scene = 'notice';
        }

        $recType = (string) $this->request->post('rec_type', 'article');
        $recId   = (int) $this->request->post('rec_id', 0);
        if ($recId > 0 && !mail_pick_content($recType, $recId)) {
            return json(['code' => 1, 'msg' => '推荐内容不存在，请重新选择']);
        }
        if ($scene === 'recommend' && $recId <= 0) {
            return json(['code' => 1, 'msg' => '内容推荐类模板必须选择推荐内容']);
        }

        $roleId   = (int) $this->request->post('role_id', 0);
        $verified = (string) $this->request->post('verified', 'all');
        $ttl      = max(5, min(10080, (int) $this->request->post('ttl', (int) ($tpl['ttl'] ?? 30))));
        $interval = (int) round(((float) $this->request->post('interval', 1.2)) * 1000);
        $interval = max(300, min(60000, $interval));

        $onlyFailed = (int) $this->request->post('only_failed', 0);
        if ($onlyFailed) {
            mail_log_ensure();
            $emails = [];
            try {
                $rows = Db::query(
                    "SELECT l.`email` FROM `mail_logs` l
                     JOIN (SELECT `email`, MAX(`id`) AS mid FROM `mail_logs` WHERE `created_at` >= ? GROUP BY `email`) x ON x.mid = l.`id`
                     WHERE l.`status` = 0 ORDER BY l.`id` ASC LIMIT 5000",
                    [date('Y-m-d H:i:s', time() - 86400 * 30)]
                );
                $byEmail = [];
                foreach (Db::name('users')->field('id,email')->select()->toArray() as $u) {
                    $byEmail[strtolower((string) $u['email'])] = (int) $u['id'];
                }
                foreach ($rows as $r) {
                    $e = (string) $r['email'];
                    if ($e === '' || mail_blocked($e)) {
                        continue;
                    }
                    $emails[] = ['user_id' => $byEmail[strtolower($e)] ?? 0, 'email' => $e];
                }
            } catch (\Throwable $ex) {
            }
            $opt = ['emails' => $emails];
        } else {
            $opt = ['role_id' => $roleId, 'verified' => $verified];
        }

        $opt += [
            'name'        => trim((string) $this->request->post('name', '')) ?: ('群发 ' . date('m-d H:i')),
            'template_id' => (int) $tpl['id'],
            'scene'       => $scene,
            'rec_type'    => $recType,
            'rec_id'      => $recId,
            'role_id'     => $roleId,
            'verified'    => $verified,
            'ttl'         => $ttl,
            'interval_ms' => $interval,
        ];
        [$ok, $ret] = \app\service\MailTask::create($opt);
        if (!$ok) {
            return json(['code' => 1, 'msg' => (string) $ret]);
        }
        return json(['code' => 0, 'id' => (int) $ret, 'msg' => '任务已创建']);
    }

    /** 任务列表（页面手动刷新时拉） */
    public function mailTasks()
    {
        return json(['code' => 0, 'data' => \app\service\MailTask::list(20)]);
    }

    /**
     * 任务执行入口（登录态点「开始/继续」时调用）：
     * 先把响应返回给浏览器并断开，再在后台跑完这一轮，然后带 secret 链式触发下一轮。
     */
    public function mailTaskTick()
    {
        $id   = (int) $this->request->param('id', 0);
        $task = $id > 0 ? Db::name('mail_tasks')->where('id', $id)->find() : null;
        if (!$task) {
            return json(['code' => 1, 'msg' => '任务不存在']);
        }

        ignore_user_abort(true);
        @set_time_limit(300);
        if (function_exists('fastcgi_finish_request')) {
            $out = json_encode(['code' => 0, 'id' => $id, 'msg' => '已在后台执行']);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($out));
            echo $out;
            fastcgi_finish_request();
        }
        \app\service\MailTask::run($id, 50);
        $fresh = Db::name('mail_tasks')->where('id', $id)->find();
        if ($fresh && (int) $fresh['status'] === 0) {
            $this->selfTick($id, (string) $fresh['secret']);
        }
        if (function_exists('fastcgi_finish_request')) {
            exit;
        }
        return json(['code' => 0, 'id' => $id]);
    }

    /** 自触发下一轮（非阻塞，走免登录的 secret 端点） */
    private function selfTick(int $id, string $secret): void
    {
        $url  = rtrim(site_base(), '/') . '/mailtask/tick';
        $body = http_build_query(['id' => $id, 'key' => $secret]);
        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST              => true,
                    CURLOPT_POSTFIELDS        => $body,
                    CURLOPT_RETURNTRANSFER    => true,
                    CURLOPT_TIMEOUT_MS        => 800,
                    CURLOPT_CONNECTTIMEOUT_MS => 800,
                    CURLOPT_SSL_VERIFYPEER    => false,
                    CURLOPT_SSL_VERIFYHOST    => false,
                ]);
                @curl_exec($ch);
                @curl_close($ch);
            }
        } catch (\Throwable $e) {
        }
    }

    /** 暂停 / 继续 / 终止任务 */
    public function mailTaskAction()
    {
        $id  = (int) $this->request->post('id', 0);
        $act = (string) $this->request->post('act', '');
        $map = ['pause' => 2, 'resume' => 1, 'stop' => 4];
        if (!isset($map[$act])) {
            return json(['code' => 1, 'msg' => '参数错误']);
        }
        if (!\app\service\MailTask::setStatus($id, $map[$act])) {
            return json(['code' => 1, 'msg' => '任务不存在']);
        }
        if ($act === 'resume') {
            // 继续时立刻在后台跑起来
            $task = Db::name('mail_tasks')->where('id', $id)->find();
            if ($task) {
                $this->selfTick($id, (string) $task['secret']);
            }
        }
        return json(['code' => 0, 'msg' => '已' . ['pause' => '暂停', 'resume' => '继续', 'stop' => '终止'][$act]]);
    }

    /** 任务报告页：每封结果、筛选、多选重发、一键补发 */
    public function mailTaskView($id = 0)
    {
        $id = (int) $id;
        $task = \app\service\MailTask::find($id);
        if (!$task) {
            abort(404, '任务不存在');
        }
        $status = (string) $this->request->param('status', 'all');
        if (!in_array($status, ['all', 'ok', 'fail', 'skip', 'pending'], true)) {
            $status = 'all';
        }
        $page = max(1, (int) $this->request->param('page', 1));
        $res  = \app\service\MailTask::items($id, $status, $page, 50);
        $cnt  = \app\service\MailTask::counts($id);
        $cnt['bad'] = $cnt['fail'] + $cnt['skip'];
        $tpl  = mail_template((int) $task['template_id']);

        return view('admin/mail_task', [
            'task'   => $task,
            'tpl'    => $tpl,
            'rows'   => $res['rows'],
            'total'  => $res['total'],
            'page'   => $page,
            'last'   => $res['last'],
            'status' => $status,
            'statusText' => ['all' => '全部', 'ok' => '成功', 'fail' => '失败', 'skip' => '未发送', 'pending' => '待发送'][$status] ?? '全部',
            'cnt'    => $cnt,
            'hourUsed'  => \app\service\MailTask::hourlyUsed(),
            'hourLimit' => (int) setting('mail_hour_limit', '45'),
            'menu'   => 'mail_send',
        ]);
    }

    /** 一键补发：失败 / 未发送 / 两者 */
    public function mailTaskRetry()
    {
        $id    = (int) $this->request->post('id', 0);
        $which = (string) $this->request->post('which', 'fail');
        if (!in_array($which, ['fail', 'skip', 'both'], true)) {
            $which = 'fail';
        }
        // 补发 = 子任务：复用本任务的明细，不新建任务，避免同一封信发两遍
        [$ok, $ret] = \app\service\MailTask::retry($id, [], $which);
        if (!$ok) {
            return json(['code' => 1, 'msg' => (string) $ret]);
        }
        $task = Db::name('mail_tasks')->where('id', $id)->find();
        if ($task) {
            $this->selfTick($id, (string) $task['secret']);
        }
        $msg = '已在本任务内开始第 ' . (int) $ret['round'] . ' 轮补发（' . (int) $ret['count'] . ' 封）';
        if ((int) $ret['skipped'] > 0) {
            $msg .= '，另有 ' . (int) $ret['skipped'] . ' 封在拒收名单里已跳过';
        }
        return json(['code' => 0, 'id' => $id, 'count' => (int) $ret['count'], 'msg' => $msg]);
    }

    /** 选中若干条（或多封）重发 */
    public function mailTaskResend()
    {
        $ids = $this->request->post('ids/a', []);
        $src = (int) $this->request->post('src', 0);
        if ($src > 0) {
            // 有归属任务：在同一个任务里复用明细补发，不新建任务
            [$ok, $ret] = \app\service\MailTask::retry($src, is_array($ids) ? $ids : []);
            if (!$ok) {
                return json(['code' => 1, 'msg' => (string) $ret]);
            }
            $task = Db::name('mail_tasks')->where('id', $src)->find();
            if ($task) {
                $this->selfTick($src, (string) $task['secret']);
            }
            return json([
                'code'  => 0,
                'id'    => $src,
                'count' => (int) $ret['count'],
                'msg'   => '已在本任务内开始第 ' . (int) $ret['round'] . ' 轮补发（' . (int) $ret['count'] . ' 封）',
            ]);
        }
        $emails = \app\service\MailTask::emailsByIds(is_array($ids) ? $ids : []);
        if (!$emails) {
            return json(['code' => 1, 'msg' => '没有可重发的收件人']);
        }
        [$ok, $ret] = \app\service\MailTask::create(['name' => '选中重发 ' . date('m-d H:i'), 'emails' => $emails]);
        if (!$ok) {
            return json(['code' => 1, 'msg' => (string) $ret]);
        }
        $task = Db::name('mail_tasks')->where('id', (int) $ret)->find();
        if ($task) {
            $this->selfTick((int) $ret, (string) $task['secret']);
        }
        return json(['code' => 0, 'id' => (int) $ret, 'count' => count($emails), 'msg' => '已创建重发任务']);
    }

    /** 任务明细导出 CSV */
    public function mailTaskExport($id = 0)
    {
        $id   = (int) $id;
        $task = Db::name('mail_tasks')->where('id', $id)->find();
        if (!$task) {
            abort(404, '任务不存在');
        }
        $rows = Db::name('mail_task_items')->where('task_id', $id)->order('id asc')->limit(20000)->select()->toArray();
        $labels = [0 => '待发送', 1 => '成功', 2 => '失败', 3 => '未发送'];
        $out = "\xEF\xBB\xBF" . "邮箱,状态,失败原因,发送时间\n";
        foreach ($rows as $r) {
            $out .= '"' . str_replace('"', '""', (string) $r['email']) . '",'
                . ($labels[(int) $r['status']] ?? '未知') . ','
                . '"' . str_replace('"', '""', (string) $r['error']) . '",'
                . '"' . (string) $r['sent_at'] . '"' . "\n";
        }
        $name = 'mail-task-' . $id . '-' . date('Ymd-His') . '.csv';
        return response($out, 200, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }

    /**
     * 拒收名单：被拒收 / 地址不存在的邮箱自动进来，必须手动放出才会再发。
     * 与「屏蔽后缀」不同：那个按域名整段屏蔽，这里是逐条地址。
     */
    public function mailRejectList()
    {
        mail_reject_ensure();
        $kw   = trim((string) $this->request->param('kw', ''));
        $kind = (string) $this->request->param('kind', '');
        $page = max(1, (int) $this->request->param('page', 1));
        $size = 50;

        $q = Db::name('mail_reject_list');
        if ($kw !== '') {
            $q->whereLike('email', '%' . $kw . '%');
        }
        if ($kind !== '' && in_array($kind, ['invalid', 'spam', 'quota', 'auth', 'network', 'other'], true)) {
            $q->where('kind', $kind);
        }
        $total = (int) (clone $q)->count();
        $rows  = $q->order('id desc')->page($page, $size)->select()->toArray();
        foreach ($rows as &$r) {
            $r['kind_text'] = mail_log_kind_text((string) ($r['kind'] ?? ''));
        }
        unset($r);

        $stat = ['all' => 0, 'invalid' => 0, 'spam' => 0];
        try {
            $stat['all'] = (int) Db::name('mail_reject_list')->count();
            $stat['invalid'] = (int) Db::name('mail_reject_list')->where('kind', 'invalid')->count();
            $stat['spam'] = (int) Db::name('mail_reject_list')->where('kind', 'spam')->count();
        } catch (\Throwable $e) {
        }

        return view('admin/mail_reject', [
            'rows'     => $rows,
            'total'    => $total,
            'page'     => $page,
            'last'     => max(1, (int) ceil($total / $size)),
            'kw'       => $kw,
            'kind'     => $kind,
            'kindTexts' => mail_log_kind_text(),
            'stat'     => $stat,
            'menu'     => 'mail_logs',
        ]);
    }

    /** 放出（移出拒收名单） */
    public function mailRejectRelease()
    {
        $ids = $this->request->post('ids/a', []);
        $ids = array_values(array_filter(array_map('intval', is_array($ids) ? $ids : [])));
        $one = trim((string) $this->request->post('email', ''));
        if (!$ids && $one === '') {
            return json(['code' => 1, 'msg' => '没有选中要放出的地址']);
        }
        $n = mail_reject_remove($ids, $one !== '' ? [$one] : []);
        return json(['code' => 0, 'count' => $n, 'msg' => '已放出 ' . $n . ' 个地址，下次发送会重新投递']);
    }

    /** 手动加入拒收名单 */
    public function mailRejectAdd()
    {
        $email = trim((string) $this->request->post('email', ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return json(['code' => 1, 'msg' => '邮箱格式不对']);
        }
        mail_reject_add($email, 'spam', '管理员手动加入');
        return json(['code' => 0, 'msg' => '已加入拒收名单']);
    }

    /** 保存一组 settings（写入或更新） */
    private function saveSettings(array $map): void
    {
        foreach ($map as $name => $value) {
            $exists = Db::name('settings')->where('name', $name)->find();
            if ($exists) {
                Db::name('settings')->where('name', $name)->update(['value' => $value]);
            } else {
                Db::name('settings')->insert(['name' => $name, 'value' => $value]);
            }
        }
    }

    /** 发送测试邮件 */
    public function mailTest()
    {
        $to = trim((string) $this->request->post('to', ''));
        if (mail_blocked($to)) {
            return json(['code' => 1, 'msg' => '该邮箱后缀已被屏蔽，换一个收件地址（可在「邮件设置」里修改屏蔽后缀）']);
        }
        [$ok, $msg] = mail_test($to);
        return json(['code' => $ok ? 0 : 1, 'msg' => $msg]);
    }

    /** 小工具（WordPress 风格拖拽布局：侧栏 / 页脚） */
    public function widgets()
    {
        $types = widget_types();
        $rows  = Db::name('widgets')->order('area asc,sort asc,id asc')->select()->toArray();
        $areas = [];
        foreach ($rows as $r) {
            $r['config']     = json_decode((string) $r['config'], true) ?: [];
            $r['type_label'] = $types[$r['type']] ?? $r['type'];
            $r['limit']      = isset($r['config']['limit']) ? (int) $r['config']['limit'] : 6;
            if ($r['limit'] < 1) {
                $r['limit'] = 6;
            }
            $r['text']       = isset($r['config']['text']) ? (string) $r['config']['text'] : '';
            $r['has_title']  = trim((string) $r['title']) !== '';
            $r['hide_mobile'] = !empty($r['config']['hide_mobile']);
            $fields = widget_fields($r['type']);
            foreach ($fields as $fkey => $f) {
                $f['value'] = widget_cfg($r['config'], $f);
                if (!isset($f['min']))  { $f['min']  = 1; }
                if (!isset($f['max']))  { $f['max']  = 60; }
                if (!isset($f['rows'])) { $f['rows'] = 4; }
                if (!isset($f['hint'])) { $f['hint'] = ''; }
                $fields[$fkey] = $f;
            }
            $r['fields'] = $fields;
            $r['summary'] = $this->widgetSummary($r['type'], $r['config']);
            $areas[$r['area']][] = $r;
        }

        $areaMeta = [
            'sidebar'        => ['name' => '首页 - 侧栏',    'preview' => '/'],
            'single-sidebar' => ['name' => '文章页 - 侧栏',  'preview' => '/'],
            'author-sidebar' => ['name' => '作者页 - 侧栏',  'preview' => '/'],
            'search-sidebar' => ['name' => '搜索页 - 侧栏',  'preview' => '/search?q=a'],
            'forum-sidebar'  => ['name' => '论坛 - 左侧栏',  'preview' => '/d'],
        ];

        // 预览地址：用真实页面看效果
        $aid = (int) Db::name('articles')->where('status', 1)->order('id desc')->value('id');
        if ($aid) {
            $areaMeta['single-sidebar']['preview'] = '/archives/' . $aid;
        }
        $uname = (string) Db::name('articles')->alias('a')
            ->join('users u', 'u.id = a.user_id')
            ->where('u.username', '<>', '')->order('a.id desc')->value('u.username');
        if ($uname !== '') {
            $areaMeta['author-sidebar']['preview'] = '/archives/author/' . $uname;
        }

        $curArea = (string) $this->request->param('area', '');
        if ($curArea !== '' && !isset($areaMeta[$curArea])) {
            $curArea = '';
        }

        $sections = [];
        foreach ($areaMeta as $key => $meta) {
            $items = $areas[$key] ?? [];
            $sections[] = [
                'key'     => $key,
                'name'    => $meta['name'],
                'preview' => $meta['preview'],
                'count'   => count($items),
                'items'   => $items,
            ];
        }

        // 位置下拉：选中某个位置时只显示这一个区域
        $shown      = $sections;
        $previewUrl = '/';
        if ($curArea !== '') {
            foreach ($sections as $s) {
                if ($s['key'] === $curArea) {
                    $shown      = [$s];
                    $previewUrl = $s['preview'];
                }
            }
        } else {
            $previewUrl = $areaMeta['sidebar']['preview'];
        }

        return view('admin/widgets', [
            'areas'      => $areas,
            'sections'   => $shown,
            'allAreas'   => $sections,
            'curArea'    => $curArea,
            'previewUrl' => $previewUrl,
            'types'      => $types,
            'areaMeta'   => $areaMeta,
            'menu'       => 'widgets',
        ]);
    }

    /** 列表行里显示的配置摘要 */
    private function widgetSummary(string $type, array $cfg): string
    {
        $limit = max(1, (int) ($cfg['limit'] ?? 6));

        switch ($type) {
            case 'search':
                return ($cfg['target'] ?? 'post') === 'forum' ? '搜索论坛主题' : '搜索站内文章';

            case 'hot':
                $order = ['views' => '阅读量最多', 'comments' => '评论最多', 'id' => '发布时间最新'][$cfg['orderby'] ?? 'views'] ?? '阅读量最多';
                $cats  = widget_cat_options();
                $cat   = $cats[(string) ($cfg['category_id'] ?? '0')] ?? '全部分类';
                return $limit . ' 条 · ' . $order . ' · ' . $cat;

            case 'latest':
                $cats = widget_cat_options();
                $cat  = $cats[(string) ($cfg['category_id'] ?? '0')] ?? '全部分类';
                return $limit . ' 条 · ' . $cat;

            case 'comments':
                return $limit . ' 条 · ' . ((int) ($cfg['show_article'] ?? 1) === 1 ? '带文章名' : '仅评论');

            case 'category':
                return '最多 ' . $limit . ' 个分类' . ((int) ($cfg['only_active'] ?? 0) === 1 ? ' · 仅非空' : '');

            case 'tags':
                $order = ['id' => '创建顺序', 'count' => '使用最多', 'rand' => '随机'][$cfg['orderby'] ?? 'id'] ?? '创建顺序';
                return $limit . ' 个 · ' . $order;

            case 'forum':
                $boards = widget_board_options();
                $board  = $boards[(string) ($cfg['board_id'] ?? '0')] ?? '全部版块';
                return $limit . ' 条 · ' . $board;

            case 'links':
                $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($cfg['text'] ?? ''))));
                return count($lines) . ' 个链接';

            case 'text':
            default:
                $txt = trim(preg_replace('/\s+/u', ' ', (string) ($cfg['text'] ?? '')));
                return $txt === '' ? '空内容' : mb_substr($txt, 0, 24) . (mb_strlen($txt) > 24 ? '…' : '');
        }
    }

    public function widgetSave()
    {
        $id         = (int) $this->request->post('id');
        $widgetType = (string) $this->request->post('type', 'text');
        if (!isset(widget_types()[$widgetType])) {
            return redirect(back_url())->with('error', '未知的小工具类型');
        }

        $cfg = [];
        $post = (array) $this->request->post('config', []);
        $cfg['hide_mobile'] = isset($post['hide_mobile']) ? 1 : 0;
        foreach (widget_fields($widgetType) as $f) {
            $k     = $f['key'];
            $ftype = $f['type'];
            if ($ftype === 'checkbox') {
                $cfg[$k] = isset($post[$k]) ? 1 : 0;
                continue;
            }
            $val = isset($post[$k]) ? (string) $post[$k] : (string) ($f['default'] ?? '');
            if ($ftype === 'number') {
                $val = (int) $val;
                $val = max((int) ($f['min'] ?? 1), min((int) ($f['max'] ?? 50), $val));
            } elseif ($ftype === 'text') {
                $val = mb_substr(trim($val), 0, (int) ($f['max'] ?? 60));
            } elseif ($ftype === 'textarea') {
                $val = mb_substr(trim($val), 0, 2000);
            } elseif ($ftype === 'select') {
                $opts = array_map('strval', array_keys((array) ($f['options'] ?? [])));
                if (!in_array($val, $opts, true)) {
                    $val = (string) ($f['default'] ?? '');
                }
            }
            $cfg[$k] = $val;
        }

        $data = [
            'area'   => $this->request->post('area') === 'footer' ? 'footer' : 'sidebar',
            'type'   => $widgetType,
            'title'  => trim((string) $this->request->post('title', '')),
            'config' => json_encode($cfg, JSON_UNESCAPED_UNICODE),
            'status' => (int) $this->request->post('status', 1) ? 1 : 0,
        ];

        if ($id > 0) {
            Db::name('widgets')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            Db::name('widgets')->insert($data);
        }

        return redirect('/admin/widgets')->with('success', '小工具已保存');
    }

    public function widgetToggle()
    {
        $id  = (int) $this->request->post('id');
        $row = Db::name('widgets')->where('id', $id)->find();
        if ($row) {
            Db::name('widgets')->where('id', $id)->update(['status' => $row['status'] ? 0 : 1]);
        }

        return redirect('/admin/widgets')->with('success', '状态已切换');
    }

    public function widgetDelete()
    {
        Db::name('widgets')->where('id', (int) $this->request->post('id'))->delete();

        return redirect('/admin/widgets')->with('success', '已删除');
    }

    /** 拖拽新增：把左侧的小工具拖进某个区域 */
    public function widgetAdd()
    {
        $area = (string) $this->request->post('area', 'sidebar');
        $area = in_array($area, ['sidebar', 'single-sidebar', 'author-sidebar', 'search-sidebar', 'forum-sidebar', 'footer'], true) ? $area : 'sidebar';
        $type = (string) $this->request->post('type');
        $types = widget_types();
        if (!isset($types[$type])) {
            return json(['code' => 1, 'msg' => '未知的小工具类型']);
        }

        $max = (int) Db::name('widgets')->where('area', $area)->max('sort');
        $cfg = [];
        $cfg['hide_mobile'] = 0;
        foreach (widget_fields($type) as $f) {
            $cfg[$f['key']] = $f['default'] ?? '';
        }
        $id  = Db::name('widgets')->insertGetId([
            'area'       => $area,
            'type'       => $type,
            'title'      => $types[$type],
            'config'     => json_encode($cfg, JSON_UNESCAPED_UNICODE),
            'sort'       => $max + 1,
            'status'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return json(['code' => 0, 'id' => $id]);
    }

    /** 拖拽排序 / 跨区域移动：提交各区域的小工具 id 顺序 */
    public function widgetMove()
    {
        $areas = (array) $this->request->post('areas', []);
        foreach (['sidebar', 'single-sidebar', 'author-sidebar', 'search-sidebar', 'forum-sidebar', 'footer'] as $area) {
            $list = (string) ($areas[$area] ?? '');
            $ids  = array_filter(array_map('intval', explode(',', $list)));
            $i    = 0;
            foreach ($ids as $id) {
                $i++;
                Db::name('widgets')->where('id', $id)->update(['area' => $area, 'sort' => $i]);
            }
        }

        return json(['code' => 0]);
    }

    // ---------------- 广告位 ----------------

    /** 广告列表 */
    public function ads()
    {
        $rows = Db::name('ads')->order('type asc,sort asc,id asc')->select()->toArray();
        $counts = Db::name('ad_bindings')->group('ad_id')->column('COUNT(*)', 'ad_id');
        foreach ($rows as &$r) {
            $r['slot_list'] = array_filter(array_map('trim', explode(',', (string) $r['slots'])));
            $r['bind_count'] = (int) ($counts[$r['id']] ?? 0);
        }
        unset($r);

        return view('admin/ads', [
            'rows'     => $rows,
            'slotOpts' => ad_slot_options(),
            'menu'     => 'ads',
        ]);
    }

    /** 保存广告（新增 / 编辑） */
    public function adSave()
    {
        $id     = (int) $this->request->post('id');
        $slots  = (array) $this->request->post('slots', []);
        $slots  = array_values(array_intersect($slots, array_keys(ad_slot_options())));
        $data   = [
            'title'       => mb_substr(trim((string) $this->request->post('title', '')), 0, 120),
            'image'       => trim((string) $this->request->post('image', '')),
            'link'        => trim((string) $this->request->post('link', '')),
            'description' => mb_substr(trim((string) $this->request->post('description', '')), 0, 500),
            'kind'        => $this->request->post('kind') === 'text' ? 'text' : 'image',
            'content'     => trim((string) $this->request->post('content', '')),
            'tag'         => mb_substr(trim((string) $this->request->post('tag', '广告')), 0, 20),
            'bg_color'    => (function () {
                $c = strtolower(trim((string) $this->request->post('bg_color', '')));
                return preg_match('/^#[0-9a-f]{3,8}$/', $c) ? $c : '';
            })(),
            'slots'       => implode(',', $slots),
            'type'        => (int) $this->request->post('type', 0) === 1 ? 1 : 0,
            'status'      => (int) $this->request->post('status', 1) ? 1 : 0,
            'sort'        => (int) $this->request->post('sort', 0),
            'updated_at'  => date('Y-m-d H:i:s'),
        ];

        if ($id > 0) {
            Db::name('ads')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = date('Y-m-d H:i:s');
            Db::name('ads')->insert($data);
        }

        return redirect('/admin/ads')->with('success', '广告已保存');
    }

    /** 启用 / 停用 */
    public function adToggle()
    {
        $id  = (int) $this->request->post('id');
        $row = Db::name('ads')->where('id', $id)->find();
        if ($row) {
            Db::name('ads')->where('id', $id)->update(['status' => $row['status'] ? 0 : 1]);
        }

        return redirect('/admin/ads')->with('success', '状态已切换');
    }

    /** 删除广告及其绑定 */
    public function adDelete()
    {
        $id = (int) $this->request->post('id');
        Db::name('ads')->where('id', $id)->delete();
        Db::name('ad_bindings')->where('ad_id', $id)->delete();

        return redirect('/admin/ads')->with('success', '已删除');
    }

    /** 一键分配：把全部正常用户平均分配到启用的定向广告（水军账号忽略） */
    public function adRebalance()
    {
        $res = ad_rebalance();
        if (empty($res['ads'])) {
            return redirect('/admin/ads')->with('error', '还没有启用的定向广告，先新增或启用一条定向广告再分配');
        }
        if (empty($res['users'])) {
            return redirect('/admin/ads')->with('error', '没有可参与分配的正常用户');
        }

        $msg = '已把 ' . $res['users'] . ' 位正常用户平均分配到 ' . $res['ads'] . ' 条定向广告（水军账号已忽略）';
        return redirect('/admin/ads')->with('success', $msg);
    }

    /** 新年专题：横栏、倒计时、待接收弹窗与 3D 祝福内容 */
    public function newYear()
    {
        $cfg = NewYearService::config();
        $cfg['target_input'] = str_replace(' ', 'T', (string) $cfg['target']);

        return view('admin/newyear', [
            'cfg'  => $cfg,
            'menu' => 'newyear',
        ]);
    }

    public function newYearSave()
    {
        try {
            NewYearService::save($this->request->post());
            return redirect('/admin/newyear')->with('success', '新年专题配置已保存');
        } catch (\Throwable $e) {
            return redirect('/admin/newyear')->with('error', $e->getMessage());
        }
    }

    public function newYearPreview()
    {
        $cfg = NewYearService::preview($this->request->post());
        $path = public_path() . 'assets/newyear/greeting.html';
        if (!is_file($path)) {
            throw new \think\exception\HttpException(404, '祝福页面不存在');
        }

        $html = (string) file_get_contents($path);
        $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $marker = '(function(){try{var m=location.search.match';
        if ($json === false || strpos($html, $marker) === false) {
            throw new \RuntimeException('祝福预览生成失败');
        }

        $html = str_replace(
            $marker,
            '(function(){window.__NY_CFG__=' . $json . ';try{var m=location.search.match',
            $html
        );

        return response($html)->contentType('text/html; charset=utf-8');
    }

    // ---------------- 角色 ----------------

    /** 权限清单（分组用于后台展示） */
    private function permCatalog(): array
    {
        return [
            '后台'   => ['admin.access' => '进入管理后台'],
            '论坛主题' => [
                'forum.topic.pin'    => '置顶 / 取消置顶',
                'forum.topic.lock'   => '锁定 / 解锁',
                'forum.topic.rename' => '重命名、编辑标签',
                'forum.topic.move'   => '移动版块',
                'forum.topic.delete' => '删除任意主题',
                'forum.topic.tag'    => '发帖时可自定义标签',
            ],
            '论坛回复' => [
                'forum.reply.edit'   => '编辑任意回复',
                'forum.reply.hide'   => '隐藏 / 恢复回复',
                'forum.reply.delete' => '删除任意回复',
            ],
            '博客'   => [
                'article.edit_any'   => '编辑任意文章',
                'article.delete_any' => '删除任意文章',
                'comment.delete'     => '删除评论',
            ],
            '用户'   => [
                'user.manage'       => '管理用户',
                'user.edit_account' => '修改用户的用户名 / 邮箱',
            ],
            '发布身份' => [
                'post.as_other' => '以绑定的账号发帖 / 回帖 / 发文',
            ],
            '附件库' => [
                'media.view_all' => '查看全部管理员附件库',
            ],
        ];
    }

    public function roles()
    {
        $list = Db::name('roles')->order('sort asc,id asc')->select()->toArray();
        foreach ($list as &$r) {
            $r['perms'] = json_decode((string) $r['perms'], true) ?: [];
            $r['count'] = Db::name('users')->where('role_id', $r['id'])->count();
            $r['color'] = $r['color'] ?: role_default_color((int) $r['id']);
        }
        unset($r);

        return view('admin/roles', [
            'list'    => $list,
            'catalog' => $this->permCatalog(),
            'menu'    => 'roles',
        ]);
    }

    public function roleSave()
    {
        $id = (int) $this->request->post('id');
        if (!Db::name('roles')->where('id', $id)->find()) {
            return redirect(back_url())->with('error', '角色不存在');
        }

        // 颜色：任何角色（含管理员）都可改
        $color = role_color_normalize((string) $this->request->post('color', ''));
        if ($color !== '') {
            Db::name('roles')->where('id', $id)->update(['color' => $color]);
        }

        if ($id === 1) {
            return redirect(back_url())->with('success', '角色颜色已保存');
        }

        $name  = trim((string) $this->request->post('name', ''));
        $perms = (array) $this->request->post('perms', []);
        $all   = [];
        foreach ($this->permCatalog() as $group) {
            foreach ($group as $key => $label) {
                $all[] = $key;
            }
        }
        $perms = array_values(array_intersect($perms, $all));

        Db::name('roles')->where('id', $id)->update([
            'name'     => $name !== '' ? mb_substr($name, 0, 20) : '未命名角色',
            'perms'    => json_encode($perms, JSON_UNESCAPED_UNICODE),
            'is_admin' => in_array('admin.access', $perms, true) ? 1 : 0,
        ]);

        return redirect(back_url())->with('success', '角色已保存');
    }

    public function roleAdd()
    {
        $name = trim((string) $this->request->post('name', ''));
        if ($name === '') {
            return redirect(back_url())->with('error', '角色名不能为空');
        }
        $slug = 'role' . bin2hex(random_bytes(3));
        $color = role_color_normalize((string) $this->request->post('color', ''));
        Db::name('roles')->insert([
            'name'       => mb_substr($name, 0, 20),
            'color'      => $color !== '' ? $color : '#8c8f94',
            'slug'       => $slug,
            'is_admin'   => 0,
            'perms'      => '[]',
            'sort'       => (int) Db::name('roles')->max('sort') + 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return redirect(back_url())->with('success', '角色已添加');
    }

    public function roleDelete()
    {
        $id = (int) $this->request->post('id');
        if ($id <= 3) {
            return redirect(back_url())->with('error', '内置角色不可删除');
        }
        Db::name('roles')->where('id', $id)->delete();
        Db::name('users')->where('role_id', $id)->update(['role_id' => 3, 'role' => 'user']);

        return redirect(back_url())->with('success', '角色已删除，原用户转为普通用户');
    }

    // ---------------- 发布身份（马甲绑定） ----------------

    /** 可配置的主账号（具备后台权限的角色下的用户） */
    private function identityOwners(): array
    {
        $roleIds = Db::name('roles')->where('is_admin', 1)->column('id');
        if (!$roleIds) {
            $roleIds = [1];
        }

        return Db::name('users')->whereIn('role_id', $roleIds)
            ->field('id,nickname,username,role_id')
            ->order('id asc')->select()->toArray();
    }

    public function identities()
    {
        $me     = current_user();
        $isRoot = (int) $me['role_id'] === 1;
        $owners = $this->identityOwners();

        $ownerId = (int) $this->request->param('owner', 0);
        if (!$isRoot) {
            $ownerId = (int) $me['id'];
        }
        if (!$ownerId) {
            $ownerId = (int) ($owners[0]['id'] ?? $me['id']);
        }

        $list = Db::name('post_identities')->alias('pi')
            ->join('users u', 'u.id = pi.user_id')
            ->where('pi.owner_id', $ownerId)
            ->field('pi.id,pi.created_at,u.id as user_id,u.nickname,u.username,u.email,u.role_id')
            ->order('pi.id asc')->select()->toArray();

        $owner = Db::name('users')->where('id', $ownerId)->find();

        return view('admin/identities', [
            'owners'  => $owners,
            'ownerId' => $ownerId,
            'owner'   => $owner,
            'isRoot'  => $isRoot,
            'list'    => $list,
            'menu'    => 'identities',
        ]);
    }

    public function identityAdd()
    {
        $me     = current_user();
        $isRoot = (int) $me['role_id'] === 1;

        $ownerId = (int) $this->request->post('owner_id', 0);
        if (!$isRoot) {
            $ownerId = (int) $me['id'];
        }
        if (!$ownerId || !Db::name('users')->where('id', $ownerId)->find()) {
            return redirect(back_url('/admin/identities'))->with('error', '主账号不存在');
        }

        $kw = trim((string) $this->request->post('account', ''));
        if ($kw === '') {
            return redirect(back_url('/admin/identities'))->with('error', '请输入要绑定的账号');
        }
        $target = Db::name('users')
            ->where('username', $kw)->whereOr('nickname', $kw)
            ->find();
        if (!$target) {
            $target = Db::name('users')->whereLike('username', $kw . '%')->find();
        }
        if (!$target) {
            return redirect(back_url('/admin/identities'))->with('error', '没有找到这个账号');
        }
        if ((int) $target['id'] === $ownerId) {
            return redirect(back_url('/admin/identities'))->with('error', '不能绑定主账号自己');
        }
        $exists = Db::name('post_identities')->where('owner_id', $ownerId)->where('user_id', $target['id'])->find();
        if ($exists) {
            return redirect(back_url('/admin/identities'))->with('error', '该账号已绑定');
        }

        // 必须用被绑定账号自己的登录密码验证，密码不对不绑定
        $pwd = (string) $this->request->post('password', '');
        if ($pwd === '') {
            return redirect(back_url('/admin/identities'))->with('error', '请输入「' . $target['nickname'] . '」的登录密码');
        }
        if (!pwd_verify($pwd, (string) $target['password'])) {
            return redirect(back_url('/admin/identities'))->with('error', '密码不正确，无法绑定「' . $target['nickname'] . '」');
        }

        Db::name('post_identities')->insert([
            'owner_id'   => $ownerId,
            'user_id'    => (int) $target['id'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return redirect('/admin/identities?owner=' . $ownerId)->with('success', '已绑定「' . $target['nickname'] . '」');
    }

    public function identityDelete()
    {
        $me     = current_user();
        $isRoot = (int) $me['role_id'] === 1;

        $id  = (int) $this->request->post('id');
        $row = Db::name('post_identities')->where('id', $id)->find();
        if (!$row) {
            return redirect(back_url('/admin/identities'))->with('error', '绑定不存在');
        }
        if (!$isRoot && (int) $row['owner_id'] !== (int) $me['id']) {
            return redirect(back_url('/admin/identities'))->with('error', '只能解除自己名下的绑定');
        }
        Db::name('post_identities')->where('id', $id)->delete();

        return redirect('/admin/identities?owner=' . $row['owner_id'])->with('success', '已解除绑定');
    }

    // ---------------- 顶部导航菜单 ----------------

    /** 导航菜单管理 */
    public function navs()
    {
        $list = Db::name('navs')->order('sort asc,id asc')->select()->toArray();

        return view('admin/navs', [
            'list'  => $list,
            'icons' => [
                '', 'home', 'dashboard', 'user', 'users', 'login', 'logout', 'settings', 'search', 'grid',
                'male', 'female', 'gender', 'heart', 'smile', 'medical', 'flask', 'leaf', 'seedling',
                'link', 'chat', 'forum', 'reply', 'bell', 'mail',
                'book', 'bookmark', 'file', 'list', 'tag', 'star', 'fire', 'thumb',
                'compass', 'globe', 'pin', 'calendar', 'clock', 'award', 'shield', 'lock', 'key',
                'image', 'camera', 'video', 'music', 'code', 'chart', 'layers', 'rocket', 'bulb',
                'gift', 'flag', 'coffee', 'moon', 'sun', 'zap', 'share', 'download', 'upload', 'trash', 'filter', 'cloud',
                'edit', 'plus', 'minus', 'refresh', 'check', 'help', 'eye',
            ],
            'roles' => ['all' => '所有人', 'guest' => '仅游客', 'user' => '仅登录用户', 'admin' => '仅管理员'],
            'menu'  => 'navs',
        ]);
    }

    /** 菜单链接选择器：列出站内可选的分类 / 文章 / 帖子标签 / 帖子 / 版块 */
    public function navPicker()
    {
        $type = (string) $this->request->param('type', 'cat');
        $kw   = trim((string) $this->request->param('kw', ''));
        $out  = [];

        if ($type === 'cat') {
            $q = Db::name('categories')->order('sort asc,id asc');
            if ($kw !== '') {
                $q->whereLike('name', '%' . $kw . '%');
            }
            foreach ($q->field('id,name,slug')->limit(200)->select()->toArray() as $r) {
                $out[] = ['title' => (string) $r['name'], 'sub' => '文章分类', 'url' => '/archives/category/' . $r['slug']];
            }
        } elseif ($type === 'article') {
            $q = Db::name('articles')->where('status', 1)->order('id desc');
            if ($kw !== '') {
                $q->whereLike('title', '%' . $kw . '%');
            }
            foreach ($q->field('id,title,created_at')->limit(100)->select()->toArray() as $r) {
                $out[] = ['title' => (string) $r['title'], 'sub' => '文章 #' . $r['id'] . ' · ' . substr((string) $r['created_at'], 0, 10), 'url' => '/archives/' . $r['id']];
            }
        } elseif ($type === 'tag') {
            $q = Db::name('tags')->order('id desc');
            if ($kw !== '') {
                $q->whereLike('name', '%' . $kw . '%');
            }
            foreach ($q->field('id,name')->limit(200)->select()->toArray() as $r) {
                $out[] = ['title' => '#' . $r['name'], 'sub' => '文章标签', 'url' => '/tag/' . rawurlencode((string) $r['name'])];
            }
        } elseif ($type === 'ftag') {
            // 帖子标签（论坛里用的话题标签）
            $q = Db::name('topics')->where('status', 1)->where('tags', '<>', '')->order('id desc');
            if ($kw !== '') {
                $q->whereLike('tags', '%' . $kw . '%');
            }
            $seen = [];
            foreach ($q->field('tags')->limit(400)->select()->toArray() as $r) {
                foreach (preg_split('/[,，\s]+/u', (string) $r['tags']) as $t) {
                    $t = trim($t);
                    if ($t === '' || isset($seen[$t])) {
                        continue;
                    }
                    $seen[$t] = 1;
                    $out[] = ['title' => '#' . $t, 'sub' => '帖子标签', 'url' => '/d/' . rawurlencode($t)];
                }
            }
            $out = array_slice($out, 0, 200);
        } elseif ($type === 'topic') {
            $q = Db::name('topics')->where('status', 1)->order('id desc');
            if ($kw !== '') {
                $q->whereLike('title', '%' . $kw . '%');
            }
            foreach ($q->field('id,title,created_at')->limit(50)->select()->toArray() as $r) {
                $out[] = ['title' => (string) $r['title'], 'sub' => '帖子 #' . $r['id'] . ' · ' . substr((string) $r['created_at'], 0, 10), 'url' => '/d/' . $r['id']];
            }
        } elseif ($type === 'board') {
            $q = Db::name('boards')->order('sort asc,id asc');
            if ($kw !== '') {
                $q->whereLike('name', '%' . $kw . '%');
            }
            foreach ($q->field('id,name,slug')->limit(100)->select()->toArray() as $r) {
                $out[] = ['title' => (string) $r['name'], 'sub' => '论坛版块', 'url' => '/d/' . $r['slug']];
            }
        } elseif ($type === 'page') {
            $fixed = [
                ['首页', '/'], ['全部文章', '/archives'], ['关于我们', '/about'],
                ['探索论坛', '/d'], ['论坛标签', '/d/tags'], ['我的关注', '/d/following'],
                ['个人中心', '/user'], ['登录', '/login'], ['注册', '/register'], ['找回密码', '/forgot'],
                ['网站地图', '/sitemap'],
            ];
            foreach ($fixed as $f) {
                if ($kw !== '' && mb_stripos($f[0], $kw) === false) {
                    continue;
                }
                $out[] = ['title' => $f[0], 'sub' => '站内页面', 'url' => $f[1]];
            }
        }

        return json(['code' => 0, 'data' => $out]);
    }

    public function navSave()
    {
        $id   = (int) $this->request->post('id');
        $name = trim((string) $this->request->post('name'));
        $url  = trim((string) $this->request->post('url'));
        $ajax = $this->request->isAjax();
        if ($id <= 0 || $name === '' || $url === '') {
            if ($ajax) {
                return json(['code' => 1, 'msg' => '名称和链接不能为空']);
            }
            return redirect(back_url())->with('error', '名称和链接不能为空');
        }
        if (!preg_match('#^(https?://|/)#i', $url)) {
            $url = '/' . ltrim($url, '/');
        }
        $role = (string) $this->request->post('role', 'all');
        $role = in_array($role, ['all', 'guest', 'user', 'admin'], true) ? $role : 'all';

        $topShow = (int) $this->request->post('top_show', 0) ? 1 : 0;
        if ($topShow) {
            // 顶部入口只保留一个
            Db::name('navs')->where('top_show', 1)->where('id', '<>', $id)->update(['top_show' => 0]);
        }

        Db::name('navs')->where('id', $id)->update([
            'name'     => mb_substr($name, 0, 30),
            'url'      => $url,
            'icon'     => (string) $this->request->post('icon', ''),
            'target'   => $this->request->post('target') === '_blank' ? '_blank' : '_self',
            'role'     => $role,
            'status'   => (int) $this->request->post('status', 1) ? 1 : 0,
            'top_show' => $topShow,
        ]);

        if ($ajax) {
            return json(['code' => 0, 'msg' => '已保存', 'data' => ['name' => mb_substr($name, 0, 30), 'url' => $url]]);
        }
        return redirect(back_url())->with('success', '导航已保存');
    }

    public function navAdd()
    {
        $max = (int) Db::name('navs')->max('sort');
        Db::name('navs')->insert([
            'name'       => '新菜单项',
            'url'        => '/',
            'icon'       => '',
            'target'     => '_self',
            'role'       => 'all',
            'sort'       => $max + 1,
            'status'     => 1,
            'top_show'   => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return redirect(back_url())->with('success', '已添加导航项');
    }

    public function navDelete()
    {
        $id = (int) $this->request->post('id');
        Db::name('navs')->where('id', $id)->delete();

        if ($this->request->isAjax()) {
            return json(['code' => 0, 'msg' => '已删除']);
        }
        return redirect(back_url())->with('success', '已删除');
    }

    public function navToggle()
    {
        $id  = (int) $this->request->post('id');
        $row = Db::name('navs')->where('id', $id)->find();
        if ($row) {
            Db::name('navs')->where('id', $id)->update(['status' => $row['status'] ? 0 : 1]);
        }

        return json(['code' => 0]);
    }

    /** 导航排序（拖拽/上下移提交 id 顺序） */
    public function navMove()
    {
        $ids = array_filter(array_map('intval', explode(',', (string) $this->request->post('ids', ''))));
        $i   = 0;
        foreach ($ids as $id) {
            $i++;
            Db::name('navs')->where('id', $id)->update(['sort' => $i]);
        }

        return json(['code' => 0]);
    }

    /* ---------------- 网站统计 ---------------- */

    /** 统计概览页 */
    public function stat()
    {
        $from = (string) $this->request->param('from', date('Y-m-d'));
        $to   = (string) $this->request->param('to', date('Y-m-d'));

        // 打开报表时把「今天」补聚合一次，避免没配定时任务时今天一直显示 0
        $today = date('Y-m-d');
        if ($from <= $today && $to >= $today) {
            try {
                StatService::aggregate($today);
            } catch (\Throwable $e) {
            }
        }

        $rep  = StatService::report($from, $to);
        $isToday = ($from === $today && $to === $today);

        // 每块明细列表的分页信息（翻页走 AJAX，不写地址参数）
        $pager = [];
        foreach ($rep['meta'] as $k => $m) {
            $pager[$k] = [
                'total' => (int) $m['total'],
                'page'  => 1,
                'last'  => (int) $m['last'],
            ];
        }

        $latest = StatService::latestVisits(30);
        foreach ($latest as &$v) {
            $v['source_label'] = StatService::sourceLabel((string) ($v['source'] ?? ''));
            $v['device_label'] = StatService::deviceLabel((string) ($v['device'] ?? ''));
            $v['region_label'] = (string) (($v['province'] ?? '') !== '' ? $v['province'] : '未知');
        }
        unset($v);

        return view('admin/stat', [
            'rep'      => $rep,
            'pager'    => $pager,
            'latest'   => $latest,
            'realtime' => StatService::realtimeVisitors(5, 30),
            'isToday'  => $isToday,
            'refreshSec' => max(0, min(3600, (int) setting('stat_refresh_sec', '10'))),
            'menu'     => 'stat',
        ]);
    }

    /** 实时访客（报表页每 10 秒拉一次，不刷新页面） */
    public function statRealtime()
    {
        $minutes = max(1, min(60, (int) $this->request->param('minutes', 5)));
        $data = StatService::realtimeVisitors($minutes, 30);
        return json(['code' => 0, 'data' => $data, 'ts' => date('H:i:s')]);
    }

    /** 统计报表各列表明细的页码参数 */
    private function statPageReq(): array
    {
        $out = [];
        foreach (['source', 'pages', 'entries', 'events', 'regions'] as $k) {
            $out[$k] = max(1, (int) $this->request->param('p_' . $k, 1));
        }
        return $out;
    }

    /** 统计图表数据（JSON） */
    public function statData()
    {
        $from = (string) $this->request->param('from', date('Y-m-d'));
        $to   = (string) $this->request->param('to', date('Y-m-d'));
        return json(array_merge(['code' => 0], StatService::report($from, $to, $this->statPageReq())));
    }

    /** 手动补聚合（服务器没配定时任务时用） */
    public function statAggregate()
    {
        $days = (int) $this->request->post('days', 2);
        $days = max(1, min(90, $days));
        $done = StatService::aggregateRecent($days);
        $pruned = StatService::prune();
        return json([
            'code'   => 0,
            'msg'    => '已聚合 ' . $days . ' 天' . ($pruned > 0 ? '，清理过期明细 ' . $pruned . ' 条' : ''),
            'data'   => $done,
            'pruned' => $pruned,
        ]);
    }
}