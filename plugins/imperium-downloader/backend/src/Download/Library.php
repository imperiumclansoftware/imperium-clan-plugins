<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

use App\Entity\User;
use App\I18n\Translator;
use App\Plugin\Package\SafeZipExtractor;
use App\Plugin\Storage\PluginStorage;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Downloader\Entity\MediaDownload;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Uid\Uuid;

/**
 * Fichiers téléchargés : {données du plugin}/library/{téléchargement}/{uuid}.{ext}, hors de public/,
 * servis uniquement par le contrôleur après vérification des droits. Dossiers de travail : work/{téléchargement}.
 */
final class Library
{
    /** Types réellement acceptés (MIME détecté sur le contenu, pas sur l'extension) → extension servie. */
    public const array MIME_TYPES = [
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/ogg' => 'ogg',
        'audio/webm' => 'weba',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
    ];

    private const int STALE_MARGIN = 600;

    public function __construct(
        private readonly PluginStorage $storage,
        private readonly EntityManagerInterface $em,
        private readonly DownloaderSettings $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function workDirectory(MediaDownload $download): string
    {
        $dir = $this->root('work').'/'.$download->getId()->toRfc4122();
        SafeZipExtractor::removeTree($dir);
        if (!mkdir($dir.'/out/.tmp', 0o700, true)) {
            throw new \RuntimeException('Dossier de travail impossible à créer.');
        }

        return $dir;
    }

    public function removeWorkDirectory(MediaDownload $download): void
    {
        SafeZipExtractor::removeTree($this->root('work').'/'.$download->getId()->toRfc4122());
    }

    /** Chemin d'un fichier de la bibliothèque, ou null s'il a disparu. */
    public function filePath(MediaDownload $download, string $fileId): ?string
    {
        $file = $download->findFile($fileId);
        if (null === $file) {
            return null;
        }
        $path = $this->root('library').'/'.$download->getId()->toRfc4122().'/'.$file['id'].'.'.$file['ext'];

        return is_file($path) ? $path : null;
    }

    /**
     * Range dans la bibliothèque les fichiers acceptés produits par l'outil.
     *
     * @return list<array{id: string, name: string, ext: string, mime: string, size: int}>
     */
    public function store(MediaDownload $download, string $outputDir): array
    {
        $target = $this->root('library').'/'.$download->getId()->toRfc4122();
        SafeZipExtractor::removeTree($target);
        if (!mkdir($target, 0o750, true)) {
            throw new \RuntimeException('Dossier de la bibliothèque impossible à créer.');
        }

        $mimes = MimeTypes::getDefault();
        $candidates = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($outputDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            if ($item->isLink() || !$item->isFile() || str_starts_with($item->getFilename(), '.') || str_contains($item->getPathname(), '/.tmp/')) {
                continue;
            }
            $candidates[] = $item->getPathname();
        }
        sort($candidates);

        $files = [];
        foreach ($candidates as $path) {
            $mime = $mimes->guessMimeType($path);
            $ext = null === $mime ? null : (self::MIME_TYPES[$mime] ?? null);
            if (null === $ext || \count($files) >= CommandBuilder::MAX_FILES) {
                continue;
            }
            $id = Uuid::v4()->toRfc4122();
            if (!rename($path, $target.'/'.$id.'.'.$ext)) {
                continue;
            }
            chmod($target.'/'.$id.'.'.$ext, 0o640);
            $files[] = ['id' => $id, 'name' => self::displayName($path, $ext), 'ext' => $ext, 'mime' => 'audio/x-m4a' === $mime ? 'audio/mp4' : $mime, 'size' => (int) filesize($target.'/'.$id.'.'.$ext)];
        }
        if ([] === $files) {
            SafeZipExtractor::removeTree($target);
        }

        return $files;
    }

    /**
     * Efface du disque un média retiré de son téléchargement (MediaDownload::removeFile()).
     *
     * @param array{id: string, ext: string} $file
     */
    public function removeFile(MediaDownload $download, array $file): void
    {
        $path = $this->root('library').'/'.$download->getId()->toRfc4122().'/'.$file['id'].'.'.$file['ext'];
        if (is_file($path) && !unlink($path)) {
            $this->logger->warning('Média impossible à effacer.', ['plugin' => DownloaderSettings::PLUGIN, 'download' => $download->getId()->toRfc4122()]);
        }
    }

    public function remove(MediaDownload $download): void
    {
        $id = $download->getId()->toRfc4122();
        SafeZipExtractor::removeTree($this->root('library').'/'.$id);
        SafeZipExtractor::removeTree($this->root('work').'/'.$id);
    }

    public function usedBytes(User $owner): int
    {
        $sum = $this->em->createQueryBuilder()->select('SUM(d.totalSize)')->from(MediaDownload::class, 'd')
            ->where('d.owner = :owner')->andWhere('d.status = :done')
            ->setParameter('owner', $owner)->setParameter('done', MediaDownload::DONE)
            ->getQuery()->getSingleScalarResult();

        return is_numeric($sum) ? (int) $sum : 0;
    }

    /**
     * Efface les téléchargements terminés depuis plus de « retentionDays », marque en échec ceux qu'un worker
     * arrêté a laissés « en cours », et supprime les dossiers orphelins (membre supprimé : lignes effacées en cascade).
     */
    public function purge(): int
    {
        $limit = new \DateTimeImmutable('-'.$this->settings->retentionDays().' days');
        /** @var list<MediaDownload> $expired */
        $expired = $this->em->createQueryBuilder()->select('d')->from(MediaDownload::class, 'd')
            ->where('d.status NOT IN (:active)')->andWhere('d.finishedAt < :limit')
            ->setParameter('active', MediaDownload::ACTIVE)->setParameter('limit', $limit)
            ->setMaxResults(500)->getQuery()->getResult();
        foreach ($expired as $download) {
            $this->remove($download);
            $this->em->remove($download);
        }

        $stale = new \DateTimeImmutable('-'.($this->settings->jobTimeoutSeconds() + self::STALE_MARGIN).' seconds');
        /** @var list<MediaDownload> $stuck */
        $stuck = $this->em->createQueryBuilder()->select('d')->from(MediaDownload::class, 'd')
            ->where('d.status = :running')->andWhere('d.startedAt < :stale')
            ->setParameter('running', MediaDownload::RUNNING)->setParameter('stale', $stale)
            ->getQuery()->getResult();
        foreach ($stuck as $download) {
            $download->fail(Translator::mark('Téléchargement interrompu (serveur redémarré). Réessayez.'));
            $this->remove($download);
        }
        $this->em->flush();

        $this->removeOrphans();
        if ([] !== $expired) {
            $this->logger->info('Téléchargements expirés effacés.', ['plugin' => DownloaderSettings::PLUGIN, 'count' => \count($expired)]);
        }

        return \count($expired);
    }

    private function removeOrphans(): void
    {
        $root = $this->root('library');
        $names = array_values(array_filter(scandir($root) ?: [], static fn (string $n): bool => Uuid::isValid($n)));
        foreach (array_chunk($names, 200) as $chunk) {
            $known = $this->em->getConnection()->fetchFirstColumn(
                'SELECT id::text FROM plugin_imperium_downloader_download WHERE id::text IN (?)',
                [$chunk],
                [ArrayParameterType::STRING],
            );
            foreach (array_diff($chunk, array_filter($known, \is_string(...))) as $orphan) {
                SafeZipExtractor::removeTree($root.'/'.$orphan);
            }
        }
    }

    private function root(string $name): string
    {
        $dir = $this->storage->directory(DownloaderSettings::PLUGIN).'/'.$name;
        if (!is_dir($dir) && !mkdir($dir, 0o750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Dossier du plugin impossible à créer.');
        }

        return $dir;
    }

    /** Nom proposé au téléchargement : celui de l'outil, nettoyé, avec l'extension du type réel. */
    private static function displayName(string $path, string $ext): string
    {
        $base = pathinfo($path, \PATHINFO_FILENAME);
        $base = preg_replace('/[^\p{L}\p{N} ._\-\[\]()]+/u', '_', $base) ?? 'media';
        $base = trim(mb_substr($base, 0, 120), ' ._');

        return ('' === $base ? 'media' : $base).'.'.$ext;
    }
}
