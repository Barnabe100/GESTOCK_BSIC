<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Journal immuable des opérations du module de sauvegarde. */
class HistoriqueSauvegarde extends Model
{
    public $timestamps = false;

    protected $table = 'historique_sauvegardes';

    protected $guarded = ['id'];

    protected $casts = [
        'details' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le journal des sauvegardes est immuable.'));
        static::deleting(fn () => throw new LogicException('Le journal des sauvegardes est immuable.'));
    }

    public function libelleAction(): string
    {
        return \App\Sauvegardes\JournalSauvegardes::LIBELLES[$this->action] ?? $this->action;
    }
}
