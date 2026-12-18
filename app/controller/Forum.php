<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

class Forum extends BaseController
{
    /** 论坛首页 / 版块列表 */
    public function index(string $board = '', string $tag = '')
    {
        $page  = max(1, (int) $this->request->param('page', 1));
        $sort  = (string) $this->request->param('sort', 'latest');
        $kw    = trim((string) $this->request->param('kw', ''));
        $per   = 15;
        $me    = current_user();
        // 「我的关注」和首页共用一套列表页，只是数据源换成关注的主题
        $following = $this->request->param('following') || trim($this->request->pathinfo(), '/') === 'd/following';
        if ($following) {
            $this->needLogin();
        }

        $boardRow = null;
        // 标签页也走这套列表：/d/{slug}
        $tagSlug = trim((string) ($tag !== '' ? $tag : $this->request->param('tag', '')));
        $activeTag = null;
        if (!$following && $tagSlug !== '') {
            $activeTag = Db::name('tags')->where('slug', $tagSlug)->find();
            if (!$activeTag) {
                abort(404, '标签不存在');
            }
        } elseif (!$following && $board !== '') {
            // 兼容老链接 /d/{slug}：先当标签找，找不到再当版块
            $activeTag = Db::name('tags')->where('slug', $board)->find();
            if (!$activeTag) {
                $boardRow = Db::name('boards')->where('slug', $board)->find();
                if (!$boardRow) {
                    abort(404, '标签不存在');
                }
            }
        }

        $query    = Db::name('topics')->alias('t')
            ->leftJoin('users u', 'u.id = t.user_id')
            ->leftJoin('users r', 'r.id = t.last_reply_uid')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.*,u.nickname,u.username,u.avatar,b.name as board_name,b.slug as board_slug,b.color as board_color,r.nickname as last_reply_name');

        // 被隐藏（举报处理 / 管理员删除）的主题只给管理员看，列表里要能区分出来
        $adminView = can_see_hidden($me);
        if ($adminView) {
            $query->whereIn('t.status', [0, 1]);
        } else {
            $query->where('t.status', 1);
        }
        // 置顶查询的基底：只带可见性与关联字段，不带版块/标签/关注筛选
        $pinBase = (clone $query);

        // 「不在首页显示」的版块：只在版块页露出，首页列表与侧栏都不出现
        $hiddenBoards = Db::name('boards')->where('hide_home', 1)->column('id');
        if ($following) {
            $fIds = Db::name('topic_follows')->where('user_id', $me['id'])->column('topic_id');
            $query->whereIn('t.id', $fIds ?: [0]);
        } elseif ($activeTag) {
            $ids = Db::name('topic_tags')->where('tag_id', $activeTag['id'])->column('topic_id') ?: [0];
            $query->whereIn('t.id', $ids);
        } elseif ($boardRow) {
            $query->where('t.board_id', $boardRow['id']);
        } elseif ($hiddenBoards) {
            $query->whereNotIn('t.board_id', $hiddenBoards);
        }
        $onHome = $board === '' && !$following && !$activeTag;

        if ($kw !== '') {
            $query->where('t.title', 'like', '%' . $kw . '%');
        }

        $total = (clone $query)->count();
        $order = match ($sort) {
            'hot'  => 't.replies desc,t.views desc',
            'new'  => 't.created_at desc,t.id desc',
            'old'  => 't.created_at asc,t.id asc',
            default => 't.last_reply_at desc,t.id desc',
        };

        // 置顶主题：始终固定在列表顶部，不参与翻页
        // pin_scope=2 全站置顶：任何列表（首页/版块/标签/关注）都显示在顶部
        // pin_scope=1 仅在本版块/标签内置顶：只在它所属的版块页、标签页显示；「全部主题」和关注列表不置顶
        $pinned = [];
        $pinIds = [0];
        if ($sort === 'latest') {
            $globalPins = (clone $pinBase)->where('t.is_top', 1)->where('t.pin_scope', 2)
                ->order('t.last_reply_at desc,t.id desc')->select()->toArray();
            // 首页不显示勾了「不在首页显示」的版块里的帖子
            if ($onHome && $hiddenBoards && $globalPins) {
                $globalPins = array_values(array_filter($globalPins, function ($row) use ($hiddenBoards) {
                    return !in_array((int) $row['board_id'], array_map('intval', $hiddenBoards), true);
                }));
            }
            $localPins = [];
            if ($activeTag) {
                $tagTopicIds = Db::name('topic_tags')->where('tag_id', $activeTag['id'])->column('topic_id') ?: [0];
                $localPins = (clone $pinBase)->where('t.is_top', 1)->where('t.pin_scope', 1)
                    ->whereIn('t.id', $tagTopicIds)
                    ->order('t.last_reply_at desc,t.id desc')->select()->toArray();
            } elseif ($boardRow) {
                $localPins = (clone $pinBase)->where('t.is_top', 1)->where('t.pin_scope', 1)
                    ->where('t.board_id', $boardRow['id'])
                    ->order('t.last_reply_at desc,t.id desc')->select()->toArray();
            }
            $pinned = array_merge($globalPins, $localPins);
            if ($pinned) {
                foreach ($pinned as &$__p) {
                    $__p['is_hidden'] = (int) ($__p['status'] ?? 1) !== 1;
                }
                unset($__p);
                $pinIds = array_map('intval', array_column($pinned, 'id'));
                $query->whereNotIn('t.id', $pinIds);
                $total = (clone $query)->count();
            }
        }

        $topics = $query->order($order)->page($page, $per)->select()->toArray();

        // 标记隐藏内容，模板据此加底色和「已被处理」角标
        foreach ($topics as &$__t) {
            $__t['is_hidden'] = (int) ($__t['status'] ?? 1) !== 1;
        }
        unset($__t);

        // 当前用户在每个主题里还有多少条没看的回帖（列表上显示成「新」角标）
        if ($me) {
            $um = topic_unread_map((int) $me['id'], array_merge(array_column($topics, 'id'), array_column($pinned, 'id')));
            foreach ($topics as &$tt) {
                $tt['unread'] = (int) ($um[(int) $tt['id']] ?? 0);
            }
            unset($tt);
            foreach ($pinned as &$pp) {
                $pp['unread'] = (int) ($um[(int) $pp['id']] ?? 0);
            }
            unset($pp);
        }

        $latestReplies = Db::name('replies')->alias('r')
            ->leftJoin('users u', 'u.id = r.user_id')
            ->leftJoin('topics t', 't.id = r.topic_id')
            ->field('r.*,u.nickname,u.avatar,t.title as topic_title')
            ->where('r.status', 1)->where('t.status', 1)
            ->when($onHome && $hiddenBoards, fn($q) => $q->whereNotIn('t.board_id', $hiddenBoards))
            ->order('r.id desc')->limit(6)->select()->toArray();

        $hotTopics = Db::name('topics')->where('status', 1)
            ->when($onHome && $hiddenBoards, fn($q) => $q->whereNotIn('board_id', $hiddenBoards))
            ->order('replies desc,views desc')->limit(6)->select()->toArray();

        $newTopics = Db::name('topics')->where('status', 1)
            ->when($onHome && $hiddenBoards, fn($q) => $q->whereNotIn('board_id', $hiddenBoards))
            ->order('created_at desc,id desc')->limit(6)->select()->toArray();

        $stats = [
            'users'   => Db::name('users')->where('status', 1)->count(),
            'topics'  => Db::name('topics')->where('status', 1)->count(),
            'replies' => Db::name('replies')->where('status', 1)->count(),
        ];
        $latestUser = Db::name('users')->where('status', 1)->order('id desc')->find();

        $qs = [];
        if ($sort !== 'latest') {
            $qs[] = 'sort=' . $sort;
        }
        if ($kw !== '') {
            $qs[] = 'kw=' . urlencode($kw);
        }
        $pagerBase = $following
            ? '/d/following'
            : ($activeTag
                ? '/d/' . $activeTag['slug']
                : ('/d' . ($boardRow ? '/t/' . $boardRow['slug'] : '')));
        $pagerBase .= $qs ? '?' . implode('&', $qs) : '';
        $moreUrl   = $pagerBase . ($qs ? '&' : '?') . 'page=' . ($page + 1);

        // 「加载更多」/「刷新」：只回传主题行
        if ($this->request->param('_partial')) {
            $html = '';
            if ($page === 1 && $sort === 'latest' && $pinned) {
                $html .= '<div class="pin-group">'
                    . \think\facade\View::fetch('forum/_topic_rows', ['topics' => $pinned])
                    . '</div>';
            }
            $html .= \think\facade\View::fetch('forum/_topic_rows', ['topics' => $topics]);
            return json([
                'html'    => $html,
                'hasMore' => $page * $per < $total + count($pinned),
            ]);
        }

        $pageTitle = $kw !== '' ? '搜索：' . $kw : ($following ? '我的关注' : ($activeTag ? '#' . $activeTag['name'] : ($boardRow ? $boardRow['name'] : '全部主题')));
        // 标签页优先用后台给标签填的 SEO 关键词与描述
        $seoDesc     = trim((string) ($activeTag['meta_desc'] ?? ''));
        $seoKeywords = trim((string) ($activeTag['meta_keywords'] ?? ''));
        if ($seoDesc === '') {
            $seoDesc = seo_desc(
                setting('site_name', '探索者笔记') . '论坛，' . $pageTitle . '（共 ' . $total . ' 个主题）',
                ['这里是站内公开讨论区，可以提问、分享经验、查看他人回复；发帖支持富文本与图片上传',
                    '帖子按最新回复排序，也可切换到最新发布浏览'],
                95
            );
        }

        return view('forum/index', [
            'seoDesc'       => $seoDesc,
            'seoKeywords'   => $seoKeywords,
            'topics'        => $topics,
            'pinned'        => $pinned,
            'boards'        => $this->boardsWithCount(),
            'sideTags'      => $this->tagsWithCount(),
            'identities'    => identity_options(),
            'boardRow'      => $boardRow,
            'activeTag'     => $activeTag,
            'sort'          => $sort,
            'moreUrl'       => $moreUrl,
            'sortStyle'     => setting('forum_sort_style', 'tabs') === 'select' ? 'select' : 'tabs',
            'unreadTotal'   => $me ? unread_notifications((int) $me['id']) : 0,
            'pager'         => pager($page, $total, $per, $pagerBase),
            'total'         => $total,
            'latestReplies' => $latestReplies,
            'hotTopics'     => $hotTopics,
            'newTopics'     => $newTopics,
            'stats'         => $stats,
            'latestUser'    => $latestUser,
            'active'        => 'forum',
            'kw'            => $kw,
            'following'     => $following,
            'listBase'      => $following
                ? '/d/following'
                : ($activeTag
                    ? '/d/' . $activeTag['slug']
                    : ('/d' . ($boardRow ? '/t/' . $boardRow['slug'] : ''))),
            'pageTitle'     => $pageTitle,
        ]);
    }

