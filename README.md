# Lutron pour Jeedom

Version 0.1.0 • Identifiant Jeedom `adoptlutron` • AdoptElec, Arnaud GERARD.

Le plugin relie Jeedom à un processeur Lutron sur le réseau local. Le menu du plugin propose la configuration, le mode démonstration et la réception des événements. Le guide de mise en service est disponible à la page [Premier essai](docs/premier-essai.html).

La configuration de connexion et les certificats du site utilisent le mécanisme de chiffrement de Jeedom. Le service PHP alimente le démon Python par un canal privé. Les actions nécessitent la connexion active et l’autorisation d’écriture. Les points ont une identité propre à l’adresse, au port et au protocole du processeur.

