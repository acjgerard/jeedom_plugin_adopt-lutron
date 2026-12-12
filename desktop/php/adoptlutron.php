<?php
if (!isConnect('admin')) throw new Exception('Accès administrateur requis.');
sendVarToJS('eqType', 'adoptlutron');
$cfg = adoptlutron::settings();
$roles = adoptlutron::schema()['roles'];
$h = function($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$devices = eqLogic::byType('adoptlutron');
?>
<div class="eqLogicThumbnailDisplay" id="lutronIndex" data-profile="<?= $h(adoptlutron::profile($cfg)) ?>">
 <div class="pull-right"><a class="btn btn-default" href="plugins/adoptlutron/docs/premier-essai.html" target="_blank" rel="noopener"><i class="fas fa-book"></i> Guide de premier essai</a></div>
 <h2>Lutron</h2>
 <div class="row"><div class="col-md-6">
 <fieldset><legend>Connexion au processeur</legend>
 <form id="lutronSettings">
 <label for="lutronMode">Protocole</label>
 <select name="mode" id="lutronMode" class="form-control">
 <?php foreach (array('none'=>'Désactivé','demo'=>'Démonstration locale','lip'=>'LIP · RadioRA 2 / HomeWorks QS','leap'=>'LEAP · Caséta / RA2 Select / RadioRA 3 / HomeWorks QSX') as $id=>$text) { ?>
 <option value="<?= $id ?>" <?= $cfg['mode']===$id?'selected':'' ?>><?= $h($text) ?></option><?php } ?>
 </select>
 <div data-lutron-for="lip leap">
 <label for="lutronHost">Adresse IP ou nom DNS</label><input id="lutronHost" name="host" class="form-control" value="<?= $h($cfg['host']) ?>">
 <button type="button" class="btn btn-default" data-lutron="discover">Rechercher une passerelle (mDNS)</button>
 <select aria-label="Passerelles découvertes" class="form-control" id="lutronDiscovered" style="display:none"></select>
 <label for="lutronPort">Port TCP</label><input id="lutronPort" name="port" type="number" min="1" max="65535" class="form-control" value="<?= (int)$cfg['port'] ?>">
 <button type="button" class="btn btn-default" data-lutron="probe">Tester les ports de cette adresse</button>
 </div>
 <div data-lutron-for="lip">
 <label for="lutronUser">Compte d’intégration LIP</label><input id="lutronUser" class="form-control" name="user" autocomplete="off" value="<?= $h($cfg['user']) ?>">
 <label for="lutronPass">Mot de passe LIP</label><input id="lutronPass" class="form-control" name="password" type="password" autocomplete="new-password" placeholder="<?= $cfg['passwordSet']?'Déjà enregistré':'' ?>">
 </div>
 <div data-lutron-for="lip leap"><label><input name="write" type="checkbox" value="1" <?= $cfg['write']?'checked':'' ?>> Autoriser les commandes vers l’installation</label></div>
 <button class="btn btn-primary" type="submit">Enregistrer la connexion</button>
 </form></fieldset>
 </div><div class="col-md-6"><fieldset><legend>Diagnostic</legend>
 <p id="lutronStatus" aria-live="polite">Lecture de l’état du démon…</p>
 <p><button class="btn btn-default" data-lutron="status">Actualiser</button>
 <button class="btn btn-default" data-lutron="restart">Relire la passerelle</button>
 <button class="btn btn-default" data-lutron="export">Exporter le diagnostic</button></p>
 <p><button class="btn btn-default" data-lutron="checkLeap">Vérifier LEAP</button>
 <button class="btn btn-default" data-lutron="prepare">Préparer les dépendances LEAP</button>
 <button class="btn btn-default" data-lutron="pair" data-lutron-for="leap">Appairer le processeur</button></p>
 <p id="lutronFeedback" role="status"></p><details><summary>Journal de connexion et derniers retours Lutron</summary><pre id="lutronEvents"></pre></details>
 </fieldset></div></div>
 <fieldset data-lutron-for="lip"><legend>Points LIP</legend>
 <p><button class="btn btn-default" data-lutron="getReport">Lire DbXmlInfo.xml sur le processeur</button>
 <label>Rapport XML, JSON ou CSV <input id="lutronFile" type="file" accept=".xml,.json,.csv"></label>
 <button class="btn btn-default" data-lutron="import">Importer</button></p>
 <details><summary>Saisir ou corriger un point par son Integration ID</summary>
 <form id="lutronManual" class="form-inline">
 <label>Type <select class="form-control" name="role"><?php foreach (array('dimmer','switch','shade','button','led','contact','group','observe') as $r) { ?><option value="<?= $r ?>"><?= $h($roles[$r][0]) ?></option><?php } ?></select></label>
 <label>ID <input class="form-control" type="number" name="number" min="1" required style="width:7em"></label>
 <label>Composant <input class="form-control" type="number" name="component" min="1" style="width:7em"></label>
 <label>Nom <input class="form-control" name="name" required></label>
 <label>Pièce <input class="form-control" name="area"></label>
 <button class="btn btn-default" type="submit">Enregistrer le point</button>
 </form></details></fieldset>
 <legend>Équipements <button type="button" class="btn btn-default btn-xs" data-lutron="reload">Recharger la liste</button></legend>
 <label><input id="lutronAll" type="checkbox"> Afficher aussi les équipements des autres connexions</label>
 <div class="eqLogicThumbnailContainer">
 <?php foreach ($devices as $eq) { ?>
 <div class="eqLogicDisplayCard cursor" data-lutron-profile="<?= $h(explode('/',$eq->getLogicalId())[0]) ?>" data-eqLogic_id="<?= (int)$eq->getId() ?>">
 <img src="plugins/adoptlutron/plugin_info/adoptlutron_icon.png" alt="">
 <br><span class="name"><?= $h($eq->getName()) ?></span></div>
 <?php } ?></div>
</div>
<div class="eqLogic" style="display:none">
 <div class="pull-right"><a class="btn btn-success eqLogicAction" data-action="save">Sauvegarder</a>
 <a class="btn btn-danger eqLogicAction" data-action="remove">Supprimer</a></div>
 <a class="btn btn-default eqLogicAction" data-action="returnToThumbnailDisplay">Retour</a>
 <h3>Équipement Lutron</h3>
 <div class="row"><div class="col-md-5">
 <input type="hidden" class="eqLogicAttr" data-l1key="id">
 <label>Nom</label><input class="form-control eqLogicAttr" data-l1key="name">
 <label>Objet parent</label><select class="form-control eqLogicAttr" data-l1key="object_id"><option value="">Aucun</option><?php foreach (jeeObject::all() as $obj) { ?><option value="<?= (int)$obj->getId() ?>"><?= $h($obj->getName()) ?></option><?php } ?></select>
 <label><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable"> Actif</label>
 <label><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible"> Visible</label>
 <div><?php foreach (jeedom::getConfiguration('eqLogic:category') as $key=>$cat) { ?>
 <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="category" data-l2key="<?= $h($key) ?>"> <?= $h($cat['name']) ?></label><?php } ?></div>
 </div><div class="col-md-6"><label>Identifiant de liaison</label><span class="form-control eqLogicAttr" data-l1key="logicalId"></span>
 <label>Modèle / type Lutron</label><span class="form-control eqLogicAttr" data-l1key="configuration" data-l2key="lutronModel"></span></div></div>
 <h3>Commandes</h3><table id="table_cmd" class="table table-condensed"></table>
</div>
<?php include_file('desktop','adoptlutron','js','adoptlutron'); include_file('core','plugin.template','js'); ?>
