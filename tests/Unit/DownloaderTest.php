<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\Entity\User;
use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Storage\PluginStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Downloader\Download\CommandBuilder;
use Plugin\Imperium\Downloader\Download\CookieJar;
use Plugin\Imperium\Downloader\Download\ToolEnvironment;
use Plugin\Imperium\Downloader\Download\ToolFailure;
use Plugin\Imperium\Downloader\Entity\MediaDownload;
use Plugin\Imperium\Downloader\Platform\MediaUrl;
use Plugin\Imperium\Downloader\Platform\Mode;
use Plugin\Imperium\Downloader\Platform\Platform;
use Plugin\Imperium\Downloader\Platform\Tool;

/** Plugin imperium.downloader : validation des liens, cookies, lignes de commande et environnement des outils. */
final class DownloaderTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Plugin\\Imperium\\Downloader\\';
            if (str_starts_with($class, $prefix)) {
                require_once \dirname(__DIR__, 2).'/plugins/imperium-downloader/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
            }
        });
    }

    public function testManifestIsValid(): void
    {
        $manifest = PluginManifest::fromFile(\dirname(__DIR__, 2).'/plugins/imperium-downloader/plugin.json');

        self::assertSame('imperium.downloader', $manifest->id);
        self::assertCount(17, $manifest->settings);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function validUrls(): iterable
    {
        yield 'instagram post' => ['https://www.instagram.com/p/C1a2B3c4D5e/?igsh=abc', 'instagram', 'https://www.instagram.com/p/C1a2B3c4D5e/'];
        yield 'instagram reels' => ['instagram.com/reels/C1a2B3c4D5e', 'instagram', 'https://www.instagram.com/reel/C1a2B3c4D5e/'];
        yield 'instagram profil + post' => ['https://www.instagram.com/someone/p/C1a2B3c4D5e/', 'instagram', 'https://www.instagram.com/p/C1a2B3c4D5e/'];
        yield 'facebook watch' => ['https://www.facebook.com/watch/?v=1234567890&ref=sharing', 'facebook', 'https://www.facebook.com/watch/?v=1234567890'];
        yield 'facebook reel' => ['https://m.facebook.com/reel/987654321', 'facebook', 'https://www.facebook.com/reel/987654321'];
        yield 'facebook share' => ['https://www.facebook.com/share/v/1AbCdEfGh/', 'facebook', 'https://www.facebook.com/share/v/1AbCdEfGh/'];
        yield 'fb.watch' => ['https://fb.watch/abcDEF12/', 'facebook', 'https://fb.watch/abcDEF12/'];
        yield 'tiktok video' => ['https://www.tiktok.com/@some.user/video/7301234567890123456?lang=fr', 'tiktok', 'https://www.tiktok.com/@some.user/video/7301234567890123456'];
        yield 'tiktok court' => ['https://vm.tiktok.com/ZMabc123/', 'tiktok', 'https://vm.tiktok.com/ZMabc123/'];
        yield 'youtube watch + playlist' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL123&t=42', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'youtu.be' => ['http://youtu.be/dQw4w9WgXcQ?si=xyz', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'shorts' => ['https://youtube.com/shorts/dQw4w9WgXcQ', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
    }

    #[DataProvider('validUrls')]
    public function testValidUrlsAreNormalized(string $input, string $platform, string $expected): void
    {
        $url = MediaUrl::parse($input);

        self::assertSame($platform, $url->platform->value);
        self::assertSame($expected, $url->url);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidUrls(): iterable
    {
        yield 'autre site' => ['https://example.com/video.mp4'];
        yield 'sous-domaine piégé' => ['https://www.youtube.com.evil.test/watch?v=dQw4w9WgXcQ'];
        yield 'hôte voisin' => ['https://evil-youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'identifiants' => ['https://user:pass@www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'port' => ['https://www.youtube.com:8443/watch?v=dQw4w9WgXcQ'];
        yield 'schéma' => ['file:///etc/passwd'];
        yield 'option déguisée' => ['--exec=id'];
        yield 'espaces' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ --exec id'];
        yield 'playlist seule' => ['https://www.youtube.com/playlist?list=PL123'];
        yield 'chaîne youtube' => ['https://www.youtube.com/@channel/videos'];
        yield 'profil instagram' => ['https://www.instagram.com/someone/'];
        yield 'accueil facebook' => ['https://www.facebook.com/'];
        yield 'profil tiktok' => ['https://www.tiktok.com/@someone'];
        yield 'vide' => [''];
    }

    #[DataProvider('invalidUrls')]
    public function testInvalidUrlsAreRejected(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MediaUrl::parse($input);
    }

    public function testCookieHeaderBecomesNetscapeFile(): void
    {
        $content = CookieJar::netscape(Platform::Instagram, 'Cookie: sessionid=abc%3A123; csrftoken=xyz; bad name=1; empty=; ds_user_id=42', 1_900_000_000);

        self::assertSame(
            "# Netscape HTTP Cookie File\n"
            .".instagram.com\tTRUE\t/\tTRUE\t1900000000\tsessionid\tabc%3A123\n"
            .".instagram.com\tTRUE\t/\tTRUE\t1900000000\tcsrftoken\txyz\n"
            .".instagram.com\tTRUE\t/\tTRUE\t1900000000\tds_user_id\t42\n",
            $content,
        );
        self::assertNull(CookieJar::netscape(Platform::YouTube, 'pas un cookie'));
        // Valeur seule : cookie de session de la plateforme (Instagram, TikTok), refusée ailleurs.
        self::assertStringContainsString("\tsessionid\t123%3Aabc\n", (string) CookieJar::netscape(Platform::Instagram, ' 123%3Aabc '));
        self::assertNull(CookieJar::netscape(Platform::Facebook, '123abc'));
        // Aucune tabulation ni retour à la ligne ne peut s'injecter dans le fichier.
        self::assertSame([], CookieJar::parse("a=b\tc; d=e\nf"));
    }

    public function testYtDlpCommandIsLockedDown(): void
    {
        $limits = ['maxHeight' => 720, 'maxFileSize' => 1000, 'maxDuration' => 60, 'compatible' => false];
        $command = CommandBuilder::build(Tool::YtDlp, '/usr/bin/yt-dlp', MediaUrl::parse('https://youtu.be/dQw4w9WgXcQ'), Mode::Media, '/w/out', '/w/cookies.txt', $limits);

        self::assertSame('/usr/bin/yt-dlp', $command[0]);
        self::assertContains('--ignore-config', $command);
        self::assertContains('--no-playlist', $command);
        self::assertSame('all,-generic', $command[array_search('--use-extractors', $command, true) + 1]);
        self::assertSame('res:720,vcodec:h264,acodec:m4a', $command[array_search('--format-sort', $command, true) + 1]);
        self::assertSame('/w/cookies.txt', $command[array_search('--cookies', $command, true) + 1]);
        self::assertSame(['--', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'], \array_slice($command, -2));
        self::assertNotContains('--exec', $command);

        $compatible = CommandBuilder::build(Tool::YtDlp, 'yt-dlp', MediaUrl::parse('https://youtu.be/dQw4w9WgXcQ'), Mode::Media, '/w/out', null, ['compatible' => true] + $limits);
        self::assertSame('vcodec:h264,res:720,acodec:m4a', $compatible[array_search('--format-sort', $compatible, true) + 1]);

        $audio = CommandBuilder::build(Tool::YtDlp, 'yt-dlp', MediaUrl::parse('https://youtu.be/dQw4w9WgXcQ'), Mode::Audio, '/w/out', null, $limits);
        self::assertContains('--extract-audio', $audio);
        self::assertNotContains('--cookies', $audio);
    }

    public function testGalleryDlCommand(): void
    {
        $command = CommandBuilder::build(Tool::GalleryDl, 'gallery-dl', MediaUrl::parse('https://www.instagram.com/p/C1a2B3c4D5e/'), Mode::Media, '/w/out', null, ['maxHeight' => 1080, 'maxFileSize' => 5000, 'maxDuration' => 60, 'compatible' => true]);

        self::assertContains('--config-ignore', $command);
        self::assertSame('/w/out', $command[array_search('--directory', $command, true) + 1]);
        self::assertSame(['--', 'https://www.instagram.com/p/C1a2B3c4D5e/'], \array_slice($command, -2));
    }

    public function testToolOrderDependsOnPlatformAndMode(): void
    {
        self::assertSame([Tool::GalleryDl, Tool::YtDlp], Platform::Instagram->tools(Mode::Media));
        self::assertSame([Tool::YtDlp], Platform::Instagram->tools(Mode::Audio));
        self::assertSame([Tool::YtDlp], Platform::YouTube->tools(Mode::Media));
    }

    public function testToolEnvironmentHidesApplicationSecrets(): void
    {
        $_SERVER['APP_SECRET'] = 'secret';
        putenv('ICC_DATA_KEY=key');
        try {
            $env = ToolEnvironment::variables('/w');
        } finally {
            unset($_SERVER['APP_SECRET']);
            putenv('ICC_DATA_KEY');
        }

        self::assertFalse($env['APP_SECRET']);
        self::assertFalse($env['ICC_DATA_KEY']);
        self::assertSame('/w', $env['HOME']);
        self::assertSame('/w/.config', $env['XDG_CONFIG_HOME']);
        self::assertIsString($env['PATH']);
    }

    public function testToolFailuresAreExplainedWithoutSecrets(): void
    {
        $failure = ToolFailure::fromOutput("ERROR: [Instagram] C1a2: Requested content is not available, rate-limit reached or login required. sessionid=abcdef\n");
        self::assertStringStartsWith('Contenu privé', $failure->message);
        self::assertStringNotContainsString('abcdef', (string) $failure->detail);
        self::assertFalse($failure->final);

        self::assertTrue(ToolFailure::fromOutput('ERROR: File is larger than max-filesize (1000 bytes > 10 bytes). Aborting.')->final);
        self::assertSame('Vidéo trop longue pour ce serveur.', ToolFailure::fromOutput('[youtube] x: video does not pass filter (duration <=? 60), skipping ..')->message);
    }

    public function testLoginFailureWinsOverALaterNoVideoFailure(): void
    {
        $gallery = ToolFailure::fromOutput("[instagram][error] HttpError: '401 Unauthorized' for 'https://www.instagram.com/api/v1/media/1/info/'");
        $ytDlp = ToolFailure::fromOutput('ERROR: [Instagram] Dgp741SOFha: There is no video in this post');

        self::assertSame('Aucun média trouvé dans cette publication.', $ytDlp->message);
        self::assertSame($gallery, $gallery->mostUseful($ytDlp));
        self::assertSame($gallery, $ytDlp->mostUseful($gallery));
    }

    public function testPluginStorageRejectsUnsafeIdentifiers(): void
    {
        $base = sys_get_temp_dir().'/icc-storage-'.bin2hex(random_bytes(4));
        $storage = new PluginStorage('/unused', $base);
        $dir = $storage->directory('imperium.downloader');
        self::assertDirectoryExists($dir);
        $storage->remove('imperium.downloader');
        self::assertDirectoryDoesNotExist($dir);
        @rmdir($base);

        $this->expectException(\InvalidArgumentException::class);
        $storage->directory('../etc');
    }

    public function testAFileCanBeRemovedFromAMultiMediaPostButNotTheLastOne(): void
    {
        $download = new MediaDownload(new User('member@example.test'), 'https://www.instagram.com/p/AAAAAA/', Platform::Instagram, Mode::Media);
        $file = static fn (string $id, int $size): array => ['id' => $id, 'name' => $id.'.jpg', 'ext' => 'jpg', 'mime' => 'image/jpeg', 'size' => $size];
        $download->complete([$file('11111111-1111-4111-8111-111111111111', 100), $file('22222222-2222-4222-8222-222222222222', 50)], 'Titre', 'someone');

        self::assertNull($download->removeFile('33333333-3333-4333-8333-333333333333'), 'média inconnu');
        self::assertSame('11111111-1111-4111-8111-111111111111', $download->removeFile('11111111-1111-4111-8111-111111111111')['id'] ?? null);
        self::assertCount(1, $download->getFiles());
        self::assertSame(50, $download->getTotalSize());
        self::assertNull($download->removeFile('22222222-2222-4222-8222-222222222222'), 'jamais le dernier');
        self::assertCount(1, $download->getFiles());
    }
}
