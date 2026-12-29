---
sidebar_position: 2
---

# Guide utilisateur

[Documentation de sSeo](README.md) · [Guide de développement](developer-guide.md) · [Référence](reference.md)

Ouvrez **Gestionnaire → Outils → sSeo**. Si un onglet manque, vérifiez les droits du rôle et les paramètres du module. Les illustrations montrent la version 1.x. La disposition a changé en 2.x.

## Tableau de bord

Après une modification, vérifiez le nombre d’URL et la date de génération de `sitemap.xml` pour chaque site. Si le fichier manque, vérifiez la génération automatique et les droits d’écriture du serveur.

![Tableau de bord](../assets/images/dashboard.jpg)

## Ressources

Ouvrez un document, un produit ou un article. Sélectionnez la langue, saisissez le titre, la description et les mots-clés, puis enregistrez la ressource. Précisez si nécessaire l’URL canonique et la directive robots. Vous pouvez exclure l’URL du plan du site ou préciser sa priorité et sa fréquence de modification.

Choisissez le site et la langue, puis vérifiez le code source HTML. Pour tester une redirection, utilisez un ancien chemin qui ne correspond plus à une ressource.

## Redirections

Les règles s’appliquent lorsque le CMS ne trouve pas la page. Activez les redirections dans la configuration. Indiquez l’ancien chemin sans domaine, sélectionnez un site ou tous les sites et saisissez le nouveau chemin ou une URL HTTP(S) absolue. Choisissez `301` pour une redirection permanente, `302` ou `307` pour une redirection temporaire. Enregistrez et vérifiez l’ancienne URL.

`old-page` → `/new-page` · `301`

![Redirections](../assets/images/redirects.jpg)

## robots.txt

Sélectionnez le fichier du site et enregistrez les règles d’exploration. Pour l’indexation d’une page, utilisez son champ robots. Si une autre personne a modifié le fichier, copiez votre brouillon avant de recharger le formulaire et comparez les versions. En cas d’erreur d’écriture, vérifiez chaque fichier séparément.

![robots.txt](../assets/images/robots.jpg)

## Configuration

Dans la configuration, saisissez les identifiants Google Tag Manager et Google Analytics 4 dans leurs champs respectifs en les séparant par des virgules. Laissez les champs inutilisés vides. Sélectionnez les paramètres de requête qui doivent déclencher `noindex`.

- Google Tag Manager — `GTM-AAAAAAA`
- Google Analytics 4 — `G-XXXXXXXXXX`

Choisissez de remplacer les balises meta existantes ou d’ajouter seulement celles qui manquent. Vous pouvez aussi activer la génération du plan du site, choisir les attributs des produits sCommerce pour les modèles et configurer l’ajout ou la suppression de `www.`.

![Configuration](../assets/images/configure.jpg)

## Modèles de métadonnées (PRO)

Définissez le titre, la description et les mots-clés par défaut. Remplacez-les dans les champs SEO de chaque page si nécessaire. En cas de conflit, copiez vos modifications, rechargez le formulaire et comparez les valeurs.

`[*pagetitle*] — [(site_name)]`

![Modèles de métadonnées](../assets/images/templates.png)

## sMultisite

Renseignez les identifiants d’analyse de chaque site sMultisite. Si un site n’a pas de fichier `robots.txt` dédié, vérifiez celui de la racine. Vérifiez le site sélectionné avant toute modification.
