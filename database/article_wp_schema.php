<?php
/**
 * 文章编辑扩展字段（WordPress 式基本设置）+ 文章标签关联表（幂等）
 * 运行：D:\anzhuang\BtSoft\php\82\php.exe database\article_wp_schema.php
 */
define('APP_PATH', 'app/');
require __DIR__ . '/../vendor/autoload.php';

$app = new think\App();
$app->initialize();

use think\facade\Db;

$have = array_column(Db::query('SHOW COLUMNS FROM articles'), 'Field');

$add = [
    'hide_sidebar'       => "ALTER TABLE `articles` ADD COLUMN `hide_sidebar` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '隐藏侧边栏'",
    'comment_author_only'=> "ALTER TABLE `articles` ADD COLUMN `comment_author_only` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '评论仅作者可见'",
    'top_in_category'    => "ALTER TABLE `articles` ADD COLUMN `top_in_category` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '在所属分类中置顶'",
    'source_name'        => "ALTER TABLE `articles` ADD COLUMN `source_name` VARCHAR(120) NOT NULL DEFAULT '' COMMENT '文章出处名称'",
    'source_url'         => "ALTER TABLE `articles` ADD COLUMN `source_url` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '文章出处链接'",
];

foreach ($add as $col => $sql) {
    if (in_array($col, $have, true)) {
        echo "skip {$col}", PHP_EOL;
        continue;
    }
    Db::execute($sql);
    echo "added {$col}", PHP_EOL;
}

Db::execute("CREATE TABLE IF NOT EXISTS `article_tags` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `article_id` INT NOT NULL DEFAULT 0,
  `tag_id` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_article_tag` (`article_id`,`tag_id`),
  KEY `idx_tag` (`tag_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='文章标签关联'");
echo "article_tags ready", PHP_EOL;

echo 'done', PHP_EOL;