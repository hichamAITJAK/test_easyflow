<?php

namespace Database\Seeders\Support;

use Illuminate\Support\Str;

/**
 * Moroccan-looking demo data for FakerSeeder: names, phones, cities with
 * their neighbourhoods and addresses written the way customers type them.
 * Faker has no Moroccan locale, so the lists live here.
 */
class MoroccanData
{
    private const MALE_FIRST_NAMES = [
        'Mohamed', 'Youssef', 'Ayoub', 'Hamza', 'Amine', 'Omar', 'Anas', 'Mehdi', 'Hicham', 'Rachid',
        'Karim', 'Said', 'Abdelilah', 'Adil', 'Khalid', 'Mustapha', 'Ilyas', 'Zakaria', 'Soufiane', 'Othmane',
        'Badr', 'Yassine', 'Ismail', 'Hassan', 'Abderrahim', 'Nabil', 'Reda', 'Tarik', 'Jamal', 'Driss',
        'Brahim', 'Noureddine', 'Achraf', 'Walid', 'Ayman', 'Abdellah', 'Marouane', 'Taha', 'Saad', 'Hamid',
    ];

    private const FEMALE_FIRST_NAMES = [
        'Fatima Zahra', 'Khadija', 'Salma', 'Meryem', 'Imane', 'Hajar', 'Sara', 'Nadia', 'Fatiha', 'Zineb',
        'Asmae', 'Siham', 'Hanane', 'Loubna', 'Ghizlane', 'Kawtar', 'Oumaima', 'Houda', 'Malika', 'Naima',
        'Samira', 'Latifa', 'Rajae', 'Chaimae', 'Hiba', 'Aya', 'Yousra', 'Ikram', 'Wiam', 'Nora',
        'Btissam', 'Soukaina', 'Majda', 'Amal', 'Widad', 'Safae', 'Hafsa', 'Lamia', 'Rim', 'Najat',
    ];

    private const LAST_NAMES = [
        'El Amrani', 'Benali', 'Alaoui', 'Bennani', 'Tazi', 'Idrissi', 'Berrada', 'El Fassi', 'Chraibi', 'Ouazzani',
        'Benjelloun', 'Lahlou', 'Sebti', 'Kettani', 'El Idrissi', 'Bouzidi', 'El Mansouri', 'Ait Ali', 'Ait Taleb', 'Ouahbi',
        'Zerouali', 'Naciri', 'Cherkaoui', 'Hajji', 'Belkadi', 'El Khattabi', 'Saidi', 'Lamrani', 'Bakkali', 'Moussaoui',
        'Benkirane', 'Tahiri', 'Rahmouni', 'Haddad', 'Jaidi', 'El Ouardi', 'Boukhris', 'Filali', 'Skalli', 'Guessous',
        'Azzouzi', 'Ait Lahcen', 'Oubella', 'Agoumi', 'Bouhaddou', 'Essaidi', 'El Hachimi', 'Fikri', 'Ziani', 'Amzil',
    ];

    /**
     * City => [share of orders, neighbourhoods]. Casablanca leads, as it
     * does for every COD business in the country.
     *
     * @var array<string, array{0: int, 1: list<string>}>
     */
    private const CITIES = [
        'Casablanca' => [28, ['Maârif', 'Hay Mohammadi', 'Sidi Bernoussi', 'Aïn Sebaâ', 'Hay Hassani', 'Sidi Moumen', 'Derb Sultan', 'Aïn Chock', 'Bourgogne', 'Oulfa', 'Lissasfa', 'Sbata', 'Belvédère', 'Californie', 'Gauthier']],
        'Rabat' => [9, ['Agdal', 'Hay Riad', 'Yacoub El Mansour', 'Hassan', 'Takaddoum', 'Akkari', 'Souissi', 'Youssoufia']],
        'Salé' => [5, ['Tabriquet', 'Hay Salam', 'Sidi Moussa', 'Bettana', 'Hay Karima']],
        'Marrakech' => [9, ['Guéliz', 'Daoudiate', 'Massira', 'Sidi Youssef Ben Ali', "M'hamid", 'Hivernage', 'Azli']],
        'Fès' => [7, ['Saïss', 'Narjiss', 'Zouagha', 'Aïn Chkef', 'Bensouda', 'Atlas', 'Fès Jdid']],
        'Tanger' => [7, ['Malabata', 'Beni Makada', 'Mesnana', 'Iberia', 'Branes', 'Drissia', 'Souani']],
        'Agadir' => [5, ['Hay Dakhla', 'Talborjt', 'Charaf', 'Les Amicales', 'Tilila', 'Hay Mohammadi']],
        'Meknès' => [4, ['Hamria', 'Marjane', 'Bassatine', 'Sidi Baba', 'Zitoune']],
        'Oujda' => [4, ['Lazaret', 'Hay El Qods', 'Al Massira', 'Sidi Yahya']],
        'Kénitra' => [4, ['Bir Rami', 'Ouled Oujih', 'La Cigogne', 'Val Fleuri', 'Saknia']],
        'Tétouan' => [3, ['Mhannech', 'Touabel', 'Sania Ramel', 'Kouilma']],
        'Témara' => [3, ['Massira', 'Wifaq', 'Harhoura']],
        'Mohammédia' => [3, ['El Alia', 'Hay Rachidia', 'La Colline']],
        'El Jadida' => [2, ['Hay Najd', 'Hay Essalam', 'Lalla Zahra']],
        'Béni Mellal' => [2, ['Hay Riad', 'Ouled Hamdan', 'Hay El Hassani']],
        'Nador' => [2, ['Ouled Mimoun', 'Hay Al Matar', 'Laari Cheikh']],
        'Safi' => [2, ['Biada', 'Jrifat', 'Kawki']],
        'Laâyoune' => [1, ['Hay Al Wahda', 'Hay Moulay Rachid']],
    ];

