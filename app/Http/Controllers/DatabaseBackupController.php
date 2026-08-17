<?php

namespace App\Http\Controllers;

use App\Models\DatabaseBackup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Réception des bases SQLite envoyées par les postes.
 *
 * Sert à réunir sur le serveur les données de plusieurs postes qui ont divergé,
 * sans passer par un transfert manuel. Le fichier va sur le disque
 * (storage/app/backups, monté en bind côté hôte) ; la base ne garde que ses
 * métadonnées.
 *
 * ⚠️ Recevoir une base ne l'IMPORTE PAS en production : c'est un dépôt, pas une
 * fusion. La fusion reste une opération délibérée (voir l'outil stockpilot-fusion),
 * parce que deux postes peuvent porter la même référence sur deux enregistrements
 * différents et que personne d'autre que l'humain ne peut trancher ce cas.
 */
class DatabaseBackupController extends Controller
{
    /** Tout fichier SQLite commence par ces 16 octets. */
    private const SQLITE_MAGIC = "SQLite format 3\0";

    /** Au-delà, c'est le nginx public (50M) qui coupera de toute façon, avec un 413 illisible. */
    private const MAX_BYTES = 48 * 1024 * 1024;

    public function index(): JsonResponse
    {
        return response()->json(
            DatabaseBackup::with('user:id,name,email')->latest()->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'poste_label' => 'required|string|max:100',
            'app_version' => 'nullable|string|max:50',
            'database'    => 'required|file',
        ]);

        $file = $request->file('database');

        if ($file->getSize() > self::MAX_BYTES) {
            return response()->json([
                'message' => 'Base trop volumineuse ('
                    . round($file->getSize() / 1048576, 1) . ' Mo). Maximum accepté : '
                    . round(self::MAX_BYTES / 1048576) . ' Mo.',
            ], 422);
        }

        // Un .db tronqué ou un fichier envoyé par erreur ne doit pas s'installer
        // silencieusement : on refuse tout ce qui n'est pas une base SQLite.
        $handle = fopen($file->getRealPath(), 'rb');
        $magic = $handle ? fread($handle, 16) : '';
        if ($handle) {
            fclose($handle);
        }
        if ($magic !== self::SQLITE_MAGIC) {
            return response()->json([
                'message' => "Ce fichier n'est pas une base SQLite. "
                    . "Si l'app est en version < 1.4.0, sa sauvegarde peut être incomplète : "
                    . 'mettre à jour puis réessayer.',
            ], 422);
        }

        $id = (string) \Illuminate\Support\Str::uuid();
        $path = "backups/{$id}.db";
        Storage::disk('local')->put($path, file_get_contents($file->getRealPath()));

        // Laravel crée ce dossier en 0700 pour www-data. Or `storage/` est monté en
        // bind : sans ces droits, les fichiers reçus sont invisibles depuis l'hôte,
        // donc inexploitables pour la fusion — qui est toute la raison d'être de
        // cet endpoint.
        @chmod(Storage::disk('local')->path('backups'), 0755);
        @chmod(Storage::disk('local')->path($path), 0644);

        $backup = DatabaseBackup::create([
            'id'            => $id,
            'poste_label'   => $request->string('poste_label')->toString(),
            'stored_path'   => $path,
            'original_name' => $file->getClientOriginalName(),
            'size_bytes'    => $file->getSize(),
            'sha256'        => hash_file('sha256', $file->getRealPath()),
            'app_version'   => $request->input('app_version'),
            'user_id'       => $request->user()?->id,
        ]);

        return response()->json($backup, 201);
    }

    public function download(DatabaseBackup $databaseBackup): StreamedResponse
    {
        return Storage::disk('local')->download(
            $databaseBackup->stored_path,
            $databaseBackup->original_name ?? "{$databaseBackup->id}.db",
        );
    }

    public function destroy(DatabaseBackup $databaseBackup): JsonResponse
    {
        Storage::disk('local')->delete($databaseBackup->stored_path);
        $databaseBackup->delete();

        return response()->json(['success' => true]);
    }
}
