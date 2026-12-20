<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/**
 * 邮件发送任务：创建后成为后台任务，逐封按间隔发送，可暂停/继续/终止。
 * 记录每封收件人，失败可单独重发。
 */
class MailTask
{
    public static function ensureTables(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            Db::execute(
                "CREATE TABLE IF NOT EXISTS `mail_tasks` (
                  `id` int unsigned NOT NULL AUTO_INCREMENT,
                  `name` varchar(120) NOT NULL DEFAULT '',
                  `template_id` int unsigned NOT NULL DEFAULT 0,
                  `scene` varchar(20) NOT NULL DEFAULT '',
                  `rec_type` varchar(20) NOT NULL DEFAULT '',
                  `rec_id` int unsigned NOT NULL DEFAULT 0,
                  `role_id` int unsigned NOT NULL DEFAULT 0,
                  `verified` varchar(20) NOT NULL DEFAULT 'all',
                  `ttl` int NOT NULL DEFAULT 30,
                  `interval_ms` int NOT NULL DEFAULT 10000,
                  `secret` varchar(40) NOT NULL DEFAULT '',
                  `total` int NOT NULL DEFAULT 0,
                  `sent` int NOT NULL DEFAULT 0,
                  `failed` int NOT NULL DEFAULT 0,
                  `status` tinyint NOT NULL DEFAULT 0,
                  `note` varchar(255) NOT NULL DEFAULT '',
                  `created_at` datetime DEFAULT NULL,
                  `started_at` datetime DEFAULT NULL,
                  `retry_round` tinyint NOT NULL DEFAULT 0,
                  `auto_resume_at` datetime DEFAULT NULL,
                  `updated_at` datetime DEFAULT NULL,
                  PRIMARY KEY (`id`),
                  KEY `idx_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
            Db::execute(
                "CREATE TABLE IF NOT EXISTS `mail_task_items` (
                  `id` int unsigned NOT NULL AUTO_INCREMENT,
                  `task_id` int unsigned NOT NULL DEFAULT 0,
                  `user_id` int unsigned NOT NULL DEFAULT 0,
                  `email` varchar(190) NOT NULL DEFAULT '',
                  `status` tinyint NOT NULL DEFAULT 0,
                  `error` varchar(500) NOT NULL DEFAULT '',
                  `attempt` tinyint NOT NULL DEFAULT 0,
                  `sent_at` datetime DEFAULT NULL,
                  PRIMARY KEY (`id`),
                  KEY `idx_task` (`task_id`, `status`),
                  KEY `idx_email` (`email`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
            // 老表补列：补发轮次（子任务轮次，不新建任务）
            foreach ([
                ['mail_tasks', 'retry_round', "ALTER TABLE `mail_tasks` ADD COLUMN `retry_round` tinyint NOT NULL DEFAULT 0"],
                ['mail_task_items', 'attempt', "ALTER TABLE `mail_task_items` ADD COLUMN `attempt` tinyint NOT NULL DEFAULT 0"],
                ['mail_tasks', 'auto_resume_at', "ALTER TABLE `mail_tasks` ADD COLUMN `auto_resume_at` datetime DEFAULT NULL"],
            ] as $c) {
                try {
                    $has = Db::query("SHOW COLUMNS FROM `{$c[0]}` LIKE '{$c[1]}'");
                    if (!$has) {
                        Db::execute($c[2]);
                    }
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /** 收件人（按筛选条件） */
    public static function recipients(int $roleId = 0, string $verified = 'all'): array
    {
        $q = Db::name('users')->where('status', 1)->where('email', '<>', '');
        if ($roleId > 0) {
            $q->where('role_id', $roleId);
        }
        if ($verified === 'verified') {
            $q->where('email_verified', 1);
        } elseif ($verified === 'unverified') {
            $q->where('email_verified', 0);
        }
        foreach (mail_block_suffixes() as $suffix) {
            $q->whereRaw('LOWER(email) NOT LIKE ?', ['%@' . $suffix]);
        }
        $rows = $q->field('id,email')->order('id asc')->limit(5000)->select()->toArray();
        $out = [];
        $rejected = mail_reject_hits(array_column($rows, 'email'));
        foreach ($rows as $r) {
            $e = (string) $r['email'];
            if ($e === '' || mail_blocked($e) || isset($rejected[strtolower($e)])) {
                continue;
            }
            $out[] = ['user_id' => (int) $r['id'], 'email' => $e];
        }
        return $out;
    }

    /** 创建任务（把收件人快照写进 items） */
    public static function create(array $opt): array
    {
        self::ensureTables();
        $emails = $opt['emails'] ?? null;
        if (!is_array($emails)) {
            $emails = self::recipients((int) ($opt['role_id'] ?? 0), (string) ($opt['verified'] ?? 'all'));
        }
        if (!$emails) {
            return [false, '没有可发送的收件人'];
        }
        // 拒收名单里的地址不建任务项（需先在发信日志页放出）
        $rejected = mail_reject_hits(array_column($emails, 'email'));
        $skippedReject = 0;
        if ($rejected) {
            $emails = array_values(array_filter($emails, function ($e) use ($rejected, &$skippedReject) {
                if (isset($rejected[strtolower((string) $e['email'])])) {
                    $skippedReject++;
                    return false;
                }
                return true;
            }));
        }
        if (!$emails) {
            return [false, '收件人都在拒收名单中（共 ' . $skippedReject . ' 个），需先手动放出'];
        }
        $interval = (int) ($opt['interval_ms'] ?? 10000);
        $interval = max(1000, min(3600000, $interval));

        $id = Db::name('mail_tasks')->insertGetId([
            'name'        => (string) ($opt['name'] ?? ('群发 ' . date('m-d H:i'))),
            'template_id' => (int) ($opt['template_id'] ?? 0),
            'scene'       => (string) ($opt['scene'] ?? ''),
            'rec_type'    => (string) ($opt['rec_type'] ?? ''),
            'rec_id'      => (int) ($opt['rec_id'] ?? 0),
            'role_id'     => (int) ($opt['role_id'] ?? 0),
            'verified'    => (string) ($opt['verified'] ?? 'all'),
            'ttl'         => (int) ($opt['ttl'] ?? 30),
            'interval_ms' => $interval,
            'secret'      => bin2hex(random_bytes(16)),
            'total'       => count($emails),
            'status'      => 0,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        $rows = [];
        foreach ($emails as $e) {
            $rows[] = [
                'task_id' => (int) $id,
                'user_id' => (int) ($e['user_id'] ?? 0),
                'email'   => (string) ($e['email'] ?? $e),
                'status'  => 0,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Db::name('mail_task_items')->insertAll($chunk);
        }
        return [true, (int) $id];
    }

    /** 运行任务：返回 [处理数, 状态说明] */
    public static function run(int $id, int $maxSeconds = 50, int $batch = 200): array
    {
        self::ensureTables();
        // 单任务互斥：定时钩子、后台自动触发、手动继续可能同时进来，
        // 没有锁会同一封信发两遍，进度也会冲过总数（例如 33/30）
        $lock = 'syr_mailtask_' . $id;
        try {
            $got = Db::query('SELECT GET_LOCK(?, 0) AS l', [$lock]);
        } catch (\Throwable $e) {
            $got = [['l' => 1]];
        }
        if (empty($got[0]['l'])) {
            return [0, '该任务正在发送中'];
        }
        try {
            // 到点自动恢复：因每小时上限暂停的任务，过了整点自己继续
            self::resumeDue($id);
            return self::runBody($id, $maxSeconds, $batch);
        } finally {
            try {
                Db::execute('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (\Throwable $e) {
            }
        }
    }

    /** 发送循环（调用前已经拿到任务锁） */
    private static function runBody(int $id, int $maxSeconds, int $batch): array
    {
        $task = Db::name('mail_tasks')->where('id', $id)->find();
        if (!$task) {
            return [0, '任务不存在'];
        }
        if ((int) $task['status'] === 3 || (int) $task['status'] === 4) {
            return [0, '任务已结束'];
        }
        if ((int) $task['status'] === 2) {
            return [0, '任务已暂停'];
        }
        $tpl = mail_template((int) $task['template_id']);
        if (!$tpl) {
            // 模板被删了：暂停而不是终止，配好模板后还能继续
            Db::name('mail_tasks')->where('id', $id)->update(['status' => 2, 'note' => '模板不存在，已暂停']);
            return [0, '模板不存在'];
        }
        $scene = (string) ($task['scene'] ?? '');
        if (!isset(mail_scenes()[$scene])) {
            $scene = (string) ($tpl['scene'] ?? 'notice');
        }

        Db::name('mail_tasks')->where('id', $id)->update([
            'status'     => 1,
            'started_at' => $task['started_at'] ?: date('Y-m-d H:i:s'),
        ]);

        $interval = max(300, (int) $task['interval_ms']);
        $siteName = (string) setting('site_name', '探索者笔记');
        $rec = null;
        if ((int) $task['rec_id'] > 0) {
            $rec = mail_pick_content((string) $task['rec_type'], (int) $task['rec_id']);
        }

        $deadline = time() + max(5, $maxSeconds);
        $done = 0;
        $hardStop = '';

        while (time() < $deadline) {
            $fresh = Db::name('mail_tasks')->where('id', $id)->field('status,sent,failed,total')->find();
            if (!$fresh || in_array((int) $fresh['status'], [2, 4, 3], true)) {
                break;
            }
            // 已发够总数（或累计成功+失败达到总数）就停止，绝不越过 total 继续发
            $reached = ((int) $fresh['sent'] + (int) $fresh['failed']) >= (int) $fresh['total'];
            if ($reached) {
                $leftNow = (int) Db::name('mail_task_items')->where('task_id', $id)->where('status', 0)->count();
                if ($leftNow === 0) {
                    break;
                }
            }
            $items = Db::name('mail_task_items')->where('task_id', $id)->where('status', 0)
                ->order('id asc')->limit($batch)->select()->toArray();
            if (!$items) {
                break;
            }
            foreach ($items as $i => $it) {
                if (time() >= $deadline) {
                    break;
                }
                // 每封发送前确认任务状态：被暂停/终止就立刻停手，不再自动续发
                $live = (int) Db::name('mail_tasks')->where('id', $id)->value('status');
                if (in_array($live, [2, 3, 4], true)) {
                    break 2;
                }
                // 每小时发送上限（全站合计）：到量就暂停，下个整点自动继续
                $hourLimit = (int) setting('mail_hour_limit', '45');
                if ($hourLimit > 0 && self::hourlyUsed() >= $hourLimit) {
                    // 撞到每小时上限后，整整等 1 小时再继续（不按正点算）
        $nextHour = time() + 3600;
                    Db::name('mail_tasks')->where('id', $id)->update([
                        'status'         => 2,
                        'auto_resume_at' => date('Y-m-d H:i:s', $nextHour),
                        'note'           => '已达每小时上限 ' . $hourLimit . ' 封，' . date('H:i', $nextHour) . ' 自动继续',
                        'updated_at'     => date('Y-m-d H:i:s'),
                    ]);
                    return [$done, '已达每小时上限 ' . $hourLimit . ' 封，' . date('H:i', $nextHour) . ' 后自动继续'];
                }
                if ($i > 0) {
                    usleep($interval * 1000);
                }
                // 拒收名单：被拒收/地址不存在的地址直接不发，等人工放出
                if (mail_reject_has((string) $it['email'])) {
                    $why = '地址在拒收名单中（被拒收/不存在），需在发信日志页手动放出后才会再发';
                    Db::name('mail_task_items')->where('id', $it['id'])->update([
                        'status'  => 3,
                        'error'   => $why,
                        'sent_at' => date('Y-m-d H:i:s'),
                    ]);
                    Db::name('mail_tasks')->where('id', $id)->update([
                        'failed'     => Db::raw('`failed` + 1'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    $done++;
                    continue;
                }
                [$ok, $why] = self::sendOne($it, $tpl, $scene, $task, $siteName, $rec);
                Db::name('mail_task_items')->where('id', $it['id'])->update([
                    'status'  => $ok ? 1 : 2,
                    'error'   => mb_substr((string) $why, 0, 480),
                    'sent_at' => date('Y-m-d H:i:s'),
                ]);
                if (!$ok) {
                    // 被拒收 / 地址不存在 → 收进拒收名单
                    $kind = mail_log_kind((string) $why);
                    if (in_array($kind, ['spam', 'invalid'], true)) {
                        mail_reject_add((string) $it['email'], $kind, (string) $why);
                    }
                }
                Db::name('mail_tasks')->where('id', $id)->update([
                    'sent'       => Db::raw('`sent` + ' . ($ok ? 1 : 0)),
                    'failed'     => Db::raw('`failed` + ' . ($ok ? 0 : 1)),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                mail_log_add([
                    'batch_no'    => 'T' . $id,
                    'template_id' => (int) $task['template_id'],
                    'scene'       => $scene,
                    'user_id'     => (int) $it['user_id'],
                    'email'       => (string) $it['email'],
                    'subject'     => '',
                    'ok'          => $ok,
                    'error'       => $why,
                ]);
                $done++;
                if (!$ok && preg_match('/quota|limit|exceed|too many|5\.4\.5|5\.4\.6|5\.7\.(1|0)|unusual|sending activity|try after|rate/i', (string) $why)) {
                    $hardStop = '服务端配额或限流：' . mb_substr((string) $why, 0, 120);
                    break 2;
                }
            }
        }

        $left = (int) Db::name('mail_task_items')->where('task_id', $id)->where('status', 0)->count();
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        $cur = Db::name('mail_tasks')->where('id', $id)->field('status')->find();
        $curStatus = (int) ($cur['status'] ?? 0);
        // 暂停 / 终止 / 已完成：保持用户设定，绝不自动改回「待发送」
        if (in_array($curStatus, [2, 3, 4], true)) {
            Db::name('mail_tasks')->where('id', $id)->update($update);
            $labels = [2 => '已暂停', 3 => '已完成', 4 => '任务已终止'];
            return [$done, $labels[$curStatus]];
        }
        if ($hardStop !== '') {
            $update['status'] = 2;
            $update['note']   = $hardStop;
        } elseif ($left === 0) {
            $update['status'] = 3;
            $update['note']   = '已完成';
        } else {
            $update['status'] = 0;
        }
        Db::name('mail_tasks')->where('id', $id)->update($update);

        return [$done, $hardStop !== '' ? $hardStop : ($left === 0 ? '已完成' : ('剩余 ' . $left . ' 封'))];
    }

    /** 发一封 */
    private static function sendOne(array $it, array $tpl, string $scene, array $task, string $siteName, ?array $rec): array
    {
        $email = (string) $it['email'];
        if (mail_blocked($email)) {
            return [false, '邮箱后缀已屏蔽'];
        }
        $u = null;
        if ((int) $it['user_id'] > 0) {
            $u = Db::name('users')->where('id', (int) $it['user_id'])
                ->field('id,username,nickname,email,verify_token')->find();
        }
        $nick = (string) ($u['nickname'] ?? '') ?: (string) ($u['username'] ?? '');
        if ($nick === '') {
            $nick = strstr($email, '@', true) ?: '朋友';
        }
        $link = '';
        $expiresText = '';
        $expiresIn = '';
        $ttl = max(5, (int) $task['ttl']);

        if ($scene === 'reset' && $u) {
            [$token, $exp] = issue_reset_token((int) $u['id'], $ttl);
            $link = reset_link($token);
            $expiresText = date('Y-m-d H:i', strtotime($exp));
            $expiresIn = human_minutes($ttl);
        } elseif ($scene === 'activate' && $u) {
            $token = (string) ($u['verify_token'] ?? '');
            if ($token === '') {
                $token = bin2hex(random_bytes(20));
                Db::name('users')->where('id', $u['id'])->update([
                    'verify_token'   => $token,
                    'verify_sent_at' => date('Y-m-d H:i:s'),
                ]);
            }
            $link = site_base() . '/verify/' . $token;
            $expiresText = date('Y-m-d H:i', time() + 86400 * 365);
            $expiresIn = '长期';
        }

        $vars = [
            'site'       => $siteName,
            'nickname'   => $nick,
            'username'   => (string) ($u['username'] ?? ''),
            'email'      => $email,
            'link'       => $link,
            'expires'    => $expiresText,
            'expires_in' => $expiresIn,
            'date'       => date('Y-m-d H:i:s'),
            'title'      => (string) ($tpl['name'] ?? ''),
            'actor'      => $siteName,
            'excerpt'    => '',
        ];
        if ($rec) {
            $vars['rec_item'] = $rec;
            if ($link === '') {
                $link = (string) ($rec['url'] ?? '');
            }
        }
        $mail = mail_compose($tpl, $vars, ['link' => $link]);
        return send_mail_detail($email, $mail['subject'], $mail['html']);
    }

    /** 本小时内已发送的封数（全站合计，成功+失败都算） */
    public static function hourlyUsed(): int
    {
        $start = date('Y-m-d H:00:00');
        try {
            return (int) Db::name('mail_task_items')->where('sent_at', '>=', $start)
                ->whereIn('status', [1, 2])->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 到点自动恢复因每小时上限而暂停的任务 */
    public static function resumeDue(?int $id = null): int
    {
        $q = Db::name('mail_tasks')->where('status', 2)
            ->whereNotNull('auto_resume_at')->where('auto_resume_at', '<=', date('Y-m-d H:i:s'));
        if ($id !== null) {
            $q->where('id', $id);
        }
        $ids = $q->column('id');
        foreach ($ids as $tid) {
            Db::name('mail_tasks')->where('id', (int) $tid)->update([
                'status'         => 0,
                'auto_resume_at' => null,
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
        }
        return count($ids);
    }

    /** 单任务详情 */
    public static function find(int $id): ?array
    {
        self::ensureTables();
        $r = Db::name('mail_tasks')->where('id', $id)->find();
        if (!$r) {
            return null;
        }
        $c = self::counts($id);
        $total = max(1, (int) ($c['total'] ?? 0) ?: (int) $r['total']);
        $finished = (int) $c['ok'] + (int) $c['fail'] + (int) $c['skip'];
        $r['done'] = $finished;
        $r['pct']  = min(100, (int) round($finished / $total * 100));
        $r['status_text'] = [0 => '待发送', 1 => '发送中', 2 => '已暂停', 3 => '已完成', 4 => '已终止'][(int) $r['status']] ?? '未知';
        $r['interval_text'] = round(((int) $r['interval_ms']) / 1000, 1) . ' 秒/封';
        // 剩余只看真正还没处理的（未发送的不算剩余）
        $r['left'] = (int) $c['pending'];
        $r['eta'] = $r['left'] > 0 ? (int) ceil($r['left'] * ((int) $r['interval_ms'] + 400) / 1000) : 0;
        unset($r['secret']);
        return $r;
    }

    /** 设置任务状态：1 继续、2 暂停、4 终止 */
    public static function setStatus(int $id, int $status): bool
    {
        self::ensureTables();
        if (!in_array($status, [1, 2, 4], true)) {
            return false;
        }
        $row = Db::name('mail_tasks')->where('id', $id)->find();
        if (!$row) {
            return false;
        }
        Db::name('mail_tasks')->where('id', $id)->update([
            'status'         => $status,
            'auto_resume_at' => null, // 手动操作一律取消「整点自动继续」
            'note'           => $status === 2 ? '手动暂停' : ($status === 4 ? '手动终止' : ''),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
        if ($status === 4) {
            // 终止：把没轮到的人标成「未发送」，报告里能单独列出来补发
            Db::name('mail_task_items')->where('task_id', $id)->where('status', 0)
                ->update(['status' => 3, 'error' => '任务已终止，尚未发送']);
        }
        return true;
    }

    /** 状态统计：成功 / 失败 / 未发送 / 待发 */
    public static function counts(int $id): array
    {
        self::ensureTables();
        $out = ['ok' => 0, 'fail' => 0, 'skip' => 0, 'pending' => 0, 'total' => 0];
        try {
            $rows = Db::query(
                'SELECT `status`, COUNT(*) c FROM `mail_task_items` WHERE `task_id` = ? GROUP BY `status`',
                [$id]
            );
            foreach ($rows as $r) {
                $s = (int) $r['status'];
                $c = (int) $r['c'];
                $out['total'] += $c;
                if ($s === 1) {
                    $out['ok'] = $c;
                } elseif ($s === 2) {
                    $out['fail'] = $c;
                } elseif ($s === 3) {
                    $out['skip'] = $c;
                } else {
                    $out['pending'] = $c;
                }
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** 明细分页：$status = all|ok|fail|skip|pending */
    public static function items(int $id, string $status = 'all', int $page = 1, int $size = 50): array
    {
        self::ensureTables();
        $q = Db::name('mail_task_items')->where('task_id', $id);
        if ($status === 'ok') {
            $q->where('status', 1);
        } elseif ($status === 'fail') {
            $q->where('status', 2);
        } elseif ($status === 'skip') {
            $q->where('status', 3);
        } elseif ($status === 'pending') {
            $q->where('status', 0);
        }
        $total = (int) (clone $q)->count();
        $rows = $q->order('id desc')->page($page, $size)->select()->toArray();
        $labels = [0 => '待发送', 1 => '成功', 2 => '失败', 3 => '未发送'];
        foreach ($rows as &$r) {
            $r['status_text'] = $labels[(int) $r['status']] ?? '未知';
            $r['round_no']    = (int) ($r['attempt'] ?? 0) + 1;
        }
        unset($r);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'last' => max(1, (int) ceil($total / $size))];
    }

    /** 取某些项对应的收件人（用于重发） */
    public static function emailsByIds(array $itemIds): array
    {
        self::ensureTables();
        $itemIds = array_values(array_filter(array_map('intval', $itemIds)));
        if (!$itemIds) {
            return [];
        }
        $rows = Db::name('mail_task_items')->whereIn('id', $itemIds)
            ->field('user_id,email')->select()->toArray();
        $out = [];
        $rejected = mail_reject_hits(array_column($rows, 'email'));
        foreach ($rows as $r) {
            $e = (string) $r['email'];
            if ($e === '' || mail_blocked($e) || isset($rejected[strtolower($e)])) {
                continue;
            }
            $out[] = ['user_id' => (int) $r['user_id'], 'email' => $e];
        }
        return $out;
    }

    /** 取任务里失败 / 未发送的收件人（用于一键补发） */
    public static function emailsByStatus(int $taskId, string $which = 'fail'): array
    {
        self::ensureTables();
        $q = Db::name('mail_task_items')->where('task_id', $taskId);
        if ($which === 'skip') {
            $q->where('status', 3);
        } elseif ($which === 'both') {
            $q->whereIn('status', [2, 3]);
        } else {
            $q->where('status', 2);
        }
        $rows = $q->field('user_id,email')->select()->toArray();
        $out = [];
        $rejected = mail_reject_hits(array_column($rows, 'email'));
        foreach ($rows as $r) {
            $e = (string) $r['email'];
            if ($e === '' || mail_blocked($e) || isset($rejected[strtolower($e)])) {
                continue;
            }
            $out[] = ['user_id' => (int) $r['user_id'], 'email' => $e];
        }
        return $out;
    }

    /** 用某个任务的原配置复制一个新任务，只发给指定收件人 */
    public static function cloneTo(int $srcTaskId, array $emails, string $nameSuffix = '补发'): array
    {
        $src = Db::name('mail_tasks')->where('id', $srcTaskId)->find();
        if (!$src) {
            return [false, '原任务不存在'];
        }
        if (!$emails) {
            return [false, '没有需要补发的收件人'];
        }
        return self::create([
            'name'        => mb_substr((string) $src['name'] . '（' . $nameSuffix . '）', 0, 110),
            'template_id' => (int) $src['template_id'],
            'scene'       => (string) $src['scene'],
            'rec_type'    => (string) $src['rec_type'],
            'rec_id'      => (int) $src['rec_id'],
            'role_id'     => (int) $src['role_id'],
            'verified'    => (string) $src['verified'],
            'ttl'         => (int) $src['ttl'],
            'interval_ms' => (int) $src['interval_ms'],
            'emails'      => $emails,
        ]);
    }

    /**
     * 补发（子任务）：不新建任务，直接把本任务里失败/未发送的明细重置为待发送复用。
     * 明细只有一份，所以任何一轮补发成功，主任务和其他轮次都会同步显示成功，永远不会重复发。
     */
    public static function retry(int $taskId, array $itemIds = [], string $which = ''): array
    {
        self::ensureTables();
        $task = Db::name('mail_tasks')->where('id', $taskId)->find();
        if (!$task) {
            return [false, '任务不存在'];
        }

        $q = Db::name('mail_task_items')->where('task_id', $taskId);
        if ($itemIds) {
            $itemIds = array_values(array_filter(array_map('intval', $itemIds)));
            if (!$itemIds) {
                return [false, '没有选中的收件人'];
            }
            $q->whereIn('id', $itemIds)->where('status', '<>', 0);
        } elseif ($which === 'skip') {
            $q->where('status', 3);
        } elseif ($which === 'both') {
            $q->whereIn('status', [2, 3]);
        } else {
            $q->where('status', 2);
        }
        $rows = $q->field('id,email')->select()->toArray();
        if (!$rows) {
            return [false, '没有需要补发的收件人'];
        }

        // 拒收名单 / 屏蔽后缀的地址不动：等人工在发信日志里放出
        $kept = [];
        $skippedReject = 0;
        foreach ($rows as $r) {
            $e = (string) $r['email'];
            if ($e === '' || mail_blocked($e) || mail_reject_has($e)) {
                $skippedReject++;
                continue;
            }
            $kept[] = (int) $r['id'];
        }
        if (!$kept) {
            return [false, '这些地址都在拒收名单或屏蔽后缀里，需先在发信日志手动放出'];
        }

        foreach (array_chunk($kept, 500) as $chunk) {
            Db::name('mail_task_items')->whereIn('id', $chunk)->update([
                'status'  => 0,
                'error'   => '',
                'sent_at' => null,
                'attempt' => Db::raw('`attempt` + 1'),
            ]);
        }

        // 计数按明细回算，避免多轮补发把成功/失败数叠加成天文数字
        $sent   = (int) Db::name('mail_task_items')->where('task_id', $taskId)->where('status', 1)->count();
        $failed = (int) Db::name('mail_task_items')->where('task_id', $taskId)->where('status', 2)->count();
        $round  = (int) $task['retry_round'] + 1;
        Db::name('mail_tasks')->where('id', $taskId)->update([
            'sent'        => $sent,
            'failed'      => $failed,
            'retry_round' => $round,
            'status'      => 0,
            'auto_resume_at' => null,
            'note'        => '第 ' . $round . ' 轮补发',
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        return [true, ['count' => count($kept), 'skipped' => $skippedReject, 'round' => $round]];
    }

    /** 任务列表（含进度） */
    public static function list(int $limit = 20): array
    {
        self::ensureTables();
        $rows = Db::name('mail_tasks')->order('id desc')->limit($limit)->select()->toArray();
        foreach ($rows as &$r) {
            $c = self::counts((int) $r['id']);
            $total = max(1, (int) ($c['total'] ?? 0) ?: (int) $r['total']);
            $finished = (int) $c['ok'] + (int) $c['fail'] + (int) $c['skip'];
            $r['done'] = $finished;
            $r['pct']  = min(100, (int) round($finished / $total * 100));
            $r['status_text'] = [
                0 => '待发送', 1 => '发送中', 2 => '已暂停', 3 => '已完成', 4 => '已终止',
            ][(int) $r['status']] ?? '未知';
            $r['interval_text'] = round(((int) $r['interval_ms']) / 1000, 1) . ' 秒/封';
            $r['left'] = (int) $c['pending'];
            $r['eta'] = 0;
            if ((int) $r['status'] === 0 || (int) $r['status'] === 1) {
                $r['eta'] = (int) ceil($r['left'] * ((int) $r['interval_ms'] + 400) / 1000);
            }
            // 列表不下发密钥，触发执行时由服务端自己查
            unset($r['secret']);
        }
        unset($r);
        return $rows;
    }
}