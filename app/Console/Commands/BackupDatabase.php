<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Process\Process;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database
                            {--keep=14 : Nombre de jours de rétention des sauvegardes}
                            {--path= : Dossier de destination (défaut: storage/app/backups)}
                            {--email= : Envoyer la sauvegarde par email (vide = destinataire par défaut)}
                            {--max-attach=20 : Taille max en Mo pour joindre le fichier à l\'email}
                            {--gdrive : Téléverser la sauvegarde vers Google Drive}';

    protected $description = 'Sauvegarde la base de données MySQL (mysqldump + gzip) avec rétention.';

    public function handle(): int
    {
        $connectionName = config('database.default');
        $db = config("database.connections.{$connectionName}");

        if (! in_array($db['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $this->error("La sauvegarde ne supporte que MySQL (connexion actuelle: {$connectionName}).");
            return self::FAILURE;
        }

        $dir = $this->option('path') ?: storage_path('app/backups');
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->error("Impossible de créer le dossier de sauvegarde: {$dir}");
            return self::FAILURE;
        }

        $host = $db['host'] ?? '127.0.0.1';
        $port = (string) ($db['port'] ?? 3306);
        $user = $db['username'] ?? 'root';
        $password = (string) ($db['password'] ?? '');
        $database = $db['database'] ?? '';

        $timestamp = Carbon::now()->format('Y-m-d_His');
        $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . "backup-{$database}-{$timestamp}.sql.gz";

        $this->info("Sauvegarde de « {$database} » en cours...");

        // Écrit à côté puis renommé : une sauvegarde interrompue n'apparaît jamais dans la liste
        $partial = $file . '.part';
        $error = $this->dump([
            config('database.dump_binary', 'mysqldump'),
            '--host=' . $host,
            '--port=' . $port,
            '--user=' . $user,
            '--single-transaction', // copie cohérente (InnoDB) sans verrouiller les tables
            '--quick',              // ligne par ligne, peu de mémoire
            '--no-tablespaces',     // évite l'erreur PROCESS sur hébergement mutualisé (cPanel)
            '--routines',
            '--events',
            $database,
        ], $password, $partial);

        if ($error !== null || ! rename($partial, $file)) {
            @unlink($partial);
            $error ??= "Impossible d'écrire {$file}.";
            $this->error('La sauvegarde a échoué.');
            $this->line($error);
            Log::error('Sauvegarde de la base échouée : ' . $error);

            // Les anciennes sauvegardes ne sont pas nettoyées : ce sont les seules bonnes
            return self::FAILURE;
        }

        $sizeMo = round(filesize($file) / 1048576, 2);
        $this->info("Sauvegarde créée: {$file} ({$sizeMo} Mo)");

        // Envoi par email (copie hors-serveur) si demandé
        $emailOption = $this->option('email');
        if ($emailOption !== null) {
            $recipient = $emailOption !== ''
                ? $emailOption
                : (config('mail.backup_to') ?: config('mail.from.address'));

            if ($recipient) {
                $this->emailBackup($file, $recipient, (int) $this->option('max-attach'), $database, $sizeMo);
            } else {
                $this->warn('Aucun destinataire email configuré (BACKUP_MAIL_TO ou MAIL_FROM_ADDRESS).');
            }
        }

        // Téléversement vers Google Drive (copie hors-serveur) si demandé
        if ($this->option('gdrive')) {
            $this->uploadToGoogleDrive($file);
        }

        $this->pruneOldBackups($dir, (int) $this->option('keep'));

        return self::SUCCESS;
    }

    /**
     * Lance mysqldump et compresse sa sortie. Renvoie l'erreur, ou null si tout s'est bien passé.
     *
     * Sans passer par « mysqldump | gzip » : le code de retour y est celui de gzip, et un
     * export raté laissait un fichier vide annoncé comme une sauvegarde réussie.
     */
    protected function dump(array $command, string $password, string $path): ?string
    {
        $gz = @gzopen($path, 'wb6');
        if (! $gz) {
            return "Impossible d'écrire dans {$path}.";
        }

        $bytes = 0;
        $errors = '';
        $writeFailed = false;

        // Le mot de passe passe par MYSQL_PWD pour ne pas apparaître dans la liste des processus
        $process = new Process($command, base_path(), ['MYSQL_PWD' => $password], null, 3600);
        $process->disableOutput();

        try {
            $process->run(function (string $type, string $chunk) use ($gz, &$bytes, &$errors, &$writeFailed) {
                if ($type === Process::ERR) {
                    $errors = substr($errors . $chunk, -2000);
                } elseif ((int) gzwrite($gz, $chunk) !== strlen($chunk)) {
                    $writeFailed = true;
                } else {
                    $bytes += strlen($chunk);
                }
            });
        } catch (\Throwable $e) {
            return 'Échec du lancement de mysqldump : ' . $e->getMessage();
        } finally {
            $closed = gzclose($gz);
        }

        return match (true) {
            ! $process->isSuccessful() => trim(mb_convert_encoding($errors, 'UTF-8', 'UTF-8')) ?: "mysqldump s'est arrêté (code {$process->getExitCode()}).",
            $writeFailed, ! $closed => 'Écriture interrompue : le disque est peut-être plein.',
            $bytes === 0 => "mysqldump n'a rien exporté.",
            default => null,
        };
    }

    /**
     * Téléverse la sauvegarde vers Google Drive si l'intégration est configurée.
     */
    protected function uploadToGoogleDrive(string $file): void
    {
        $service = new \App\Services\GoogleDriveBackupService();

        if (! \App\Services\GoogleDriveBackupService::isConfigured()) {
            $this->warn('Google Drive non disponible : ' . \App\Services\GoogleDriveBackupService::unavailableReason());
            return;
        }

        $id = $service->upload($file);

        if ($id) {
            $this->info("Sauvegarde téléversée sur Google Drive (id: {$id}).");
        } else {
            $this->warn('Échec du téléversement Google Drive (voir les logs).');
        }
    }

    /**
     * Envoie la sauvegarde par email (avec garde de taille pour les pièces jointes).
     */
    protected function emailBackup(string $file, string $recipient, int $maxMb, string $database, float $sizeMo): void
    {
        $filename = basename($file);
        $date = \App\Support\DateHelper::fmt(now(), 'd/m/Y H:i');

        try {
            if ($sizeMo > $maxMb) {
                Mail::raw(
                    "La sauvegarde de la base « {$database} » du {$date} pèse {$sizeMo} Mo, ce qui dépasse la limite d'envoi ({$maxMb} Mo).\n"
                    . "Elle N'A PAS été jointe à cet email mais reste disponible sur le serveur : storage/app/backups/{$filename}",
                    fn ($m) => $m->to($recipient)->subject("[Sauvegarde BD] {$database} — trop volumineuse pour l'email ({$sizeMo} Mo)")
                );
                $this->warn("Sauvegarde trop volumineuse pour l'email ({$sizeMo} Mo > {$maxMb} Mo) — email envoyé sans pièce jointe.");
                return;
            }

            Mail::raw(
                "Sauvegarde automatique de la base de données.\n\n"
                . "Base : {$database}\nFichier : {$filename}\nTaille : {$sizeMo} Mo\nDate : {$date}\n\n"
                . "Le fichier compressé (.sql.gz) est joint à cet email.",
                fn ($m) => $m->to($recipient)
                    ->subject("[Sauvegarde BD] {$database} — {$date}")
                    ->attach($file, ['as' => $filename, 'mime' => 'application/gzip'])
            );

            $this->info("Sauvegarde envoyée par email à {$recipient}.");
        } catch (\Throwable $e) {
            $this->warn('Envoi email échoué : ' . $e->getMessage());
            Log::warning("Backup email failed: {$e->getMessage()}");
        }
    }

    /**
     * Supprime les sauvegardes plus anciennes que $keepDays jours.
     */
    protected function pruneOldBackups(string $dir, int $keepDays): void
    {
        if ($keepDays <= 0) {
            return;
        }

        $cutoff = Carbon::now()->subDays($keepDays)->getTimestamp();
        $deleted = 0;

        foreach (glob(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'backup-*.sql.gz') ?: [] as $backup) {
            if (filemtime($backup) < $cutoff) {
                if (@unlink($backup)) {
                    $deleted++;
                }
            }
        }

        if ($deleted > 0) {
            $this->line("Rétention: {$deleted} ancienne(s) sauvegarde(s) supprimée(s) (> {$keepDays} jours).");
        }
    }
}
