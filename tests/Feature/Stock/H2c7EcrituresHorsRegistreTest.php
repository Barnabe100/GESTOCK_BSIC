<?php

namespace Tests\Feature\Stock;

use Tests\TestCase;

/**
 * H2c-7 : contrôle structurel final. Toute écriture du registre de stock
 * (mouvements, stock initial) et de la projection (stock disponible) passe
 * par App\Stock\RegistreStock.
 *
 * Analyse du code applicatif (app/, routes/, database/seeders/, bootstrap/,
 * config/), commentaires retirés, instruction par instruction (découpage au
 * point-virgule, donc y compris les écritures écrites sur plusieurs lignes).
 * Le détecteur est lui-même éprouvé sur des cas témoins (vrais contournements
 * et fausses alertes connues), et la liste des appelants du registre est
 * figée : tout nouveau chemin d'écriture impose une revue.
 *
 * Ce test ne remplace pas l'audit des appels indirects (rapport H2c-7).
 */
class H2c7EcrituresHorsRegistreTest extends TestCase
{
    private const REGISTRE = 'app/Stock/RegistreStock.php';

    private const RACINES = ['app', 'routes', 'database/seeders', 'bootstrap', 'config'];

    /** Écritures des mouvements (registre de stock). */
    private const ECRITURE_MOUVEMENT = '/MouvementStock::(create|forceCreate|insert|insertOrIgnore|upsert|updateOrCreate|firstOrCreate|destroy)\s*\(|new\s+MouvementStock\b|table\(\s*[\'"]mouvement_stocks[\'"]\s*\)[^;]*->(insert|insertOrIgnore|upsert|update|delete|increment|decrement)\s*\(|->mouvements(Stock)?\(\)[^;]*->(create|save|update|delete|insert)\s*\(|(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?mouvement_stocks\b/i';

    /** Cible « article » d'une instruction (modèle, requête, table, instance). */
    private const CIBLE_ARTICLE = '/Article::|table\(\s*[\'"]articles[\'"]\s*\)|\$(article|a|x|articleVerrouille)\b\s*->/';

    /** Méthode d'écriture. */
    private const METHODE_ECRITURE = '/->(update|increment|decrement|insert|upsert|save|forceFill|fill|push)\s*\(|::(create|forceCreate|insert|upsert|updateOrCreate|firstOrCreate)\s*\(/';

    /** Champ de stock (registre ou projection) ÉCRIT : clé d'un tableau d'écriture (une condition where() n'en est pas une). */
    private const CHAMP_STOCK = '/[\'"](stock_disponible|stock_initial)[\'"]\s*=>/';

    /**
     * Affectation directe d'un champ de stock : propriété d'une instance (avant
     * un save()) ou élément d'un tableau d'attributs préparé pour une écriture
     * ultérieure ($valeurs['stock_initial'] = … ; $article->update($valeurs)).
     * Les tableaux de messages ($erreurs, $messages, $errors) sont exclus.
     */
    private const AFFECTATION_STOCK = '/->(stock_disponible|stock_initial)\s*=(?![=>])|(?<!\$erreurs|\$messages|\$errors)\[\s*[\'"](stock_disponible|stock_initial)[\'"]\s*\]\s*=(?![=>])/';

    /** SQL brut écrivant le stock d'un article. */
    private const SQL_STOCK = '/UPDATE\s+`?articles`?\s+SET[^;]*\b(stock_disponible|stock_initial)\b/i';

    /** Assignation en masse d'un article depuis la requête (champs de stock dans $fillable). */
    private const MASSE_REQUETE = '/Article::(create|forceCreate|updateOrCreate)\s*\(\s*\$request|\$(article|a)\s*->(update|fill|forceFill)\s*\(\s*\$request/';

    /**
     * Sonde de fonctionnement des déclencheurs (module de sauvegarde) : exception
     * NOMINATIVE, limitée à ce fichier et à la seule instruction qui contient
     * exactement les deux sondes ci-dessous (sans effet, exécutées uniquement sur
     * une base restaurée, dans une transaction toujours annulée, et qui DOIVENT
     * être refusées par les déclencheurs). Toute autre écriture détectée dans ce
     * fichier, ou ces sondes dans un autre fichier, fait échouer le contrôle.
     */
    private const FICHIER_SONDES = 'app/Console/Commands/Sauvegardes/RestaurationControleCible.php';

