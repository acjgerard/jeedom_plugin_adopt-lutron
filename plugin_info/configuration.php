<?php if (!isConnect('admin')) throw new Exception('Accès administrateur requis.'); ?>
<a class="btn btn-primary" href="index.php?v=d&m=adoptlutron&p=adoptlutron"><i class="fas fa-plug"></i> Configurer la passerelle Lutron</a>
<a class="btn btn-default" href="plugins/adoptlutron/docs/premier-essai.html" target="_blank" rel="noopener">Guide de premier essai</a>
