<?php
require_once dirname(__FILE__).'/../../../../core/php/core.inc.php';

class adoptlutron extends eqLogic {
    public static $_encryptConfigKey = array('connection', 'pairings');

    public static function resources() { return dirname(__DIR__, 2).'/resources'; }
    public static function schema() {
        static $schema;
        if ($schema === null) $schema = json_decode(file_get_contents(self::resources().'/profiles.json'), true);
        return $schema;
    }
    public static function connection() {
        $current = config::byKey('connection', __CLASS__, array(), true);
        return array_merge(array('mode'=>'none','host'=>'','port'=>23,'user'=>'','password'=>'','write'=>false), is_array($current) ? $current : array());
    }
    public static function profile($cfg) {
        return substr(hash('sha256', $cfg['mode'].'|'.strtolower($cfg['host']).'|'.$cfg['port']), 0, 12);
    }
    public static function settings() {
        $cfg = self::connection();
        $cfg['passwordSet'] = $cfg['password'] !== '';
        unset($cfg['password']);
        $cfg['paired'] = !empty(self::certificates()[self::profile($cfg)]);
        return $cfg;
    }
    public static function certificates() {
        $items = config::byKey('pairings', __CLASS__, array(), true);
        return is_array($items) ? $items : array();
    }
    public static function host($value) {
        $host = strtolower(trim($value));
        if ($host === '' || strlen($host) > 253 || (!filter_var($host, FILTER_VALIDATE_IP) &&
            !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new Exception('Saisissez une adresse IP ou un nom DNS, sans URL ni port.');
        }
        return $host;
    }
    public static function saveSettings($params) {
        $old = self::connection();
        $mode = $params['mode'] ?? '';
        if (!in_array($mode, array('none','demo','lip','leap'), true)) throw new Exception('Mode inconnu.');
        $real = in_array($mode, array('lip','leap'), true);
        $host = $real ? self::host($params['host'] ?? '') : '';
        $port = $real ? filter_var($params['port'] ?? 0, FILTER_VALIDATE_INT, array('options'=>array('min_range'=>1,'max_range'=>65535))) : 0;
        if ($real && !$port) throw new Exception('Port TCP invalide.');
        $user = $mode === 'lip' ? trim($params['user'] ?? '') : '';
        $password = $mode === 'lip' ? ($params['password'] ?? '') : '';
        if ($mode === 'lip' && $password === '' && $old['mode'] === $mode && $old['host'] === $host && $old['port'] == $port && $old['user'] === $user) $password = $old['password'];
        if (strlen($user) > 128 || strlen($password) > 256 || preg_match('/[\x00-\x1f\x7f]/', $user.$password)) throw new Exception('Identifiants LIP invalides.');
        if ($mode === 'lip' && ($user === '' || $password === '')) throw new Exception('Renseignez le compte d’intégration LIP et son mot de passe.');
        $cfg = array('mode'=>$mode,'host'=>$host,'port'=>$port,'user'=>$user,'password'=>$password,'write'=>$real && ($params['write'] ?? 0) == 1);
        self::deamon_stop();
        config::save('connection', $cfg, __CLASS__);
        if ($old['mode'] === 'demo' && $mode !== 'demo') self::showDemo(false, self::profile($old));
        if ($old['mode'] !== 'demo' && $mode === 'demo') self::showDemo(true, self::profile($cfg));
        if ($mode !== 'none') self::deamon_start();
        return self::settings();
    }
    private static function showDemo($visible, $profile) {
        foreach (eqLogic::byType(__CLASS__) as $eq) {
            if (strpos($eq->getLogicalId(), $profile.'/') !== 0) continue;
            $previous = $eq->getConfiguration('demoVisibility', -1);
            if (!$visible && $previous == -1) {
                $eq->setConfiguration('demoVisibility', $eq->getIsVisible());
                $eq->setIsVisible(0); $eq->save();
            } elseif ($visible && $previous != -1) {
                $eq->setIsVisible((int)$previous);
                $eq->setConfiguration('demoVisibility', -1); $eq->save();
            }
        }
    }
    public static function tmp() {
        $dir = jeedom::getTmpFolder(__CLASS__);
        if (!is_dir($dir)) throw new Exception('Dossier temporaire Jeedom indisponible.');
        if ((fileperms($dir) & 0777) !== 0700 && !chmod($dir, 0700)) throw new Exception('Dossier privé du démon inaccessible.');
        return $dir;
    }
    public static function python() {
        $venv = '/var/lib/jeedom/adoptlutron/venv/bin/python';
        return is_executable($venv) ? $venv : '/usr/bin/python3';
    }

    public static function rpc($op, $args = array()) {
        $dir = self::tmp();
        $url = 'unix://'.$dir.'/io.sock';
        $fallback = @file_get_contents($dir.'/loopback.json');
        if ($fallback !== false) {
            $auth = json_decode($fallback, true);
            if (!isset($auth['port'], $auth['token']) || !is_int($auth['port']) || $auth['port'] < 1 || $auth['port'] > 65535 ||
                !preg_match('/^[a-f0-9]{64}$/D', $auth['token'])) throw new Exception('Point de connexion du démon invalide.');
            $url = 'tcp://127.0.0.1:'.$auth['port'];
            $args['token'] = $auth['token'];
        }
        $sock = @stream_socket_client($url, $errno, $err, 1);
        if (!$sock) throw new Exception('Démon Lutron arrêté ou en cours de démarrage.');
        try {
            stream_set_timeout($sock, 11);
            if (!fwrite($sock, json_encode(array_merge($args, array('op'=>$op)))."\n")) throw new Exception('Connexion au démon interrompue.');
            $raw = fgets($sock, 32768);
            $reply = json_decode($raw ?: '', true);
            if (!is_array($reply)) throw new Exception('Réponse du démon absente. Contrôlez le retour d’état avant de répéter un ordre.');
            if (empty($reply['ok'])) throw new Exception($reply['error'] ?? 'Échec de la commande.');
            return $reply['result'];
        } finally { fclose($sock); }
    }
    public static function dependancy_info() {
        $cfg = self::connection();
        $script = self::resources().'/check.py';
        $ok = is_executable(self::python());
        if ($ok) {
            exec(escapeshellarg(self::python()).' '.escapeshellarg($script).' '.($cfg['mode'] === 'leap' ? 'leap' : 'base').' 2>&1', $out, $rc);
            $ok = $rc === 0;
        }
        return array('state'=>$ok ? 'ok' : 'nok', 'log'=>'adoptlutron_dep', 'progress_file'=>self::tmp().'/dependency');
    }
    public static function dependancy_install() {
        return array('script'=>self::resources().'/install.sh', 'log'=>log::getPathToLog('adoptlutron_dep'));
    }
    public static function deamon_info() {
        $cfg = self::connection();
        $info = array('state'=>'nok','launchable'=>$cfg['mode'] === 'none' ? 'nok' : 'ok','log'=>__CLASS__,
            'launchable_message'=>$cfg['mode'] === 'none' ? 'Choisissez une connexion dans le plugin Lutron.' : '');
        try { self::rpc('status'); $info['state'] = 'ok'; } catch (Exception $e) {}
        return $info;
    }
    public static function deamon_start() {
        if (self::connection()['mode'] === 'none') return;
        try { self::rpc('status'); return; } catch (Exception $e) {}
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR.'/php';
        if (!is_executable($php)) $php = '/usr/bin/php';
        $cmd = escapeshellarg($php).' '.escapeshellarg(self::resources().'/daemon.php').' >> '.escapeshellarg(log::getPathToLog(__CLASS__)).' 2>&1 < /dev/null &';
        exec($cmd);
        for ($i=0; $i<40; $i++) {
            usleep(100000);
            try { self::rpc('status'); return; } catch (Exception $e) {}
        }
        throw new Exception('Le démon n’a pas démarré. Consultez le log adoptlutron et les dépendances.');
    }
    public static function deamon_stop() {
        $handle = fopen(self::tmp().'/service.lock', 'c');
        if (!$handle) throw new Exception('Verrou du démon inaccessible.');
        try {
            for ($n=0; $n<55; $n++) {
                if (flock($handle, LOCK_EX | LOCK_NB)) { flock($handle, LOCK_UN); return; }
                if ($n % 5 === 0) { try { self::rpc('stop'); } catch (Exception $e) {} }
                usleep(100000);
            }
            throw new Exception('Le démon termine son arrêt. Réessayez dans quelques secondes.');
        } finally { fclose($handle); }
    }
    public static function persistedPoints($profile) {
        $map = config::byKey('points::'.$profile, __CLASS__, array(), true);
        return is_array($map) ? array_values($map) : array();
    }
    public static function resumePoints($profile) {
        $map = array_column(self::persistedPoints($profile), null, 'key');
        $prefix = $profile.'/';
        foreach (eqLogic::byType(__CLASS__) as $eq) {
            $id = $eq->getLogicalId();
            if (strpos($id, $prefix) !== 0) continue;
            $key = substr($id, strlen($prefix));
            $role = $eq->getConfiguration('lutronRole');
            if (isset($map[$key]) || !in_array($role,array('observe','group'),true)) continue;
            $map[$key] = array('key'=>$key, 'role'=>$role, 'name'=>$eq->getName(), 'area'=>'', 'model'=>'');
        }
        return array_values($map);
    }
    public static function importReport($content) {
        $cfg = self::connection();
        if ($cfg['mode'] !== 'lip') throw new Exception('Enregistrez d’abord la configuration LIP.');
        if (strlen($content) > 2097152) throw new Exception('Rapport limité à 2 Mio.');
        $in = tmpfile(); $out = tmpfile();
        try {
            fwrite($in, $content); rewind($in);
            $proc = proc_open(array(self::python(), self::resources().'/report.py'), array(0=>$in,1=>$out,2=>array('file','/dev/null','a')), $pipes);
            if (!is_resource($proc)) throw new Exception('Impossible de lancer le lecteur de rapport.');
            $rc = proc_close($proc); rewind($out);
            $parsed = json_decode(stream_get_contents($out), true);
            if ($rc !== 0 || !isset($parsed['points'])) throw new Exception($parsed['error'] ?? 'Rapport illisible.');
        } finally { fclose($in); fclose($out); }
        $profile = self::profile($cfg);
        $map = array_column(self::persistedPoints($profile), null, 'key');
        foreach ($parsed['points'] as $point) $map[$point['key']] = $point;
        if (count($map) > 2000) throw new Exception('Limite de 2 000 points.');
        config::save('points::'.$profile, array_values($map), __CLASS__);
        self::deamon_stop(); self::deamon_start();
        return count($parsed['points']).' points lus. Les identifiants déjà connus ont été conservés.';
    }
    public static function getReport() {
        $cfg = self::connection();
        if ($cfg['mode'] !== 'lip') throw new Exception('Ce rapport concerne les processeurs LIP compatibles.');
        $host = self::host($cfg['host']);
        if (strpos($host, ':') !== false) $host = '['.$host.']';
        $ctx = stream_context_create(array('http'=>array('timeout'=>5,'follow_location'=>0,'max_redirects'=>0,'user_agent'=>'Jeedom-Lutron')));
        $xml = @file_get_contents('http://'.$host.'/DbXmlInfo.xml', false, $ctx, 0, 2097153);
        if ($xml === false || !preg_match('/^HTTP\/\S+ 200\b/', $http_response_header[0] ?? '')) throw new Exception('Rapport HTTP indisponible. Importez le XML ou le CSV depuis votre poste.');
        return self::importReport($xml);
    }
    public static function discover() {
        if (!is_executable('/usr/bin/avahi-browse') || !is_executable('/usr/bin/timeout')) throw new Exception('Découverte mDNS indisponible. Utilisez l’adresse indiquée dans le routeur ou le logiciel Lutron.');
        exec('/usr/bin/timeout 7 /usr/bin/avahi-browse -prtk _lutron._tcp 2>/dev/null', $lines, $code);
        $found = array();
        foreach ($lines as $line) {
            $fields = explode(';', $line, 10);
            if (count($fields) < 9 || $fields[0] !== '=' || !filter_var($fields[7], FILTER_VALIDATE_IP)) continue;
            $ip = $fields[7];
            // IPv6 link-local addresses require an interface scope. Prefer IPv4 or hostname.
            if (stripos($ip, 'fe80:') === 0) continue;
            $found[$ip] = array('host'=>$ip, 'label'=>$fields[6].' · '.$ip);
        }
        if (!$found) throw new Exception('Aucune annonce Lutron reçue. Saisissez l’IP du processeur, notamment entre deux VLAN.');
        return array_values($found);
    }
    public static function probe($value, $port = 0) {
        $host = self::host($value);
        if (strpos($host, ':') !== false) $host = '['.$host.']';
        $ports = array(23,8081,8083);
        if ($port > 0 && $port <= 65535) $ports[] = (int)$port;
        $results = array();
        foreach (array_unique($ports) as $p) {
            $s = @stream_socket_client('tcp://'.$host.':'.$p, $err, $msg, 1.2);
            $results[] = $p.' '.($s ? 'ouvert' : 'injoignable');
            if ($s) fclose($s);
        }
        return implode(' · ', $results);
    }
    private static function plain($s) {
        return trim(preg_replace('/[\x00-\x1f\x7f\[\]#<>]/u', '', strip_tags((string)$s)));
    }
    public static function point($profile, $p) {
        $roles = self::schema()['roles'];
        $role = $p['role'];
        if (!isset($roles[$role]) || !preg_match('/^[a-z0-9:]+$/D', $p['key'])) throw new Exception('Point invalide.');
        $id = $profile.'/'.$p['key'];
        $eq = eqLogic::byLogicalId($id, __CLASS__);
        $new = !is_object($eq);
        $previousRole = $new ? '' : $eq->getConfiguration('lutronRole');
        $upgrade = !$new && $previousRole === 'observe' && $role !== 'observe';
        $rename = $upgrade && $eq->getName() === $eq->getConfiguration('importedName');
        if ($new) {
            $eq = new self();
            $eq->setEqType_name(__CLASS__); $eq->setLogicalId($id);
        }
        if ($new || $rename) {
            $area = self::plain($p['area'] ?? '');
            $name = self::plain($p['name']);
            $prefix = ($area !== '' ? $area.' · ' : '').($name ?: $roles[$role][0]);
            $name = mb_substr($prefix, 0, 88);
            $suffix = ' ('.$p['key'].')';
            if (count(eqLogic::byObjectNameEqLogicName(__('Aucun', __FILE__), $name)) > 0) $name .= $suffix;
            if (count(eqLogic::byObjectNameEqLogicName(__('Aucun', __FILE__), $name)) > 0) $name .= ' '.substr($profile,0,6);
            $eq->setName($name); $eq->setConfiguration('importedName', $name);
        }
        if ($new) {
            $eq->setIsEnable(1); $eq->setIsVisible(1);
        }
        $oldCategory = $eq->getConfiguration('importedCategory','');
        $category = in_array($role,array('dimmer','switch','led')) ? 'light' : (in_array($role,array('shade','tilt','motor')) ? 'opening' : 'automatism');
        if ($new || ($previousRole !== $role && $oldCategory !== '' && $eq->getCategory($oldCategory) && count(array_filter($eq->getCategory())) === 1)) {
            if ($oldCategory !== '' && $oldCategory !== $category) $eq->setCategory($oldCategory, 0);
            $eq->setCategory($category, 1);
            $eq->setConfiguration('importedCategory', $category);
        }
        $eq->setConfiguration('lutronRole', $role);
        $eq->setConfiguration('lutronArea', self::plain($p['area'] ?? ''));
        $eq->setConfiguration('lutronModel', self::plain($p['model'] ?? ''));
        if ($new || $eq->getChanged()) $eq->save();
        $eq->syncCommands($role, $previousRole);
        return $eq;
    }
    public function syncCommands($role, $previousRole) {
        $schema = self::schema();
        if ($previousRole !== '' && $previousRole !== $role) {
            $keys = array_slice($schema['roles'][$role], 1);
            foreach ($this->getCmd() as $existing) {
                if (!isset($schema['commands'][$existing->getLogicalId()])) continue;
                $old = $existing->getConfiguration('lutronOldVisibility', -1);
                if (!in_array($existing->getLogicalId(), $keys, true) && $old == -1) {
                    $existing->setConfiguration('lutronOldVisibility', $existing->getIsVisible());
                    $existing->setIsVisible(0); $existing->save();
                } elseif (in_array($existing->getLogicalId(), $keys, true) && $old != -1) {
                    $existing->setIsVisible((int)$old); $existing->setConfiguration('lutronOldVisibility',-1); $existing->save();
                }
            }
        }
        foreach (array_slice($schema['roles'][$role], 1) as $order=>$key) {
            $cmd = $this->getCmd(null, $key);
            if (is_object($cmd)) continue;
            $desc = $schema['commands'][$key];
            $cmd = new adoptlutronCmd();
            $cmd->setEqLogic_id($this->getId()); $cmd->setLogicalId($key); $cmd->setName($desc[0]);
            $cmd->setType($desc[1]); $cmd->setSubType($desc[2]); $cmd->setOrder($order); $cmd->setIsVisible(1);
            if (isset($desc[3])) $cmd->setUnite($desc[3]);
            if (isset($desc[4])) {
                $info = $this->getCmd('info',$desc[4]);
                if ($info) $cmd->setValue($info->getId());
            }
            if (($desc[3] ?? '') === '%') { $cmd->setConfiguration('minValue',0); $cmd->setConfiguration('maxValue',100); }
            if ($key === 'event') $cmd->setConfiguration('repeatEventManagement','always');
            if ($key === 'setspeed') $cmd->setConfiguration('listValue','Off|Arrêt;Low|Lente;Medium|Moyenne;MediumHigh|Moyenne haute;High|Rapide');
            $cmd->save();
        }
    }
    public static function bridgePoint($profile, $cfg) {
        return self::point($profile, array('key'=>'bridge','role'=>'bridge','name'=>$cfg['mode'] === 'demo' ? 'Lutron · Démonstration' : 'Lutron · '.$cfg['host'],'model'=>strtoupper($cfg['mode'])));
    }
}
class adoptlutronCmd extends cmd {
    public function execute($_options = array()) {
        if ($this->getType() !== 'action') return;
        $eq = $this->getEqLogic();
        $cfg = adoptlutron::connection();
        list($profile,$key) = array_pad(explode('/', $eq->getLogicalId(), 2), 2, '');
        if (!$eq->getIsEnable() || $profile !== adoptlutron::profile($cfg)) throw new Exception('Cet équipement ne correspond pas à la connexion active.');
        if ($cfg['mode'] !== 'demo' && !$cfg['write']) throw new Exception('La passerelle est en lecture seule.');
        $cmd = $this->getLogicalId();
        $valid = adoptlutron::schema()['roles'][$eq->getConfiguration('lutronRole')] ?? array();
        if (!in_array($cmd, array_slice($valid,1), true)) throw new Exception('Commande absente du profil actuel.');
        return adoptlutron::rpc('action', array('profile'=>$profile,'key'=>$key,'cmd'=>$cmd,'value'=>$_options['slider'] ?? $_options['select'] ?? null));
    }
}
