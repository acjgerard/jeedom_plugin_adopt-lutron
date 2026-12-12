<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__,3).'/core/php/core.inc.php';

$dir = adoptlutron::tmp();
$lock = fopen($dir.'/service.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;
$cfg = adoptlutron::connection();
if ($cfg['mode'] === 'none') exit;
$profile = adoptlutron::profile($cfg);
$proc = null;
$points = array();
try {
    $bridge = adoptlutron::bridgePoint($profile, $cfg);
    $bridge->checkAndUpdateCmd('online',0);
    $bridge->checkAndUpdateCmd('detail','Démarrage du démon.');
    $cfg['profile'] = $profile;
    $cfg['points'] = $cfg['mode'] === 'lip' ? adoptlutron::resumePoints($profile) : array();
    $cfg['pairing'] = $cfg['mode'] === 'leap' ? (adoptlutron::certificates()[$profile] ?? null) : null;
    $pipes = array();
    $proc = proc_open(array(adoptlutron::python(), '-B', adoptlutron::resources().'/service.py', $dir.'/io.sock'),
        array(0=>array('pipe','r'),1=>array('pipe','w'),2=>STDERR), $pipes);
    if (!is_resource($proc)) throw new Exception('Impossible de lancer Python.');
    $line = json_encode($cfg, JSON_THROW_ON_ERROR)."\n";
    for ($i=0; $i<strlen($line);) {
        $size = fwrite($pipes[0], substr($line,$i));
        if (!$size) throw new Exception('Échec de transmission de la configuration.');
        $i += $size;
    }
    fflush($pipes[0]);
    unset($line,$cfg['password'],$cfg['pairing']);
    while (($line = fgets($pipes[1])) !== false) {
        $msg = json_decode($line, true);
        if (!isset($msg['kind'])) continue;
        try {
            switch ($msg['kind']) {
                case 'paired':
                    $all = adoptlutron::certificates();
                    $all[$profile] = $msg['credentials'];
                    config::save('pairings', $all, 'adoptlutron');
                    fwrite($pipes[0], "pair-saved\n"); fflush($pipes[0]);
                    break;
                case 'point':
                    $point = $msg['point'];
                    $points[$point['key']] = adoptlutron::point($profile,$point)->getId();
                    break;
                case 'value':
                    $id = $points[$msg['key']] ?? null;
                    if (!$id) break;
                    $eq = eqLogic::byId($id);
                    if ($eq) $eq->checkAndUpdateCmd($msg['cmd'], $msg['value']);
                    break;
                case 'status':
                    $bridge->checkAndUpdateCmd('online',$msg['online']);
                    $bridge->checkAndUpdateCmd('detail',$msg['message']);
                    log::add('adoptlutron','info',$msg['message']);
                    break;
            }
        } catch (Throwable $e) { log::add('adoptlutron','error','Synchronisation Jeedom : '.$e->getMessage()); }
    }
} catch (Throwable $e) {
    log::add('adoptlutron','error',$e->getMessage());
    fwrite(STDERR,$e->getMessage().PHP_EOL);
} finally {
    if (isset($pipes)) foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    if (is_resource($proc)) proc_close($proc);
    if (isset($bridge)) {
        $bridge->checkAndUpdateCmd('online',0);
        $bridge->checkAndUpdateCmd('detail','Démon arrêté.');
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}
