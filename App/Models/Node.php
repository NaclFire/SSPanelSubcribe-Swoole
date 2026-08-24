<?php

namespace App\Models;

use App\Utils\Tools;
use EasySwoole\EasySwoole\Config;

class Node extends Models
{
    /**
     * 与模型关联的表名
     *
     * @var string
     */
    protected $table = 'ss_node';

    protected $casts = [
        'node_speedlimit' => 'float',
        'traffic_rate' => 'float',
        'mu_only' => 'int',
        'sort' => 'int',
    ];

    /**
     * 获取节点出口地址
     */
    public function getServer(): string
    {
        $out = '';
        $explode = explode(';', $this->server);
        if (in_array($this->sort, [0, 10]) && isset($explode[1]) && stripos($explode[1], 'server=') !== false) {
            $out = Tools::parse_args($explode[1])['server'];
        }
        return ($out != '' ? $out : $explode[0]);
    }

    public function getSSServerAndPort(): array
    {
        $explode = explode(';', $this->server);
        if (isset($explode[2])) {
            // 如果存在server=xxx|outside_port=12123，说明开启了中转，返回中转的域名和端口
            $item = Tools::parse_args($explode[2]);
            $serverInfo['server'] = $item['server'];
            $serverInfo['port'] = (int)$item['outside_port'];
        } else {
            $serverInfo['server'] = $explode[0];
            $serverInfo['port'] = (int)$explode[1];
        }
        return $serverInfo;
    }

