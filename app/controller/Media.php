<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

class Media extends BaseController
{
    /**
     * 附件库列表
     * - 普通用户：只能看到自己上传的附件
     * - 拥有「查看全部管理员附件库」权限的角色：可看到所有后台管理员的附件 + 自己的
     */
    public function index()
    {
        $me = current_user();
        if (!$me) {
            return json(['code' => 1, 'msg' => '请先登录', 'data' => []]);
        }
        $limit = min(200, max(1, (int) $this->request->param('limit', 60)));
        $kw    = trim((string) $this->request->param('kw', ''));
        $mine  = (int) $this->request->param('mine', 0) ? 1 : 0; // mine=1 只看自己的

        $viewAll = !$mine && can('media.view_all');
        $adminIds = $viewAll ? $this->adminUserIds() : [];

        $q = Db::name('user_media')->alias('m')
            ->leftJoin('users u', 'u.id = m.user_id');

        if ($viewAll) {
            $ids = array_values(array_unique(array_merge($adminIds, [(int) $me['id']])));
            $q->whereIn('m.user_id', $ids);
        } else {
            $q->where('m.user_id', $me['id']);
        }

        if ($kw !== '') {
            $q->whereLike('m.path', '%' . $kw . '%');
        }

        $rows = $q->field('m.*,u.nickname,u.username')
            ->order('m.id desc')->limit($limit)->select()->toArray();

        $data = [];
        foreach ($rows as $r) {
            $data[] = [
                'id'     => (int) $r['id'],
                'url'    => $r['path'],
                'kind'   => $r['kind'],
                'origin' => $r['origin'],
                'size'   => (int) $r['filesize'],
                'time'   => $r['created_at'],
                'owner'  => (int) $r['user_id'] === (int) $me['id'] ? '' : (string) ($r['nickname'] ?: $r['username']),
                'mine'   => (int) $r['user_id'] === (int) $me['id'] ? 1 : 0,
            ];
        }

        return json([
            'code'    => 0,
            'data'    => $data,
            'scope'   => $viewAll ? 'admins' : 'self',
            'can_all' => can('media.view_all') ? 1 : 0,
        ]);
    }

    /** 所有「后台管理员」用户 ID（含 is_admin 角色与 role=admin） */
    private function adminUserIds(): array
    {
        static $ids = null;
        if ($ids !== null) {
            return $ids;
        }

        $roleIds = Db::name('roles')->where('is_admin', 1)->column('id');
        $roleIds = array_map('intval', $roleIds ?: []);

        $q = Db::name('users')->where('role', 'admin');
        if ($roleIds) {
            $q->whereOr('role_id', 'in', $roleIds);
        }
        $ids = array_map('intval', $q->column('id') ?: []);
        return $ids;
    }
}