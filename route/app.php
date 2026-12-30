<?php
// +----------------------------------------------------------------------
// | 路由定义：博客（WordPress 风格 permalink）+ 论坛（Flarum 风格短链）
// +----------------------------------------------------------------------
use think\facade\Route;

// ------------------ 博客 ------------------
Route::get('/', 'Index/index');
Route::get('page/:page', 'Index/index');
Route::get('search', 'Index/search');
Route::get('about', 'Index/about');
Route::get('about/about', 'Index/aboutRedirect');
Route::get('about/index', 'Index/aboutRedirect');
Route::get('sitemap', 'Sitemap/index');
Route::get('sitemap.xml', 'Sitemap/xml');
Route::get('archives', 'Index/archives');
Route::get('archives/category/:slug', 'Index/category');
Route::get('archives/cat/:slug', 'Index/archives');
Route::get('archives/author/:username', 'Profile/byName')->pattern(['username' => '[\w\.\-]+']);
Route::get('archives/:id', 'Article/detail')->pattern(['id' => '\d+']);
Route::post('archives/:id/comment', 'Article/comment');

// ------------------ 统计上报 ------------------
Route::post('stat/collect', 'Stat/collect');

// ------------------ 账号 ------------------
Route::get('login', 'Auth/login');
Route::post('login', 'Auth/doLogin');
Route::get('register', 'Auth/register');
Route::get('register/check', 'Auth/checkUnique');
Route::post('register', 'Auth/doRegister');
Route::get('forgot', 'Auth/forgot');
Route::post('forgot', 'Auth/doForgot');
Route::get('reset/:token', 'Auth/reset')->pattern(['token' => '[a-f0-9]{20,64}']);
Route::post('reset', 'Auth/doReset');
Route::get('verify/pending', 'Auth/verifyPending');
Route::post('verify/resend', 'Auth/verifyResend');
Route::get('verify/:token', 'Auth/verify')->pattern(['token' => '[A-Za-z0-9]+']);
Route::post('logout', 'Auth/logout');
Route::get('logout', 'Auth/logout');

// ------------------ 个人中心 ------------------
Route::get('user', 'User/index');
Route::post('user/profile', 'User/update');
Route::post('user/password', 'User/password');
Route::post('user/notify', 'User/notify');

// ------------------ 附件库 ------------------
Route::get('media/list', 'Media/index');

// ------------------ 论坛 ------------------
// 论坛首页 /d；帖子 /d/1；标签或版块 /d/qa-discuss
Route::get('d', 'Forum/index');
Route::get('d/search', 'Forum/index');
Route::get('d/tags', 'Forum/tags');
Route::get('d/new', 'Forum/create');
Route::post('d/new', 'Forum/save');
Route::get('d/my', 'Forum/my');
Route::get('d/following', 'Forum/index');
Route::get('d/notify', 'Forum/notify');
Route::post('d/notify/read-all', 'Forum/notifyReadAll');
Route::post('d/read-all', 'Forum/readAll');
Route::post('d/notify/read/:id', 'Forum/notifyRead')->pattern(['id' => '\d+']);
Route::get('d/mention/search', 'Forum/mentionSearch');
Route::get('d/u/:id', 'Profile/show')->pattern(['id' => '\d+']);
Route::get('d/r/:id/raw', 'Forum/replyRaw')->pattern(['id' => '\d+']);
Route::post('d/r/action', 'Forum/replyAction');
Route::post('d/:id/action', 'Forum/action')->pattern(['id' => '\d+']);
Route::get('d/:id/raw', 'Forum/raw')->pattern(['id' => '\d+']);
Route::post('d/:id/reply', 'Forum/reply')->pattern(['id' => '\d+']);
Route::get('d/:id', 'Forum/topic')->pattern(['id' => '\d+']);
Route::post('d/:id/react', 'Forum/react')->pattern(['id' => '\d+']);
Route::get('d/:tag', 'Forum/index')->pattern(['tag' => '[A-Za-z_\-][A-Za-z0-9_\-]*']);

// 旧 /bbs 系列地址 301 跳到 /d，别让收藏和外链失效
Route::get('bbs', function () { return redirect('/d', 301); });
Route::get('bbs/d/:id', function ($id) { return redirect('/d/' . $id, 301); });
Route::get('bbs/t/:slug', function ($slug) { return redirect('/d/' . $slug, 301); });
Route::get('bbs/tag/:slug', function ($slug) { return redirect('/d/' . $slug, 301); });
Route::get('bbs/u/:id', function ($id) { return redirect('/d/u/' . $id, 301); });
Route::get('bbs/<rest>', function ($rest) { return redirect('/d/' . $rest, 301); });

// ------------------ 上传 ------------------
Route::post('upload/image', 'Upload/image');

// ------------------ 举报 ------------------
Route::post('report', 'Report/submit');

// ------------------ 新年专题 ------------------
Route::post('newyear/receive', 'NewYear/receive');

// 邮件任务内部执行端点（secret 校验，免登录，供链式自触发）
Route::post('mailtask/tick', 'MailTick/tick');
    Route::get('mailtask/auto', 'MailTick/auto');
    Route::post('mailtask/auto', 'MailTick/auto');

