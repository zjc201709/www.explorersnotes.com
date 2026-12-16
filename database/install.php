<?php
/**
 * 一键初始化数据库（建表 + 演示数据）
 * 用法：php database/install.php          追加安装（表已存在会跳过建表）
 *      php database/install.php --reset  清空重建（会删除所有数据）
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use think\facade\Db;

$driver = config('database.default');
$reset  = in_array('--reset', $argv ?? [], true);

$tables = ['settings', 'tags', 'topic_tags', 'replies', 'topics', 'boards', 'comments', 'articles', 'categories', 'users'];

if ($reset) {
    echo "→ 清理旧表...\n";
    foreach ($tables as $t) {
        try { Db::execute("DROP TABLE IF EXISTS `{$t}`"); } catch (\Throwable $e) {}
    }
    if ($driver === 'sqlite') {
        try { Db::execute('VACUUM'); } catch (\Throwable $e) {}
    }
}

$mysql = $driver === 'mysql';
$pk    = $mysql ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$int   = 'INT NOT NULL DEFAULT 0';
$str   = 'VARCHAR(255) NOT NULL DEFAULT \'\'';
$text  = $mysql ? 'TEXT' : 'TEXT';
$opt   = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

$ddl = [
    'users' => "CREATE TABLE IF NOT EXISTS `users` (
        `id` {$pk},
        `username` VARCHAR(50) NOT NULL,
        `nickname` VARCHAR(50) NOT NULL DEFAULT '',
        `email` VARCHAR(120) NOT NULL DEFAULT '',
        `password` VARCHAR(255) NOT NULL,
        `avatar` {$str},
        `bio` {$str},
        `role` VARCHAR(20) NOT NULL DEFAULT 'user',
        `status` TINYINT NOT NULL DEFAULT 1,
        `posts` {$int},
        `replies` {$int},
        `created_at` VARCHAR(25) NOT NULL DEFAULT '',
        `last_active_at` VARCHAR(25) NOT NULL DEFAULT '',
        `email_verified` TINYINT NOT NULL DEFAULT 0,
        `verify_token` VARCHAR(64) NOT NULL DEFAULT '',
        `verify_sent_at` VARCHAR(25) NOT NULL DEFAULT '',
        `reset_token` VARCHAR(64) NOT NULL DEFAULT '',
        `reset_expires` VARCHAR(25) NOT NULL DEFAULT '',
        `last_login_ip` VARCHAR(64) NOT NULL DEFAULT '',
        `last_login_ua` VARCHAR(255) NOT NULL DEFAULT '',
        `last_login_at` VARCHAR(25) NOT NULL DEFAULT '',
        `pending_nickname` VARCHAR(50) NOT NULL DEFAULT '',
        `pending_avatar` VARCHAR(255) NOT NULL DEFAULT '',
        `pending_at` VARCHAR(25) NOT NULL DEFAULT '',
        `notify_prefs` TEXT NULL
    ){$opt}",
    'categories' => "CREATE TABLE IF NOT EXISTS `categories` (
        `id` {$pk},
        `name` VARCHAR(50) NOT NULL,
        `slug` VARCHAR(60) NOT NULL DEFAULT '',
        `description` {$str},
        `sort` {$int},
        `created_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
    'articles' => "CREATE TABLE IF NOT EXISTS `articles` (
        `id` {$pk},
        `category_id` {$int},
        `user_id` {$int},
        `title` VARCHAR(200) NOT NULL DEFAULT '',
        `slug` VARCHAR(220) NOT NULL DEFAULT '',
        `cover` VARCHAR(500) NOT NULL DEFAULT '',
        `excerpt` VARCHAR(500) NOT NULL DEFAULT '',
        `content` {$text},
        `views` {$int},
        `comments` {$int},
        `is_top` TINYINT NOT NULL DEFAULT 0,
        `status` TINYINT NOT NULL DEFAULT 1,
        `created_at` VARCHAR(25) NOT NULL DEFAULT '',
        `updated_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
    'comments' => "CREATE TABLE IF NOT EXISTS `comments` (
        `id` {$pk},
        `article_id` {$int},
        `user_id` {$int},
        `parent_id` {$int},
        `content` {$text},
        `status` TINYINT NOT NULL DEFAULT 1,
        `created_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
    'boards' => "CREATE TABLE IF NOT EXISTS `boards` (
        `id` {$pk},
        `name` VARCHAR(50) NOT NULL,
        `slug` VARCHAR(60) NOT NULL DEFAULT '',
        `description` {$str},
        `color` VARCHAR(20) NOT NULL DEFAULT '#d9251d',
        `sort` {$int},
        `created_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
    'topics' => "CREATE TABLE IF NOT EXISTS `topics` (
        `id` {$pk},
        `board_id` {$int},
        `user_id` {$int},
        `title` VARCHAR(200) NOT NULL DEFAULT '',
        `content` {$text},
        `views` {$int},
        `replies` {$int},
        `is_top` TINYINT NOT NULL DEFAULT 0,
        `is_closed` TINYINT NOT NULL DEFAULT 0,
        `status` TINYINT NOT NULL DEFAULT 1,
        `last_reply_at` VARCHAR(25) NOT NULL DEFAULT '',
        `last_reply_uid` {$int},
        `created_at` VARCHAR(25) NOT NULL DEFAULT '',
        `updated_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
    'replies' => "CREATE TABLE IF NOT EXISTS `replies` (
        `id` {$pk},
        `topic_id` {$int},
        `user_id` {$int},
        `quote_id` {$int},
        `content` {$text},
        `status` TINYINT NOT NULL DEFAULT 1,
        `created_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
    'tags' => "CREATE TABLE IF NOT EXISTS `tags` (
        `id` {$pk},
        `name` VARCHAR(50) NOT NULL,
        `slug` VARCHAR(60) NOT NULL DEFAULT '',
        `created_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
    'topic_tags' => "CREATE TABLE IF NOT EXISTS `topic_tags` (
        `id` {$pk},
        `topic_id` {$int},
        `tag_id` {$int}
    ){$opt}",
    'settings' => "CREATE TABLE IF NOT EXISTS `settings` (
        `id` {$pk},
        `name` VARCHAR(60) NOT NULL,
        `value` VARCHAR(500) NOT NULL DEFAULT ''
    ){$opt}",
    'widgets' => "CREATE TABLE IF NOT EXISTS `widgets` (
        `id` {$pk},
        `area` VARCHAR(20) NOT NULL DEFAULT 'sidebar',
        `type` VARCHAR(30) NOT NULL DEFAULT 'text',
        `title` VARCHAR(80) NOT NULL DEFAULT '',
        `config` TEXT,
        `sort` {$int} DEFAULT 0,
        `status` {$int} DEFAULT 1,
        `created_at` VARCHAR(25) NOT NULL DEFAULT ''
    ){$opt}",
];

echo "→ 数据库驱动：{$driver}\n";
foreach ($ddl as $name => $sql) {
    Db::execute($sql);
    echo "   ✓ {$name}\n";
}

$indexes = [
    'CREATE INDEX IF NOT EXISTS idx_articles_cat ON `articles` (`category_id`)',
    'CREATE INDEX IF NOT EXISTS idx_articles_time ON `articles` (`created_at`)',
    'CREATE INDEX IF NOT EXISTS idx_comments_article ON `comments` (`article_id`)',
    'CREATE INDEX IF NOT EXISTS idx_topics_board ON `topics` (`board_id`)',
    'CREATE INDEX IF NOT EXISTS idx_topics_last ON `topics` (`last_reply_at`)',
    'CREATE INDEX IF NOT EXISTS idx_replies_topic ON `replies` (`topic_id`)',
];
if ($mysql) {
    // MySQL 不支持 CREATE INDEX IF NOT EXISTS，逐条容错执行
    $indexes = [
        'CREATE INDEX idx_articles_cat ON `articles` (`category_id`)',
        'CREATE INDEX idx_articles_time ON `articles` (`created_at`)',
        'CREATE INDEX idx_comments_article ON `comments` (`article_id`)',
        'CREATE INDEX idx_topics_board ON `topics` (`board_id`)',
        'CREATE INDEX idx_topics_last ON `topics` (`last_reply_at`)',
        'CREATE INDEX idx_replies_topic ON `replies` (`topic_id`)',
    ];
}
foreach ($indexes as $sql) {
    try { Db::execute($sql); } catch (\Throwable $e) {}
}

// ------------------- 演示数据 -------------------
$now = date('Y-m-d H:i:s');

if (Db::name('users')->count() > 0) {
    echo "→ 已有数据，跳过演示数据写入（如需重建请加 --reset）\n";
    exit;
}

echo "→ 写入演示数据...\n";

$uid = Db::name('users')->insertGetId([
    'username' => 'admin',
    'nickname' => '站长',
    'email'    => 'admin@example.com',
    'password' => password_hash('admin888', PASSWORD_DEFAULT),
    'role'     => 'admin',
    'bio'      => '站点管理员，负责内容与社区运营。',
    'status'   => 1,
    'created_at' => $now,
    'last_active_at' => $now,
]);

$demoUsers = [
    ['editor', '编辑小周', '记录与整理，让经验留下来。'],
    ['anran', '安然', '慢一点，也会到。'],
    ['lumo', '路末', '喜欢走路、拍照、写下见闻。'],
];
foreach ($demoUsers as $u) {
    Db::name('users')->insert([
        'username' => $u[0],
        'nickname' => $u[1],
        'email'    => $u[0] . '@example.com',
        'password' => password_hash('123456', PASSWORD_DEFAULT),
        'bio'      => $u[2],
        'role'     => 'user',
        'status'   => 1,
        'created_at' => $now,
        'last_active_at' => $now,
    ]);
}

$cats = [
    ['男性', 'men', '关于身体、护理与自我照顾的日常记录。'],
    ['羁绊', 'bond', '关系里的沟通、边界与相处。'],
    ['探索', 'explore', '新玩法、新场景与实地见闻。'],
    ['随笔', 'essay', '想到哪写到哪的碎碎念。'],
];
$catIds = [];
foreach ($cats as $i => $c) {
    $catIds[$c[1]] = Db::name('categories')->insertGetId([
        'name' => $c[0], 'slug' => $c[1], 'description' => $c[2], 'sort' => $i, 'created_at' => $now,
    ]);
}

$articles = [
    [
        'cat' => 'explore',
        'title' => '第一次探索前，值得先做好的 6 项准备',
        'cover' => '',
        'excerpt' => '很多人一上来就急着出发，结果到了现场才发现缺东少西。这篇把准备清单拆成可以直接照做的六步，从信息确认到应急方案。',
        'content' => "## 一、先把目标写下来\n\n探索这件事，最怕的是“说不清”。出门前用三句话写下你这次想得到什么：想看到什么、想学到什么、想验证什么。\n\n## 二、确认场地与时间\n\n- 场地是否对外开放，是否需要预约\n- 最晚返回时间与最后一班交通\n- 天气与备用方案\n\n## 三、装备清单\n\n1. 照明：头灯优先，手机手电只是备份\n2. 电源：充电宝 + 数据线\n3. 补给：水、热量密度高的食物\n4. 急救：创可贴、碘伏棉片、常用药\n\n## 四、告诉一个不在场的人\n\n把行程、同行人、预计返回时间发给一位朋友。这条看起来啰嗦，但它是所有户外活动的第一道保险。\n\n## 五、记录方式\n\n手机足够，但请提前清理存储。想拍视频的话，稳定器比高像素更重要。\n\n## 六、留一点余量\n\n计划里永远留出 20% 的时间。真正让人记住的，往往是计划之外的那一段。",
    ],
    [
        'cat' => 'men',
        'title' => '关于日常护理的几个常见误区',
        'cover' => '',
        'excerpt' => '清洁不是越用力越好，频率也不是越高越好。把常见误区梳理一遍，顺便给一份简单到能坚持的日常流程。',
        'content' => "## 误区一：洗得越勤越干净\n\n皮肤有自己的屏障，过度清洁反而更容易出问题。日常温水冲洗即可，重点在“温和”和“及时擦干”。\n\n## 误区二：所有产品都能混着用\n\n不同成分叠加可能互相抵消甚至刺激。换新产品时，一次只换一样，观察三到五天。\n\n## 误区三：出现不适先忍着\n\n持续的红、痒、痛，先停用所有新产品，再考虑就医。别把“忍一忍”当成经验。\n\n## 一份能坚持的流程\n\n- 早晚各一次温水清洁\n- 清洁后三分钟内保湿\n- 每周一次检查皮肤状态\n- 毛巾、贴身衣物单独清洗并晒干",
    ],
    [
        'cat' => 'bond',
        'title' => '边界、同意与沟通：关系里的三个关键词',
        'cover' => '',
        'excerpt' => '一段关系能走多远，往往不取决于激情，而取决于能不能把“我不太舒服”说出口。聊聊怎么建立可持续的沟通习惯。',
        'content' => "## 边界不是拒绝，是说明书\n\n说清楚“我可以接受什么、我不接受什么”，比事后抱怨有效得多。边界可以随时调整，前提是双方都知道。\n\n## 同意是持续的，不是一次性的\n\n同意可以撤回，也可以只针对某一件具体的事。任何时候的沉默都不等于同意。\n\n## 沟通的三种句式\n\n- 事实：昨天那件事，我听到的是……\n- 感受：我当时有点紧张\n- 请求：下次能不能先问我一句\n\n把这三句练熟，很多误会其实不会发生。",
    ],
    [
        'cat' => 'essay',
        'title' => '写投稿之前，先看看这份排版建议',
        'cover' => '',
        'excerpt' => '排版不是形式主义。同样的内容，分段清楚、重点明确，阅读完成率能差一倍。这里是一份十分钟就能上手的清单。',
        'content' => "## 标题\n\n控制在 20 字以内，把最有信息量的词放前面。\n\n## 开头\n\n前三行决定读者要不要继续。直接说结论，别铺垫。\n\n## 正文\n\n- 一段一个意思，超过五行就拆\n- 数字、步骤用列表\n- 图片放在对应段落之后\n\n## 结尾\n\n不要写“综上所述”。留一句具体的话，或者一个能引发回应的问题。",
    ],
    [
        'cat' => 'explore',
        'title' => '夜行记录：城市边缘的那条旧路',
        'cover' => '',
        'excerpt' => '一条被导航忽略的小路，走完用了四十分钟。记录一下路况、照明和需要注意的地方。',
        'content' => "路口没有灯，前两百米靠头灯。地面是碎石，鞋底要有纹路。\n\n中途有一段积水，绕行需要贴着围墙走。尽头是封闭的铁门，白天会开。\n\n如果只是散步，建议两人以上同行；如果想拍照，日落前半小时光线最好。",
    ],
    [
        'cat' => 'men',
        'title' => '装备入门：别一上来就买贵的',
        'cover' => '',
        'excerpt' => '新手最容易犯的错是把预算花在看起来最专业的那件东西上。按使用频率排序，钱应该这样花。',
        'content' => "## 先买会天天用的\n\n照明、背包、水壶——这三样决定体验下限。\n\n## 再买只在特定场景用的\n\n专业装备等你有明确需求再买，否则大概率吃灰。\n\n## 最后才考虑升级\n\n用满三个月再决定要不要换。真正的需求，用着用着才会浮出来。",
    ],
];
foreach ($articles as $i => $a) {
    $t = date('Y-m-d H:i:s', time() - (count($articles) - $i) * 86400 - $i * 3600);
    Db::name('articles')->insert([
        'category_id' => $catIds[$a['cat']],
        'user_id'     => $uid,
        'title'       => $a['title'],
        'slug'        => 'a' . ($i + 1),
        'cover'       => $a['cover'],
        'excerpt'     => $a['excerpt'],
        'content'     => $a['content'],
        'views'       => [3288, 1412, 2860, 967, 2301, 1804][$i] ?? 500,
        'comments'    => 0,
        'status'      => 1,
        'created_at'  => $t,
        'updated_at'  => $t,
    ]);
}

$boards = [
    ['探索开发', 'explore-dev', '玩法、工具与实战经验', '#d9251d'],
    ['提问讨论', 'qa-discuss', '有问题就问，别憋着', '#2f6fed'],
    ['成功经验', 'dev-case', '走通过的路，写下来给别人', '#16a34a'],
    ['好图鉴赏', 'gallery', '照片、截图与视觉记录', '#a855f7'],
    ['探索杂谈', 'ExploratoryChats', '想到什么聊什么', '#f59e0b'],
];
$boardIds = [];
foreach ($boards as $i => $b) {
    $boardIds[$b[1]] = Db::name('boards')->insertGetId([
        'name' => $b[0], 'slug' => $b[1], 'description' => $b[2], 'color' => $b[3], 'sort' => $i, 'created_at' => $now,
    ]);
}

$topics = [
    ['explore-dev', '论坛发帖规范与免责声明（新人必读）', "欢迎来到探索论坛。\n\n发帖前请确认：\n\n1. 内容真实、不侵权，图片需为本人拍摄或已获授权\n2. 禁止发布违法信息、涉及未成年人的内容\n3. 禁止人身攻击与地域歧视\n4. 转载注明出处\n\n违规内容将被删除，情节严重者封禁账号。", 1],
    ['explore-dev', '新人报到，说说你是怎么找到这里的', "先自我介绍一下吧：从哪来、平时喜欢做什么、最想在这看到什么内容。\n\n楼层不限，认真回复的都会加精。", 1],
    ['qa-discuss', '图片上传失败是什么原因？', "试了几次都提示上传失败，图片大概 3MB，是尺寸问题还是格式问题？", 0],
    ['gallery', '分享一组最近拍的夜景（附参数）', "机位在桥上，风有点大，三脚架压了包。\n\n参数：ISO 800，f/2.8，1/15s。\n\n欢迎交流。", 0],
    ['dev-case', '从零搭一个内容站：我的踩坑记录', "用 ThinkPHP 8.1 起的项目，记录几个实际遇到的问题：路由缓存、上传目录权限、分页参数保留。\n\n详细过程写在下面。", 0],
    ['ExploratoryChats', '你们一般怎么整理自己的照片？', "相册越存越乱，想听听大家的工作流。是按时间、地点还是项目分？", 0],
];
$topicIds = [];
foreach ($topics as $i => $t) {
    [$slug, $title, $content, $top] = $t;
    $created = date('Y-m-d H:i:s', time() - (count($topics) - $i) * 7200 - 1800);
    $id = Db::name('topics')->insertGetId([
        'board_id' => $boardIds[$slug],
        'user_id'  => $uid,
        'title'    => $title,
        'content'  => $content,
        'views'    => [1203, 866, 402, 731, 519, 288][$i] ?? 100,
        'replies'  => 0,
        'is_top'   => $top,
        'status'   => 1,
        'last_reply_at' => $created,
        'last_reply_uid' => $uid,
        'created_at' => $created,
        'updated_at' => $created,
    ]);
    $topicIds[] = $id;
}

$replySeed = [
    [0, '收到，先看完再发帖。'],
    [1, '从朋友那里知道的，平时喜欢徒步和拍照。'],
    [2, '大概率是尺寸超了，压缩到 2MB 以内再试。'],
    [3, '光比控制得不错，下次可以试试降 ISO 拉长曝光。'],
    [4, '上传目录权限记得给 www 用户写权限，这个坑我也踩过。'],
];
foreach ($replySeed as $r) {
    [$ti, $content] = $r;
    $topic = Db::name('topics')->where('id', $topicIds[$ti])->find();
    Db::name('replies')->insert([
        'topic_id' => $topicIds[$ti],
        'user_id'  => $uid,
        'content'  => $content,
        'status'   => 1,
        'created_at' => date('Y-m-d H:i:s', time() - (5 - $ti) * 3600),
    ]);
    Db::name('topics')->where('id', $topicIds[$ti])->update([
        'replies' => Db::raw('replies + 1'),
        'last_reply_at' => date('Y-m-d H:i:s', time() - (5 - $ti) * 3600),
        'last_reply_uid' => $uid,
    ]);
}

$tags = ['新人', '装备', '摄影', '安全', '沟通'];
foreach ($tags as $i => $t) {
    Db::name('tags')->insert(['name' => $t, 'slug' => 'tag' . ($i + 1), 'created_at' => $now]);
}

$settings = [
    'site_name'   => '手艺人',
    'site_slogan' => '倡导健康、开放地探索新玩法',
    'forum_name'  => '探索论坛',
    'site_notice' => '社区倡导理性讨论，请勿发布违法及侵权内容。',
    'site_icp'    => '',
    'login_limit_enable'  => '0',
    'login_limit_times'   => '5',
    'login_limit_minutes' => '5',
];
foreach ($settings as $k => $v) {
    Db::name('settings')->insert(['name' => $k, 'value' => $v]);
}

// 侧栏小工具（WordPress 风格）
$widgets = [
    ['sidebar', 'search',  '搜索',     ['limit' => 0], 1],
    ['sidebar', 'hot',     '热门文章', ['limit' => 6], 2],
    ['sidebar', 'comments','最新评论', ['limit' => 5], 3],
    ['sidebar', 'category','文章分类', ['limit' => 20], 4],
    ['sidebar', 'tags',    '标签云',   ['limit' => 24], 5],
    ['sidebar', 'forum',   '论坛新帖', ['limit' => 6], 6],
    ['sidebar', 'text',    '关于本站', ['text' => '记录探索、护理与沟通的日常实践。这里没有标准答案，只有彼此可参考的经验。欢迎在论坛里交流。'], 7],
    ['footer',  'text',    '关于我们', ['text' => '手艺人 · 一个记录手艺与探索的内容社区。'], 1],
    ['footer',  'category','内容分类', ['limit' => 8], 2],
    ['footer',  'forum',   '社区入口', ['limit' => 4], 3],
];
foreach ($widgets as $w) {
    Db::name('widgets')->insert([
        'area'       => $w[0],
        'type'       => $w[1],
        'title'      => $w[2],
        'config'     => json_encode($w[3], JSON_UNESCAPED_UNICODE),
        'sort'       => $w[4],
        'status'     => 1,
        'created_at' => $now,
    ]);
}

echo "\n✓ 安装完成\n";
echo "  博客首页：/        论坛：/bbs\n";
echo "  后台：/admin      管理员账号：admin / admin888\n";
echo "  演示用户：editor、anran、lumo  密码：123456\n";