    private const SONDES_DECLENCHEURS = [
        "UPDATE mouvement_stocks SET id = id WHERE id = ?",
        "DELETE FROM mouvement_stocks WHERE id = ?",
    ];

    /** Appelants attendus du registre (fichier => méthodes d'écriture appelées). */
    private const APPELANTS = [
        'app/Http/Controllers/ArticleController.php' => ['creerArticle', 'definirStockInitial', 'rebuter'],
        'app/Http/Controllers/CommandeController.php' => ['entrer'],
        'app/Http/Controllers/DemandeController.php' => ['sortir'],
        'app/Inventaires/GestionInventaires.php' => ['ajusterParInventaire', 'realignerProjectionParInventaire'],
        'app/Stock/RegularisationStockInitial.php' => ['regulariserStockInitialNegatif'],
    ];

    /** @return list<string> instructions PHP sans commentaires */
    private function instructions(string $source): array
    {
        $sans = preg_replace('#/\*.*?\*/#s', '', $source);
        $sans = preg_replace('#(?m)^\s*//.*$#', '', $sans);
        $sans = preg_replace('#(?m)\s//[^\'"\n]*$#', '', $sans);

        return array_map(fn ($i) => preg_replace('/\s+/', ' ', $i), explode(';', $sans));
    }

    /** @return list<string> motifs de contournement trouvés dans une instruction */
    private function contournements(string $instruction): array
    {
        $trouves = [];
        if (preg_match(self::ECRITURE_MOUVEMENT, $instruction)) {
            $trouves[] = 'écriture de mouvement';
        }
        if (preg_match(self::CIBLE_ARTICLE, $instruction) && preg_match(self::METHODE_ECRITURE, $instruction) && preg_match(self::CHAMP_STOCK, $instruction)) {
            $trouves[] = 'écriture du stock d’un article';
        }
        if (preg_match(self::AFFECTATION_STOCK, $instruction)) {
            $trouves[] = 'affectation directe du stock';
        }
        if (preg_match('/->(increment|decrement)\s*\(\s*[\'"](stock_disponible|stock_initial)[\'"]/', $instruction)) {
            $trouves[] = 'incrément ou décrément du stock';
        }
        if (preg_match(self::SQL_STOCK, $instruction)) {
            $trouves[] = 'SQL brut sur le stock';
        }
        if (preg_match(self::MASSE_REQUETE, $instruction)) {
            $trouves[] = 'assignation en masse depuis la requête';
        }

        return $trouves;
    }

    /** L'instruction est-elle la sonde des déclencheurs autorisée, et elle seule ? */
    private function estSondeAutorisee(string $chemin, array $trouves, string $instruction): bool
    {
        if ($chemin !== self::FICHIER_SONDES || $trouves !== ['écriture de mouvement']) {
            return false;
        }
        foreach (self::SONDES_DECLENCHEURS as $sonde) {
            if (substr_count($instruction, $sonde) !== 1) {
                return false;
            }
        }
        // Aucune autre écriture SQL sur les mouvements que les deux sondes.
        $ecritures = preg_match_all('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?mouvement_stocks\b/i', $instruction);
        $autres = preg_replace('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?mouvement_stocks\b/i', '', $instruction);

        return $ecritures === count(self::SONDES_DECLENCHEURS) && $this->contournements($autres) === [];
    }

