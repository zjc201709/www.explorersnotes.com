<?php
/**
 * 角色与权限：建表 + 播种内置角色
 * 用法：php database/roles_schema.php
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
$app = new \think\App();
$app->initialize();

use think\facade\Db;

Db::execute("CREATE TABLE IF NOT EXISTS `roles` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(30) NOT NULL DEFAULT '',
  `slug` varchar(30) NOT NULL DEFAULT '',
  `is_admin` tinyint NOT NULL DEFAULT 0,
  `perms` text,
  `sort` int NOT NULL DEFAULT 0,
  `created_at` varchar(25) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='角色'");

echo "roles 表就绪\n";

$cols = Db::query("SHOW COLUMNS FROM `users` LIKE 'role_id'");
if (!$cols) {
    Db::execute("ALTER TABLE `users` ADD COLUMN `role_id` int NOT NULL DEFAULT 3");
    echo "users.role_id 已添加\n";
}

if (Db::name('roles')->count() === 0) {
    $all = ['admin.access', 'forum.topic.pin', 'forum.topic.lock', 'forum.topic.rename', 'forum.topic.move',
            'forum.topic.delete', 'forum.reply.delete', 'article.edit_any', 'article.delete_any',
            'comment.delete', 'user.manage'];
    $mod = ['admin.access', 'forum.topic.pin', 'forum.topic.lock', 'forum.topic.rename', 'forum.topic.move',
            'forum.topic.delete', 'forum.reply.delete', 'comment.delete'];

    Db::name('roles')->insertAll([
        ['name' => '管理员', 'slug' => 'admin', 'is_admin' => 1, 'perms' => json_encode($all, JSON_UNESCAPED_UNICODE), 'sort' => 1, 'created_at' => date('Y-m-d H:i:s')],
        ['name' => '版主', 'slug' => 'moderator', 'is_admin' => 1, 'perms' => json_encode($mod, JSON_UNESCAPED_UNICODE), 'sort' => 2, 'created_at' => date('Y-m-d H:i:s')],
        ['name' => '普通用户', 'slug' => 'user', 'is_admin' => 0, 'perms' => '[]', 'sort' => 3, 'created_at' => date('Y-m-d H:i:s')],
    ]);
    echo "已播种 3 个内置角色\n";
}

// 现有 admin 账号归入管理员角色
$adminRole = (int) Db::name('roles')->where('slug', 'admin')->value('id');
Db::name('users')->where('role', 'admin')->update(['role_id' => $adminRole]);
echo "管理员账号已绑定角色\n";

// 关注表
Db::execute("CREATE TABLE IF NOT EXISTS `topic_follows` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `topic_id` int NOT NULL DEFAULT 0,
  `user_id` int NOT NULL DEFAULT 0,
  `created_at` varchar(25) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk` (`topic_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='主题关注'");
echo "topic_follows 表就绪\n";