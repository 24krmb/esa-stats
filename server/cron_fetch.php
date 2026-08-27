<?php
/**
 * ============================================================
 *  ESA 统计系统 - 后端数据抓取脚本 v2 (cron_fetch.php)
 * ============================================================
 *  功能：
 *    通过阿里云 ESA 官方 SDK 拉取看板所需的全部统计数据，
 *    组装成一个完整 JSON 写入缓存表 esa_stats_cache（stat_key = esa_dashboard）。
 *    前端页面【永远不直接】调用 ESA API，只读缓存表。
 *
 *  执行方式：
 *    命令行手动执行：/www/server/php/83/bin/php /www/esa_stats_app/cron_fetch.php
 *    宝塔计划任务：每 5 分钟一次（脚本内部有 TTL 判断，不会重复调 API）
 *
 *  基础版套餐可用的指标(Field)与维度(Dimension)：
 *    指标 : Requests(请求数) / Traffic(响应流量Byte) / RequestTraffic / PageView
 *    维度 : ALL / ClientCountryCode / ClientProvinceCode / ClientDevice /
 *           ClientOS / ClientBrowser / ClientISP /
 *           EdgeResponseStatusCode / EdgeCacheStatus 等
 *
 *  本脚本抓取内容：
 *    1) trend24h : 近24小时时序（Requests/Traffic/PageView，粒度1小时）
 *    2) trend7d  : 近7天时序   （同上，粒度1小时）
 *    3) qps      : 近1小时实时QPS（Requests，粒度1分钟）
 *    4) tops     : 国家/省份/设备/操作系统/浏览器/运营商/状态码/缓存状态 Top榜
 *    5) derived  : 由状态码派生4xx/5xx数量占比，由缓存状态派生命中率等
 *
 *  容错策略：每部分独立 try/catch；某部分失败时沿用旧缓存对应部分，
 *  保证看板永远有数据可展示。
 * ============================================================
 */

// ---------- 安全防护：只允许命令行(CLI)执行，禁止浏览器访问 ----------
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// ---------- 加载 Composer 自动加载器（SDK 所需） ----------
require __DIR__ . '/vendor/autoload.php';

use AlibabaCloud\SDK\ESA\V20240910\ESA;
use AlibabaCloud\SDK\ESA\V20240910\Models\ListSitesRequest;
use AlibabaCloud\SDK\ESA\V20240910\Models\DescribeSiteTimeSeriesDataRequest;
use AlibabaCloud\SDK\ESA\V20240910\Models\DescribeSiteTimeSeriesDataRequest\fields as TimeSeriesField;
use AlibabaCloud\SDK\ESA\V20240910\Models\DescribeSiteTopDataRequest;
use AlibabaCloud\SDK\ESA\V20240910\Models\DescribeSiteTopDataRequest\fields as TopField;
use Darabonba\OpenApi\Models\Config as OpenApiConfig;

/* ============================================================
 *  一、基础工具函数
 * ============================================================ */

/**
 * 兼容取值工具：
 * ESA 接口原始 JSON 键为 PascalCase（FieldName/DetailData...），
 * 不同 SDK 版本解析结果可能是驼峰属性模型对象、原始 stdClass 或数组，
 * 本函数对以上情况统一兼容。
 */
function pick($container, string $camel, string $pascal)
{
    if (is_array($container)) {
        return $container[$camel] ?? $container[$pascal] ?? null;
    }
    if (is_object($container)) {
        if (isset($container->{$camel})) {
            return $container->{$camel};
        }
        if (isset($container->{$pascal})) {
            return $container->{$pascal};
        }
    }
    return null;
}

/** 安全地把任意值转成数字（非数字返回 0） */
function toNum($v): float
{
    return is_numeric($v) ? ($v + 0) : 0;
}

