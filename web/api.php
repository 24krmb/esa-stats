<?php
/**
 * ============================================================
 *  ESA 统计系统 - 前端数据接口 v2 (api.php)
 * ============================================================
 *  职责：
 *    只从 esa_stats_cache 表读取 stat_key = 'esa_dashboard'
 *    的现成统计数据并返回 JSON。不包含任何 AK / SDK 代码。
 *
 *  返回格式：
 *    { code:0, msg:'ok', server_time:.., data:{...完整看板数据} }
 *    code=2 表示定时任务还没跑过；code=3 服务端异常（详情看日志）
 * ============================================================
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$configPath = '/www/esa_db.php';
if (!is_file($configPath)) {
    echo json_encode(['code' => 1, 'msg' => '服务端配置缺失', 'data' => null], JSON_UNESCAPED_UNICODE);
    exit;
}
$config = require $configPath;

/** 错误只写服务器日志，绝不回显给公网 */
function logApiError(string $msg): void
{
    $dir = '/www/esa_stats_app/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    @file_put_contents(
        $dir . '/api_' . date('Ymd') . '.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

$pdo = null;
try {
    $db  = $config['db'];
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $db['host'], $db['port'], $db['dbname'], $db['charset']),
        $db['user'],
        $db['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3]
    );

    // 只读缓存表（预处理语句防注入），取整份看板数据
    $stmt = $pdo->prepare(
        "SELECT stat_data,
                DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s') AS updated_at
           FROM esa_stats_cache
          WHERE stat_key = :k
          LIMIT 1"
    );
    $stmt->execute([':k' => 'esa_dashboard']);
    $row = $stmt->fetch();

    if (!$row || !($data = json_decode($row['stat_data'], true))) {
        echo json_encode([
            'code' => 2,
            'msg'  => '暂无数据：请等待定时任务首次执行后再刷新页面',
            'data' => null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'code'        => 0,
        'msg'         => 'ok',
        'server_time' => date('Y-m-d H:i:s'),
        'updated_at'  => $row['updated_at'],
        'data'        => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    logApiError($e->getMessage());
    echo json_encode(['code' => 3, 'msg' => '服务暂时不可用，请稍后重试', 'data' => null], JSON_UNESCAPED_UNICODE);
} finally {
    $pdo = null;
}