    /** 帖子详情 */
    public function topic($id)
    {
        $topic = Db::name('topics')->alias('t')
            ->leftJoin('users u', 'u.id = t.user_id')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.*,u.nickname,u.username,u.avatar,u.bio,u.role,b.name as board_name,b.slug as board_slug,b.color as board_color')
            ->where('t.id', (int) $id)->find();

        if (!$topic || (!(int) $topic['status'] && !can_see_hidden())) {
            abort(404, '主题不存在或已删除');
        }
        // 被举报处理过（status=0）的内容仅管理员可见，前台要打上明显标记
        $adminView = can_see_hidden();
        $topic['is_hidden'] = (int) $topic['status'] !== 1;

        if (view_should_count('topics', (int) $topic['id'])) {
            Db::name('topics')->where('id', $topic['id'])->inc('views')->update();
        }
        if ($viewer = current_user()) {
            recent_touch((int) $viewer['id'], (int) $topic['user_id'], 'visit');
            topic_mark_read((int) $viewer['id'], (int) $topic['id']);
        }

        // 正文字数与预计阅读时长
        $plain = preg_replace('/\s+/u', ' ', trim(strip_tags(render_content((string) $topic['content']))));
        $topic['chars']    = mb_strlen((string) $plain);
        $topic['read_min'] = max(1, (int) ceil($topic['chars'] / 400));

        $page  = max(1, (int) $this->request->param('page', 1));
        $per   = 20;
        $totalQ = Db::name('replies')->where('topic_id', $topic['id']);
        if ($adminView) {
            $totalQ->whereIn('status', [0, 1]);
        } else {
            $totalQ->where('status', 1);
        }
        $total = $totalQ->count();

        // 楼层树需要父子同页，回复数不多的主题一次性载入
        $allInOne = $total <= 300;

        $baseQuery = Db::name('replies')->alias('r')
            ->leftJoin('users u', 'u.id = r.user_id')
            ->field('r.*,u.nickname,u.username,u.avatar,u.role')
            ->where('r.topic_id', $topic['id']);
        if ($adminView) {
            $baseQuery->whereIn('r.status', [0, 1]);
        } else {
            $baseQuery->where('r.status', 1);
        }

        $rawReplies = $allInOne
            ? $baseQuery->order('r.id asc')->select()->toArray()
            : $baseQuery->order('r.id asc')->page($page, $per)->select()->toArray();

        // 父楼层昵称（同页取不到的单独查）
        $parentIds = array_values(array_unique(array_filter(array_map(fn($r) => (int) $r['parent_id'], $rawReplies))));
        $parentMap = [];
        if ($parentIds) {
            foreach (Db::name('replies')->alias('r')->leftJoin('users u', 'u.id = r.user_id')
                         ->field('r.id,u.nickname')->whereIn('r.id', $parentIds)->select()->toArray() as $p) {
                $parentMap[(int) $p['id']] = (string) $p['nickname'];
            }
        }

        foreach ($rawReplies as &$rr) {
            $pid = (int) $rr['parent_id'];
            $rr['parent_nick'] = $pid && isset($parentMap[$pid]) ? $parentMap[$pid] : '';
            // 正文里已经带了 @某人（旧站迁移数据），就不再重复显示一行
            $plain = ltrim(strip_tags((string) $rr['content']));
            $rr['has_mention'] = strpos($plain, '@') === 0 ? 1 : 0;
            $rr['depth']       = 0;
            // 被举报处理过的回复：只有管理员看得到，前台要标出来
            $rr['is_hidden']   = (int) ($rr['status'] ?? 1) !== 1;
        }
        unset($rr);

        // 按 parent_id 组装成树，再拍平成带缩进层级的有序列表
        $idx = [];
        foreach ($rawReplies as $i => $r) {
            $idx[(int) $r['id']] = $i;
        }
        $children = [];
        $roots    = [];
        foreach ($rawReplies as $i => $r) {
            $pid = (int) $r['parent_id'];
            if ($pid && isset($idx[$pid]) && $idx[$pid] !== $i) {
                $children[$pid][] = $i;
            } else {
                $roots[] = $i;
            }
        }

        $maxDepth = (int) setting('reply_depth_max', '4');
        $maxDepth = $maxDepth > 0 ? $maxDepth : 4;
        $replies = [];
        $seen    = [];
        $walk    = function ($i, $depth) use (&$walk, &$replies, &$seen, $rawReplies, $children, $maxDepth) {
            if (isset($seen[$i])) {
                return;
            }
            $seen[$i] = 1;
            $row            = $rawReplies[$i];
            $row['depth']   = min($depth, $maxDepth - 1);
            $replies[]      = $row;
            $cid            = (int) $row['id'];
            if (!empty($children[$cid])) {
                foreach ($children[$cid] as $c) {
                    $walk($c, $depth + 1);
                }
            }
        };
        foreach ($roots as $i) {
            $walk($i, 0);
        }
        // 父子成环等异常情况兜底
        foreach (array_keys($rawReplies) as $i) {
            if (!isset($seen[$i])) {
                $walk($i, 0);
            }
        }

        // 引用关系（保留字段，兼容历史 quote_id）
        $quoteIds = array_values(array_filter(array_map(fn($r) => (int) $r['quote_id'], $replies)));
        $quotes   = [];
        if ($quoteIds) {
            $qRows = Db::name('replies')->alias('r')
                ->leftJoin('users u', 'u.id = r.user_id')
                ->field('r.id,r.content,r.user_id,r.created_at,u.nickname')
                ->whereIn('r.id', $quoteIds)->select()->toArray();
            foreach ($qRows as $q) {
                $quotes[(int) $q['id']] = $q;
            }
        }

        // 把被引用楼层的信息挂到回复上，便于模板直接渲染
        foreach ($replies as &$rr) {
            $rr['created_text'] = reply_time_text($rr['created_at'] ?? '');
            $qid = (int) $rr['quote_id'];
            $rr['quote_nick'] = '';
            $rr['quote_text'] = '';
            if ($qid && isset($quotes[$qid])) {
                $rr['quote_nick'] = $quotes[$qid]['nickname'] ?: '该用户';
                $rr['quote_text'] = excerpt_of((string) $quotes[$qid]['content'], 60);
            }
        }
        unset($rr);

        // 树状展示时楼层号按拍平后的顺序连续编号
        $floorBase = $allInOne ? 0 : ($page - 1) * $per;

        // 右侧栏用：互动数据 + 作者档案
        $me = current_user();
        $react = topic_react_stats((int) $topic['id'], $me ? (int) $me['id'] : 0);
        $author = [
            'topics'  => Db::name('topics')->where('user_id', $topic['user_id'])->where('status', 1)->count(),
            'replies' => Db::name('replies')->where('user_id', $topic['user_id'])->where('status', 1)->count(),
            'since'   => (string) Db::name('users')->where('id', $topic['user_id'])->value('created_at'),
        ];
        // 左侧返回按钮悬停时展开的「全部帖子」
        $sideTopics = Db::name('topics')->alias('t')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.id,t.title,t.replies,t.last_reply_at,b.name as board_name,b.color as board_color')
            ->where('t.status', 1)->order('t.last_reply_at desc,t.id desc')->limit(20)->select()->toArray();

        return view('forum/topic', [
            'topic'     => $topic,
            'replies'   => $replies,
            'quotes'    => $quotes,
            'floorBase' => $floorBase,
            'pager'     => $allInOne ? '' : pager($page, $total, $per, '/d/' . $topic['id']),
            'react'     => $react,
            'author'    => $author,
            'sideTopics' => $sideTopics,
            'identities' => identity_options(),
            'active'    => 'forum',
        ]);
    }