/** 写运行日志到 logs 目录（按天分文件） */
function writeLog(string $msg): void
{
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    @file_put_contents(
        $dir . '/esa_cron_' . date('Ymd') . '.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

/** 创建 PDO 数据库连接 */
function makePdo(array $dbConf): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $dbConf['host'],
        $dbConf['port'],
        $dbConf['dbname'],
        $dbConf['charset']
    );
    return new PDO($dsn, $dbConf['user'], $dbConf['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
}

/** 创建 ESA SDK 客户端（统一鉴权配置） */
function makeEsaClient(array $esaConf): ESA
{
    $config = new OpenApiConfig([
        'accessKeyId'     => $esaConf['access_key_id'],
        'accessKeySecret' => $esaConf['access_key_secret'],
    ]);
    // 必须显式指定服务地址
    $config->endpoint = $esaConf['endpoint'];
    return new ESA($config);
}

/**
 * 获取站点 ID：
 *  - 配置里已硬编码 → 直接用（最稳妥）
 *  - 配置为空       → 调 ListSites 按域名精确匹配自动发现
 */
function resolveSiteId(ESA $client, array $esaConf): string
{
    if (!empty($esaConf['site_id'])) {
        return (string)$esaConf['site_id'];
    }

    $request = new ListSitesRequest([
        'siteName'       => $esaConf['domain'],
        'siteSearchType' => 'exact',
        'pageNumber'     => 1,
        'pageSize'       => 10,
    ]);
    $response = $client->listSites($request);

    $body  = pick($response, 'body', 'Body') ?? $response;
    $sites = pick($body, 'sites', 'Sites') ?? [];

    foreach ($sites as $site) {
        if ((string)pick($site, 'siteName', 'SiteName') === $esaConf['domain']) {
            return (string)pick($site, 'siteId', 'SiteId');
        }
    }
    throw new RuntimeException('ListSites 未找到站点：' . $esaConf['domain']);
}

/* ============================================================
 *  二、ESA API 底层封装
 * ============================================================ */

/**
 * 通用时序查询（DescribeSiteTimeSeriesData）
 *
 * @param array $fieldsSpec 二维数组，如 [['name'=>'Requests','dim'=>'ALL'], ...]
 * @return array{start:string,end:string,series:array<string,array<int,float>>,summary:array<string,float>}
 *               series[指标名][Unix时间戳] = 数值
 */
function fetchTimeSeries(ESA $client, string $siteId, int $seconds, int $interval, array $fieldsSpec): array
{
    $endTime   = gmdate('Y-m-d\TH:i:s\Z');
    $startTime = gmdate('Y-m-d\TH:i:s\Z', time() - $seconds);

    $fields = [];
    foreach ($fieldsSpec as $f) {
        $fields[] = new TimeSeriesField(['fieldName' => $f['name'], 'dimension' => [$f['dim']]]);
    }

    $request = new DescribeSiteTimeSeriesDataRequest([
        'siteId'    => $siteId,
        'startTime' => $startTime,
        'endTime'   => $endTime,
        'interval'  => (string)$interval,
        'fields'    => $fields,
    ]);

    $body      = $client->describeSiteTimeSeriesData($request)->body;
    $seriesMap = [];
    foreach ((pick($body, 'data', 'Data') ?? []) as $series) {
        $fname = (string)pick($series, 'fieldName', 'FieldName');
        foreach ((pick($series, 'detailData', 'DetailData') ?? []) as $pt) {
            $ts = strtotime((string)pick($pt, 'timeStamp', 'TimeStamp')); // UTC → 时间戳
            $seriesMap[$fname][(int)$ts] = toNum(pick($pt, 'value', 'Value'));
        }
    }

    $summary = [];
    foreach ((pick($body, 'summarizedData', 'SummarizedData') ?? []) as $s) {
        $summary[(string)pick($s, 'fieldName', 'FieldName')] = toNum(pick($s, 'value', 'Value'));
    }

    return ['start' => $startTime, 'end' => $endTime, 'series' => $seriesMap, 'summary' => $summary];
}

/**
 * 把时序结果整理成补齐空档后的数据点数组
 *
 * @return array[] 每项 ['ts'=>int,'time'=>'mm-dd HH:ii','requests'=>..,'pv'=>..,'traffic_mb'=>..]
 */
function buildTrendPoints(array $tsResult, int $interval): array
{
    $points   = [];
    $startTs  = strtotime($tsResult['start']);
    $endTs    = time();
    $requests = $tsResult['series']['Requests'] ?? [];
    $pv       = $tsResult['series']['PageView']  ?? [];
    $traffic  = $tsResult['series']['Traffic']   ?? [];

    for ($t = ceil($startTs / $interval) * $interval; $t <= $endTs; $t += $interval) {
        $points[] = [
            'ts'         => $t,
            'time'       => date('m-d H:i', $t),
            'requests'   => (int)round($requests[$t] ?? 0),
            'pv'         => (int)round($pv[$t] ?? 0),
            'traffic_mb' => round(($traffic[$t] ?? 0) / 1048576, 2),
        ];
    }
    return $points;
}

/**
 * 通用 Top 榜查询（DescribeSiteTopData）
 *
 * @return array[] [['k'=>维度值,'v'=>数值], ...] 按数值降序
 */
function fetchTop(ESA $client, string $siteId, int $seconds, string $fieldName, string $dimension, string $limit = '100'): array
{
    $request = new DescribeSiteTopDataRequest([
        'siteId'    => $siteId,
        'startTime' => gmdate('Y-m-d\TH:i:s\Z', time() - $seconds),
        'endTime'   => gmdate('Y-m-d\TH:i:s\Z'),
        'interval'  => '3600', // 粒度对Top结果不敏感
        'limit'     => in_array($limit, ['5','10','15','100','150','300','999'], true) ? $limit : '100',
        'fields'    => [new TopField(['fieldName' => $fieldName, 'dimension' => [$dimension]])],
    ]);

    $body  = $client->describeSiteTopData($request)->body;
    $items = [];
    foreach ((pick($body, 'data', 'Data') ?? []) as $series) {
        foreach ((pick($series, 'detailData', 'DetailData') ?? []) as $item) {
            $k = trim((string)pick($item, 'dimensionValue', 'DimensionValue'));
            if ($k === '' || $k === '-') {
                $k = 'UNKNOWN';
            }
            $v = (int)round(toNum(pick($item, 'value', 'Value')));
            if ($v > 0) {
                $items[] = ['k' => $k, 'v' => $v];
            }
        }
    }
    usort($items, fn($a, $b) => $b['v'] <=> $a['v']);
    return $items;
}

/* ============================================================
 *  三、名称翻译表（让前端直接展示中文）
 * ============================================================ */

/** 国家/地区码 → 中文名 */
function countryCodeToName(string $code): string
{
    static $map = [
        'CN' => '中国',         'HK' => '中国香港',     'MO' => '中国澳门',   'TW' => '中国台湾',
        'US' => '美国',         'JP' => '日本',         'KR' => '韩国',       'SG' => '新加坡',
        'MY' => '马来西亚',     'TH' => '泰国',         'VN' => '越南',       'PH' => '菲律宾',
        'ID' => '印度尼西亚',   'IN' => '印度',         'PK' => '巴基斯坦',   'BD' => '孟加拉国',
        'KH' => '柬埔寨',       'LA' => '老挝',         'MM' => '缅甸',       'MN' => '蒙古',
        'KZ' => '哈萨克斯坦',   'NP' => '尼泊尔',       'LK' => '斯里兰卡',
        'DE' => '德国',         'FR' => '法国',         'GB' => '英国',       'IT' => '意大利',
        'ES' => '西班牙',       'NL' => '荷兰',         'BE' => '比利时',     'SE' => '瑞典',
        'CH' => '瑞士',         'AT' => '奥地利',       'PL' => '波兰',       'PT' => '葡萄牙',
        'CZ' => '捷克',         'RO' => '罗马尼亚',     'GR' => '希腊',       'DK' => '丹麦',
        'FI' => '芬兰',         'NO' => '挪威',         'IE' => '爱尔兰',     'UA' => '乌克兰',
        'RU' => '俄罗斯',       'TR' => '土耳其',       'IL' => '以色列',
        'CA' => '加拿大',       'MX' => '墨西哥',       'BR' => '巴西',
        'AR' => '阿根廷',       'CL' => '智利',         'CO' => '哥伦比亚',   'PE' => '秘鲁',
        'AU' => '澳大利亚',     'NZ' => '新西兰',
        'ZA' => '南非',         'NG' => '尼日利亚',     'EG' => '埃及',       'KE' => '肯尼亚',
        'SA' => '沙特阿拉伯',   'AE' => '阿联酋',       'QA' => '卡塔尔',     'KW' => '科威特',
        'IR' => '伊朗',         'IQ' => '伊拉克',
    ];
    return $map[$code] ?? $code;
}

/**
 * 省份维度值 → 中文名。
 * ESA 未公开该字段的具体格式，这里按优先级兼容所有已知形态：
 *   ① 带前缀的 ISO 码：CN-ZJ / CN-32 ...
 *   ② GB/T 2260 两位数字码：11~82（含 320000 这类六位码，取前两位）
 *   ③ ISO 3166-2:CN 字母码：BJ/TJ/ZJ/JS/HA/HB/HN...
 *   ④ 已是中文名（去掉"省/市/自治区"等后缀返回核心名）
 *   ⑤ 兜底：原样返回
 */
function provinceToName(string $raw): string
{
    $s = strtoupper(trim($raw));

    // ① 去掉可能的国家前缀 CN-
    if (str_starts_with($s, 'CN-')) {
        $s = substr($s, 3);
    }

    // ② 数字码：取前两位查 GB/T 2260 表
    if (ctype_digit($s)) {
        static $numeric = [
            '11'=>'北京','12'=>'天津','13'=>'河北','14'=>'山西','15'=>'内蒙古',
            '21'=>'辽宁','22'=>'吉林','23'=>'黑龙江','31'=>'上海','32'=>'江苏',
            '33'=>'浙江','34'=>'安徽','35'=>'福建','36'=>'江西','37'=>'山东',
            '41'=>'河南','42'=>'湖北','43'=>'湖南','44'=>'广东','45'=>'广西',
            '46'=>'海南','50'=>'重庆','51'=>'四川','52'=>'贵州','53'=>'云南',
            '54'=>'西藏','61'=>'陕西','62'=>'甘肃','63'=>'青海','64'=>'宁夏',
            '65'=>'新疆','71'=>'台湾','81'=>'香港','82'=>'澳门',
        ];
        $two = substr($s, 0, 2);
        return $numeric[$two] ?? $raw;
    }

    // ②-b 英文名（实测 ESA 返回形态：Liaoning / Sichuan / Zhejiang ...）
    static $english = [
        'BEIJING'=>'北京','TIANJIN'=>'天津','HEBEI'=>'河北','SHANXI'=>'山西',
        'INNER MONGOLIA'=>'内蒙古','NEI MONGOL'=>'内蒙古','LIAONING'=>'辽宁',
        'JILIN'=>'吉林','HEILONGJIANG'=>'黑龙江','SHANGHAI'=>'上海','JIANGSU'=>'江苏',
        'ZHEJIANG'=>'浙江','ANHUI'=>'安徽','FUJIAN'=>'福建','JIANGXI'=>'江西',
        'SHANDONG'=>'山东','HENAN'=>'河南','HUBEI'=>'湖北','HUNAN'=>'湖南',
        'GUANGDONG'=>'广东','GUANGXI'=>'广西','HAINAN'=>'海南','CHONGQING'=>'重庆',
        'SICHUAN'=>'四川','GUIZHOU'=>'贵州','YUNNAN'=>'云南','TIBET'=>'西藏',
        'XIZANG'=>'西藏','SHAANXI'=>'陕西','GANSU'=>'甘肃','QINGHAI'=>'青海',
        'NINGXIA'=>'宁夏','XINJIANG'=>'新疆','TAIWAN'=>'台湾',
        'HONG KONG'=>'香港','HONGKONG'=>'香港','MACAU'=>'澳门','MACAO'=>'澳门',
        'UNKNOWN'=>'其他',
    ];
    if (isset($english[$s])) {
        return $english[$s];
    }

    // ③ ISO 3166-2:CN 字母码（与国标拼音缩写基本一致）
    static $abbr = [
        'BJ'=>'北京','TJ'=>'天津','HE'=>'河北','SX'=>'山西','NM'=>'内蒙古','LN'=>'辽宁',
        'JL'=>'吉林','HL'=>'黑龙江','SH'=>'上海','JS'=>'江苏','ZJ'=>'浙江','AH'=>'安徽',
        'FJ'=>'福建','JX'=>'江西','SD'=>'山东','HA'=>'河南','HB'=>'湖北','HN'=>'湖南',
        'GD'=>'广东','GX'=>'广西','HI'=>'海南','CQ'=>'重庆','SC'=>'四川','GZ'=>'贵州',
        'YN'=>'云南','XZ'=>'西藏','SN'=>'陕西','GS'=>'甘肃','QH'=>'青海','NX'=>'宁夏',
        'XJ'=>'新疆','TW'=>'台湾','HK'=>'香港','MO'=>'澳门',
        // 兼容部分接口使用的全拼变体写法
        'HEB'=>'河北','NMG'=>'内蒙古','HLJ'=>'黑龙江','HEN'=>'河南','HUB'=>'湖北',
        'HUN'=>'湖南','HAN'=>'海南','GXZ'=>'广西','XJG'=>'新疆',
    ];
    if (isset($abbr[$s])) {
        return $abbr[$s];
    }

    // ④ 已经是中文：去掉常见行政区划后缀，返回核心名（如"浙江省"→"浙江"）
    if (preg_match('/[\x{4e00}-\x{9fa5}]/u', $raw)) {
        $name = preg_replace(
            '/(特别行政区|维吾尔自治区|回族自治区|壮族自治区|自治区|省|市|地区|盟)$/u',
            '',
            trim($raw)
        );
        return $name !== '' ? $name : $raw;
    }

    // ⑤ 兜底原样返回
    return $raw;
}

/** 缓存状态 → 中文说明 */
function cacheStatusName(string $k): string
{
    static $map = [
        'HIT'             => '命中缓存',
        'MISS'            => '未命中(回源)',
        'EXPIRED'         => '已过期(回源)',
        'STALE'           => '过期但沿用',
        'UPDATING'        => '更新中',
        'DYNAMIC'         => '动态请求',
        'REVALIDATED'     => '重新验证',
        'NOT_CACHEABLE'   => '不可缓存',
        'UNKNOWN'         => '未知',
    ];
    return $map[strtoupper($k)] ?? $k;
}

/* ============================================================
 *  四、缓存读写
 * ============================================================ */

/** 读取缓存（返回解码后的数组或 null） */
function readCache(PDO $pdo, string $statKey): ?array
{
    $stmt = $pdo->prepare('SELECT stat_data FROM esa_stats_cache WHERE stat_key = :k LIMIT 1');
    $stmt->execute([':k' => $statKey]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $decoded = json_decode($row['stat_data'], true);
    return is_array($decoded) ? $decoded : null;
}

/** 写缓存（存在则更新，不存在则插入；预处理语句防注入） */
function writeCache(PDO $pdo, string $statKey, array $payload): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO esa_stats_cache (stat_key, stat_data)
         VALUES (:k, :d)
         ON DUPLICATE KEY UPDATE stat_data = VALUES(stat_data),
                                 updated_at = CURRENT_TIMESTAMP'
    );
    $stmt->execute([
        ':k' => $statKey,
        ':d' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

/**
 * 分部抓取器：执行 $fn，成功返回结果；
 * 失败时记日志并回退到旧缓存同名字段（保证看板不空白）。
 */
function putSection(array &$out, ?array $old, string $name, callable $fn): void
{
    try {
        $out[$name] = $fn();
    } catch (Throwable $e) {
        writeLog("[{$name}] 抓取失败：" . $e->getMessage());
        if (isset($old[$name])) {
            $out[$name] = $old[$name]; // 沿用旧数据
            writeLog("[{$name}] 已降级使用旧缓存");
        }
    }
}

/* ============================================================
 *  五、主流程
 * ============================================================ */

$exitCode = 0;

try {
    // ---------- 加载配置 ----------
    $configPath = '/www/esa_db.php';
    if (!is_file($configPath)) {
        throw new RuntimeException("配置文件不存在：{$configPath}");
    }
    $config = require $configPath;

    writeLog('========== 任务开始 ==========');

    $pdo    = makePdo($config['db']);
    $client = makeEsaClient($config['esa']);
    $siteId = resolveSiteId($client, $config['esa']);
    writeLog("站点ID：{$siteId}");

    $ttl     = (int)($config['esa']['cache_ttl'] ?? 300);
    $range   = (int)($config['esa']['range_seconds'] ?? 86400);
    $range7d = 7 * 86400;

    // TTL 未过期 → 本次任务无需刷新（由计划任务每5分钟触发一次）
    $old = readCache($pdo, 'esa_dashboard');
    $age = null;
    if ($old !== null) {
        $stmt = $pdo->prepare('SELECT UNIX_TIMESTAMP(updated_at) AS ts FROM esa_stats_cache WHERE stat_key = :k');
        $stmt->execute([':k' => 'esa_dashboard']);
        $row = $stmt->fetch();
        $age = $row ? (time() - (int)$row['ts']) : null;
    }
    if ($age !== null && $age < $ttl && isset($old['generated_at'])) {
        writeLog("缓存有效({$age}秒前更新)，跳过本次抓取");
        echo "cache fresh ({$age}s), skip\n";
        exit(0);
    }

    $new = [];

    // ---------- 1. 近24小时趋势 ----------
    putSection($new, $old, 'trend24h', function () use ($client, $siteId, $range) {
        $tsr = fetchTimeSeries($client, $siteId, $range, 3600, [
            ['name' => 'Requests', 'dim' => 'ALL'],
            ['name' => 'Traffic',  'dim' => 'ALL'],
            ['name' => 'PageView', 'dim' => 'ALL'],
        ]);
        return ['points' => buildTrendPoints($tsr, 3600), 'summary' => $tsr['summary']];
    });

    // ---------- 2. 近7天趋势 ----------
    putSection($new, $old, 'trend7d', function () use ($client, $siteId, $range7d) {
        $tsr = fetchTimeSeries($client, $siteId, $range7d, 3600, [
            ['name' => 'Requests', 'dim' => 'ALL'],
            ['name' => 'Traffic',  'dim' => 'ALL'],
            ['name' => 'PageView', 'dim' => 'ALL'],
        ]);
        return ['points' => buildTrendPoints($tsr, 3600), 'summary' => $tsr['summary']];
    });

    // ---------- 3. 近1小时实时QPS（每分钟一个点） ----------
    putSection($new, $old, 'qps', function () use ($client, $siteId) {
        $tsr = fetchTimeSeries($client, $siteId, 3600, 60, [
            ['name' => 'Requests', 'dim' => 'ALL'],
        ]);
        $points = [];
        foreach (buildTrendPoints($tsr, 60) as $p) {
            $points[] = ['time' => date('H:i', $p['ts']), 'qps' => round($p['requests'] / 60, 2)];
        }
        return ['points' => $points];
    });

    // ---------- 4. 各类 Top 榜 ----------
    // 维度名 => 是否为需要翻译的国家码维度
    $topDefs = [
        'country'     => ['ClientCountryCode'],
        'province'    => ['ClientProvinceCode'],
        'device'      => ['ClientDevice'],
        'os'          => ['ClientOS'],
        'browser'     => ['ClientBrowser'],
        'isp'         => ['ClientISP'],
        'statuscode'  => ['EdgeResponseStatusCode'],
        'cachestatus' => ['EdgeCacheStatus'],
    ];
    foreach ($topDefs as $key => [$dimension]) {
        putSection($new, $old, 'top_' . $key, function () use ($client, $siteId, $range, $dimension) {
            $items = fetchTop($client, $siteId, $range, 'Requests', $dimension);
            $out   = [];
            foreach ($items as $it) {
                $label = (string)$it['k'];
                if ($dimension === 'ClientCountryCode') {
                    $out[] = ['code' => $label, 'name' => countryCodeToName(strtoupper($label)), 'v' => $it['v']];
                } elseif ($dimension === 'ClientProvinceCode') {
                    $out[] = ['code' => $label, 'name' => provinceToName($label), 'v' => $it['v']];
                } elseif ($dimension === 'EdgeCacheStatus') {
                    $out[] = ['code' => strtoupper($label), 'name' => cacheStatusName($label), 'v' => $it['v']];
                } else {
                    $out[] = ['code' => $label, 'name' => $label, 'v' => $it['v']];
                }
            }
            return array_slice($out, 0, 100);
        });
    }

    // ---------- 5. 派生指标（4xx/5xx、命中率等） ----------
    putSection($new, $old, 'derived', function () use ($new) {
        $totalReq = (int)round($new['trend24h']['summary']['Requests'] ?? 0);

        // 状态码归类
        $cnt4xx = 0; $cnt5xx = 0; $cntOk = 0;
        foreach (($new['top_statuscode'] ?? []) as $it) {
            $code = (int)$it['code'];
            $sum  = (int)$it['v'];
            if ($code >= 400 && $code < 500) {
                $cnt4xx += $sum;
            } elseif ($code >= 500) {
                $cnt5xx += $sum;
            } elseif ($code >= 200 && $code < 400) {
                $cntOk += $sum;
            }
        }

        // 缓存命中率：HIT / 全部带状态请求
        $hit = 0; $cachedTotal = 0;
        foreach (($new['top_cachestatus'] ?? []) as $it) {
            $cachedTotal += (int)$it['v'];
            if (strtoupper($it['code']) === 'HIT') {
                $hit += (int)$it['v'];
            }
        }

        $pct = fn(int $a) => $totalReq > 0 ? round($a / $totalReq * 100, 2) : 0;

        // 峰值QPS（取24h内最大小时请求数折算）
        $peakReq = 0;
        foreach (($new['trend24h']['points'] ?? []) as $p) {
            $peakReq = max($peakReq, (int)$p['requests']);
        }

        return [
            'total_requests' => $totalReq,
            'total_pv'       => (int)round($new['trend24h']['summary']['PageView'] ?? 0),
            'total_traffic'  => (int)round($new['trend24h']['summary']['Traffic'] ?? 0),
            'cnt_4xx'        => $cnt4xx, 'rate_4xx' => $pct($cnt4xx),
            'cnt_5xx'        => $cnt5xx, 'rate_5xx' => $pct($cnt5xx),
            'cnt_ok'         => $cntOk,  'rate_ok'  => $pct($cntOk),
            'cache_hit'      => $hit,
            'cache_rate'     => $cachedTotal > 0 ? round($hit / $cachedTotal * 100, 2) : 0,
            'peak_hour_req'  => $peakReq,
            'country_count'  => count($new['top_country'] ?? []),
            'province_count' => count($new['top_province'] ?? []),
        ];
    });

    // ---------- 写入缓存 ----------
    $new['generated_at'] = date('Y-m-d H:i:s');
    $new['site_id']      = $siteId;
    writeCache($pdo, 'esa_dashboard', $new);

    $okCount = count(array_keys($new));
    writeLog("抓取完成，共写入 {$okCount} 个数据段");
    writeLog('========== 任务结束 ==========');
    echo "dashboard updated: {$okCount} sections\n";
} catch (Throwable $e) {
    writeLog('致命错误：' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    echo '[ERROR] ' . $e->getMessage() . "\n";
    $exitCode = 1;
}

exit($exitCode);



