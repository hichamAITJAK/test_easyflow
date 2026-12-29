<?php

namespace Database\Seeders\Support;

/**
 * What each demo store sells: name, price in MAD, photos (files in
 * assets/products, without extension), a short text, and at most one
 * variant axis.
 */
class DemoCatalogue
{
    private const SHOES = ['Pointure', ['38', '39', '40', '41', '42', '43']];

    private const SIZES = ['Taille', ['S', 'M', 'L', 'XL']];

    /**
     * Keyed by the store's logo name.
     */
    private const STORES = [
        'atlas-beauty' => [
            ["Huile d'Argan Bio 50ml", 149, ['huile-argan-1', 'huile-argan-2'], "Huile d'argan pure, pressée à froid. Pour le visage, le corps et les cheveux."],
            ['Trio de Savons Naturels', 89, ['savons-naturels-1', 'savons-naturels-2'], 'Trois savons faits main : concombre, citron et avoine.'],
            ['Kit Pinceaux Maquillage 12 pièces', 199, ['pinceaux-1', 'pinceaux-2'], 'Pinceaux doux et éponges, avec leur trousse.'],
            ['Rouge à Lèvres Mat Longue Tenue', 79, ['rouge-levres-1', 'rouge-levres-2'], 'Fini mat, confortable toute la journée.', ['Teinte', ['Rouge', 'Corail', 'Prune']]],
            ['Patchs Yeux Hydratants (60 pcs)', 99, ['patchs-yeux-1'], 'Atténuent les cernes et les poches en 15 minutes.'],
            ['Gua Sha & Rouleau Jade', 119, ['gua-sha-1', 'gua-sha-2'], 'Le duo de massage pour un visage reposé.'],
            ['Crème Mains Karité', 69, ['creme-mains-1', 'creme-mains-2'], 'Nourrit les mains sèches sans effet gras.'],
            ['Huile à Barbe Naturelle', 99, ['huile-barbe-1'], 'Assouplit la barbe et apaise la peau.'],
            ['Baume à Barbe', 89, ['baume-barbe-1'], 'Discipline et parfume légèrement la barbe.'],
            ['Masque Charbon Peel-off', 89, ['masque-charbon-1'], 'Nettoie les pores en profondeur.'],
            ['Palette Fards à Paupières', 129, ['palette-fards-1', 'palette-fards-2'], 'Des couleurs intenses, faciles à estomper.'],
        ],
        'atlas-gadget' => [
            ['Casque Bluetooth Pro', 299, ['casque-bluetooth-1', 'casque-bluetooth-2'], 'Son puissant, 20 heures d\'autonomie, micro intégré.'],
            ['Écouteurs Sans Fil TWS', 199, ['ecouteurs-tws-1'], 'Compacts, avec boîtier de charge.'],
            ['Écouteurs Sport Bluetooth', 149, ['ecouteurs-sport-1', 'ecouteurs-sport-2'], 'Tiennent bien pendant la course, résistent à la sueur.'],
            ['Mini Enceinte Bluetooth', 179, ['enceinte-1', 'enceinte-2'], 'Petite, puissante, à emporter partout.'],
            ['Bracelet Connecté Fitness', 249, ['bracelet-fitness-1', 'bracelet-fitness-2'], 'Pas, sommeil et rythme cardiaque.', ['Couleur', ['Vert', 'Noir', 'Bleu']]],
            ['Montre Bois & Cuir', 279, ['montre-bois-1'], 'Cadran en bois, bracelet en cuir véritable.', ['Modèle', ['Homme', 'Femme']]],
            ['Coque Téléphone Motif', 79, ['coque-telephone-1', 'coque-telephone-2'], 'Protection souple, motifs colorés.', ['Motif', ['Tropical', 'Marbre', 'Fleurs']]],
            ['Baskets LED Rechargeables', 349, ['baskets-led-1', 'baskets-led-2'], 'Semelle lumineuse, charge par USB.', self::SHOES],
            ['Souris Optique Design', 99, ['souris-1'], 'Précise et silencieuse.'],
            ['Lampe de Chevet Cuivre', 229, ['lampe-chevet-1'], 'Une lumière douce pour la chambre.'],
        ],
        'lbaraka-style' => [
            ['Collier Doré Multi-rangs', 129, ['collier-dore-1', 'collier-dore-2'], 'Trois rangs fins, plaqué or.'],
            ['Pendentif Améthyste', 149, ['pendentif-1'], 'Pierre naturelle, chaîne argentée.'],
            ["Boucles d'Oreilles Turquoise", 89, ['boucles-turquoise-1'], 'Légères, montées à la main.'],
            ['Set Bracelets Bohème', 119, ['bracelets-boheme-1', 'bracelets-boheme-2'], 'Quatre bracelets à porter ensemble.'],
            ['Bracelet Ancre Homme', 99, ['bracelet-ancre-1'], 'Cordon tressé et ancre dorée.'],
            ['Mocassins Cuir Artisanal', 399, ['mocassins-1'], 'Cuir souple, cousus à la main.', self::SHOES],
            ['Baskets Toile Marine', 279, ['baskets-toile-1'], 'Légères, pour tous les jours.', self::SHOES],
            ['T-shirt Coton Premium', 99, ['tshirt-1', 'tshirt-2'], '100 % coton, coupe droite.', self::SIZES],
            ['Panier Osier Marocain', 199, ['panier-osier-1'], 'Tressé à la main, anses en cuir.'],
            ['Sac à Dos Toile & Cuir', 349, ['sac-dos-1'], 'Grande contenance, fermetures en laiton.'],
        ],
        'lbaraka-maison' => [
            ['Tajine Décoré de Fès', 249, ['tajine-fes-1'], 'Peint à la main par un artisan de Fès.'],
            ['Bonbonnière Poterie de Fès', 189, ['bonbonniere-fes-1'], 'Céramique bleue, avec son plateau.'],
            ['Tapis Berbère Tissé Main', 899, ['tapis-berbere-1'], 'Laine, motifs traditionnels.', ['Dimension', ['120x180', '160x230', '200x300']]],
            ['Set Ustensiles Bois & Silicone', 159, ['ustensiles-1'], 'Cinq ustensiles qui ne rayent pas.'],
            ['Set Serviettes Coton 6 pièces', 179, ['serviettes-1', 'serviettes-2'], 'Coton épais, très absorbant.', ['Couleur', ['Vert d\'eau', 'Beige', 'Rose']]],
            ['Pantoufles Feutre', 129, ['pantoufles-1'], 'Chaudes, semelle antidérapante.', self::SHOES],
            ['Bombes de Bain (lot de 6)', 99, ['bombes-bain-1', 'bombes-bain-2'], 'Parfums de fleurs, peau douce.'],
        ],
        'yasmine-home' => [
            ['Set Café Filtre Complet', 329, ['set-cafe-1'], 'Moulin, carafe et tasses en verre.'],
            ['Set Cuisine Déco 12 pièces', 449, ['set-cuisine-1'], 'Vaisselle, linge et accessoires assortis.'],
            ['Coussin Velours Moutarde', 129, ['coussin-1'], 'Housse amovible, 45 x 45 cm.'],
            ['Étagère Ronde Dorée', 259, ['etagere-1'], 'Métal doré, pour plantes et bougies.'],
            ['Coupe-légumes Express', 79, ['coupe-legumes-1', 'coupe-legumes-2'], 'Tomates et oignons en un geste.'],
            ['Savon Artisanal Emballé', 59, ['savon-emballe-1', 'savon-emballe-2'], 'Le petit cadeau qui sent bon.'],
            ['Peigne en Bois Naturel', 49, ['peignes-1'], 'Antistatique, doux avec les cheveux.'],
        ],
        'yasmine-fit' => [
            ['Tapis de Yoga Antidérapant', 199, ['tapis-yoga-1', 'tapis-yoga-2'], 'Épais de 8 mm, avec sangle.', ['Couleur', ['Violet', 'Rose']]],
            ['Blocs de Yoga (lot de 2)', 99, ['blocs-yoga-1'], 'Mousse dense et légère.'],
            ['Roue de Yoga', 249, ['roue-yoga-1', 'roue-yoga-2'], 'Pour assouplir le dos en douceur.'],
            ['Gourde Isotherme 750ml', 149, ['gourde-1'], 'Froid 24 heures, chaud 12 heures.', ['Couleur', ['Rose', 'Noir', 'Blanc']]],
            ['Baskets Running Légères', 379, ['baskets-running-1'], 'Semelle souple, tissu respirant.', self::SHOES],
            ['Legging Sport Taille Haute', 159, ['legging-1'], 'Gainant et opaque.', self::SIZES],
        ],
        'yasmine-boutique' => [
            ['Parure Turquoise', 199, ['parure-1', 'parure-2'], 'Collier et boucles assortis.'],
            ['Collier Cristal Bleu', 139, ['collier-turquoise-1'], 'Fin et discret, chaîne argentée.'],
            ['Montre Classique Cadran Blanc', 259, ['montre-classique-1', 'montre-classique-2'], 'Élégante, pour homme et femme.', ['Bracelet', ['Noir', 'Marron']]],
            ['Chaussons Bébé Cœur', 89, ['chaussons-bebe-1'], 'Tout doux, dans leur pochette cadeau.', ['Âge', ['0-3 mois', '3-6 mois', '6-12 mois']]],
        ],
    ];

    /** @return list<array{0: string, 1: int, 2: list<string>, 3: string, 4?: array{0: string, 1: list<string>}}> */
    public static function products(string $store): array
    {
        // The list is too long for PHPStan to keep its exact shape.
        return self::STORES[$store]; // @phpstan-ignore return.type
    }
}
