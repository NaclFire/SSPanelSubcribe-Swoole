<?php

namespace App\HttpController;

use App\Models\Link;
use App\Utils\Subcribe;
use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\ServerManager;

class Links extends Controller
{
    public $clientFlags = [
        'clash' => ['meta', 'verge', 'flclash', 'nekobox', 'clashmetaforandroid', 'stash'],
        'v2rayn' => ['general', 'v2rayn', 'v2rayng', 'passwall', 'ssrplus', 'sagernet', 'shadowrocket'],
        'quantumult' => ['quantumult%20x', 'quantumult-x'],
        'loon' => ['loon'],
        'shadowsocks' => ['shadowsocks'],
        'surge' => ['surge'],
        'singbox' => ['sing-box', 'hiddify', 'sfm'],
        'surfboard' => ['surfboard'],
    ];


    public function index()
    {
        // 查询 token 对应记录
        // $sToken = Link::where('type', 11)->where('token', $this->request()->getQueryParam('token'))->first();
        $sToken = Link::where('token', $this->request()->getQueryParam('token'))->first();
        if ($sToken === null) {
            // token 不存在
            return $this->response()
                ->withStatus(404)
                ->write('not found.');
        }

        // 取得 token 对应用户
        $user = $sToken->getUser();
        if ($user === null) {
            // 用户不存在
            // 删除该 token 记录
            $sToken->delete();
            return $this->response()
                ->withStatus(404)
                ->write('not found user.');
        }

        // 配置
        $config = Config::getInstance();

        // 筛选节点的类型
        $Rule['type'] = $this->requestQuery('type', 'all');

        // 合并订阅以及单端口
        $Rule['is_mu'] = (int)$this->requestQuery('mu', $config->getConf('SUB.mergeSub'));

//        // 获取指定等级的节点
//        if ($this->requestFilled('class')) {
//            $class = trim(urldecode($this->requestQuery('class')));
//            $Rule['content']['class'] = array_map(
//                function ($item) {
//                    return (int)$item;
//                },
//                explode('-', $class)
//            );
//        }
//
//        // 去除指定等级的节点
//        if ($this->requestFilled('noclass')) {
//            $noclass = trim(urldecode($this->requestQuery('noclass')));
//            $Rule['content']['noclass'] = array_map(
//                function ($item) {
//                    return (int)$item;
//                },
//                explode('-', $noclass)
//            );
//        }

//        // 使用正则对节点名称进行筛选
//        if ($this->requestFilled('regex')) {
//            $Rule['content']['regex'] = trim(urldecode($this->requestQuery('regex')));
//        }

        // 为节点名称添加 Emoji
        $Rule['emoji'] = (bool)$this->requestQuery('emoji', $config->getConf('SUB.addEmoji'));
        // 控制订阅中显示流量以及到期时间等
        $Rule['extend'] = (bool)$this->requestQuery('extend', $config->getConf('SUB.extend'));
        // 当前访问 URL
        if (isset($this->request()->getServerParams()['query_string'])) {
            $Rule['URL'] = $config->getConf('baseUrl') . $this->request()->getServerParams()['request_uri'] . '?' . $this->request()->getServerParams()['query_string'];
        } else {
            $Rule['URL'] = $config->getConf('baseUrl') . $this->request()->getServerParams()['request_uri'];
        }

        // 订阅类型
        $subscribe_type = '';

        $opts = $this->request()->getQueryParams();
        $sub_type_array = ['clash', 'sub'];
        $hasSubType = false;
        foreach ($sub_type_array as $key) {
            if (isset($opts[$key])) {
                $query_value = $opts[$key];
                if ($query_value != '0' && $query_value != '') {
                    // 兼容代码开始
                    if ($key == 'sub' && $query_value > 4) {
                        $query_value = 3;
                    }
                    // 兼容代码结束
                    $SubscribeExtend = $this->getSubscribeExtend($key, $query_value);
                    $filename = $SubscribeExtend['filename'] . '_' . time() . '.' . $SubscribeExtend['suffix'];
                    $subscribe_type = $SubscribeExtend['filename'];
                    $class = ('get' . $SubscribeExtend['class']);
                    $content = Subcribe::$class($user, $query_value, $opts, $Rule);
                    $hasSubType = true;
                    break;
                }
            }
        }
        if (!$hasSubType) {
            $headers = $this->request()->getHeaders();
            $headers = array_change_key_case($headers);
            $userAgent = strtolower($headers['user-agent'][0] ?? '');
            $client = 'unknown';
//            echo '$userAgent = ' . $userAgent . PHP_EOL;
            foreach ($this->clientFlags as $type => $flags) {
                foreach ($flags as $flag) {
                    if (strpos($userAgent, $flag) !== false) {
                        $client = $type;
                        break;
                    }
                }
            }
            $SubscribeExtend = $this->getSubscribeExtend($client);
            $filename = $SubscribeExtend['filename'] . '_' . time() . '.' . $SubscribeExtend['suffix'];
            $subscribe_type = $SubscribeExtend['filename'];
//            $content = Subcribe::getCommonSub($user, $Rule);
            $class = ('get' . $SubscribeExtend['class']);
            $content = Subcribe::$class($user, 0, $opts, $Rule);
        }

        $this->response()->withHeader('Content-type', ' application/octet-stream; charset=utf-8');
        $this->response()->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        $this->response()->withHeader('Content-Disposition', ' attachment; filename=' . $filename);
        $this->response()->withHeader('profile-update-interval', '24');
        $value = ('upload=' . $user->u
            . '; download=' . $user->d
            . '; total=' . $user->transfer_enable
            . '; expire=' . strtotime($user->class_expire));
        $this->response()->withHeader('subscription-userinfo', $value);
//        $this->response()->getSwooleResponse()->header(
//            'Subscription-Userinfo',
//            $value,
//            false
//        );
        $this->response()->write($content);

        // 记录订阅日志
        if ($config->getConf('SUB.Log') === true) {
            $headers = $this->request()->getHeaders();
            $headers = array_change_key_case($headers);
            $userAgent = strtolower($headers['user-agent'][0] ?? '');
            $user->addSubLog($subscribe_type, $this->getRemoteIP(), $userAgent);
        }

        return $this->response()->end();
    }

