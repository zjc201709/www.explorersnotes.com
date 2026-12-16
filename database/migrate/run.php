<?php
/**
 * 仿站数据迁移：WordPress(tsz_*) + Flarum(bbs_*) → 本站
 * 源库只读。
 *
 * 用法：
 *   php database/migrate/run.php users
 *   php database/migrate/run.php articles
 *   php database/migrate/run.php forum
 *   php database/migrate/run.php stats
 *   php database/migrate/run.php all
 */
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use think\facade\Db;

require __DIR__ . '/lib.php';

ini_set('memory_limit', '1024M');
set_time_limit(0);

$step = $argv[1] ?? 'all';
$m    = new Migrator();

/** 本地已有用户名集合，避免唯一冲突 */
$GLOBALS['usedNames'] = array_flip(array_map('strtolower', Db::name('users')->column('username')));

function uniqName(string $base): string
{
    $base = trim(preg_replace('/\s+/u', '_', $base));
    $base = preg_replace('/[^\p{L}\p{N}_\.\-]/u', '', $base) ?: 'user';
    $base = mb_substr($base, 0, 40);
    $name = $base;
    $i    = 1;
    while (isset($GLOBALS['usedNames'][strtolower($name)])) {
        $i++;
        $name = $base . '_' . $i;
    }
    $GLOBALS['usedNames'][strtolower($name)] = true;
    return $name;
}

