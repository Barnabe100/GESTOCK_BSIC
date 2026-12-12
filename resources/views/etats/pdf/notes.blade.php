{{-- Limites des données (CMUP non déterminable, total partiel), jamais de valeur inventée. --}}
@php
    $messages = \App\Etats\Valorisation::messagesLacunes($lacunes ?? []);
    if (!empty($totalPartiel)) {
        array_unshift($messages, \App\Etats\Presentation::NOTE_TOTAL_PARTIEL);
    }
@endphp
@if ($messages)
    <div class="notes-etat">
        <p><strong>Limites des données :</strong></p>
        @foreach ($messages as $message)
            <p>{{ $message }}</p>
        @endforeach
    </div>
@endif
