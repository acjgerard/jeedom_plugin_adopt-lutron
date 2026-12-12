<?php
try {
    require_once dirname(__FILE__).'/../../../../core/php/core.inc.php';
    include_file('core','authentification','php');
    if (!isConnect('admin')) throw new Exception('Accès administrateur requis.');
    ajax::init();
    $op = init('action');
    if ($op !== 'status') unautorizedInDemo();
    switch ($op) {
        case 'status':
            try { $state = adoptlutron::rpc('status'); }
            catch (Exception $e) { $state = array('online'=>false, 'message'=>$e->getMessage(), 'points'=>0, 'events'=>array()); }
            ajax::success($state);
        case 'save':
            ajax::success(adoptlutron::saveSettings($_POST));
        case 'discover':
            ajax::success(adoptlutron::discover());
        case 'probe':
            ajax::success(adoptlutron::probe(init('host'), (int)init('port')));
        case 'pair':
            ajax::success(adoptlutron::rpc('pair', array('profile'=>adoptlutron::profile(adoptlutron::connection()))));
        case 'restart':
            adoptlutron::deamon_stop(); adoptlutron::deamon_start(); ajax::success('Relecture lancée.');
        case 'checkLeap':
            exec(escapeshellarg(adoptlutron::python()).' -B '.escapeshellarg(adoptlutron::resources().'/check.py').' leap 2>&1', $lines, $code);
            if ($code !== 0) throw new Exception(end($lines) ?: 'Dépendances LEAP indisponibles.');
            ajax::success(end($lines));
        case 'prepare':
            plugin::byId('adoptlutron')->dependancy_install(true); ajax::success('Installation lancée. Consultez le log adoptlutron_dep.');
        case 'getReport':
            ajax::success(adoptlutron::getReport());
        case 'import':
            if (!isset($_FILES['report']) || $_FILES['report']['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['report']['tmp_name'])) throw new Exception('Fichier absent ou trop volumineux.');
            if ($_FILES['report']['size'] > 2097152) throw new Exception('Rapport limité à 2 Mio.');
            ajax::success(adoptlutron::importReport(file_get_contents($_FILES['report']['tmp_name'])));
        case 'manual':
            $fp = fopen('php://temp','w+');
            fputcsv($fp, array('type','id','composant','nom','piece'), ';','"','');
            fputcsv($fp, array(init('role'),init('number'),init('component'),init('name'),init('area')), ';','"','');
            rewind($fp); $content = stream_get_contents($fp); fclose($fp);
            ajax::success(adoptlutron::importReport($content));
        default: throw new Exception('Action inconnue.');
    }
} catch (Throwable $e) { ajax::error($e->getMessage(), $e->getCode()); }
