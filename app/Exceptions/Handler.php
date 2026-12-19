<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    public const MESSAGE_REFERENCE_UTILISEE = 'Opération impossible : cet élément est encore utilisé par d’autres données (historique, utilisateurs, mouvements ou rattachements). Archivez-le plutôt que de le supprimer.';

    /** Refus d'une suppression ou d'une modification par une clé étrangère (1451). */
    public static function estRefusDeReferenceUtilisee(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1451;
    }

    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // E1 (R17) : suppression refusée par une clé étrangère (MySQL/MariaDB
        // 1451, « Cannot delete or update a parent row »). Au lieu d'une page
        // d'erreur, l'utilisateur revient sur la page précédente avec un
        // message clair. Aucune donnée n'a été modifiée : l'instruction a été
        // refusée par la base. L'erreur reste journalisée.
        $this->renderable(function (QueryException $e, $request) {
            if (! self::estRefusDeReferenceUtilisee($e) || $request->expectsJson()) {
                return null;
            }
            report($e);

            return back()->with('error', self::MESSAGE_REFERENCE_UTILISEE);
        });
    }
}
