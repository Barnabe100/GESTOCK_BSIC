{{-- Lot E1.3 : fenêtre de réception d'une commande, commune à la LISTE et au
     DÉTAIL (même formulaire, même route commandes.livrer, jeton anti-rejeu). --}}
<div class="modal fade" id="livrer{{ $commande->ulid }}">

    <div class="modal-dialog modal-xl">

        <div class="modal-content">

            <div class="modal-header bg-primary text-white">

                <h5>

                    Réception commande

                    {{ $commande->numero_bon_commande }}

                </h5>

            </div>

            <form action="{{ route('commandes.livrer', $commande) }}"
                method="POST">

                @csrf

                @method('PUT')

                {{-- Jeton unique : une réception rejouée n'est jamais enregistrée deux fois --}}
                <input type="hidden" name="jeton_reception"
                    value="{{ \Illuminate\Support\Str::uuid() }}">

                <div class="modal-body">

                    <div class="mb-3">

                        <label>

                            Date réelle réception

                        </label>

                        {{-- H3 (D-02) : bornes indicatives ; le serveur contrôle aussi le
                             dernier mouvement, le comptage et la création des articles. --}}
                        <input type="date" name="date_livraison"
                            class="form-control" required
                            value="{{ date('Y-m-d') }}" max="{{ date('Y-m-d') }}"
                            @if ($commande->date) min="{{ \Illuminate\Support\Str::substr((string) $commande->date, 0, 10) }}" @endif>

                    </div>

                    <table class="table table-bordered">

                        <thead>

                            <tr>

                                <th>

                                    Article

                                </th>

                                <th>

                                    Commandée

                                </th>

                                <th>

                                    Livrée

                                </th>

                                <th>

                                    Restante

                                </th>

                                <th>

                                    Réception du jour

                                </th>

                            </tr>

                        </thead>

                        <tbody>

                            @foreach ($commande->articles as $ligne)
                                @if ($ligne->quantite_restante > 0)
                                    <tr>

                                        <td>

                                            {{ $ligne->article->libelle }}

                                        </td>

                                        <td>

                                            {{ $ligne->quantite }}

                                        </td>

                                        <td>

                                            {{ $ligne->quantite_livree }}

                                        </td>

                                        <td>

                                            <span class="badge bg-warning">

                                                {{ $ligne->quantite_restante }}

                                            </span>

                                        </td>

                                        <td>

                                            <input type="number"
                                                class="form-control"
                                                name="quantites[{{ $ligne->id }}]"
                                                value="0"
                                                min="0"
                                                max="{{ $ligne->quantite_restante }}">

                                        </td>

                                    </tr>
                                @endif
                            @endforeach

                        </tbody>

                    </table>

                </div>

                <div class="modal-footer">

                    <button type="button" class="btn btn-secondary"
                        data-bs-dismiss="modal">

                        Annuler

                    </button>

                    <button type="submit" class="btn btn-success">

                        Enregistrer réception

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>
