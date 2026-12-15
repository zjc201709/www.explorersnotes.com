<?php
/**
 * 迁移前置：给本地库补字段 / 建映射表
 * 只改本地 syr 库，源库一律只读。
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$app    = new think\App();
$app->initialize();
use think\facade\Db;

function tryExec(string $sql, string $label): void
{
    try {
        Db::execute($sql);
        echo "   ✓ {$label}\n";
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        if (str_contains($msg, 'Duplicate column') || str_contains($msg, 'already exists') || str_contains($msg, 'Duplicate key name')) {
            echo "   · {$label}（已存在，跳过）\n";
        } else {
            echo "   ✗ {$label}：{$msg}\n";
        }
    }
}

echo "→ 补充本地库结构\n";

// 回复树
tryExec("ALTER TABLE `replies` ADD COLUMN `parent_id` INT NOT NULL DEFAULT 0", 'replies.parent_id');

// 用户扩展
tryExec("ALTER TABLE `users` ADD COLUMN `source` VARCHAR(20) NOT NULL DEFAULT 'local'", 'users.source');
tryExec("ALTER TABLE `users` ADD COLUMN `wp_id` INT NOT NULL DEFAULT 0", 'users.wp_id');
tryExec("ALTER TABLE `users` ADD COLUMN `bbs_id` INT NOT NULL DEFAULT 0", 'users.bbs_id');

// 来源映射（可重跑、可回溯）
tryExec("CREATE TABLE IF NOT EXISTS `migrate_map` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `kind` VARCHAR(30) NOT NULL,
    `src_id` INT NOT NULL DEFAULT 0,
    `dst_id` INT NOT NULL DEFAULT 0,
    UNIQUE KEY `uk_kind_src` (`kind`, `src_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'migrate_map');

// 用户图库
tryExec("CREATE TABLE IF NOT EXISTS `user_media` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL DEFAULT 0,
    `kind` VARCHAR(20) NOT NULL DEFAULT 'image',
    `path` VARCHAR(500) NOT NULL DEFAULT '',
    `thumb` VARCHAR(500) NOT NULL DEFAULT '',
    `origin` VARCHAR(600) NOT NULL DEFAULT '',
    `source` VARCHAR(20) NOT NULL DEFAULT '',
    `article_id` INT NOT NULL DEFAULT 0,
    `topic_id` INT NOT NULL DEFAULT 0,
    `reply_id` INT NOT NULL DEFAULT 0,
    `filesize` INT NOT NULL DEFAULT 0,
    `created_at` VARCHAR(25) NOT NULL DEFAULT '',
    KEY `idx_media_user` (`user_id`),
    KEY `idx_media_origin` (`origin`(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'user_media');

echo "完成。\n";