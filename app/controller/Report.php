<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

class Report extends BaseController
{
    /** 提交举报（主题 / 回复 / 文章 / 评论） */
    public function submit()
    {
        $this->needLogin();
        $me = current_user();

        $type   = (string) $this->request->post('target_type', '');
        $target = (int) $this->request->post('target_id');
        $reason = trim((string) $this->request->post('reason', ''));
        $detail = trim((string) $this->request->post('detail', ''));

        $map = [
            'topic'   => ['topics', '论坛主题'],
            'reply'   => ['replies', '论坛回复'],
            'article' => ['articles', '博客文章'],
            'comment' => ['comments', '文章评论'],
        ];
        if (!isset($map[$type]) || $target <= 0) {
            return json(['code' => 1, 'msg' => '举报对象不正确']);
        }

        [$table, $label] = $map[$type];
        $row = Db::name($table)->where('id', $target)->find();
        if (!$row) {
            return json(['code' => 1, 'msg' => '被举报的内容不存在或已被删除']);
        }

        // 同一内容同一人重复举报，只保留一条
        $has = Db::name('reports')->where('target_type', $type)->where('target_id', $target)
            ->where('reporter_id', $me['id'])->where('status', 0)->find();
        if ($has) {
            return json(['code' => 1, 'msg' => '你已举报过这条内容，管理员正在处理']);
        }

        $parentId = 0;
        if ($type === 'reply') {
            $parentId = (int) $row['topic_id'];
        } elseif ($type === 'comment') {
            $parentId = (int) $row['article_id'];
        }

        Db::name('reports')->insert([
            'target_type' => $type,
            'target_id'   => $target,
            'parent_id'   => $parentId,
            'reporter_id' => $me['id'],
            'reason'      => mb_substr($reason !== '' ? $reason : '未选择原因', 0, 40),
            'detail'      => mb_substr($detail, 0, 500),
            'status'      => 0,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);

        // 匿名提醒内容作者：只说「被举报」，不带举报人、不带举报原因与详情
        $ownerId = (int) ($row['user_id'] ?? 0);
        if ($ownerId > 0 && $ownerId !== (int) $me['id']) {
            $urls = [
                'topic'   => '/bbs/d/' . $target,
                'reply'   => '/bbs/d/' . $parentId,
                'article' => '/archives/' . $target,
                'comment' => '/archives/' . $parentId,
            ];
            notification_add($ownerId, 0, 'deleted', [
                'topic_id' => $type === 'topic' ? $target : ($type === 'reply' ? $parentId : 0),
                'excerpt'  => '你发布的' . $label . '被其他用户举报，管理员会尽快核实处理',
                'url'      => $urls[$type] ?? '/',
            ]);
        }

        return json(['code' => 0, 'msg' => '举报已提交，管理员会尽快处理']);
    }
}