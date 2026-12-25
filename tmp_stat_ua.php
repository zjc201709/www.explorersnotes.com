<?php
require __DIR__ . '/vendor/autoload.php';
$app = new \think\App();
$app->initialize();
use think\facade\Db;

echo "== UA 分布 ==\n";
foreach (Db::query("SELECT SUBSTRING(`browser`,1,30) b, COUNT(*) c FROM stat_visits GROUP BY b ORDER BY c DESC LIMIT 10") as $r) {
    echo $r['b'] . ' => ' . $r['c'] . PHP_EOL;
}
echo "== 会话 UA ==\n";
foreach (Db::query("SELECT SUBSTRING(`browser`,1,30) b, COUNT(*) c FROM stat_sessions GROUP BY b ORDER BY c DESC LIMIT 10") as $r) {
    echo $r['b'] . ' => ' . $r['c'] . PHP_EOL;
}
echo "== 最近 IP ==\n";
foreach (Db::query("SELECT ip, COUNT(*) c, MAX(created_at) t FROM stat_visits GROUP BY ip ORDER BY t DESC LIMIT 10") as $r) {
    echo $r['ip'] . ' => ' . $r['c'] . ' ' . $r['t'] . PHP_EOL;
}
echo 'PV total=' . Db::name('stat_visits')->count() . PHP_EOL;
