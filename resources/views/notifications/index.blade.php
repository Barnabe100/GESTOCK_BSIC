@extends('includes.master')

@section('title', 'Mes notifications')

@section('content')
    <div class="container-fluid mt-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h4 class="mb-0"><i class="fas fa-bell me-2"></i>Mes notifications</h4>
            @if (auth()->user()->unreadNotifications()->exists())
                <form method="POST" action="{{ route('notifications.lues') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary btn-sm">Tout marquer comme lu</button>
                </form>
            @endif
        </div>

        <div class="card shadow-sm">
            <ul class="list-group list-group-flush">
                @forelse ($notifications as $n)
                    <li class="list-group-item d-flex justify-content-between align-items-start {{ $n->read_at ? '' : 'list-group-item-info' }}">
                        <div>
                            <div class="fw-bold">{{ $n->data['titre'] ?? 'Notification' }}</div>
                            <div class="small">{{ $n->data['message'] ?? '' }}</div>
                            <div class="small text-muted">@dateHeure($n->created_at)</div>
                        </div>
                        @if (! empty($n->data['url']))
                            <a href="{{ route('notifications.ouvrir', $n->id) }}" class="btn btn-sm btn-primary">Ouvrir</a>
                        @endif
                    </li>
                @empty
                    <li class="list-group-item text-muted">Aucune notification.</li>
                @endforelse
            </ul>
        </div>
        <div class="mt-2">{{ $notifications->links() }}</div>
    </div>
@endsection
