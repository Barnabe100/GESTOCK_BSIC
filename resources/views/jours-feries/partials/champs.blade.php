<div class="row">

    <div class="col-md-4 mb-3">
        <label for="date">Date</label>
        <span class="text-danger">*</span>
        <input type="date" id="date" name="date" class="form-control" value="{{ $date }}" required>
        @error('date')
            <div class="alert alert-danger mt-2">{{ $message }}</div>
        @enderror
    </div>

    <div class="col-md-8 mb-3">
        <label for="libelle">Libellé</label>
        <span class="text-danger">*</span>
        <input type="text" id="libelle" name="libelle" class="form-control" value="{{ $libelle }}" maxlength="150" required>
        @error('libelle')
            <div class="alert alert-danger mt-2">{{ $message }}</div>
        @enderror
    </div>

</div>

{{-- JF-3 : motif obligatoire pour toute opération qui porte sur une date passée. --}}
<div class="row">

    <div class="col-md-12 mb-3">
        <label for="motif">Motif</label>
        <textarea id="motif" name="motif" class="form-control" rows="2" maxlength="500">{{ old('motif') }}</textarea>
        <small class="text-muted">
            Obligatoire si la date (actuelle ou nouvelle) est passée : les indicateurs de délais sont alors recalculés à
            l’affichage avec le calendrier à jour ; aucune donnée enregistrée n’est modifiée.
        </small>
        @error('motif')
            <div class="alert alert-danger mt-2">{{ $message }}</div>
        @enderror
    </div>

</div>
