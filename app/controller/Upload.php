<?php
declare (strict_types = 1);

namespace app\controller;

use app\BaseController;
use think\facade\Db;

class Upload extends BaseController
{
    /** 图片上传（编辑器 / 头像 / 帖子配图共用） */
    public function image()
    {
        $me = current_user();
        if (!$me) {
            return $this->api(401, '请先登录');
        }

        $file = $this->request->file('file') ?: $this->request->file('image');
        if (!$file) {
            return $this->api(1, '没有收到文件');
        }
        if (!$file->isValid()) {
            return $this->api(1, '文件上传失败，请重试');
        }

        $size = (int) $file->getSize();
        if ($size > 5 * 1024 * 1024) {
            return $this->api(1, '图片不能超过 5MB');
        }

        $original = $file->getOriginalName();
        $ext      = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return $this->api(1, '只支持 jpg / png / gif / webp');
        }

        $mime = function_exists('mime_content_type') ? @mime_content_type($file->getPathname()) : '';
        if ($mime && strpos($mime, 'image/') !== 0) {
            return $this->api(1, '文件类型不合法');
        }

        $dir  = 'uploads/' . date('Y/m');
        $save = $this->app->getRootPath() . 'public/' . $dir;
        if (!is_dir($save)) {
            @mkdir($save, 0755, true);
        }
        if (!is_dir($save)) {
            return $this->api(1, '上传目录创建失败，请检查 public/uploads 目录权限');
        }
        if (!is_writable($save)) {
            return $this->api(1, '上传目录不可写，请把 public/uploads 权限设为 755 并归属运行用户');
        }

        $name = date('d') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        try {
            $file->move($save, $name);
        } catch (\Throwable $e) {
            return $this->api(1, '文件保存失败：' . $e->getMessage());
        }

        // 按后台配置给图片加水印（失败不影响上传）
        // 头像等「私人内容」不加：前端带 scene=avatar 或 no_watermark=1
        $scene = (string) $this->request->param('scene', '');
        $noWm  = $scene === 'avatar' || (int) $this->request->param('no_watermark', 0) === 1;
        if (!$noWm) {
            image_watermark($save . DIRECTORY_SEPARATOR . $name, $ext);
        }

        $url = '/' . $dir . '/' . $name;

        // 记入用户自己的附件库
        try {
            Db::name('user_media')->insert([
                'user_id'    => (int) $me['id'],
                'kind'       => 'image',
                'path'       => $url,
                'thumb'      => $url,
                'origin'     => mb_substr($original, 0, 200),
                'source'     => 'user',
                'filesize'   => $size,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 入库失败不影响上传结果
        }

        return $this->api(0, 'ok', ['url' => $url]);
    }
}