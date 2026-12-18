<?php
// 一次性迁移：主题置顶增加范围（1=仅所在版块/标签，2=全站）
$env = parse_ini_file(__DIR__ . '/../.env');
$pdo = new PDO(
    "mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4",
    $env['DB_USER'],
    $env['DB_PASS']
);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = $pdo->query("SHOW COLUMNS FROM topics LIKE 'pin_scope'")->fetchAll();
if (!$cols) {
    $pdo->exec("ALTER TABLE topics ADD COLUMN pin_scope TINYINT(1) NOT NULL DEFAULT 0 COMMENT '0不置顶 1版块/标签内置顶 2全站置顶' AFTER is_top");
    echo "added column pin_scope\n";
} else {
    echo "column exists\n";
}
$pdo->exec("UPDATE topics SET pin_scope = 2 WHERE is_top = 1 AND pin_scope = 0");
$n = $pdo->query("SELECT COUNT(*) FROM topics WHERE is_top = 1")->fetchColumn();
echo "pinned total={$n}\n";