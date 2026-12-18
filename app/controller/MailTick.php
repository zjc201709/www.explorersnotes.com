<?php
declare(strict_types=1);

namespace app\controller;

use think\facade\Db;
use think\response\Json;

/**
 * 邮件任务的内部执行端点：不校验登录，用任务 secret 校验。
 * 用于「发起后就是后台任务」——浏览器关了也继续跑，链式推进直到发完/暂停。
 */
class MailTick
{
    protected $request;

    public function __construct(\think\Request $request)
    {
        $this->request = $request;
    }

    public function tick(): Json
    {
        $id   = (int) $this->request->param('id', 0);
        $key  = (string) $this->request->param('key', '');
        $task = $id > 0 ? Db::name('mail_tasks')->where('id', $id)->find() : null;
        if (!$task) {
            return json(['code' => 1, 'msg' => '任务不存在']);
        }
        if ($key === '' || !hash_equals((string) ($task['secret'] ?? ''), $key)) {
            return json(['code' => 403, 'msg' => '无效的任务密钥']);
        }

        ignore_user_abort(true);
        @set_time_limit(0); // 会在服务端守着跑到整点（最多约 1 小时），不能被超时砍断

        if (function_exists('fastcgi_finish_request')) {
            $out = json_encode(['code' => 0, 'id' => $id, 'msg' => '执行中']);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($out));
            echo $out;
            fastcgi_finish_request();
        }

        [$done, $note] = [0, ''];

        // 服务器端自己守着跑：撞到每小时上限后要等满 1 小时，所以预算给到 70 分钟，
        // 中途不用计划任务、也不用浏览器一直开着。
        $deadline = time() + 4200;
        $idle = 0;
        while (time() < $deadline) {
            [$d, $note] = \app\service\MailTask::run($id, 50);
            $done += $d;
            $fresh = Db::name('mail_tasks')->where('id', $id)->field('status,auto_resume_at')->find();
            if (!$fresh) {
                break;
            }
            $st = (int) $fresh['status'];
            if ($st === 2 && !empty($fresh['auto_resume_at'])) {
                // 每小时上限暂停：等到 auto_resume_at（分片睡，用户手动暂停/终止能立即生效）
                $due = (int) strtotime((string) $fresh['auto_resume_at']);
                while (time() < $due && time() < $deadline) {
                    sleep(max(1, min(30, $due - time())));
                    $live = Db::name('mail_tasks')->where('id', $id)->field('status,auto_resume_at')->find();
                    if (!$live || (int) $live['status'] !== 2 || empty($live['auto_resume_at'])) {
                        break 2;
                    }
                }
                if (time() >= $deadline) {
                    break;
                }
                continue;
            }
            if ($st === 0 || $st === 1) {
                if ($d === 0) {
                    if (++$idle >= 3) {
                        break;
                    }
                    sleep(2);
                } else {
                    $idle = 0;
                }
                continue;
            }
            break;
        }

        $fresh = Db::name('mail_tasks')->where('id', $id)->find();
        // 还有没发完的（或到了整一小时等待、本次请求预算用尽）就链式推进下一棒
        $needChain = $fresh && (
            (int) $fresh['status'] === 0
            || ((int) $fresh['status'] === 2 && !empty($fresh['auto_resume_at']))
        );
        if ($needChain) {
            $url  = rtrim(site_base(), '/') . '/mailtask/tick';
            $body = http_build_query(['id' => $id, 'key' => (string) $fresh['secret']]);
            try {
                if (function_exists('curl_init')) {
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_POST              => true,
                        CURLOPT_POSTFIELDS        => $body,
                        CURLOPT_RETURNTRANSFER    => true,
                        CURLOPT_TIMEOUT_MS        => 800,
                        CURLOPT_CONNECTTIMEOUT_MS => 800,
                        CURLOPT_SSL_VERIFYPEER    => false,
                        CURLOPT_SSL_VERIFYHOST    => false,
                    ]);
                    @curl_exec($ch);
                    @curl_close($ch);
                }
            } catch (\Throwable $e) {
            }
        }

        if (function_exists('fastcgi_finish_request')) {
            exit;
        }
        return json(['code' => 0, 'done' => $done, 'note' => $note]);
    }

    /**
     * 兜底自动推进（给服务器计划任务用，不依赖浏览器、不依赖链式）。
     * 加一条每分钟执行一次的计划任务：
     *   curl -s "https://站点域名/mailtask/auto?key=XXXX"
     * key 由域名派生，可在后台「邮件发送」页复制。
     */
    public function auto(): Json
    {
        $host = strtolower((string) $this->request->host());
        $base = strtolower((string) (parse_url((string) site_base(), PHP_URL_HOST) ?: ''));
        $allow = [self::autoKey($host)];
        if ($base !== '') {
            $allow[] = self::autoKey($base);
        }
        $key = (string) $this->request->param('key', '');
        $hit = false;
        foreach ($allow as $k) {
            if ($key !== '' && hash_equals($k, $key)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return json(['code' => 403, 'msg' => '无效密钥']);
        }

        \app\service\MailTask::ensureTables();
        // 先看有没有因为每小时上限暂停、已经到点的任务
        \app\service\MailTask::resumeDue();
        $ids = Db::name('mail_tasks')->whereIn('status', [0, 1])->order('id asc')->limit(3)->column('id');
        if (!$ids) {
            return json(['code' => 0, 'msg' => '没有待发送任务', 'count' => 0]);
        }

        ignore_user_abort(true);
        @set_time_limit(600);
        if (function_exists('fastcgi_finish_request')) {
            $out = json_encode(['code' => 0, 'msg' => '执行中', 'count' => count($ids)], JSON_UNESCAPED_UNICODE);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($out));
            echo $out;
            fastcgi_finish_request();
        }

        $report = [];
        foreach ($ids as $id) {
            [$done, $note] = \app\service\MailTask::run((int) $id, 20);
            $report[] = ['id' => (int) $id, 'done' => $done, 'note' => $note];
        }

        if (function_exists('fastcgi_finish_request')) {
            exit;
        }
        return json(['code' => 0, 'report' => $report]);
    }

    /** 由域派生计划任务密钥 */
    public static function autoKey(string $host): string
    {
        return substr(hash('sha256', 'explorersnotes-mailtask|' . strtolower($host)), 0, 16);
    }
}