    /**
     * 获取订阅类型的文件名
     *
     * @param string $type 订阅类型
     * @param string $value
     */
    public function getSubscribeExtend(string $type, string $value = null): array
    {
        switch ($type) {
            case 'ss':
                $return = [
                    'filename' => 'SS',
                    'suffix' => 'txt',
                    'class' => 'Sub'
                ];
                break;
            case 'ssa':
                $return = [
                    'filename' => 'SSA',
                    'suffix' => 'json',
                    'class' => 'Lists'
                ];
                break;
            case 'ssd':
                $return = [
                    'filename' => 'SSD',
                    'suffix' => 'txt',
                    'class' => 'SSD'
                ];
                break;
            case 'ssr':
                $return = [
                    'filename' => 'SSR',
                    'suffix' => 'txt',
                    'class' => 'Sub'
                ];
                break;
            case 'sub':
                $strArray = [
                    1 => 'ssr',
                    2 => 'ss',
                    3 => 'v2rayn',
                    4 => 'trojan',
                ];
                $str = (!in_array($value, $strArray) ? $strArray[$value] : $strArray[1]);
                $return = self::getSubscribeExtend($str);
                break;
            case 'clash':
                if ($value !== null) {
                    $return = self::getSubscribeExtend((int)$value == 2 ? 'clashr' : 'clash');
                } else {
                    $return = [
                        'filename' => 'Clash',
                        'suffix' => 'yaml',
                        'class' => 'Clash'
                    ];
                }
                break;
            case 'surge':
                if ($value !== null) {
                    $return = [
                        'filename' => 'Surge',
                        'suffix' => 'conf',
                        'class' => 'Surge'
                    ];
                    $return['filename'] .= $value;
                } else {
                    $return = [
                        'filename' => 'SurgeList',
                        'suffix' => 'list',
                        'class' => 'Lists'
                    ];
                }
                break;
            case 'clashr':
                $return = [
                    'filename' => 'ClashR',
                    'suffix' => 'yaml',
                    'class' => 'Lists'
                ];
                break;
            case 'v2rayn':
                $return = [
                    'filename' => 'V2RayN',
                    'suffix' => 'txt',
                    'class' => 'Sub'
                ];
                break;
            case 'kitsunebi':
                $return = [
                    'filename' => 'Kitsunebi',
                    'suffix' => 'txt',
                    'class' => 'Lists'
                ];
                break;
            case 'surfboard':
                $return = [
                    'filename' => 'Surfboard',
                    'suffix' => 'conf',
                    'class' => 'Surfboard'
                ];
                break;
            case 'quantumult':
                if ($value !== null) {
                    if ((int)$value == 2) {
                        $return = self::getSubscribeExtend('quantumult_sub');
                    } else {
                        $return = self::getSubscribeExtend('quantumult_conf');
                    }
                } else {
                    $return = [
                        'filename' => 'Quantumult',
                        'suffix' => 'conf',
                        'class' => 'Lists'
                    ];
                }
                break;
            case 'quantumultx':
                $return = [
                    'filename' => 'QuantumultX',
                    'suffix' => 'txt',
                    'class' => 'Lists'
                ];
                if ($value !== null) {
                    $return['class'] = 'QuantumultX';
                }
                break;
            case 'shadowrocket':
                $return = [
                    'filename' => 'Shadowrocket',
                    'suffix' => 'txt',
                    'class' => 'Lists'
                ];
                break;
            case 'clash_provider':
                $return = [
                    'filename' => 'ClashProvider',
                    'suffix' => 'yaml',
                    'class' => 'Lists'
                ];
                break;
            case 'clashr_provider':
                $return = [
                    'filename' => 'ClashRProvider',
                    'suffix' => 'yaml',
                    'class' => 'Lists'
                ];
                break;
            case 'quantumult_sub':
                $return = [
                    'filename' => 'QuantumultSub',
                    'suffix' => 'conf',
                    'class' => 'Quantumult'
                ];
                break;
            case 'quantumult_conf':
                $return = [
                    'filename' => 'QuantumultConf',
                    'suffix' => 'conf',
                    'class' => 'Quantumult'
                ];
                break;
            default:
                $return = [
                    'filename' => 'UndefinedNode',
                    'suffix' => 'txt',
                    'class' => 'Sub'
                ];
                break;
        }
        return $return;
    }

