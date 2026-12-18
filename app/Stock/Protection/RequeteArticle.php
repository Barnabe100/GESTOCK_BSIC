<?php

namespace App\Stock\Protection;

use Illuminate\Database\Eloquent\Builder;

/**
 * H2d : constructeur de requêtes Eloquent du modèle Article.
 *
 * Toute écriture Eloquent d'un article y passe (save() et saveQuietly() d'un
 * modèle, create(), update(), increment(), opérations de masse), événements
 * activés ou non : les règles de GardeEcrituresStock y sont appliquées avant
 * l'écriture. Le comportement des écritures autorisées est inchangé (appel
 * de la méthode d'origine).
 */
class RequeteArticle extends Builder
{
    public function update(array $values)
    {
        GardeEcrituresStock::miseAJourArticles($this, array_keys($values));

        return parent::update($values);
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        GardeEcrituresStock::miseAJourArticles($this, [$column, ...array_keys($extra)]);

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        GardeEcrituresStock::miseAJourArticles($this, [$column, ...array_keys($extra)]);

        return parent::decrement($column, $amount, $extra);
    }

    /** Transmis au constructeur de base comme le ferait __call (même valeur de retour). */
    public function incrementEach(array $columns, array $extra = [])
    {
        GardeEcrituresStock::miseAJourArticles($this, [...array_keys($columns), ...array_keys($extra)]);
        $this->query->incrementEach($columns, $extra);

        return $this;
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        GardeEcrituresStock::miseAJourArticles($this, [...array_keys($columns), ...array_keys($extra)]);
        $this->query->decrementEach($columns, $extra);

        return $this;
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        GardeEcrituresStock::insertionArticles($values);
        if ($update !== null) {
            GardeEcrituresStock::sansColonneSensible(self::nomsDeColonnes((array) $update), 'upsert');
        } elseif ($values !== []) {
            $premiere = reset($values);
            GardeEcrituresStock::sansColonneSensible(array_keys(is_array($premiere) ? $premiere : $values), 'upsert');
        }

        return parent::upsert($values, $uniqueBy, $update);
    }

    public function updateOrInsert(array $attributes, array $values = [])
    {
        GardeEcrituresStock::sansColonneSensible([...array_keys($attributes), ...array_keys($values)], 'updateOrInsert');
        $this->query->updateOrInsert($attributes, $values);

        return $this;
    }

    public function insert(array $values)
    {
        GardeEcrituresStock::insertionArticles($values);

        return $this->toBase()->insert($values);
    }

    public function insertGetId(array $values, $sequence = null)
    {
        GardeEcrituresStock::insertionArticles($values);

        return $this->toBase()->insertGetId($values, $sequence);
    }

    public function insertOrIgnore(array $values)
    {
        GardeEcrituresStock::insertionArticles($values);

        return $this->toBase()->insertOrIgnore($values);
    }

    public function insertUsing(array $columns, $query)
    {
        GardeEcrituresStock::sansColonneSensible($columns, 'insertUsing');

        return $this->toBase()->insertUsing($columns, $query);
    }

    public function insertOrIgnoreUsing(array $columns, $query)
    {
        GardeEcrituresStock::sansColonneSensible($columns, 'insertOrIgnoreUsing');

        return $this->toBase()->insertOrIgnoreUsing($columns, $query);
    }

    public function delete()
    {
        GardeEcrituresStock::suppressionArticles($this);

        return parent::delete();
    }

    public function forceDelete()
    {
        GardeEcrituresStock::suppressionArticles($this);

        return parent::forceDelete();
    }

    /** Vidage de la table : refusé (stock et journal des mouvements effacés sans trace). */
    public function truncate()
    {
        throw new EcritureStockInterdite('Vidage de la table des articles refusé : le stock et le journal des mouvements seraient effacés sans trace.');
    }

    /**
     * @param  array<int|string, mixed>  $colonnes  liste de noms ou tableau colonne => valeur
     * @return list<mixed>
     */
    private static function nomsDeColonnes(array $colonnes): array
    {
        $noms = [];
        foreach ($colonnes as $cle => $valeur) {
            $noms[] = is_string($cle) ? $cle : $valeur;
        }

        return $noms;
    }
}
