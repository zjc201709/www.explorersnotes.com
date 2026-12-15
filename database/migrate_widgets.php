<?php
/**
 * 小工具（widgets）表迁移：建表 + 写入默认小工具，可重复执行
 * 用法：php database/migrate_widgets.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = new think\App(__DIR__ . '/..');
$app->initialize();

use think\facade\Db;

$mysql = str_contains((string) config('database.default'), 'mysql');
$pk    = $mysql ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$int   = $mysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0';
$opt   = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

Db::execute("CREATE TABLE IF NOT EXISTS `widgets` (
    `id` {$pk},
    `area` VARCHAR(20) NOT NULL DEFAULT 'sidebar',
    `type` VARCHAR(30) NOT NULL DEFAULT 'text',
    `title` VARCHAR(80) NOT NULL DEFAULT '',
    `config` TEXT,
    `sort` {$int} DEFAULT 0,
    `status` {$int} DEFAULT 1,
    `created_at` VARCHAR(25) NOT NULL DEFAULT ''
){$opt}");
echo "✓ widgets 表已就绪\n";

if (Db::name('widgets')->count() > 0) {
    echo "→ 已存在小工具数据，跳过写入\n";
    exit;
}

$now = date('Y-m-d H:i:s');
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
echo "✓ 已写入 " . count($widgets) . " 个小工具\n";