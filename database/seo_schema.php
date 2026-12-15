<?php
/**
 * 文章 SEO 字段（幂等）
 * 运行：D:\anzhuang\BtSoft\php\82\php.exe database\seo_schema.php
 */
define('APP_PATH', 'app/');
require __DIR__ . '/../vendor/autoload.php';

$app = new think\App();
$app->initialize();

use think\facade\Db;

$table = 'articles';
$exists = Db::query('SHOW COLUMNS FROM ' . $table);
$have = array_column($exists, 'Field');

$add = [
    'seo_title'    => "ALTER TABLE `{$table}` ADD COLUMN `seo_title` VARCHAR(200) NOT NULL DEFAULT '' COMMENT 'SEO标题'",
    'seo_desc'     => "ALTER TABLE `{$table}` ADD COLUMN `seo_desc` VARCHAR(300) NOT NULL DEFAULT '' COMMENT 'SEO描述'",
    'seo_keywords' => "ALTER TABLE `{$table}` ADD COLUMN `seo_keywords` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'SEO关键词'",
    'seo_noindex'  => "ALTER TABLE `{$table}` ADD COLUMN `seo_noindex` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '禁止索引'",
];

foreach ($add as $col => $sql) {
    if (in_array($col, $have, true)) {
        echo "skip {$col}", PHP_EOL;
        continue;
    }
    Db::execute($sql);
    echo "added {$col}", PHP_EOL;
}

echo 'done', PHP_EOL;