function uniqEmail(string $email, int $selfId = 0): string
{
    $email = trim(strtolower($email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return '';
    }
    $try = $email;
    $i   = 1;
    while (true) {
        $hit = Db::name('users')->where('email', $try)->where('id', '<>', $selfId)->find();
        if (!$hit) {
            return $try;
        }
        $i++;
        [$n, $d] = explode('@', $email, 2);
        $try = $n . '+' . $i . '@' . $d;
        if ($i > 20) {
            return '';
        }
    }
}

// ---------------- 用户 ----------------

function stepUsers(Migrator $m): void
{
    echo "→ 迁移用户\n";

    $bbsUsers = $m->rows("SELECT id,username,nickname,email,password,avatar_url,joined_at,last_seen_at,
                                 discussion_count,comment_count
                          FROM bbs_users ORDER BY id");

    // Flarum bio 在 preferences JSON 里（部分站点）
    $bbsBio = [];
    foreach ($m->rows("SELECT id,preferences FROM bbs_users WHERE preferences IS NOT NULL") as $r) {
        try {
            $p = @unserialize(base64_decode((string) $r['preferences']));
            if (is_array($p)) {
                $b = $p['bio'] ?? ($p['biography'] ?? '');
                if (is_string($b) && trim($b) !== '') {
                    $bbsBio[(int) $r['id']] = trim(strip_tags($b));
                }
            }
        } catch (\Throwable $e) {
        }
    }

    $wpUsers = $m->rows("SELECT ID,user_login,user_email,display_name,user_registered FROM tsz_users ORDER BY ID");
    $wpDesc  = [];
    foreach ($m->rows("SELECT user_id,meta_key,meta_value FROM tsz_usermeta WHERE meta_key IN ('description','nickname')") as $r) {
        $wpDesc[(int) $r['user_id']][$r['meta_key']] = $r['meta_value'];
    }

    $bbsMap = Db::name('migrate_map')->where('kind', 'bbs_user')->column('dst_id', 'src_id');
    $wpMap  = Db::name('migrate_map')->where('kind', 'wp_user')->column('dst_id', 'src_id');

    // email → bbs 用户
    $bbsByEmail = [];
    foreach ($bbsUsers as $b) {
        $e = strtolower(trim((string) $b['email']));
        if ($e !== '' && !isset($bbsByEmail[$e])) {
            $bbsByEmail[$e] = $b;
        }
    }

    $created = 0;
    $merged  = 0;

    // 1) Flarum 用户先落库
    foreach ($bbsUsers as $b) {
        $sid = (int) $b['id'];
        if (isset($bbsMap[$sid])) {
            continue;
        }

        $pwd = (string) $b['password'];
        $pwd = preg_replace('/^\$wp\$/', '', $pwd); // SSO 标记
        if (!preg_match('/^\$2[aby]\$|^\$argon2/i', $pwd)) {
            $pwd = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        }

        $nick = trim((string) ($b['nickname'] ?? '')) ?: (string) $b['username'];
        $bio  = $bbsBio[$sid] ?? '';

        $data = [
            'username'       => uniqName((string) $b['username']),
            'nickname'       => mb_substr($nick, 0, 30),
            'email'          => uniqEmail((string) $b['email']),
            'password'       => $pwd,
            'avatar'         => '',
            'bio'            => mb_substr($bio, 0, 200),
            'role'           => 'user',
            'status'         => 1,
            'posts'          => 0,
            'replies'        => 0,
            'source'         => 'bbs',
            'wp_id'          => 0,
            'bbs_id'         => $sid,
            'created_at'     => substr((string) ($b['joined_at'] ?: date('Y-m-d H:i:s')), 0, 19),
            'last_active_at' => substr((string) ($b['last_seen_at'] ?: ''), 0, 19),
        ];
        $id = (int) Db::name('users')->insertGetId($data);
        $bbsMap[$sid] = $id;
        Db::name('migrate_map')->insert(['kind' => 'bbs_user', 'src_id' => $sid, 'dst_id' => $id]);
        $created++;

        // 头像
        $av = trim((string) ($b['avatar_url'] ?? ''));
        if ($av !== '') {
            $url = preg_match('#^https?://#i', $av) ? $av : 'https://bbs.explorersnotes.com/assets/avatars/' . rawurlencode($av);
            $rel = $m->download($url, $id, 'avatar', ['source' => 'bbs', 'created_at' => $data['created_at']]);
            if ($rel) {
                Db::name('users')->where('id', $id)->update(['avatar' => $rel]);
            }
        }
    }

    // 2) WordPress 用户：按邮箱并入 Flarum 用户，无法匹配则新建
    foreach ($wpUsers as $w) {
        $wid = (int) $w['ID'];
        if (isset($wpMap[$wid])) {
            continue;
        }
        $email = strtolower(trim((string) $w['user_email']));
        $hit   = $email !== '' ? ($bbsByEmail[$email] ?? null) : null;

        if ($hit) {
            $dst = (int) ($bbsMap[(int) $hit['id']] ?? 0);
            if ($dst) {
                Db::name('users')->where('id', $dst)->update([
                    'wp_id'  => $wid,
                    'source' => 'both',
                ]);
                $wpMap[$wid] = $dst;
                Db::name('migrate_map')->insert(['kind' => 'wp_user', 'src_id' => $wid, 'dst_id' => $dst]);
                $merged++;
                continue;
            }
        }

        // 新建 WP 侧用户
        $nick = trim((string) ($wpDesc[$wid]['nickname'] ?? '')) ?: (string) ($w['display_name'] ?: $w['user_login']);
        $bio  = (string) ($wpDesc[$wid]['description'] ?? '');
        $data = [
            'username'       => uniqName((string) ($hit['username'] ?? $w['user_login'])),
            'nickname'       => mb_substr($nick, 0, 30),
            'email'          => uniqEmail((string) $w['user_email']),
            'password'       => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
            'avatar'         => '',
            'bio'            => mb_substr(trim(strip_tags($bio)), 0, 200),
            'role'           => 'user',
            'status'         => 1,
            'posts'          => 0,
            'replies'        => 0,
            'source'         => 'wp',
            'wp_id'          => $wid,
            'bbs_id'         => (int) ($hit['id'] ?? 0),
            'created_at'     => substr((string) ($w['user_registered'] ?: date('Y-m-d H:i:s')), 0, 19),
            'last_active_at' => '',
        ];
        $id = (int) Db::name('users')->insertGetId($data);
        $wpMap[$wid] = $id;
        Db::name('migrate_map')->insert(['kind' => 'wp_user', 'src_id' => $wid, 'dst_id' => $id]);
        $created++;
    }

    echo "   新建用户 {$created}，WP 并入已有用户 {$merged}，合计用户 " . Db::name('users')->count() . "\n";
}

// ---------------- 博客文章 ----------------

function stepArticles(Migrator $m): void
{
    echo "→ 迁移博客文章\n";

    $wpMap   = Db::name('migrate_map')->where('kind', 'wp_user')->column('dst_id', 'src_id');
    $adminId = (int) (Db::name('users')->where('username', 'admin')->value('id') ?: 1);

    // 本地 email → uid
    $byEmail = [];
    foreach (Db::name('users')->field('id,email')->where('email', '<>', '')->select() as $u) {
        $byEmail[strtolower($u['email'])] = (int) $u['id'];
    }

    // 1) 分类
    $catMap = Db::name('migrate_map')->where('kind', 'wp_cat')->column('dst_id', 'src_id');
    $cats   = $m->rows("SELECT t.term_id,t.name,t.slug,'' AS description
                        FROM tsz_terms t
                        JOIN tsz_term_taxonomy tt ON tt.term_id=t.term_id
                        WHERE tt.taxonomy='category' ORDER BY t.term_id");
    foreach ($cats as $c) {
        $tid = (int) $c['term_id'];
        if (isset($catMap[$tid])) {
            continue;
        }
        $slug = trim((string) $c['slug']) ?: 'cat-' . $tid;
        $hit  = Db::name('categories')->where('slug', $slug)->find();
        if ($hit) {
            $catMap[$tid] = (int) $hit['id'];
        } else {
            $id = (int) Db::name('categories')->insertGetId([
                'name'        => mb_substr(trim((string) $c['name']) ?: '未命名', 0, 50),
                'slug'        => mb_substr($slug, 0, 60),
                'description' => mb_substr(trim(strip_tags((string) $c['description'])), 0, 255),
                'sort'        => $tid,
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
            $catMap[$tid] = $id;
        }
        Db::name('migrate_map')->insert(['kind' => 'wp_cat', 'src_id' => $tid, 'dst_id' => $catMap[$tid]]);
    }

    // term_taxonomy_id → term_id
    $ttToTerm = [];
    foreach ($m->rows("SELECT term_taxonomy_id,term_id FROM tsz_term_taxonomy WHERE taxonomy='category'") as $r) {
        $ttToTerm[(int) $r['term_taxonomy_id']] = (int) $r['term_id'];
    }
    // 文章 → 分类（取第一个）
    $postCat = [];
    foreach ($m->rows("SELECT object_id,term_taxonomy_id FROM tsz_term_relationships ORDER BY term_order") as $r) {
        $tid = $ttToTerm[(int) $r['term_taxonomy_id']] ?? 0;
        if ($tid && !isset($postCat[(int) $r['object_id']])) {
            $postCat[(int) $r['object_id']] = $catMap[$tid] ?? 0;
        }
    }
    $defaultCat = (int) (Db::name('categories')->order('sort')->value('id') ?: 0);

    // 2) 封面（postmeta _thumbnail_id → attachment guid）
    $thumb = [];
    foreach ($m->rows("SELECT post_id,meta_value FROM tsz_postmeta WHERE meta_key='_thumbnail_id'") as $r) {
        $thumb[(int) $r['post_id']] = (int) $r['meta_value'];
    }
    $guid = [];
    foreach ($m->rows("SELECT ID,guid FROM tsz_posts WHERE post_type='attachment'") as $r) {
        $guid[(int) $r['ID']] = (string) $r['guid'];
    }

    // 3) 阅读量（多个插件键，按优先级取第一个非零）
    $prio     = ['views' => 0, 'pk_view_num' => 1, 'puock_view_count' => 2, 'pk_post_views' => 3];
    $viewsTmp = [];
    foreach ($m->rows("SELECT post_id,meta_key,meta_value FROM tsz_postmeta WHERE meta_key IN ('views','pk_view_num','puock_view_count','pk_post_views')") as $r) {
        $v = (int) $r['meta_value'];
        if ($v <= 0) {
            continue;
        }
        $pid = (int) $r['post_id'];
        $p   = $prio[$r['meta_key']] ?? 9;
        if (!isset($viewsTmp[$pid]) || $p < $viewsTmp[$pid][0]) {
            $viewsTmp[$pid] = [$p, $v];
        }
    }
    $views = [];
    foreach ($viewsTmp as $pid => $v) {
        $views[$pid] = $v[1];
    }

    // 4) 文章
    $postMap = Db::name('migrate_map')->where('kind', 'wp_post')->column('dst_id', 'src_id');
    $posts   = $m->rows("SELECT ID,post_author,post_date,post_content,post_title,post_excerpt,post_name,comment_count
                         FROM tsz_posts
                         WHERE post_type='post' AND post_status='publish'
                         ORDER BY post_date");
    $n = 0;
    $c = 0;
    foreach ($posts as $p) {
        $pid = (int) $p['ID'];
        if (isset($postMap[$pid])) {
            // 已迁移：补阅读量
            Db::name('articles')->where('id', $postMap[$pid])->update(['views' => $views[$pid] ?? 0]);
            continue;
        }
        $uid = (int) ($wpMap[(int) $p['post_author']] ?? 0) ?: $adminId;

        $html    = $m->wpHtml((string) $p['post_content']);
        $html    = $m->localizeImages($html, $uid, 'article', ['source' => 'wp', 'created_at' => substr((string) $p['post_date'], 0, 19)]);
        $excerpt = trim((string) $p['post_excerpt']);
        if ($excerpt === '') {
            $excerpt = mb_substr($m->plain($html), 0, 160);
        }
        $title = trim((string) $p['post_title']) ?: ('未命名文章 ' . $pid);
        $slug  = trim((string) $p['post_name']) ?: ('p' . $pid);
        $slug  = mb_substr(preg_replace('/[^\p{L}\p{N}\-_]/u', '-', $slug), 0, 200);

        // 封面
        $cover = '';
        $attId = $thumb[$pid] ?? 0;
        if ($attId && !empty($guid[$attId])) {
            $cover = $m->download($guid[$attId], $uid, 'cover', ['source' => 'wp', 'created_at' => substr((string) $p['post_date'], 0, 19)]) ?: '';
        }
        if ($cover === '') {
            $imgs = $m->collectImages($html);
            if ($imgs) {
                $cover = $imgs[0];
            }
        }

        $aid = (int) Db::name('articles')->insertGetId([
            'category_id' => (int) ($postCat[$pid] ?? $defaultCat),
            'user_id'     => $uid,
            'title'       => mb_substr($title, 0, 200),
            'slug'        => $slug,
            'cover'       => $cover,
            'excerpt'     => mb_substr($excerpt, 0, 490),
            'content'     => $html,
            'views'       => $views[$pid] ?? 0,
            'comments'    => 0,
            'is_top'      => 0,
            'status'      => 1,
            'created_at'  => substr((string) $p['post_date'], 0, 19),
            'updated_at'  => substr((string) $p['post_date'], 0, 19),
        ]);
        $postMap[$pid] = $aid;
        Db::name('migrate_map')->insert(['kind' => 'wp_post', 'src_id' => $pid, 'dst_id' => $aid]);
        $n++;
        if ($n % 10 === 0) {
            echo "   文章 {$n}/" . count($posts) . "\n";
        }
    }

    // 4) 评论
    $cmMap = Db::name('migrate_map')->where('kind', 'wp_comment')->column('dst_id', 'src_id');
    $rows  = $m->rows("SELECT comment_ID,comment_post_ID,comment_author,comment_author_email,user_id,
                              comment_content,comment_date,comment_parent
                       FROM tsz_comments
                       WHERE comment_approved='1' AND comment_post_ID IN (" . implode(',', array_map('intval', array_keys($postMap))) . ")
                       ORDER BY comment_date");
    foreach ($rows as $r) {
        $cid = (int) $r['comment_ID'];
        if (isset($cmMap[$cid])) {
            continue;
        }
        $uid = (int) ($wpMap[(int) $r['user_id']] ?? 0);
        if (!$uid && !empty($r['comment_author_email'])) {
            $uid = $byEmail[strtolower(trim((string) $r['comment_author_email']))] ?? 0;
        }
        if (!$uid) {
            $uid = $adminId;
        }
        $content = trim((string) $r['comment_content']);
        $content = $m->plain($content) ?: $content;
        $pid     = (int) $r['comment_parent'];
        $id      = (int) Db::name('comments')->insertGetId([
            'article_id' => $postMap[(int) $r['comment_post_ID']],
            'user_id'    => $uid,
            'parent_id'  => isset($cmMap[$pid]) ? $cmMap[$pid] : 0,
            'content'    => mb_substr($content, 0, 2000),
            'status'     => 1,
            'created_at' => substr((string) $r['comment_date'], 0, 19),
        ]);
        $cmMap[$cid] = $id;
        Db::name('migrate_map')->insert(['kind' => 'wp_comment', 'src_id' => $cid, 'dst_id' => $id]);
        $c++;
    }

    // 5) 回写评论数（真实评论数，但不少于源站计数，避免显示 0）
    $srcCount = [];
    foreach ($posts as $p) {
        $srcCount[(int) $p['ID']] = (int) $p['comment_count'];
    }
    foreach ($postMap as $srcPid => $dstAid) {
        $real = (int) Db::name('comments')->where('article_id', $dstAid)->where('status', 1)->count();
        Db::name('articles')->where('id', $dstAid)->update(['comments' => max($real, $srcCount[(int) $srcPid] ?? 0)]);
    }

    echo "   文章 {$n} 篇，评论 {$c} 条，分类 " . count($cats) . " 个\n";
}

// ---------------- 论坛 ----------------

function stepForum(Migrator $m): void
{
    echo "→ 迁移论坛数据\n";

    $adminId = (int) (Db::name('users')->where('username', 'admin')->value('id') ?: 1);
    $bbsUser = Db::name('migrate_map')->where('kind', 'bbs_user')->column('dst_id', 'src_id');

    // 1) 版块 + 标签（Flarum tag 双写）
    $tagMap = Db::name('migrate_map')->where('kind', 'bbs_tag')->column('dst_id', 'src_id');
    $tags   = $m->rows("SELECT id,name,slug,color,position,description FROM bbs_tags ORDER BY position,id");
    $boardOfTag = [];
    $tagCloud   = [];
    foreach ($tags as $t) {
        $tid  = (int) $t['id'];
        $slug = trim((string) $t['slug']) ?: ('tag-' . $tid);

        if (isset($tagMap[$tid])) {
            $boardOfTag[$tid] = (int) $tagMap[$tid];
        } else {
            $hit = Db::name('boards')->where('slug', $slug)->find();
            if ($hit) {
                $bid = (int) $hit['id'];
            } else {
                $bid = (int) Db::name('boards')->insertGetId([
                    'name'        => mb_substr(trim((string) $t['name']) ?: '未命名版块', 0, 50),
                    'slug'        => mb_substr($slug, 0, 60),
                    'description' => mb_substr(trim(strip_tags((string) $t['description'])), 0, 255),
                    'color'       => mb_substr(trim((string) $t['color']) ?: '#d9251d', 0, 20),
                    'sort'        => (int) $t['position'],
                    'created_at'  => date('Y-m-d H:i:s'),
                ]);
            }
            $boardOfTag[$tid] = $bid;
            Db::name('migrate_map')->insert(['kind' => 'bbs_tag', 'src_id' => $tid, 'dst_id' => $bid]);
        }

        // 标签云同步
        $tagHit = Db::name('tags')->where('slug', $slug)->find();
        if ($tagHit) {
            $tagCloud[$tid] = (int) $tagHit['id'];
        } else {
            $tagCloud[$tid] = (int) Db::name('tags')->insertGetId([
                'name'       => mb_substr(trim((string) $t['name']) ?: '未命名', 0, 50),
                'slug'       => mb_substr($slug, 0, 60),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }
    $defaultBoard = (int) (Db::name('boards')->order('sort')->value('id') ?: 0);

    // 标签 → 标签id
    $tagNameId = Db::name('tags')->column('id', 'slug');

    // 主题 → 版块
    $topicBoard = [];
    foreach ($m->rows("SELECT discussion_id,tag_id FROM bbs_discussion_tag ORDER BY tag_id") as $r) {
        $did = (int) $r['discussion_id'];
        if (!isset($topicBoard[$did])) {
            $topicBoard[$did] = $boardOfTag[(int) $r['tag_id']] ?? 0;
        }
    }

    // 2) 主题
    $topicMap = Db::name('migrate_map')->where('kind', 'bbs_discussion')->column('dst_id', 'src_id');
    $discs    = $m->rows("SELECT id,title,slug,user_id,created_at,last_posted_at,last_posted_user_id,
                                 view_count,comment_count,is_sticky,is_locked,first_post_id
                          FROM bbs_discussions
                          WHERE hidden_at IS NULL
                          ORDER BY created_at");

    // 首帖正文
    $firstIds = array_values(array_unique(array_filter(array_map(fn($d) => (int) $d['first_post_id'], $discs))));
    $firstBody = [];
    if ($firstIds) {
        foreach ($m->rows("SELECT id,content FROM bbs_posts WHERE id IN (" . implode(',', $firstIds) . ")") as $r) {
            $firstBody[(int) $r['id']] = (string) $r['content'];
        }
    }

    $tn = 0;
    foreach ($discs as $d) {
        $did = (int) $d['id'];
        if (isset($topicMap[$did])) {
            continue;
        }
        $uid  = (int) ($bbsUser[(int) $d['user_id']] ?? 0) ?: $adminId;
        $body = $m->flarumXml($firstBody[(int) $d['first_post_id']] ?? '');
        $body = $m->localizeImages($body, $uid, 'topic', ['source' => 'bbs', 'created_at' => substr((string) $d['created_at'], 0, 19)]);

        $title = trim((string) $d['title']) ?: ('未命名主题 ' . $did);
        $tid   = (int) Db::name('topics')->insertGetId([
            'board_id'      => (int) ($topicBoard[$did] ?? 0) ?: $defaultBoard,
            'user_id'       => $uid,
            'title'         => mb_substr($title, 0, 200),
            'content'       => $body,
            'views'         => (int) $d['view_count'],
            'replies'       => 0,
            'is_top'        => (int) $d['is_sticky'] > 0 ? 1 : 0,
            'is_closed'     => (int) $d['is_locked'] > 0 ? 1 : 0,
            'status'        => 1,
            'last_reply_at' => substr((string) ($d['last_posted_at'] ?: $d['created_at']), 0, 19),
            'last_reply_uid' => (int) ($bbsUser[(int) $d['last_posted_user_id']] ?? 0) ?: $uid,
            'created_at'    => substr((string) $d['created_at'], 0, 19),
            'updated_at'    => substr((string) ($d['last_posted_at'] ?: $d['created_at']), 0, 19),
        ]);
        $topicMap[$did] = $tid;
        Db::name('migrate_map')->insert(['kind' => 'bbs_discussion', 'src_id' => $did, 'dst_id' => $tid]);

        // 标签关联
        foreach ($m->rows("SELECT tag_id FROM bbs_discussion_tag WHERE discussion_id=?", [$did]) as $tr) {
            $tagId = (int) ($tagCloud[(int) $tr['tag_id']] ?? 0);
            if ($tagId) {
                Db::name('topic_tags')->insert(['topic_id' => $tid, 'tag_id' => $tagId]);
            }
        }
        $tn++;
    }

    echo "   主题 {$tn}/" . count($discs) . "\n";

    // 3) 回复（保持 parent_id 树状）
    $postMap = Db::name('migrate_map')->where('kind', 'bbs_post')->column('dst_id', 'src_id');
    $posts   = $m->rows("SELECT id,discussion_id,parent_id,number,created_at,user_id,content
                         FROM bbs_posts
                         WHERE number>1 AND hidden_at IS NULL
                         ORDER BY discussion_id,number");
    $rn = 0;
    foreach ($posts as $p) {
        $sid = (int) $p['id'];
        if (isset($postMap[$sid])) {
            continue;
        }
        $did = (int) $p['discussion_id'];
        $tid = (int) ($topicMap[$did] ?? 0);
        if (!$tid) {
            continue;
        }
        $uid  = (int) ($bbsUser[(int) $p['user_id']] ?? 0) ?: $adminId;
        $body = $m->flarumXml((string) $p['content']);
        $body = $m->localizeImages($body, $uid, 'reply', ['source' => 'bbs', 'topic_id' => $tid, 'created_at' => substr((string) $p['created_at'], 0, 19)]);

        $par   = (int) $p['parent_id'];
        $parId = $par ? (int) ($postMap[$par] ?? 0) : 0;

        $rid = (int) Db::name('replies')->insertGetId([
            'topic_id'   => $tid,
            'user_id'    => $uid,
            'parent_id'  => $parId,
            'quote_id'   => 0,
            'content'    => $body,
            'status'     => 1,
            'created_at' => substr((string) $p['created_at'], 0, 19),
        ]);
        $postMap[$sid] = $rid;
        Db::name('migrate_map')->insert(['kind' => 'bbs_post', 'src_id' => $sid, 'dst_id' => $rid]);
        $rn++;
        if ($rn % 100 === 0) {
            echo "   回复 {$rn}/" . count($posts) . "\n";
        }
    }

    // 4) 计数回写
    foreach ($topicMap as $srcDid => $tid) {
        $real = (int) Db::name('replies')->where('topic_id', $tid)->where('status', 1)->count();
        Db::name('topics')->where('id', $tid)->update(['replies' => $real]);
    }

    echo "   版块 " . count($tags) . " 个，回复 {$rn} 条\n";
}

// ---------------- 计数回写 ----------------

function stepStats(): void
{
    echo "→ 回写统计\n";

    Db::execute("UPDATE users u
        LEFT JOIN (SELECT user_id, COUNT(*) c FROM topics WHERE status=1 GROUP BY user_id) t ON t.user_id=u.id
        LEFT JOIN (SELECT user_id, COUNT(*) c FROM replies WHERE status=1 GROUP BY user_id) r ON r.user_id=u.id
        SET u.posts=IFNULL(t.c,0), u.replies=IFNULL(r.c,0)");

    Db::execute("UPDATE articles a
        LEFT JOIN (SELECT article_id, COUNT(*) c FROM comments WHERE status=1 GROUP BY article_id) cm ON cm.article_id=a.id
        SET a.comments=GREATEST(IFNULL(cm.c,0), a.comments)");

    Db::execute("UPDATE topics t
        LEFT JOIN (SELECT topic_id, COUNT(*) c FROM replies WHERE status=1 GROUP BY topic_id) rp ON rp.topic_id=t.id
        SET t.replies=IFNULL(rp.c,0)");

    echo "   用户/文章/主题计数已刷新\n";
}

// ---------------- 主流程 ----------------

$t0 = microtime(true);

if (in_array($step, ['users', 'all'], true)) {
    stepUsers($m);
}
if (in_array($step, ['articles', 'all'], true)) {
    stepArticles($m);
}
if (in_array($step, ['forum', 'all'], true)) {
    stepForum($m);
}
if (in_array($step, ['stats', 'all'], true)) {
    stepStats();
}

printf("耗时 %.1fs\n", microtime(true) - $t0);
if ($m->failed) {
    echo "失败图片 " . count($m->failed) . " 个（可重跑补齐）\n";
    file_put_contents(__DIR__ . '/failed.log', implode("\n", $m->failed) . "\n", FILE_APPEND);
}