    /** @return array<string, string> chemin relatif => contenu */
    private function sources(): array
    {
        $fichiers = [];
        foreach (self::RACINES as $racine) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($racine), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $fichiers[ltrim(str_replace(base_path(), '', $f->getPathname()), '/')] = file_get_contents($f->getPathname());
                }
            }
        }
        ksort($fichiers);

        return $fichiers;
    }

    public function test_le_detecteur_reconnait_les_contournements_et_ignore_les_fausses_alertes(): void
    {
        $contournements = [
            "MouvementStock::create(['article_id' => 1, 'type' => 'SORTIE'])",
            "\$m = new MouvementStock(['type' => 'ENTREE'])",
            "DB::table('mouvement_stocks')->where('id', 3)->update(['quantite' => 9])",
            "DB::table('mouvement_stocks')->where('id', 3)->delete()",
            "Article::whereKey(\$id)\n ->where('x', 1)\n ->update(['stock_disponible' => 50])",
            "\$article->increment('stock_disponible', 5)",
            "\$article->forceFill(['stock_initial' => 3])->save()",
            "DB::table('articles')->where('id', 1)->update(['stock_initial' => 0])",
            "DB::statement('UPDATE articles SET stock_disponible = 0')",
            "Article::create(\$request->all())",
            "\$article->update(\$request->validated())",
            "\$article->stock_disponible = 40",
            "\$valeurs['stock_initial'] = \$nouveau",
            "Article::where('id', 1)->update(['stock_securite' => 1, 'stock_disponible' => 0])",
        ];
        foreach ($contournements as $code) {
            $this->assertNotSame([], $this->contournements(implode(' ', $this->instructions($code.';'))), "Non détecté : {$code}");
        }

        $faussesAlertes = [
            // Journal d'inventaire : clé « stock_disponible » dans des données, aucune écriture d'article.
            "\$this->journal->consigner(\$i, 'ajustement', \$s, \$l, ['stock_disponible' => \$p], ['stock_disponible' => \$c], \$m, \$par)",
            // Lectures.
            "\$x = (int) \$article->stock_disponible",
            "Article::where('stock_disponible', '<=', 0)->count()",
            "DB::table('mouvement_stocks')->where('article_id', 1)->sum('quantite')",
            // Écriture d'article sans champ de stock (prix, seuil, archivage).
            "\$article->update(['prix_unitaire' => 10, 'stock_securite' => 2])",
            "\$article->update(['archiver' => 1])",
            // Validation de saisie.
            "\$request->validate(['stock_disponible' => ['nullable', 'integer']])",
            // Commentaire.
            "// MouvementStock::create([...]) ancien code",
            // Gel du coût (valorisation) : stock_initial seulement en condition, écriture du coût.
            "Article::whereKey(\$id)->whereNull('cout_stock_initial_fige_le')->where('stock_initial', '>', 0)->update(['cout_stock_initial' => 1])",
            // Message d'erreur de validation rattaché au champ (aucune écriture).
            "\$erreurs['stock_disponible'] = self::MESSAGE_STOCK_DISPONIBLE_CREATION",
            // Comparaison (lecture).
            "if (\$article->stock_disponible == 0) { return 1",
        ];
        foreach ($faussesAlertes as $code) {
            $this->assertSame([], $this->contournements(implode(' ', $this->instructions($code.';'))), "Fausse alerte : {$code}");
        }
    }

    public function test_exception_des_sondes_strictement_limitee(): void
    {
        $sonde = "foreach ([ 'Modification' => fn () => DB::update('UPDATE mouvement_stocks SET id = id WHERE id = ?', [\$id]), "
            ."'Suppression' => fn () => DB::delete('DELETE FROM mouvement_stocks WHERE id = ?', [\$id]), ] as \$l => \$o) { DB::beginTransaction()";
        $verifier = fn (string $chemin, string $code) => $this->estSondeAutorisee($chemin, $this->contournements($code), $code);

        $this->assertTrue($verifier(self::FICHIER_SONDES, $sonde), 'La sonde prévue est admise.');
        $refusees = [
            'même sonde, autre fichier' => ['app/Console/Commands/Autre.php', $sonde],
            'sonde + insertion' => [self::FICHIER_SONDES, $sonde." DB::insert('INSERT INTO mouvement_stocks (id) VALUES (1)')"],
            'sonde + suppression large' => [self::FICHIER_SONDES, $sonde." DB::delete('DELETE FROM mouvement_stocks')"],
            'sonde + stock d’un article' => [self::FICHIER_SONDES, $sonde." Article::whereKey(1)->update(['stock_disponible' => 0])"],
            'stock d’un article seul' => [self::FICHIER_SONDES, "Article::whereKey(1)->update(['stock_disponible' => 0])"],
            'création de mouvement' => [self::FICHIER_SONDES, 'MouvementStock::create([])'],
            'une seule des deux sondes' => [self::FICHIER_SONDES, "DB::update('UPDATE mouvement_stocks SET id = id WHERE id = ?', [\$id])"],
            'modification réelle' => [self::FICHIER_SONDES, "DB::update('UPDATE mouvement_stocks SET quantite = 0 WHERE id = ?', [\$id]) DB::delete('DELETE FROM mouvement_stocks WHERE id = ?', [\$id])"],
        ];
        foreach ($refusees as $cas => [$chemin, $code]) {
            $this->assertNotSame([], $this->contournements($code), "Le détecteur doit voir : {$cas}");
            $this->assertFalse($verifier($chemin, $code), "Exception accordée à tort : {$cas}");
        }
    }

    public function test_aucune_ecriture_de_stock_hors_registre_dans_le_code_applicatif(): void
    {
        $horsRegistre = [];
        $dansRegistre = 0;
        $sondes = 0;
        foreach ($this->sources() as $chemin => $source) {
            foreach ($this->instructions($source) as $instruction) {
                $trouves = $this->contournements($instruction);
                if ($trouves === []) {
                    continue;
                }
                if ($chemin === self::REGISTRE) {
                    $dansRegistre++;
                } elseif ($this->estSondeAutorisee($chemin, $trouves, $instruction)) {
                    $sondes++;
                } else {
                    $horsRegistre[] = $chemin.' : '.implode(', ', $trouves).' — '.mb_strimwidth(trim($instruction), 0, 160, '…');
                }
            }
        }

        $this->assertSame([], $horsRegistre, "Écritures de stock hors de RegistreStock :\n".implode("\n", $horsRegistre));
        // Sonde des déclencheurs : une seule instruction admise, transaction annulée, base restaurée seulement.
        $this->assertSame(1, $sondes, 'La sonde des déclencheurs doit être présente une seule fois, à l’identique.');
        $source = (string) file_get_contents(base_path(self::FICHIER_SONDES));
        $this->assertStringContainsString('DB::beginTransaction()', $source);
        $this->assertStringContainsString('DB::rollBack()', $source);
        $this->assertStringContainsString('RestaurationBase::PREFIXE_RESTAURATION', $source);
        $this->assertStringContainsString('sonde refusée : la base connectée', $source);
        // Contre-épreuve (aucun faux négatif structurel) : les écritures du registre lui-même sont bien vues.
        $this->assertGreaterThanOrEqual(7, $dansRegistre, 'Le détecteur doit reconnaître les écritures internes du registre.');
    }

    public function test_appelants_du_registre_figes(): void
    {
        $methodes = ['creerArticle', 'definirStockInitial', 'regulariserStockInitialNegatif', 'entrer', 'sortir', 'rebuter',
            'ajusterParInventaire', 'realignerProjectionParInventaire'];
        $trouves = [];
        foreach ($this->sources() as $chemin => $source) {
            if ($chemin === self::REGISTRE) {
                continue;
            }
            $sans = implode(';', $this->instructions($source));
            foreach ($methodes as $m) {
                if (preg_match('/->'.$m.'\s*\(/', $sans)) {
                    $trouves[$chemin][] = $m;
                }
            }
            if (str_contains($sans, 'new RegistreStock()') && ! isset($trouves[$chemin])) {
                $trouves[$chemin] = [];
            }
        }
        foreach ($trouves as &$liste) {
            sort($liste);
        }
        $attendus = self::APPELANTS;
        foreach ($attendus as &$liste) {
            sort($liste);
        }
        ksort($trouves);
        ksort($attendus);

        $this->assertSame($attendus, $trouves, 'Appelants de RegistreStock modifiés : revue des chemins d’écriture requise (H2c-7).');
    }
}
