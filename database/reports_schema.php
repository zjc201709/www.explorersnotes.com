<?php
/**
 * 举报：建表
 * 用法：php database/reports_schema.php
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
$app = new \think\App();
$app->initialize();

use think\facade\Db;

Db::execute("CREATE TABLE IF NOT EXISTS `reports` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `target_type` varchar(20) NOT NULL DEFAULT 'topic',
  `target_id` int NOT NULL DEFAULT 0,
  `parent_id` int NOT NULL DEFAULT 0,
  `reporter_id` int NOT NULL DEFAULT 0,
  `reason` varchar(40) NOT NULL DEFAULT '',
  `detail` varchar(500) NOT NULL DEFAULT '',
  `status` tinyint NOT NULL DEFAULT 0,
  `handler_id` int NOT NULL DEFAULT 0,
  `handled_at` varchar(25) NOT NULL DEFAULT '',
  `created_at` varchar(25) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_target` (`target_type`,`target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='内容举报'");

echo "reports 表就绪\n";