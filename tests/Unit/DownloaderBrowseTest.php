<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Downloader\Browse\AccountBrowser;
use Plugin\Imperium\Downloader\Browse\ListingParser;
use Plugin\Imperium\Downloader\Browse\ThumbnailSigner;
use Plugin\Imperium\Downloader\Platform\AccountUrl;
use Plugin\Imperium\Downloader\Platform\Platform;
use Plugin\Imperium\Downloader\Platform\Tool;

/** Plugin imperium.downloader : parcours d'un compte public (liens de comptes, lecture des outils, vignettes signées). */
final class DownloaderBrowseTest extends TestCase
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

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function validAccounts(): iterable
    {
        yield 'instagram lien' => ['https://www.instagram.com/some.user/?hl=fr', '', 'instagram', '@some.user', 'https://www.instagram.com/some.user/posts/'];
        yield 'instagram reels' => ['instagram.com/some_user/reels/', '', 'instagram', '@some_user', 'https://www.instagram.com/some_user/posts/'];
        yield 'instagram @nom' => ['@some_user', 'instagram', 'instagram', '@some_user', 'https://www.instagram.com/some_user/posts/'];
        yield 'tiktok' => ['https://www.tiktok.com/@some.user?lang=fr', '', 'tiktok', '@some.user', 'https://www.tiktok.com/@some.user'];
        yield 'tiktok nom' => ['some.user', 'tiktok', 'tiktok', '@some.user', 'https://www.tiktok.com/@some.user'];
        yield 'youtube handle' => ['https://www.youtube.com/@SomeChannel', '', 'youtube', '@SomeChannel', 'https://www.youtube.com/@SomeChannel/videos'];
        yield 'youtube shorts' => ['youtube.com/@SomeChannel/shorts', '', 'youtube', '@SomeChannel', 'https://www.youtube.com/@SomeChannel/shorts'];
        yield 'youtube chaîne' => ['https://m.youtube.com/channel/UCBR8-60-B28hp2BmDPdntcQ', '', 'youtube', 'UCBR8-60-B28hp2BmDPdntcQ', 'https://www.youtube.com/channel/UCBR8-60-B28hp2BmDPdntcQ/videos'];
        yield 'facebook page' => ['https://www.facebook.com/some.page', '', 'facebook', 'some.page', 'https://www.facebook.com/some.page/photos'];
    }

    #[DataProvider('validAccounts')]
    public function testAccountsAreNormalized(string $input, string $hint, string $platform, string $name, string $url): void
    {
        $account = AccountUrl::parse($input, Platform::tryFrom($hint));

        self::assertSame($platform, $account->platform->value);
        self::assertSame($name, $account->name);
        self::assertSame($url, $account->url);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidAccounts(): iterable
    {
        yield 'publication instagram' => ['https://www.instagram.com/p/C1a2B3c4D5e/', ''];
        yield 'page réservée instagram' => ['https://www.instagram.com/explore/', ''];
        yield 'vidéo youtube' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', ''];
        yield 'facebook watch' => ['https://www.facebook.com/watch/', ''];
        yield 'nom sans plateforme' => ['@someone', ''];
        yield 'autre site' => ['https://example.com/@someone', ''];
        yield 'option déguisée' => ['--exec=id', 'instagram'];
        yield 'port' => ['https://www.instagram.com:8443/someone/', ''];
        yield 'javascript' => ['javascript:alert(1)', ''];
    }

    #[DataProvider('invalidAccounts')]
    public function testInvalidAccountsAreRejected(string $input, string $hint): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AccountUrl::parse($input, Platform::tryFrom($hint));
    }

    public function testYtDlpListingIsReduced(): void
    {
        $json = json_encode(['channel' => 'Some Channel', 'entries' => [
            ['id' => 'dQw4w9WgXcQ', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'title' => "Un  titre\n", 'duration' => 212.0, 'timestamp' => null,
                'thumbnails' => [['url' => 'https://i.ytimg.com/vi/x/small.jpg', 'width' => 168], ['url' => 'https://i.ytimg.com/vi/x/hq720.jpg', 'width' => 720], ['url' => 'https://i.ytimg.com/vi/x/max.jpg', 'width' => 1280], ['url' => 'https://evil.example/x.jpg', 'width' => 700]]],
            ['id' => '7715596235788307725', 'url' => 'https://www.tiktok.com/@tiktok/video/7715596235788307725', 'title' => 'TikTok', 'timestamp' => 1796427247],
            ['id' => 'bad', 'url' => 'https://example.com/x'],
            'garbage',
        ]], \JSON_THROW_ON_ERROR);

        $listing = ListingParser::ytDlp($json);

        self::assertSame('Some Channel', $listing['title']);
        self::assertCount(3, $listing['posts']);
        self::assertSame('Un titre', $listing['posts'][0]['title']);
        self::assertSame(212, $listing['posts'][0]['duration']);
        self::assertSame('https://i.ytimg.com/vi/x/hq720.jpg', $listing['posts'][0]['thumbnail']);
        self::assertTrue($listing['posts'][0]['downloadable']);
        self::assertSame('2026-12-04T23:34:07+00:00', $listing['posts'][1]['date']);
        self::assertFalse($listing['posts'][2]['downloadable']);
    }

    public function testGalleryDlInstagramPostsAreGrouped(): void
    {
        $file = static fn (string $code, int $num, bool $video = false): array => [3, 'https://scontent.cdninstagram.com/v/'.$code.$num.($video ? '.mp4' : '.jpg'), [
            'post_shortcode' => $code, 'num' => $num, 'description' => 'Légende', 'post_date' => '2026-12-01 10:00:00', 'username' => 'someone', 'fullname' => 'Some One',
            'display_url' => 'https://scontent.cdninstagram.com/v/'.$code.$num.'.jpg', 'extension' => $video ? 'mp4' : 'jpg',
        ]];
        $json = json_encode([[2, ['username' => 'someone']], $file('AAAAAA', 1), $file('AAAAAA', 2, true), $file('BBBBBB', 1), [3, 'https://x/', ['post_shortcode' => '../x']]], \JSON_THROW_ON_ERROR);

        $listing = ListingParser::galleryDl($json, Platform::Instagram);

        self::assertSame('Some One', $listing['title']);
        self::assertCount(2, $listing['posts']);
        self::assertSame(['AAAAAA', 2, 'video', 'https://www.instagram.com/p/AAAAAA/'], [$listing['posts'][0]['id'], $listing['posts'][0]['count'], $listing['posts'][0]['kind'], $listing['posts'][0]['url']]);
        self::assertSame('2026-12-01T10:00:00+00:00', $listing['posts'][0]['date']);
        self::assertSame('https://scontent.cdninstagram.com/v/AAAAAA1.jpg', $listing['posts'][0]['thumbnail']);
        self::assertNull($listing['error']);
    }

    public function testGalleryDlErrorsAndFacebookPhotos(): void
    {
        $error = ListingParser::galleryDl('[[-1, {"error": "AbortExtraction", "message": "HTTP redirect to home page (https://www.instagram.com/)"}]]', Platform::Instagram);
        self::assertSame([], $error['posts']);
        self::assertSame('HTTP redirect to home page (https://www.instagram.com/)', $error['error']);

        $facebook = ListingParser::galleryDl(json_encode([[3, 'https://scontent-cdg4-2.xx.fbcdn.net/v/a.jpg', ['id' => '1745368320968514', 'date' => '2026-12-04 17:01:39', 'caption' => '', 'username' => 'Facebook']]], \JSON_THROW_ON_ERROR), Platform::Facebook);
        self::assertSame('https://www.facebook.com/photo/?fbid=1745368320968514', $facebook['posts'][0]['url']);
        self::assertNull($facebook['posts'][0]['title']);
        self::assertTrue($facebook['posts'][0]['downloadable']);
    }

    public function testThumbnailTokensAreSignedAndScoped(): void
    {
        $signer = new ThumbnailSigner('secret');
        $url = 'https://scontent-cdg4-2.xx.fbcdn.net/v/a.jpg?oh=1&oe=2';
        $token = $signer->sign($url, 1000);

        self::assertSame($url, $signer->verify($token, 1000));
        self::assertNull($signer->verify($token, 1000 + ThumbnailSigner::TTL + 1), 'expiré');
        self::assertNull((new ThumbnailSigner('autre'))->verify($token, 1000), 'autre clé');
        [$expires, , $signature] = explode('.', $token);
        self::assertNull($signer->verify($expires.'.'.rtrim(strtr(base64_encode('https://evil.example/'), '+/', '-_'), '=').'.'.$signature, 1000), 'URL substituée');
        self::assertNull($signer->verify($signer->sign('https://evil.example/x.jpg', 1000), 1000), 'hôte non autorisé');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function thumbnailHosts(): iterable
    {
        yield 'ytimg' => ['https://i.ytimg.com/vi/x/hq720.jpg', true];
        yield 'instagram' => ['https://scontent-cdg4-1.cdninstagram.com/v/x.jpg', true];
        yield 'tiktok' => ['https://p16-common-sign.tiktokcdn-eu.com/x.image', true];
        yield 'http' => ['http://i.ytimg.com/vi/x.jpg', false];
        yield 'port' => ['https://i.ytimg.com:444/vi/x.jpg', false];
        yield 'suffixe piégé' => ['https://cdninstagram.com.evil.example/x.jpg', false];
        yield 'sans point' => ['https://evilytimg.com/x.jpg', false];
        yield 'identifiants' => ['https://user@i.ytimg.com/x.jpg', false];
    }

    #[DataProvider('thumbnailHosts')]
    public function testThumbnailHostsAreAllowListed(string $url, bool $allowed): void
    {
        self::assertSame($allowed, ThumbnailSigner::allowed($url));
    }

    public function testBrowseCommandsNeverExposeTheUrlAsAnOption(): void
    {
        $account = AccountUrl::parse('https://www.youtube.com/@SomeChannel');
        $ytDlp = AccountBrowser::command(Tool::YtDlp, '/bin/yt-dlp', $account, 13, 25, '/w/cookies.txt');
        self::assertSame(['--', 'https://www.youtube.com/@SomeChannel/videos'], \array_slice($ytDlp, -2));
        self::assertContains('all,-generic', $ytDlp);
        self::assertContains('13:25', $ytDlp);
        self::assertContains('/w/cookies.txt', $ytDlp);
        self::assertNotContains('--no-simulate', $ytDlp);

        $galleryDl = AccountBrowser::command(Tool::GalleryDl, '/bin/gallery-dl', AccountUrl::parse('@someone', Platform::Instagram), 1, 13, null);
        self::assertSame(['--', 'https://www.instagram.com/someone/posts/'], \array_slice($galleryDl, -2));
        self::assertContains('1-13', $galleryDl);
        self::assertContains('--dump-json', $galleryDl);
        self::assertNotContains('--cookies', $galleryDl);
    }

    public function testInstagramListingResumesFromAValidatedPosition(): void
    {
        $command = AccountBrowser::listingCommand('/opt/tools/bin/python', AccountUrl::parse('@someone', Platform::Instagram), 'QVFDabc_-123==', 4, 2, '/w/cookies.txt');
        self::assertSame(['/opt/tools/bin/python', '-I', '-c'], \array_slice($command, 0, 3));
        self::assertSame(['https://www.instagram.com/someone/posts/', '/w/cookies.txt', 'QVFDabc_-123==', '4', '2', '12'], \array_slice($command, 4));

        $output = json_encode([[2, ['post_shortcode' => 'ABCDEFG']], [-2, ['cursor' => 'QVFDnext', 'skip' => 3]]], \JSON_THROW_ON_ERROR);
        self::assertSame(['cursor' => 'QVFDnext', 'skip' => 3], ListingParser::nextPosition($output));
        self::assertNull(ListingParser::nextPosition('[[2, {}]]'), 'Pas de position : dernière page.');
        self::assertSame(['cursor' => null, 'skip' => 13], ListingParser::position(['cursor' => null, 'skip' => 13]));
        self::assertNull(ListingParser::position(['cursor' => "--option\nx", 'skip' => 0]));
        self::assertNull(ListingParser::position(['cursor' => 'abc', 'skip' => -1]));
        self::assertNull(ListingParser::position('abc'));
    }
}
