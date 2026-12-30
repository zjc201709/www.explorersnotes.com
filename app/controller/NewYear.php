<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\NewYear as NewYearService;

class NewYear extends BaseController
{
    public function receive()
    {
        if (!$this->request->isPost()) {
            return redirect('/');
        }

        $cfg = NewYearService::config();
        $year = NewYearService::year($cfg);
        $me = current_user();
        $visitorKey = view_visitor_key();
        $visitorId = preg_match('/^v(.+)$/', $visitorKey, $m) ? $m[1] : '';
        $ip = (string) $this->request->ip();

        NewYearService::markReceived(
            (int) ($me['id'] ?? 0),
            $visitorId,
            $ip,
            $year
        );

        if ($this->request->isAjax() || $this->request->header('X-Requested-With') === 'XMLHttpRequest') {
            return json(['code' => 0, 'msg' => '已接收']);
        }

        return redirect('/');
    }
}