    /**
     * 获取 SS/SSR 节点
     *
     * @param User $user
     * @param int $mu_port
     * @param int $relay_rule_id
     * @param int $is_ss
     * @param bool $emoji
     */
    public function getItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false): ?array
    {
        $relay_rule = Relay::where('id', $relay_rule_id)
            ->where(
                static function ($query) use ($user) {
                    $query->Where('user_id', '=', $user->id)
                        ->orWhere('user_id', '=', 0);
                }
            )
            ->orderBy('priority', 'DESC')
            ->orderBy('id')
            ->first();
        $node_name = $this->name;
        if ($relay_rule != null) {
            $node_name .= ' - ' . $relay_rule->dist_node()->name;
        }
        if ($mu_port != 0) {
            $mu_user = User::where('port', '=', $mu_port)->where('is_multi_user', '<>', 0)->first();
            if ($mu_user == null) {
                return null;
            }
            $mu_user->obfs_param = $user->getMuMd5();
            $mu_user->protocol_param = $user->id . ':' . $user->passwd;
            $user = $mu_user;
            $node_name .= (Config::getInstance()->getConf('SUB.disable_sub_mu_port') ? '' : ' - ' . $mu_port . ' 单端口');
        }
        if ($is_ss) {
            if (!Tools::SSCanConnect($user)) {
                return null;
            }
            $user = Tools::getSSConnectInfo($user);
            $return_array['type'] = 'ss';
        } else {
            if (!Tools::SSRCanConnect($user)) {
                return null;
            }
            $user = Tools::getSSRConnectInfo($user);
            $return_array['type'] = 'ssr';
        }
        $return_array['address'] = $this->getServer();
        $return_array['port'] = $user->port;
        $return_array['protocol'] = $user->protocol;
        $return_array['protocol_param'] = $user->protocol_param;
        $return_array['obfs'] = $user->obfs;
        $return_array['obfs_param'] = $user->obfs_param;
        if ($mu_port != 0 && strpos($this->server, ';') !== false) {
            $node_tmp = Tools::OutPort($this->server, $this->name, $mu_port);
            $return_array['port'] = $node_tmp['port'];
            $node_name = $node_tmp['name'];
        }
        $return_array['passwd'] = $user->passwd;
        $return_array['method'] = $user->method;
        $return_array['remark'] = ($emoji ? Tools::addEmoji($node_name) : $node_name);
        $return_array['class'] = $this->node_class;
        $return_array['group'] = Config::getInstance()->getConf('appName');
        $return_array['ratio'] = ($relay_rule != null ? $this->traffic_rate + $relay_rule->dist_node()->traffic_rate : $this->traffic_rate);

        return $return_array;
    }

    public function getSSItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false): array
    {
        $serverAndPort = $this->getSSServerAndPort();
        $methodKeyLengthMap = [
            '2022-blake3-aes-128-gcm' => 16,
            '2022-blake3-aes-256-gcm' => 32,
            '2022-blake3-chacha20-poly1305' => 32,
        ];
        $keyLength = $methodKeyLengthMap[$this->method] ?? null;
        // 获取连接密码字段，用‘:’分割
        $passwdArray = explode(':', $user->passwd);
        if ($keyLength === 16) {
            $userPasswd = $passwdArray[0];
        } else {
            $userPasswd = $passwdArray[1];
        }
        $return_array['type'] = 'ss';
        $return_array['address'] = $serverAndPort['server'];
        $return_array['port'] = $serverAndPort['port'];
        $return_array['method'] = $this->method;
        $return_array['remark'] = ($emoji ? Tools::addEmoji($this->name) : $this->name);
        $return_array['obfs'] = $this->custom_obfs;
        $return_array['passwd'] = $keyLength ? $this->getServerKey($this->create_at, $keyLength) . ':' . $userPasswd : null;
        return $return_array;
    }

    public function getTUICItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false): array
    {
//        printf('getTUICItem' . PHP_EOL);
        $explode = explode(';', $this->server);
        $return_array['type'] = 'tuic';
        $return_array = $this->getReturn_array($explode, $return_array, $user);
        $passwdArray = explode(':', $user->passwd);
        if ($this->method === '2022-blake3-aes-128-gcm') {
            $password = $passwdArray[0];
        } else {
            $password = $passwdArray[1];
        }
        $return_array['password'] = $password;
        $return_array['congestion-controller'] = 'bbr';
        $return_array['udp-relay-mode'] = 'quic';
        $return_array['skip-cert-verify'] = 'false';
        return $return_array;
    }

    public function getAnyTLSItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false): array
    {
        $return_array['type'] = 'anytls';
        $explode = explode(';', $this->server);
        return $this->getReturn_array($explode, $return_array, $user);
    }

    public function getServerKey($timestamp, $length)
    {
        return base64_encode(substr(md5($timestamp), 0, $length));
    }

    /**
     * 获取 V2Ray 节点
     *
     * @param User $user
     * @param int $mu_port
     * @param int $relay_rule_id
     * @param int $is_ss
     * @param bool $emoji
     */
    public function getV2RayItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false): array
    {
        $item = Tools::v2Array($this->server);
        $item['type'] = 'vmess';
        $item['remark'] = ($emoji ? Tools::addEmoji($this->name) : $this->name);
        $item['id'] = $user->getUuid();
        $item['class'] = $this->node_class;
        return $item;
    }

    public function getVlessItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false): array
    {
        $item = Tools::vl2Array($this->server, $this->method);
        $item['remark'] = ($emoji ? Tools::addEmoji($this->name) : $this->name);
        $item['id'] = $user->getUuid();
        $item['type'] = 'vless';
        return $item;
    }

    /**
     * 获取 V2RayPlugin | obfs 节点
     *
     * @param User $user 用户
     * @param int $mu_port
     * @param int $relay_rule_id
     * @param int $is_ss
     * @param bool $emoji
     *
     * @return array|null
     */
    public function getV2RayPluginItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false)
    {
        $return_array = Tools::ssv2Array($this->server);
        // 非 AEAD 加密无法使用
        if ($return_array['net'] != 'obfs' && !in_array($user->method, Tools::getSupportParam('ss_aead_method'))) {
            return null;
        }
        $return_array['remark'] = ($emoji ? Tools::addEmoji($this->name) : $this->name);
        $return_array['address'] = $return_array['add'];
        $return_array['method'] = $user->method;
        $return_array['passwd'] = $user->passwd;
        $return_array['protocol'] = 'origin';
        $return_array['protocol_param'] = '';
        if ($return_array['net'] == 'obfs') {
            $return_array['obfs_param'] = $user->getMuMd5();
        } else {
            $return_array['obfs'] = 'v2ray';
            if ($return_array['tls'] == 'tls' && $return_array['net'] == 'ws') {
                $return_array['obfs_param'] = ('mode=ws;security=tls;path=' . $return_array['path'] .
                    ';host=' . $return_array['host']);
            } else {
                $return_array['obfs_param'] = ('mode=ws;security=none;path=' . $return_array['path'] .
                    ';host=' . $return_array['host']);
            }
            $return_array['path'] = ($return_array['path'] . '?redirect=' . $user->getMuMd5());
        }
        $return_array['class'] = $this->node_class;
        $return_array['group'] = Config::getInstance()->getConf('appName');
        $return_array['type'] = 'ss';
        $return_array['ratio'] = $this->traffic_rate;

        return $return_array;
    }

    /**
     * Trojan 节点
     *
     * @param User $user 用户
     * @param int $mu_port
     * @param int $relay_rule_id
     * @param int $is_ss
     * @param bool $emoji
     */
    public function getTrojanItem(User $user, int $mu_port = 0, int $relay_rule_id = 0, int $is_ss = 0, bool $emoji = false): array
    {
        $server = explode(';', $this->server);
        $opt = [];
        if (isset($server[1])) {
            $opt = Tools::parse_args($server[1]);
        }
        $item['remark'] = ($emoji ? Tools::addEmoji($this->name) : $this->name);
        $item['type'] = 'trojan';
        $item['address'] = $server[0];
        $item['port'] = (isset($opt['port']) ? (int)$opt['port'] : 443);
        $item['passwd'] = $user->getUuid();
        $item['host'] = $item['address'];
        if (isset($opt['host'])) {
            $item['host'] = $opt['address'];
        }
        return $item;
    }

    /**
     * @param $explode
     * @param array $return_array
     * @param User $user
     * @return array
     */
    public function getReturn_array($explode, array $return_array, User $user): array
    {
        $item = Tools::parse_args($explode[2]);
        if (isset($item['server'])) {
            // 节点开启中转，返回中转的地址和端口
            $return_array['server'] = $item['server'];
            $return_array['port'] = (int)$item['outside_port'];
        } else {
            $return_array['server'] = $explode[0];
            $return_array['port'] = (int)$explode[1];
        }
        $return_array['name'] = $this->name;
        $return_array['uuid'] = $user->uuid;
        return $return_array;
    }
}
