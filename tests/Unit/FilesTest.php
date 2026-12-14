<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\I18n\TranslationProviders;
use App\I18n\Translator;
use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Sdk\Files\FileException;
use App\Plugin\Storage\PluginStorage;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Celebrities\Entity\Celebrity;
use Plugin\Imperium\Celebrities\Entity\CelebrityImage;
use Plugin\Imperium\Celebrities\Service\CelebrityFiles;
use Plugin\Imperium\Celebrities\Service\Gallery;
use Plugin\Imperium\Files\Service\SharedSpace;
use Plugin\Imperium\Media\Service\MediaFiles;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;

/** Plugin imperium.files (espace partagé) et dossiers lisibles des galeries Célébrités et des fiches Médias. */
final class FilesTest extends TestCase
{
    private string $dir;

    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            foreach (['Plugin\\Imperium\\Files\\' => 'imperium-files', 'Plugin\\Imperium\\Celebrities\\' => 'imperium-celebrities', 'Plugin\\Imperium\\Media\\' => 'imperium-media', 'Plugin\\Imperium\\Tmdb\\' => 'imperium-tmdb'] as $prefix => $dir) {
                if (str_starts_with($class, $prefix)) {
                    require_once \dirname(__DIR__, 2).'/plugins/'.$dir.'/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
                }
            }
        });
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/icc-files-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function testManifest(): void
    {
        $manifest = PluginManifest::fromFile(\dirname(__DIR__, 2).'/plugins/imperium-files/plugin.json');

        self::assertSame('imperium.files', $manifest->id);
        self::assertSame(['view', 'manage'], array_map(static fn (\App\Plugin\Manifest\PluginPermission $p): string => $p->code, $manifest->permissions));
    }

    public function testSharedSpaceOperations(): void
    {
        $space = $this->space(manage: true);
        $folder = $space->createFolder(null, 'Photos de groupe');
        self::assertTrue($folder->folder);
        self::assertDirectoryExists($this->dir.'/imperium.files/Photos de groupe');

        $source = $this->dir.'/upload.txt';
        file_put_contents($source, 'bonjour');
        $file = $space->upload($folder->id, new UploadedFile($source, 'note.txt', null, null, true));
        self::assertSame('note.txt', $file->name);
        self::assertSame('text/plain', $file->mimeType);
        file_put_contents($source, 'encore');
        self::assertSame('note (2).txt', $space->upload($folder->id, new UploadedFile($source, 'note.txt', null, null, true))->name);

        $renamed = $space->rename($file->id, 'mémo.txt');
        self::assertFileExists($this->dir.'/imperium.files/Photos de groupe/mémo.txt');
        $space->move([$renamed->id], null);
        self::assertFileExists($this->dir.'/imperium.files/mémo.txt');
        self::assertSame(['Photos de groupe', 'mémo.txt'], array_map(static fn ($e): string => $e->name, $space->list(null)->items));
        self::assertSame('text/plain', $space->content($renamed->id === $file->id ? $file->id : SharedSpace::encode('mémo.txt'))['type']);

        $space->remove([$folder->id]);
        self::assertDirectoryDoesNotExist($this->dir.'/imperium.files/Photos de groupe');
    }

    public function testSharedSpaceRejectsTraversalAndHiddenNames(): void
    {
        $space = $this->space(manage: true);
        mkdir($this->dir.'/secret');
        file_put_contents($this->dir.'/secret/key', 'x');
        foreach (['../secret/key', '../secret', '.', '/etc/passwd', '.cache'] as $path) {
            try {
                $space->list(SharedSpace::encode($path));
                self::fail('Chemin accepté : '.$path);
            } catch (FileException $e) {
                self::assertSame(404, $e->status, $path);
            }
        }
        is_dir($this->dir.'/imperium.files') || mkdir($this->dir.'/imperium.files');
        symlink($this->dir.'/secret', $this->dir.'/imperium.files/lien');
        $this->expectException(FileException::class);
        $space->content(SharedSpace::encode('lien/key'));
    }

    public function testSharedSpaceChecksNamesAndRights(): void
    {
        try {
            $this->space(manage: true)->createFolder(null, '.cache');
            self::fail('Nom caché accepté.');
        } catch (FileException) {
        }
        $this->expectException(FileException::class);
        $this->space(manage: false)->createFolder(null, 'Dossier');
    }

    public function testCelebrityImagesAreStoredInReadableFolders(): void
    {
        $files = new CelebrityFiles(new PluginStorage($this->dir, $this->dir));
        $jpeg = "\xFF\xD8\xFF".str_repeat('x', 20);
        $stored = $files->store($jpeg, 'Marion Cotillard', CelebrityImage::TMDB, 'abcDEF123');
        self::assertSame('Galerie/TMDB/abcDEF123.jpg', $stored['name']);
        self::assertSame('Galerie/TMDB/abcDEF123 (2).jpg', $files->store($jpeg, 'Marion Cotillard', CelebrityImage::TMDB, 'abcDEF123')['name']);
        $thumb = $files->storeThumb($jpeg, 'Marion Cotillard');
        self::assertStringStartsWith('.vignettes/', $thumb);
        self::assertSame('image/jpeg', $files->find('Marion Cotillard', $stored['name'])['type'] ?? null);
        self::assertNull($files->find('Marion Cotillard', '../../etc/passwd'));
        self::assertNull($files->find('..', 'x.jpg'));

        $files->renameFolder('Marion Cotillard', 'Marion Cotillard (2)');
        self::assertNotNull($files->find('Marion Cotillard (2)', $stored['name']), 'chemins relatifs au dossier de la fiche');

        mkdir($this->dir.'/imperium.celebrities/images');
        $legacy = '0b5a0d8e-1c2f-4f8e-9d3a-2b7c1e4f5a6b.jpg';
        file_put_contents($this->dir.'/imperium.celebrities/images/'.$legacy, $jpeg);
        self::assertNotNull($files->find(null, $legacy), 'ancien format lu');
        self::assertSame('Galerie/Envoyées/photo.jpg', $files->relocateLegacy($legacy, 'Marion Cotillard (2)', 'Galerie/Envoyées/photo.x'));
        self::assertFileDoesNotExist($this->dir.'/imperium.celebrities/images/'.$legacy);

        $files->remove('Marion Cotillard (2)', 'Galerie/Envoyées/photo.jpg');
        self::assertDirectoryDoesNotExist($this->dir.'/imperium.celebrities/Marion Cotillard (2)/Galerie/Envoyées', 'dossier vidé supprimé');
        self::assertFalse(CelebrityFiles::validFolder('images'));
        self::assertFalse(CelebrityFiles::validFolder('.vignettes'));
    }

    public function testCelebrityFileNamesFollowTheirSource(): void
    {
        $celebrity = new Celebrity('Marion Cotillard', null);
        self::assertSame('pYtSxLGL8D5mVQzYp1uZt5yP6xT', Gallery::baseName(new CelebrityImage($celebrity, CelebrityImage::TMDB, '/pYtSxLGL8D5mVQzYp1uZt5yP6xT.jpg', null)));
        self::assertSame('Marion Cotillard Cannes 2012', Gallery::baseName(new CelebrityImage($celebrity, CelebrityImage::WIKIMEDIA, 'File:Marion Cotillard Cannes 2012.jpg', null)));
        self::assertSame('vacances', Gallery::baseName(new CelebrityImage($celebrity, CelebrityImage::UPLOAD, str_repeat('a', 64), null), 'vacances.png'));
    }

    public function testMediaFoldersAreGroupedByKind(): void
    {
        self::assertTrue(MediaFiles::validFolder('Films/Inception (2010)'));
        self::assertTrue(MediaFiles::validFolder('Séries TV/The Morning Show (2019)'));
        self::assertFalse(MediaFiles::validFolder('Inception (2010)'));
        self::assertFalse(MediaFiles::validFolder('Films/../x'));
        self::assertFalse(MediaFiles::validFolder('Films/.vignettes'));

        $files = new MediaFiles(new PluginStorage($this->dir, $this->dir));
        $png = "\x89PNG\r\n\x1A\n".str_repeat('x', 20);
        self::assertSame('Affiche.png', $files->store($png, 'Films/Inception (2010)', '', 'Affiche'));
        self::assertSame('Affiche.png', $files->store($png, 'Films/Inception (2010)', '', 'Affiche', 'Affiche.png'), 'remplacée sur place');
        self::assertSame('Logos/logo.png', $files->store($png, 'Films/Inception (2010)', 'Logos', 'logo'));
        $files->renameFolder('Films/Inception (2010)', 'Films/Inception (2010) (2)');
        self::assertNotNull($files->find('Films/Inception (2010) (2)', 'Logos/logo.png'));
    }

    private function space(bool $manage): SharedSpace
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => SharedSpace::PERMISSION_VIEW === $attribute || $manage);

        return new SharedSpace(new PluginStorage($this->dir, $this->dir), $security, new Translator(new TranslationProviders([]), new RequestStack()));
    }
}
