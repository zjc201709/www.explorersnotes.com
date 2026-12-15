<?php
/**
 * 顶部导航菜单：建表 + 首次播种（沿用站点现有导航结构）
 * 用法：php database/navs_schema.php
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
$app = new \think\App();
$app->initialize();

use think\facade\Db;

Db::execute("CREATE TABLE IF NOT EXISTS `navs` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL DEFAULT '',
  `url` varchar(255) NOT NULL DEFAULT '/',
  `icon` varchar(30) NOT NULL DEFAULT '',
  `target` varchar(10) NOT NULL DEFAULT '_self',
  `role` varchar(10) NOT NULL DEFAULT 'all',
  `sort` int NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1,
  `created_at` varchar(25) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='顶部导航菜单'");

echo "navs 表就绪\n";

if (Db::name('navs')->count() > 0) {
    echo "已有 " . Db::name('navs')->count() . " 条导航，跳过播种\n";
    exit;
}

$rows = [];
$i    = 0;

$rows[] = ['name' => '首页', 'url' => '/', 'icon' => 'home', 'role' => 'all', 'sort' => ++$i];

$iconMap = ['men' => 'user', 'bond' => 'heart', 'explore' => 'compass'];
foreach (Db::name('categories')->order('sort asc,id asc')->select() as $c) {
    $rows[] = [
        'name' => $c['name'],
        'url'  => '/archives/category/' . $c['slug'],
        'icon' => $iconMap[$c['slug']] ?? 'edit',
        'role' => 'all',
        'sort' => ++$i,
    ];
}

$rows[] = ['name' => setting('forum_name', '探索论坛'), 'url' => '/bbs', 'icon' => 'chat', 'role' => 'all', 'sort' => ++$i];
$rows[] = ['name' => '标签', 'url' => '/bbs/tags', 'icon' => 'tag', 'role' => 'all', 'sort' => ++$i];
$rows[] = ['name' => '个人中心', 'url' => '/user', 'icon' => 'user', 'role' => 'user', 'sort' => ++$i];
$rows[] = ['name' => '管理', 'url' => '/admin', 'icon' => 'settings', 'role' => 'admin', 'sort' => ++$i];
$rows[] = ['name' => '登录', 'url' => '/login', 'icon' => 'login', 'role' => 'guest', 'sort' => ++$i];

foreach ($rows as $r) {
    $r['target']     = '_self';
    $r['status']     = 1;
    $r['created_at'] = date('Y-m-d H:i:s');
    Db::name('navs')->insert($r);
}

echo "已播种 " . count($rows) . " 条导航\n";