    /** 主题互动：点赞 / 不喜欢 / 收藏（再点一次取消） */
    public function react($id = 0)
    {
        $this->needLogin();
        $me  = current_user();
        $id  = (int) $id;
        $kind = (string) $this->request->post('kind', 'like');
        $topic = Db::name('topics')->where('id', $id)->field('id,user_id,status')->find();
        if (!$topic) {
            return json(['code' => 1, 'msg' => '主题不存在']);
        }
        topic_react_ensure();
        if ($kind === 'fav') {
            $has = Db::name('forum_topic_favs')->where('topic_id', $id)->where('user_id', $me['id'])->find();
            if ($has) {
                Db::name('forum_topic_favs')->where('id', $has['id'])->delete();
                $msg = '已取消收藏';
            } else {
                Db::name('forum_topic_favs')->insert([
                    'topic_id' => $id, 'user_id' => $me['id'], 'created_at' => date('Y-m-d H:i:s'),
                ]);
                $msg = '已收藏';
            }
        } else {
            $k = $kind === 'dislike' ? 2 : 1;
            $has = Db::name('forum_topic_reacts')->where('topic_id', $id)->where('user_id', $me['id'])->find();
            if ($has && (int) $has['kind'] === $k) {
                Db::name('forum_topic_reacts')->where('id', $has['id'])->delete();
                $msg = $k === 2 ? '已取消不喜欢' : '已取消点赞';
            } elseif ($has) {
                Db::name('forum_topic_reacts')->where('id', $has['id'])->update(['kind' => $k]);
                $msg = $k === 2 ? '已标记不喜欢' : '已点赞';
            } else {
                Db::name('forum_topic_reacts')->insert([
                    'topic_id' => $id, 'user_id' => $me['id'], 'kind' => $k,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                $msg = $k === 2 ? '已标记不喜欢' : '已点赞';
            }
        }
        $stats = topic_react_stats($id, (int) $me['id']);
        return json(['code' => 0, 'msg' => $msg, 'stats' => $stats]);
    }

    /** 发布主题页 */
    public function create()
    {
        $this->needLogin();

        return view('forum/create', [
            'boards'    => $this->tagsWithCount(),
            'boardId'   => (int) $this->request->param('board', 0),
            'identities' => identity_options(),
            'active'    => 'forum',
        ]);
    }

    /** 保存主题 */
    public function save()
    {
        $this->needLogin();
        $me = current_user();
        if (!email_ok($me)) {
            return $this->back('请先激活邮箱后再发帖');
        }

        $tagId   = (int) $this->request->post('primary_tag', 0);
        $title   = trim((string) $this->request->post('title'));
        $content = trim((string) $this->request->post('content'));
        // 二级标签只能勾选主标签下的子标签，不接受手写
        $subIds = $this->request->post('sub_tags/a', []);
        $needLogin = (int) $this->request->post('need_login', 0) ? 1 : 0;
        $content = render_content($content);

        // 版块已并入标签：发帖必须先选一个主标签
        $tagRow = $tagId > 0 ? Db::name('tags')->where('id', $tagId)->find() : null;
        if (!$tagRow) {
            return $this->back('请选择标签');
        }
        // 兼容旧字段：把主标签对应到同名版块（没有就留 0）
        $boardId = (int) Db::name('boards')->where('slug', $tagRow['slug'])->value('id');
        if (mb_strlen($title) < 4 || mb_strlen($title) > 90) {
            return $this->back('标题需在 4–90 字之间');
        }
        if (mb_strlen(trim(strip_tags($content))) < 10) {
            return $this->back('正文太短了，至少 10 个字');
        }

        $now = date('Y-m-d H:i:s');
        $as  = resolve_identity($this->request->post('as_user_id', 0), $me);
        $id  = Db::name('topics')->insertGetId([
            'board_id'       => $boardId,
            'user_id'        => $as['id'],
            'title'          => $title,
            'content'        => $content,
            'need_login'     => $needLogin,
            'views'          => 0,
            'replies'        => 0,
            'status'         => 1,
            'last_reply_at'  => $now,
            'last_reply_uid' => $as['id'],
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        $this->syncSubTags($id, (int) $tagRow['id'], $subIds);
        // 主标签一定要挂上
        if (!Db::name('topic_tags')->where('topic_id', $id)->where('tag_id', $tagRow['id'])->find()) {
            Db::name('topic_tags')->insert(['topic_id' => $id, 'tag_id' => $tagRow['id']]);
        }
        Db::name('users')->where('id', $as['id'])->inc('posts')->update();

        // @ 提及通知
        notify_mentions((int) $as['id'], $content, [
            'topic_id' => $id,
            'excerpt'  => mb_substr(trim(strip_tags($content)), 0, 100),
            'url'      => '/d/' . $id,
        ]);

        if ($this->request->isAjax()) {
            return json(['code' => 0, 'redirect' => '/d/' . $id, 'msg' => '发布成功']);
        }

        return redirect('/d/' . $id);
    }

    /** 回复主题 */
    public function reply()
    {
        $this->needLogin();
        $me = current_user();
        if (!email_ok($me)) {
            return $this->back('请先激活邮箱后再回帖');
        }

        $topicId = (int) $this->request->post('topic_id');
        $content = trim((string) $this->request->post('content'));
        $quoteId = (int) $this->request->post('quote_id', 0);
        // 回复某一层跟帖时挂到父楼层下，前台按树状缩进显示
        $parentId = (int) $this->request->post('parent_id', 0);
        $content = render_content($content);

        $topic = Db::name('topics')->where('id', $topicId)->find();
        if (!$topic) {
            return redirect('/d');
        }
        if ((int) $topic['is_closed']) {
            return $this->back('该主题已关闭回复');
        }
        if ($content === '' || mb_strlen($content) > 2000) {
            return $this->back('回复内容需在 1–2000 字之间');
        }

        $now = date('Y-m-d H:i:s');
        if ($parentId) {
            $p = Db::name('replies')->where('id', $parentId)->where('topic_id', $topicId)
                ->where('status', 1)->find();
            $parentId = $p ? $parentId : 0;
        }
        $as = resolve_identity($this->request->post('as_user_id', 0), $me);
        $replyId = Db::name('replies')->insertGetId([
            'topic_id'   => $topicId,
            'user_id'    => $as['id'],
            'quote_id'   => $quoteId,
            'parent_id'  => $parentId,
            'content'    => $content,
            'status'     => 1,
            'created_at' => $now,
        ]);

        Db::name('topics')->where('id', $topicId)->update([
            'replies'        => Db::raw('replies + 1'),
            'last_reply_at'  => $now,
            'last_reply_uid' => $as['id'],
            'updated_at'     => $now,
        ]);
        Db::name('users')->where('id', $as['id'])->inc('replies')->update();

        $excerpt = mb_substr(trim(strip_tags($content)), 0, 100);
        $url     = '/d/' . $topicId . '#reply-' . $replyId;

        // 被 @ 的人收到提及通知
        notify_mentions((int) $as['id'], $content, [
            'topic_id' => $topicId,
            'reply_id' => $replyId,
            'excerpt'  => $excerpt,
            'url'      => $url,
        ]);
        // 楼主收到回复通知（同一人同一天同一链接只发一次，notification_add 内去重）
        notification_add((int) $topic['user_id'], (int) $as['id'], 'reply', [
            'topic_id' => $topicId,
            'reply_id' => $replyId,
            'excerpt'  => $excerpt,
            'url'      => $url,
        ]);
        // 被回复的那一层作者也收到通知
        if ($parentId) {
            $pRow = Db::name('replies')->where('id', $parentId)->field('user_id')->find();
            if ($pRow) {
                notification_add((int) $pRow['user_id'], (int) $as['id'], 'replyed', [
                    'topic_id' => $topicId,
                    'reply_id' => $replyId,
                    'excerpt'  => $excerpt,
                    'url'      => $url,
                ]);
                recent_touch((int) $as['id'], (int) $pRow['user_id'], 'reply');
            }
        }
        recent_touch((int) $as['id'], (int) $topic['user_id'], 'reply');

        $count = Db::name('replies')->where('topic_id', $topicId)->where('status', 1)->count();
        $lastPage = max(1, (int) ceil($count / 20));

        return redirect('/d/' . $topicId . ($lastPage > 1 ? '?page=' . $lastPage : '') . '#reply-' . $replyId);
    }

    /** 标签广场 */
    public function tags()
    {
        $tags = Db::name('tags')->order('sort asc,id asc')->select()->toArray();
        foreach ($tags as &$t) {
            $t['count'] = Db::name('topic_tags')->where('tag_id', $t['id'])->count();
            $t['color'] = $t['color'] ?: '#2f6fed';
            $t['icon']  = !empty($t['icon']) ? $t['icon'] : board_icon($t['slug']);
            // 该标签下最新主题，用于宫格卡片底部
            $ids = Db::name('topic_tags')->where('tag_id', $t['id'])->column('topic_id') ?: [0];
            $latest = Db::name('topics')->whereIn('id', $ids)->where('status', 1)
                ->order('last_reply_at desc,id desc')->find();
            $t['latest_title'] = $latest['title'] ?? '';
            $t['latest_time']  = $latest['last_reply_at'] ?? ($latest['created_at'] ?? '');
        }
        unset($t);

        // 有内容的标签排前面，空标签垫后
        usort($tags, function ($a, $b) {
            if (($a['count'] > 0) !== ($b['count'] > 0)) {
                return $a['count'] > 0 ? -1 : 1;
            }
            if ((int) $a['sort'] !== (int) $b['sort']) {
                return (int) $a['sort'] <=> (int) $b['sort'];
            }
            return (int) $a['id'] <=> (int) $b['id'];
        });

        return view('forum/tags', [
            'tags'   => $tags,
            'active' => 'forum',
        ]);
    }

    /** 用户主页 */
    public function user($id)
    {
        $user = Db::name('users')->where('id', (int) $id)->find();
        if (!$user) {
            abort(404, '用户不存在');
        }
        // 记录「浏览过某人主页」，@ 时优先出现
        if ($me = current_user()) {
            recent_touch((int) $me['id'], (int) $user['id'], 'visit');
        }

        $topics = Db::name('topics')->alias('t')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.*,b.name as board_name,b.color as board_color')
            ->where('t.user_id', $user['id'])->where('t.status', 1)
            ->order('t.last_reply_at desc')->limit(20)->select()->toArray();

        $replies = Db::name('replies')->alias('r')
            ->leftJoin('topics t', 't.id = r.topic_id')
            ->field('r.*,t.title as topic_title')
            ->where('r.user_id', $user['id'])->where('r.status', 1)
            ->order('r.id desc')->limit(20)->select()->toArray();

        return view('forum/user', [
            'user'    => $user,
            'topics'  => $topics,
            'replies' => $replies,
            'active'  => 'forum',
        ]);
    }

    /** 我的主题 */
    public function my()
    {
        $this->needLogin();
        $me = current_user();

        $topics = Db::name('topics')->alias('t')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('t.*,b.name as board_name,b.color as board_color')
            ->where('t.user_id', $me['id'])
            ->order('t.id desc')->select()->toArray();

        return view('forum/my', [
            'topics' => $topics,
            'active' => 'forum',
        ]);
    }

    /** 取主题原始内容（编辑弹窗用） */
    public function raw($id)
    {
        $this->needLogin();
        $me = current_user();

        $topic = Db::name('topics')->field('id,user_id,title,content,need_login,board_id')->where('id', (int) $id)->find();
        if (!$topic) {
            return json(['code' => 1, 'msg' => '主题不存在']);
        }
        if ((int) $topic['user_id'] !== (int) $me['id'] && !can('forum.topic.rename')) {
            return json(['code' => 1, 'msg' => '没有编辑权限']);
        }

        return json([
            'code' => 0,
            'data' => [
                'id'         => (int) $topic['id'],
                'title'      => $topic['title'],
                'content'    => render_content((string) $topic['content']),
                'need_login' => (int) $topic['need_login'],
            ],
        ]);
    }

    /** 主题快捷操作：关注 / 重命名 / 编辑内容 / 标签 / 锁定 / 置顶 / 移动 / 删除 */
    public function action()
    {
        $this->needLogin();
        $me  = current_user();
        $id  = (int) $this->request->post('id');
        $act = (string) $this->request->post('act');

        $topic = Db::name('topics')->where('id', $id)->find();
        if (!$topic) {
            return json(['code' => 1, 'msg' => '主题不存在']);
        }
        $isOwner = (int) $topic['user_id'] === (int) $me['id'];

        switch ($act) {
            case 'follow':
                $has = Db::name('topic_follows')->where('topic_id', $id)->where('user_id', $me['id'])->find();
                if ($has) {
                    Db::name('topic_follows')->where('id', $has['id'])->delete();
                    return json(['code' => 0, 'followed' => 0, 'msg' => '已取消关注']);
                }
                Db::name('topic_follows')->insert([
                    'topic_id' => $id, 'user_id' => $me['id'], 'created_at' => date('Y-m-d H:i:s'),
                ]);
                return json(['code' => 0, 'followed' => 1, 'msg' => '已关注']);

            case 'rename':
                if (!$isOwner && !can('forum.topic.rename')) {
                    return json(['code' => 1, 'msg' => '没有重命名权限']);
                }
                $title = trim((string) $this->request->post('value'));
                if (mb_strlen($title) < 4 || mb_strlen($title) > 90) {
                    return json(['code' => 1, 'msg' => '标题需在 4–90 字之间']);
                }
                Db::name('topics')->where('id', $id)->update(['title' => $title, 'updated_at' => date('Y-m-d H:i:s')]);
                return json(['code' => 0, 'msg' => '标题已更新']);

            case 'edit':
                if (!$isOwner && !can('forum.topic.rename')) {
                    return json(['code' => 1, 'msg' => '没有编辑内容权限']);
                }
                $content = trim((string) $this->request->post('value'));
                if (mb_strlen(trim(strip_tags($content))) < 5) {
                    return json(['code' => 1, 'msg' => '正文太短，至少 5 个字']);
                }
                $content = render_content($content);
                $needLogin = $this->request->post('need_login');
                $update = ['content' => $content, 'updated_at' => date('Y-m-d H:i:s')];
                if ($needLogin !== null) {
                    $update['need_login'] = (int) $needLogin ? 1 : 0;
                }
                Db::name('topics')->where('id', $id)->update($update);
                return json(['code' => 0, 'msg' => '正文已更新', 'need_login' => (int) ($update['need_login'] ?? $topic['need_login'])]);

            case 'tags':
                if (!$isOwner && !can('forum.topic.rename')) {
                    return json(['code' => 1, 'msg' => '没有编辑标签权限']);
                }
                $tags = trim((string) $this->request->post('value'));
                Db::name('topic_tags')->where('topic_id', $id)->delete();
                $this->syncTags($id, $tags);
                return json(['code' => 0, 'msg' => '标签已更新']);

            case 'lock':
                if (!can('forum.topic.lock')) {
                    return json(['code' => 1, 'msg' => '没有锁定权限']);
                }
                $v = (int) $topic['is_closed'] ? 0 : 1;
                Db::name('topics')->where('id', $id)->update(['is_closed' => $v]);
                return json(['code' => 0, 'state' => $v, 'msg' => $v ? '主题已锁定' : '主题已解锁']);

            case 'pin':
                if (!can('forum.topic.pin')) {
                    return json(['code' => 1, 'msg' => '没有置顶权限']);
                }
                // value：0 取消置顶，1 仅在所在版块/标签置顶，2 全站置顶
                $raw = $this->request->post('value');
                if ($raw === null || $raw === '') {
                    $scope = (int) $topic['is_top'] ? 0 : 2;
                } else {
                    $scope = (int) $raw;
                    if (!in_array($scope, [0, 1, 2], true)) {
                        return json(['code' => 1, 'msg' => '置顶范围不正确']);
                    }
                }
                Db::name('topics')->where('id', $id)->update([
                    'is_top'    => $scope > 0 ? 1 : 0,
                    'pin_scope' => $scope,
                ]);
                $msg = ['已取消置顶', '已在所在版块/标签内置顶', '已全站置顶'][$scope];
                return json(['code' => 0, 'state' => $scope, 'msg' => $msg]);

            case 'move':
                if (!can('forum.topic.move')) {
                    return json(['code' => 1, 'msg' => '没有移动标签权限']);
                }
                $tid = (int) $this->request->post('value');
                $tag = $tid > 0 ? Db::name('tags')->where('id', $tid)->find() : null;
                if (!$tag) {
                    return json(['code' => 1, 'msg' => '标签不存在']);
                }
                // 标签即分类：换标签后旧标签一并替换
                $bid = (int) Db::name('boards')->where('slug', $tag['slug'])->value('id');
                Db::name('topics')->where('id', $id)->update(['board_id' => $bid]);
                Db::name('topic_tags')->where('topic_id', $id)->delete();
                Db::name('topic_tags')->insert(['topic_id' => $id, 'tag_id' => $tag['id']]);
                return json(['code' => 0, 'msg' => '标签已更新']);

            case 'delete':
                if (!$isOwner && !can('forum.topic.delete')) {
                    return json(['code' => 1, 'msg' => '没有删除权限']);
                }
                // 已经是被处理（隐藏）状态的帖子，管理员再点就是彻底删除
                if (can('forum.topic.delete') && (int) $topic['status'] !== 1) {
                    Db::name('replies')->where('topic_id', $id)->delete();
                    Db::name('topic_tags')->where('topic_id', $id)->delete();
                    Db::name('topic_follows')->where('topic_id', $id)->delete();
                    try { Db::name('reports')->where('target_type', 'topic')->where('target_id', $id)->delete(); } catch (\Throwable $e) {}
                    Db::name('topics')->where('id', $id)->delete();
                    return json(['code' => 0, 'redirect' => '/d', 'msg' => '主题已彻底删除']);
                }
                Db::name('topics')->where('id', $id)->update(['status' => 0]);
                Db::name('replies')->where('topic_id', $id)->update(['status' => 0]);
                // 通知主题作者（自己删自己的不发）
                notification_add((int) $topic['user_id'], (int) $me['id'], 'deleted', [
                    'topic_id' => $id,
                    'excerpt'  => '你的主题《' . mb_substr((string) $topic['title'], 0, 40) . '》' . ($isOwner ? '已删除' : '被管理员删除'),
                    'url'      => '/d/' . $id,
                ]);
                return json(['code' => 0, 'redirect' => '/d', 'msg' => '主题已删除']);
        }

        return json(['code' => 1, 'msg' => '未知操作']);
    }

    /** 取回复原始内容（编辑弹窗用） */
    public function replyRaw($id)
    {
        $this->needLogin();
        $me = current_user();

        $row = Db::name('replies')->field('id,user_id,topic_id,content,status')->where('id', (int) $id)->find();
        if (!$row) {
            return json(['code' => 1, 'msg' => '回复不存在']);
        }
        if ((int) $row['user_id'] !== (int) $me['id'] && !can('forum.reply.edit')) {
            return json(['code' => 1, 'msg' => '没有编辑权限']);
        }

        return json([
            'code' => 0,
            'data' => [
                'id'       => (int) $row['id'],
                'topic_id' => (int) $row['topic_id'],
                'content'  => render_content((string) $row['content']),
            ],
        ]);
    }

    /** 回复快捷操作：编辑 / 隐藏 / 恢复 / 删除 */
    public function replyAction()
    {
        $this->needLogin();
        $me  = current_user();
        $id  = (int) $this->request->post('id');
        $act = (string) $this->request->post('act');

        $row = Db::name('replies')->where('id', $id)->find();
        if (!$row) {
            return json(['code' => 1, 'msg' => '回复不存在']);
        }
        $isOwner = (int) $row['user_id'] === (int) $me['id'];
        $topicId = (int) $row['topic_id'];

        switch ($act) {
            case 'edit':
                if (!$isOwner && !can('forum.reply.edit')) {
                    return json(['code' => 1, 'msg' => '没有编辑回复权限']);
                }
                $content = trim((string) $this->request->post('value'));
                if (mb_strlen(trim(strip_tags($content))) < 2) {
                    return json(['code' => 1, 'msg' => '内容太短，至少 2 个字']);
                }
                Db::name('replies')->where('id', $id)->update([
                    'content' => render_content($content),
                ]);
                return json(['code' => 0, 'msg' => '回复已更新']);

            case 'hide':
            case 'show':
                if (!can('forum.reply.hide')) {
                    return json(['code' => 1, 'msg' => '没有隐藏回复权限']);
                }
                $v = $act === 'hide' ? 0 : 1;
                Db::name('replies')->where('id', $id)->update(['status' => $v]);
                $this->recountTopic($topicId);
                $this->recountUserReplies((int) $row['user_id'], $v ? 1 : -1);
                return json(['code' => 0, 'state' => $v, 'msg' => $v ? '回复已恢复' : '回复已隐藏']);

            case 'delete':
                if (!$isOwner && !can('forum.reply.delete')) {
                    return json(['code' => 1, 'msg' => '没有删除回复权限']);
                }
                Db::name('replies')->where('id', $id)->delete();
                if ((int) $row['status']) {
                    $this->recountUserReplies((int) $row['user_id'], -1);
                }
                $this->recountTopic($topicId);
                notification_add((int) $row['user_id'], (int) $me['id'], 'deleted', [
                    'topic_id' => $topicId,
                    'reply_id' => $id,
                    'excerpt'  => '你在主题里的回复' . ($isOwner ? '已删除' : '被管理员删除'),
                    'url'      => '/d/' . $topicId,
                ]);
                return json(['code' => 0, 'redirect' => '/d/' . $topicId, 'msg' => '回复已删除']);
        }

        return json(['code' => 1, 'msg' => '未知操作']);
    }

    // ---------------- 内部方法 ----------------

    /** 重算主题的回复数与最后回复人 */
    private function recountTopic(int $topicId): void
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

    /** 用户的回复数增减（不为负） */
    private function recountUserReplies(int $userId, int $delta): void
    {
        if ($delta < 0) {
            Db::name('users')->where('id', $userId)->where('replies', '>', 0)->dec('replies')->update();
        } elseif ($delta > 0) {
            Db::name('users')->where('id', $userId)->inc('replies')->update();
        }
    }

    protected function boardsWithCount(): array
    {
        $boards = Db::name('boards')->order('sort asc,id asc')->select()->toArray();
        foreach ($boards as &$b) {
            $b['count'] = Db::name('topics')->where('board_id', $b['id'])->where('status', 1)->count();
        }
        return $boards;
    }

    /** 侧栏用的主标签（标签即版块） */
    protected function tagsWithCount(): array
    {
        $tags = Db::name('tags')->where('parent_id', 0)->order('sort asc,id asc')->select()->toArray();
        foreach ($tags as &$t) {
            $t['count'] = Db::name('topic_tags')->where('tag_id', $t['id'])->count();
            $t['color'] = !empty($t['color']) ? $t['color'] : '#2f6fed';
            $t['icon']  = !empty($t['icon']) ? $t['icon'] : board_icon($t['slug']);
        }
        unset($t);

        return $tags;
    }

    /**
     * 兼容旧的「编辑标签」入口：只挂已存在的标签，不再自动创建新标签
     */
    protected function syncTags(int $topicId, string $tags): void
    {
        if (trim($tags) === '') {
            return;
        }
        $names = array_filter(array_map('trim', preg_split('/[,，\s]+/u', $tags)));
        $names = array_slice(array_unique($names), 0, 5);
        foreach ($names as $name) {
            $tag = Db::name('tags')->where('name', $name)->find();
            if (!$tag) {
                continue;
            }
            $exists = Db::name('topic_tags')->where('topic_id', $topicId)->where('tag_id', $tag['id'])->find();
            if (!$exists) {
                Db::name('topic_tags')->insert(['topic_id' => $topicId, 'tag_id' => $tag['id']]);
            }
        }
    }

    /**
     * 挂二级标签：只接受主标签下面的子标签，最多 5 个
     */
    protected function syncSubTags(int $topicId, int $parentId, array $subIds): void
    {
        if (!$subIds) {
            return;
        }
        $ids = [];
        foreach ($subIds as $sid) {
            $sid = (int) $sid;
            if ($sid > 0) {
                $ids[$sid] = $sid;
            }
        }
        if (!$ids) {
            return;
        }
        $ids = array_slice(array_values($ids), 0, 5);
        $rows = Db::name('tags')->whereIn('id', $ids)->where('parent_id', $parentId)->field('id')->select()->toArray();
        foreach ($rows as $r) {
            $exists = Db::name('topic_tags')->where('topic_id', $topicId)->where('tag_id', $r['id'])->find();
            if (!$exists) {
                Db::name('topic_tags')->insert(['topic_id' => $topicId, 'tag_id' => $r['id']]);
            }
        }
    }

    private function back(string $msg)
    {
        if ($this->request->isAjax()) {
            return $this->api(1, $msg);
        }
        return redirect(back_url())->with('error', $msg);
    }

    /** @ 输入时的用户候选（支持昵称 / 用户名模糊搜索） */
    public function mentionSearch()
    {
        $q    = trim((string) $this->request->param('q', ''));
        $me   = current_user();
        $meId = $me ? (int) $me['id'] : 0;

        $list = [];
        if ($q === '') {
            $list = mention_recent_users($meId, 8);
        } else {
            $query = Db::name('users')->where('status', 1)->where('id', '<>', $meId)
                ->where(function ($w) use ($q) {
                    $w->whereLike('nickname', '%' . $q . '%')->whereOr('username', 'like', '%' . $q . '%');
                })
                ->field('id,nickname,avatar,bio')->orderRaw('id asc')->limit(8);
            $blocked = mention_blocked_user_ids();
            if ($blocked) {
                $query->whereNotIn('id', $blocked);
            }
            $list = $query->select()->toArray();
        }

        $out = [];
        foreach ($list as $u) {
            $out[] = [
                'id'       => (int) $u['id'],
                'nickname' => (string) $u['nickname'],
                'avatar'   => (string) ($u['avatar'] ?: '/assets/img/avatar.svg'),
                'bio'      => (string) mb_substr((string) ($u['bio'] ?? ''), 0, 24),
            ];
        }

        return json(['code' => 0, 'data' => $out]);
    }

    /** 消息通知列表 */
    public function notify()
    {
        $this->needLogin();
        $me = current_user();

        // 不再进页面就全部已读：由「全部已读」按钮或点击单条来决定
        $total  = Db::name('notifications')->where('user_id', $me['id'])->count();
        $page   = max(1, (int) $this->request->param('page', 1));
        $per    = 20;
        $rows   = Db::name('notifications')->alias('n')
            ->leftJoin('users u', 'u.id = n.actor_id')
            ->leftJoin('topics t', 't.id = n.topic_id')
            ->leftJoin('boards b', 'b.id = t.board_id')
            ->field('n.*,u.nickname,u.username,u.avatar,b.name as board_name,b.color as board_color,b.slug as board_slug')
            ->where('n.user_id', $me['id'])
            ->order('n.id desc')->page($page, $per)->select()->toArray();

        // 每行显示「这个帖子还有多少回帖没看」
        $unreadMap = topic_unread_map((int) $me['id'], array_column($rows, 'topic_id'));
        foreach ($rows as &$r) {
            $tid = (int) $r['topic_id'];
            $r['unread'] = $tid ? (int) ($unreadMap[$tid] ?? 0) : 0;
        }
        unset($r);

        return view('forum/notify', [
            'rows'        => $rows,
            'unreadTotal' => unread_notifications((int) $me['id']),
            'pager'       => pager($page, $total, $per, '/d/notify'),
            'active'      => 'forum',
        ]);
    }

    /** 论坛首页的「一键全部已读」：清通知 + 把所有主题标成看过 */
    public function readAll()
    {
        $this->needLogin();
        $me = current_user();
        Db::name('notifications')->where('user_id', $me['id'])->where('is_read', 0)->update(['is_read' => 1]);
        topic_read_all((int) $me['id']);

        return json(['code' => 0, 'msg' => '已全部标为已读']);
    }

    /** 全部标为已读 */
    public function notifyReadAll()
    {
        $this->needLogin();
        $me = current_user();
        Db::name('notifications')->where('user_id', $me['id'])->where('is_read', 0)->update(['is_read' => 1]);
        return json(['code' => 0, 'msg' => '已全部标记为已读']);
    }

    /** 单条标为已读 */
    public function notifyRead($id)
    {
        $me = current_user();
        if ($me) {
            Db::name('notifications')->where('id', (int) $id)->where('user_id', $me['id'])->update(['is_read' => 1]);
        }
        return json(['code' => 0]);
    }
}
