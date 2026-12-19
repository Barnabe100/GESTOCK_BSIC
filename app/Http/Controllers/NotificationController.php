<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Lot L2 (A-30) : notifications internes de l'utilisateur connecté (les
 * siennes seulement). Une notification ne confère aucun droit : son lien
 * mène à une page qui applique ses propres contrôles.
 */
class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $notifications = $request->user()->notifications()->latest()->paginate(30);

        return view('notifications.index', compact('notifications'));
    }

    /** Ouvre une notification : marquée comme lue, puis redirection vers sa page. */
    public function ouvrir(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();
        $url = $notification->data['url'] ?? null;

        return $url && str_starts_with($url, url('/')) ? redirect()->to($url) : redirect()->route('notifications.index');
    }

    public function toutMarquerLu(Request $request)
    {
        $request->user()->unreadNotifications->markAsRead();

        return back()->with('success', 'Notifications marquées comme lues.');
    }
}