// ------------------ 后台 ------------------
Route::group('admin', function () {
    Route::get('/', 'Admin/index');
    Route::get('articles', 'Admin/articles');
    Route::get('article/edit/:id?', 'Admin/articleEdit');
    Route::post('article/save', 'Admin/articleSave');
    Route::post('article/delete', 'Admin/articleDelete');

    Route::get('categories', 'Admin/categories');
    Route::post('category/save', 'Admin/categorySave');
    Route::post('category/delete', 'Admin/categoryDelete');

    // 版块已并入标签，旧后台入口下线（数据表保留兼容）
    Route::get('tags', 'Admin/tags');
    Route::post('tag/save', 'Admin/tagSave');
    Route::post('tag/delete', 'Admin/tagDelete');
    Route::post('tag/settings', 'Admin/tagSettings');
    Route::post('tag/clean', 'Admin/tagClean');

    Route::get('topics', 'Admin/topics');
    Route::post('topic/toggle', 'Admin/topicToggle');
    Route::post('topic/delete', 'Admin/topicDelete');

    Route::get('replies', 'Admin/replies');
    Route::post('reply/toggle', 'Admin/replyToggle');
    Route::post('reply/delete', 'Admin/replyDelete');

    Route::get('reports', 'Admin/reports');
    Route::post('report/handle', 'Admin/reportHandle');

    Route::get('comments', 'Admin/comments');
    Route::post('comment/delete', 'Admin/commentDelete');

    Route::get('users', 'Admin/users');
    Route::get('users/data', 'Admin/usersData');
    Route::post('user/save', 'Admin/userSave');
    Route::post('user/verify', 'Admin/userVerify');

    Route::get('audits', 'Admin/audits');
    Route::post('audit/handle', 'Admin/auditHandle');

    Route::get('settings', 'Admin/settings');
    Route::post('settings/save', 'Admin/settingsSave');

    // 网站统计
    Route::get('stat', 'Admin/stat');
    Route::rule('stat/data', 'Admin/statData', 'GET|POST');
    Route::rule('stat/realtime', 'Admin/statRealtime', 'GET|POST');
    Route::post('stat/aggregate', 'Admin/statAggregate');
    Route::post('setting/favicon', 'Admin/settingFavicon');
Route::post('mail/test', 'Admin/mailTest');
    Route::get('mail', 'Admin/mail');
    Route::post('mail/save', 'Admin/mailSave');
    Route::get('mail/send', 'Admin/mailSend');
    Route::post('mail/preview', 'Admin/mailPreview');
    Route::get('mail/content', 'Admin/mailContentSearch');
    Route::post('mail/tpl', 'Admin/mailTplSave');
    Route::post('mail/tpl/delete', 'Admin/mailTplDelete');
    Route::post('mail/batch', 'Admin/mailBatch');
    Route::post('mail/task/create', 'Admin/mailTaskCreate');
    Route::get('mail/tasks', 'Admin/mailTasks');
    Route::post('mail/task/tick', 'Admin/mailTaskTick');
    Route::post('mail/task/action', 'Admin/mailTaskAction');
    Route::get('mail/task/:id', 'Admin/mailTaskView');
    Route::get('mail/task/:id/export', 'Admin/mailTaskExport');
    Route::post('mail/task/retry', 'Admin/mailTaskRetry');
    Route::post('mail/task/resend', 'Admin/mailTaskResend');
    Route::get('mail/logs', 'Admin/mailLogs');
    Route::get('mail/logs/export', 'Admin/mailLogsExport');
    Route::get('mail/reject', 'Admin/mailRejectList');
    Route::post('mail/reject/release', 'Admin/mailRejectRelease');
    Route::post('mail/reject/add', 'Admin/mailRejectAdd');
    Route::post('mail/logs/resend', 'Admin/mailLogsResend');
    Route::post('mail/logs/clear', 'Admin/mailLogsClear');

    Route::get('widgets', 'Admin/widgets');
    Route::post('widget/save', 'Admin/widgetSave');
    Route::post('widget/toggle', 'Admin/widgetToggle');
    Route::post('widget/delete', 'Admin/widgetDelete');
    Route::post('widget/add', 'Admin/widgetAdd');
    Route::post('widget/move', 'Admin/widgetMove');

    // 广告位
    Route::get('ads', 'Admin/ads');
    Route::post('ad/save', 'Admin/adSave');
    Route::post('ad/toggle', 'Admin/adToggle');
    Route::post('ad/delete', 'Admin/adDelete');
    Route::post('ad/rebalance', 'Admin/adRebalance');

    // 新年专题
    Route::get('newyear', 'Admin/newYear');
    Route::post('newyear/save', 'Admin/newYearSave');
    Route::post('newyear/preview', 'Admin/newYearPreview');

    Route::get('roles', 'Admin/roles');
    Route::post('role/save', 'Admin/roleSave');
    Route::post('role/add', 'Admin/roleAdd');
    Route::post('role/delete', 'Admin/roleDelete');

    Route::get('navs', 'Admin/navs');
    Route::get('nav/picker', 'Admin/navPicker');
    Route::post('nav/save', 'Admin/navSave');
    Route::post('nav/add', 'Admin/navAdd');
    Route::post('nav/delete', 'Admin/navDelete');
    Route::post('nav/toggle', 'Admin/navToggle');
    Route::post('nav/move', 'Admin/navMove');

    Route::get('identities', 'Admin/identities');
    Route::post('identity/add', 'Admin/identityAdd');
    Route::post('identity/delete', 'Admin/identityDelete');
});

// ------------------ 未知地址 ------------------
// 找不到的路由一律显示首页（URL 保持不变），不抛 404 错误页
Route::miss(function (\think\Request $request) {
    $path = '/' . trim((string) $request->pathinfo(), '/');
    // 后台地址写错（少写或多写层级）时回后台首页，别把管理员丢到前台首页
    if (strpos($path, '/admin') === 0) {
        return redirect('/admin');
    }
    if ($request->isPost()) {
        return redirect('/');
    }
    return app(\app\controller\Index::class)->index();
});