    /**
     * 判断查询字符串是否存在且不为空
     *
     * @param mixed $key
     */
    public function requestFilled($key): bool
    {
        $params = $this->request()->getQueryParams();
        $keys = is_array($key) ? $key : func_get_args();
        foreach ($keys as $value) {
            if (!isset($params[$value])) {
                return false;
            }
            if ($params[$value] == '') {
                return false;
            }
        }
        return true;
    }

    /**
     * 获取查询字符串或返回默认值
     *
     * @param string $key
     * @param mixed $default
     */
    public function requestQuery(string $key, $default = null)
    {
        if (isset($this->request()->getQueryParams()[$key])) {
            return $this->request()->getQueryParams()[$key];
        }
        if ($default !== null) {
            return $default;
        }
        return null;
    }

    /**
     * 取得客户端 IP
     *
     * 默认取 TCP 连接的对端 IP；只有当对端在 SUB.trustedProxies 中时，
     * 才采信反向代理写入的 X-Real-IP / X-Forwarded-For。
     */
    public function getRemoteIP(): string
    {
        $info = ServerManager::getInstance()
            ->getSwooleServer()
            ->connection_info(
                $this->request()->getSwooleRequest()->fd
            );
        $peerIp = (string)($info['remote_ip'] ?? '');

        $trustedProxies = Config::getInstance()->getConf('SUB.trustedProxies', []);
        if (!is_array($trustedProxies)) {
            $trustedProxies = [];
        }
        if (!$this->isTrustedProxy($peerIp, $trustedProxies)) {
            return $peerIp;
        }

        $headers = array_change_key_case($this->request()->getHeaders());
        $realIp = $headers['x-real-ip'] ?? '';
        if (is_array($realIp)) {
            $realIp = $realIp[0] ?? '';
        }
        $realIp = trim((string)$realIp);
        if (filter_var($realIp, FILTER_VALIDATE_IP)) {
            return $realIp;
        }

        $forwardedFor = $headers['x-forwarded-for'] ?? [];
        if (!is_array($forwardedFor)) {
            $forwardedFor = [$forwardedFor];
        }
        $ips = [];
        foreach ($forwardedFor as $line) {
            foreach (explode(',', (string)$line) as $ip) {
                $ip = trim($ip);
                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        // 从右往左跳过可信代理，取第一个不可信地址
        for ($i = count($ips) - 1; $i >= 0; $i--) {
            $ip = $ips[$i];
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                continue;
            }
            if ($this->isTrustedProxy($ip, $trustedProxies)) {
                continue;
            }
            return $ip;
        }

        return $peerIp;
    }

    /**
     * 判断 IP 是否属于可信代理（支持单 IP 与 CIDR）
     */
    private function isTrustedProxy(string $ip, array $trustedProxies): bool
    {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        foreach ($trustedProxies as $proxy) {
            $proxy = trim((string)$proxy);
            if ($proxy === '') {
                continue;
            }

            if (strpos($proxy, '/') === false) {
                if ($ip === $proxy) {
                    return true;
                }
                continue;
            }

            list($network, $bits) = explode('/', $proxy, 2);
            $network = trim($network);
            $networkBin = @inet_pton($network);
            if ($networkBin === false || strlen($networkBin) !== strlen($ipBin)) {
                continue;
            }

            $bits = (int)$bits;
            $maxBits = strlen($ipBin) * 8;
            if ($bits < 0 || $bits > $maxBits) {
                continue;
            }

            $fullBytes = intdiv($bits, 8);
            $remainingBits = $bits % 8;
            if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($networkBin, 0, $fullBytes)) {
                continue;
            }
            if ($remainingBits > 0) {
                $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
                if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($networkBin[$fullBytes]) & $mask)) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }
}
