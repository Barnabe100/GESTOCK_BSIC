<?php

namespace App\Stock\Protection;

use Illuminate\Database\Eloquent\Builder;

/**
 * H2d : constructeur de requêtes Eloquent du modèle MouvementStock.
 *
 * Le journal des mouvements est immuable : toute modification ou suppression
 * Eloquent est refusée (save() d'un mouvement existant, saveQuietly(),
 * update(), delete(), destroy(), opérations de masse, increment()…), avec ou
 * sans événements. Une création n'est admise que sous l'autorisation à usage
 * unique ouverte par RegistreStock pour CE mouvement (insertGetId, chemin de
 * Model::save()).
 */
class RequeteMouvementStock extends Builder
{
    public function insertGetId(array $values, $sequence = null)
    {
        GardeEcrituresStock::insertionMouvement($this, $values);

        return $this->toBase()->insertGetId($values, $sequence);
    }

    public function insert(array $values)
    {
        GardeEcrituresStock::refuserCreationMouvement();
    }

    public function insertOrIgnore(array $values)
    {
        GardeEcrituresStock::refuserCreationMouvement();
    }

    public function insertUsing(array $columns, $query)
    {
        GardeEcrituresStock::refuserCreationMouvement();
    }

    public function insertOrIgnoreUsing(array $columns, $query)
    {
        GardeEcrituresStock::refuserCreationMouvement();
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        GardeEcrituresStock::refuserMouvementImmuable('upsert');
    }

    public function updateOrInsert(array $attributes, array $values = [])
    {
        GardeEcrituresStock::refuserMouvementImmuable('updateOrInsert');
    }

    public function update(array $values)
    {
        GardeEcrituresStock::refuserMouvementImmuable('modification');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        GardeEcrituresStock::refuserMouvementImmuable('modification');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        GardeEcrituresStock::refuserMouvementImmuable('modification');
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        GardeEcrituresStock::refuserMouvementImmuable('modification');
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        GardeEcrituresStock::refuserMouvementImmuable('modification');
    }

    public function touch($column = null)
    {
        GardeEcrituresStock::refuserMouvementImmuable('modification');
    }

    public function delete()
    {
        GardeEcrituresStock::refuserMouvementImmuable('suppression');
    }

    public function forceDelete()
    {
        GardeEcrituresStock::refuserMouvementImmuable('suppression');
    }

    public function truncate()
    {
        GardeEcrituresStock::refuserMouvementImmuable('suppression');
    }
}
