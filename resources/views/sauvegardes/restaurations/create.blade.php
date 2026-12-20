@extends('includes.master')

@section('title', 'Demander une restauration')

@section('content')
    <x-formulaire.carte titre="Demander une restauration">
        <form method="POST" action="{{ route('sauvegardes.restaurations.store') }}" data-envoi-unique>
            @csrf
            <x-formulaire.erreurs />
            <x-formulaire.mention-requis />

            <div class="alert alert-info small" role="note">
                La sauvegarde sera restaurée dans une <strong>base neuve</strong>, distincte de la base en service, qui n’est jamais modifiée.
                La demande sera exécutée après approbation par une autre personne.
            </div>

            <x-formulaire.section titre="Restauration" icone="fa-undo">
                <div class="row">
                    <x-formulaire.champ nom="sauvegarde" id="sauvegarde" label="Sauvegarde vérifiée" requis col="col-md-6">
                        <select id="sauvegarde" name="sauvegarde" required class="form-select @error('sauvegarde') is-invalid @enderror">
                            <option value="">— Choisir —</option>
                            @foreach ($sauvegardes as $s)
                                <option value="{{ $s->ulid }}" @selected(old('sauvegarde', $choisie) === $s->ulid)>
                                    {{ $s->terminee_le?->format('d-m-Y H:i') }} — {{ $s->type === 'automatique' ? 'automatique' : 'manuelle' }}{{ $s->motif ? ' — '.\Illuminate\Support\Str::limit($s->motif, 60) : '' }}
                                </option>
                            @endforeach
                        </select>
                    </x-formulaire.champ>
                    <x-formulaire.champ nom="suffixe" id="suffixe" label="Nom de la base cible" requis col="col-md-6"
                        aide="Lettres minuscules, chiffres et « _ ». La base doit être nouvelle.">
                        <div class="input-group">
                            <span class="input-group-text">gestok_restauration_</span>
                            <input type="text" id="suffixe" name="suffixe" maxlength="44" required pattern="[a-z0-9_]{1,44}" aria-describedby="suffixe_aide"
                                class="form-control @error('suffixe') is-invalid @enderror" value="{{ old('suffixe') }}">
                        </div>
                    </x-formulaire.champ>
                </div>
                <div class="row">
                    <x-formulaire.champ nom="motif" id="motif" label="Motif" requis col="col-12">
                        <textarea id="motif" name="motif" rows="2" maxlength="1000" required class="form-control @error('motif') is-invalid @enderror">{{ old('motif') }}</textarea>
                    </x-formulaire.champ>
                </div>
                <div class="form-check mb-3">
                    <input type="hidden" name="reconstituer_declencheurs" value="0">
                    <input class="form-check-input" type="checkbox" id="reconstituer_declencheurs" name="reconstituer_declencheurs" value="1"
                        aria-describedby="reconstituer_aide" @checked(old('reconstituer_declencheurs'))>
                    <label class="form-check-label" for="reconstituer_declencheurs">Reconstituer les déclencheurs de protection</label>
                    <div id="reconstituer_aide" class="form-text">
                        À cocher seulement si le propriétaire d’origine des déclencheurs n’existe pas sur le serveur : ils seront recréés
                        sous le compte technique de restauration. Ce changement de propriétaire est tracé et soumis à l’approbation.
                    </div>
                </div>
            </x-formulaire.section>

            <x-actions-formulaire :retour="route('sauvegardes.restaurations.index')" libelle="Envoyer la demande" icone="fa-paper-plane" />
        </form>
    </x-formulaire.carte>
@endsection
