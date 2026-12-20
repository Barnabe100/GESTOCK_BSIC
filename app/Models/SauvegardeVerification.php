<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SauvegardeVerification extends Model
{
    public const STANDARD = 'standard';
    public const COMPLETE = 'complete';

    public const DEMANDEE = 'demandee';
    public const EN_COURS = 'en_cours';
    public const REUSSIE = 'reussie';
    public const ECHEC = 'echec';

    protected $table = 'sauvegarde_verifications';

    protected $guarded = ['id'];

    protected $casts = [
        'details' => 'array',
        'demarree_le' => 'datetime',
        'terminee_le' => 'datetime',
    ];

    public function sauvegarde()
    {
        return $this->belongsTo(Sauvegarde::class);
    }
}