    private const LOTISSEMENTS = ['Al Wifaq', 'Al Amal', 'Annour', 'Assalam', 'Al Massira', 'Ennasr', 'Al Firdaous', 'Al Majd'];

    private const RESIDENCES = ['Al Andalous', 'Riad Salam', 'Les Jardins', 'Nassim', 'Al Boustane', 'Yasmine', 'Al Qods'];

    private const LANDMARKS = [
        'près de la pharmacie', 'à côté de la mosquée', "en face de l'école", 'près du café', 'derrière Marjane',
        'près du hanout', 'à côté du hammam', 'en face de la poste', 'près de la station Afriquia',
    ];

    private const PHONE_PREFIXES = ['060', '061', '062', '063', '064', '065', '066', '067', '068', '069', '070', '071', '077', '078'];

    private const ORDER_NOTES = [
        'Appeler après 18h',
        'Livraison au travail',
        'Le client veut ouvrir le colis avant de payer',
        'Rappeler demain matin',
        'Client joignable sur WhatsApp seulement',
        'Livrer le samedi',
        'Numéro du mari en secours',
        'Demande la couleur noire si dispo',
        'Client pressé, livrer vite',
        'Ne pas appeler avant 10h',
    ];

    /**
     * @template T
     *
     * @param  array<T>  $values
     * @return T
     */
    public static function pick(array $values): mixed
    {
        return $values[array_rand($values)];
    }

    /** True $percent times out of a hundred. */
    public static function chance(int $percent): bool
    {
        return mt_rand(1, 100) <= $percent;
    }

    public static function digits(int $count): string
    {
        return implode('', array_map(fn (): int => mt_rand(0, 9), range(1, $count)));
    }

    /** @return array{first: string, last: string, name: string} */
    public static function person(?bool $female = null): array
    {
        $female ??= self::chance(55);
        $first = self::pick($female ? self::FEMALE_FIRST_NAMES : self::MALE_FIRST_NAMES);
        $last = self::pick(self::LAST_NAMES);

        return ['first' => $first, 'last' => $last, 'name' => "{$first} {$last}"];
    }

    public static function name(?bool $female = null): string
    {
        return self::person($female)['name'];
    }

    /** A mobile number as the platform stores it: 06XXXXXXXX / 07XXXXXXXX. */
    public static function phone(): string
    {
        return self::pick(self::PHONE_PREFIXES).self::digits(7);
    }

    /** A city, weighted by how many orders it really sends. */
    public static function city(): string
    {
        $weights = array_map(fn (array $city) => $city[0], self::CITIES);
        $pick = mt_rand(1, array_sum($weights));

        foreach ($weights as $city => $weight) {
            $pick -= $weight;

            if ($pick <= 0) {
                return $city;
            }
        }

        return 'Casablanca';
    }

    /** An address in $city, written the way customers type it. */
    public static function address(string $city): string
    {
        $quartier = self::pick(self::CITIES[$city][1] ?? ['Centre ville']);
        $n = rand(1, 120);
        $m = rand(1, 80);

        $address = match (rand(1, 4)) {
            1 => "{$quartier}, Rue {$n} N° {$m}",
            2 => 'Lotissement '.self::pick(self::LOTISSEMENTS)." N° {$m}, {$quartier}",
            3 => 'Résidence '.self::pick(self::RESIDENCES).", Imm {$n} Appt {$m}, {$quartier}",
            default => "{$quartier}, Derb {$n} N° {$m}",
        };

        return self::chance(25) ? $address.', '.self::pick(self::LANDMARKS) : $address;
    }

    /** A Moroccan mobile/ADSL address (Maroc Telecom, Orange, inwi blocks). */
    public static function ip(): string
    {
        $first = self::pick(['105', '41', '196', '102', '160']);

        return $first.'.'.rand(0, 255).'.'.rand(0, 255).'.'.rand(1, 254);
    }

    public static function orderNote(): string
    {
        return self::pick(self::ORDER_NOTES);
    }

    /**
     * firstname.lastname@easyflow.ma, for staff accounts.
     *
     * @param  array{first: string, last: string}  $person
     */
    public static function staffEmail(array $person): string
    {
        $slug = fn (string $part) => str_replace(' ', '', strtolower(Str::ascii($part)));

        return $slug($person['first']).'.'.$slug($person['last']).'@easyflow.ma';
    }
}
