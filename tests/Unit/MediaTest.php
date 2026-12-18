<?php

declare(strict_types=1);

namespace Imperium\Plugins\Tests\Unit;

use App\Plugin\Manifest\PluginManifest;
use PHPUnit\Framework\TestCase;
use Plugin\Imperium\Media\Entity\MediaItem;
use Plugin\Imperium\Media\Service\MediaImporter;

/** Plugin de fonctionnalité imperium.media : fiches locales de films et de séries importées depuis TMDB. */
final class MediaTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        spl_autoload_register(static function (string $class): void {
            foreach (['Plugin\\Imperium\\Tmdb\\' => 'imperium-tmdb', 'Plugin\\Imperium\\Media\\' => 'imperium-media'] as $prefix => $dir) {
                if (str_starts_with($class, $prefix)) {
                    require_once \dirname(__DIR__, 2).'/plugins/'.$dir.'/backend/src/'.str_replace('\\', '/', substr($class, \strlen($prefix))).'.php';
                }
            }
        });
    }

    public function testManifestRequiresTmdb(): void
    {
        $root = \dirname(__DIR__, 2).'/plugins';
        $media = PluginManifest::fromFile($root.'/imperium-media/plugin.json');
        $tmdb = PluginManifest::fromFile($root.'/imperium-tmdb/plugin.json');

        self::assertSame(['imperium.tmdb' => '^1.3'], $media->dependencies);
        self::assertTrue(\Composer\Semver\Semver::satisfies($tmdb->version, $media->dependencies['imperium.tmdb']));
        self::assertSame(['view', 'edit'], array_map(static fn (\App\Plugin\Manifest\PluginPermission $p): string => $p->code, $media->permissions));
    }

    public function testMovieValuesAreReducedAndValidated(): void
    {
        $values = MediaImporter::values(MediaItem::MOVIE, [
            'title' => 'La Môme', 'original_title' => 'La Môme', 'tagline' => "Accroche\x07", 'overview' => "Ligne 1\nLigne 2",
            'release_date' => '2007-02-14', 'runtime' => 140, 'status' => 'Released', 'vote_average' => 7.46, 'imdb_id' => 'tt0450188',
            'genres' => [['name' => 'Drame'], ['name' => 'Musique'], ['name' => 'Drame']],
            'production_countries' => [['iso_3166_1' => 'FR', 'name' => 'France']],
            'credits' => [
                'cast' => [
                    ['id' => 8293, 'name' => 'Marion Cotillard', 'character' => 'Édith Piaf', 'profile_path' => '/pYtSxLGL8D5mVQzYp1uZt5yP6xT.jpg'],
                    ['id' => 1, 'name' => '', 'character' => 'Vide'],
                    ['id' => 2, 'name' => 'Chemin piégé', 'profile_path' => 'javascript:alert(1)'],
                ],
                'crew' => [
                    ['id' => 69, 'name' => 'Olivier Dahan', 'job' => 'Director', 'department' => 'Directing'],
                    ['id' => 69, 'name' => 'Olivier Dahan', 'job' => 'Director', 'department' => 'Directing'],
                    ['id' => 70, 'name' => 'Isabelle Sobelman', 'job' => 'Screenplay', 'department' => 'Writing'],
                    ['id' => 71, 'name' => 'Chef électro', 'job' => 'Gaffer', 'department' => 'Lighting'],
                    ['id' => 72, 'name' => 'Sans poste'],
                ],
            ],
            'videos' => ['results' => [
                ['site' => 'YouTube', 'key' => 'abcDEF12345', 'type' => 'Teaser', 'name' => 'Teaser', 'official' => false, 'iso_639_1' => 'fr', 'published_at' => '2006-10-01T10:00:00.000Z'],
                ['site' => 'YouTube', 'key' => 'zzzZZZ99999', 'type' => 'Trailer', 'name' => 'Bande-annonce', 'official' => true, 'iso_639_1' => 'fr', 'published_at' => '2006-12-01T10:00:00.000Z'],
                ['site' => 'Dailymotion', 'key' => 'x7abc', 'type' => 'Trailer', 'name' => 'Autre site'],
                ['site' => 'YouTube', 'key' => '"><script>', 'type' => 'Trailer', 'name' => 'Clé piégée'],
            ]],
        ]);

        self::assertSame('La Môme', $values['title']);
        self::assertSame('Accroche', $values['tagline']);
        self::assertSame("Ligne 1\nLigne 2", $values['overview']);
        self::assertSame(140, $values['runtime']);
        self::assertSame(7.5, $values['vote']);
        self::assertSame('tt0450188', $values['imdbId']);
        self::assertSame(['Drame', 'Musique'], $values['genres']);
        self::assertSame(['France'], $values['countries']);
        self::assertNull($values['seasons']);
        self::assertSame([
            ['name' => 'Olivier Dahan', 'tmdbId' => 69, 'job' => 'Director', 'department' => 'Directing', 'profilePath' => null, 'episodes' => null],
            ['name' => 'Isabelle Sobelman', 'tmdbId' => 70, 'job' => 'Screenplay', 'department' => 'Writing', 'profilePath' => null, 'episodes' => null],
            ['name' => 'Chef électro', 'tmdbId' => 71, 'job' => 'Gaffer', 'department' => 'Lighting', 'profilePath' => null, 'episodes' => null],
        ], $values['crew'], 'équipe complète, doublons et entrées sans poste écartés');
        self::assertSame([
            ['name' => 'Marion Cotillard', 'tmdbId' => 8293, 'character' => 'Édith Piaf', 'profilePath' => '/pYtSxLGL8D5mVQzYp1uZt5yP6xT.jpg', 'episodes' => null],
            ['name' => 'Chemin piégé', 'tmdbId' => 2, 'character' => '', 'profilePath' => null, 'episodes' => null],
        ], $values['cast'], 'sans nom écarté, chemin d’image non conforme retiré');
        $videos = $values['videos'];
        self::assertIsArray($videos);
        self::assertSame(['zzzZZZ99999', 'abcDEF12345'], array_column($videos, 'key'), 'YouTube / Vimeo seulement, clés vérifiées, bande-annonce officielle d’abord');
        self::assertIsArray($videos[0]);
        self::assertSame('2006-12-01', $videos[0]['publishedAt']);
    }

    public function testSeriesValuesUseTheirOwnFields(): void
    {
        $values = MediaImporter::values(MediaItem::TV, [
            'name' => 'Dix pour cent', 'original_name' => 'Dix pour cent', 'first_air_date' => '2015-10-14', 'last_air_date' => '2020-11-18',
            'episode_run_time' => [52], 'number_of_seasons' => 4, 'number_of_episodes' => 24, 'networks' => [['name' => 'France 2']],
            'created_by' => [['id' => 5, 'name' => 'Fanny Herrero']], 'external_ids' => ['imdb_id' => 'tt4277922'],
        ], [ // aggregate_credits : toutes les saisons
            'cast' => [['id' => 9, 'name' => 'Camille Cottin', 'profile_path' => null, 'total_episode_count' => 24, 'roles' => [['character' => 'Andréa Martel', 'episode_count' => 24], ['character' => 'Andréa Martel', 'episode_count' => 1]]]],
            'crew' => [['id' => 5, 'name' => 'Fanny Herrero', 'department' => 'Writing', 'jobs' => [['job' => 'Writer', 'episode_count' => 12], ['job' => 'Creator', 'episode_count' => 24]]]],
        ]);

        self::assertSame('Dix pour cent', $values['title']);
        self::assertSame('2020-11-18', $values['endDate']);
        self::assertSame(52, $values['runtime']);
        self::assertSame(4, $values['seasons']);
        self::assertSame(['France 2'], $values['companies']);
        self::assertSame([
            ['name' => 'Fanny Herrero', 'tmdbId' => 5, 'job' => 'Creator', 'department' => 'Writing', 'profilePath' => null, 'episodes' => null],
            ['name' => 'Fanny Herrero', 'tmdbId' => 5, 'job' => 'Writer', 'department' => 'Writing', 'profilePath' => null, 'episodes' => 12],
        ], $values['crew'], 'créatrice une seule fois, puis un poste par entrée de « jobs »');
        self::assertSame([['name' => 'Camille Cottin', 'tmdbId' => 9, 'character' => 'Andréa Martel', 'profilePath' => null, 'episodes' => 24]], $values['cast']);
        self::assertSame('tt4277922', $values['imdbId']);
    }

    public function testEditedFieldsSurviveRefreshes(): void
    {
        $item = new MediaItem(MediaItem::MOVIE, 'La Môme', null);
        $item->sync(['title' => 'La Môme', 'overview' => 'TMDB', 'runtime' => 140, 'cast' => [['name' => 'Marion Cotillard', 'tmdbId' => 8293, 'character' => 'Piaf', 'profilePath' => null], 'x']]);
        $item->edit(['overview' => 'Résumé maison', 'runtime' => 140]);

        self::assertSame(['overview'], $item->getLockedFields());
        $item->sync(['overview' => 'TMDB 2', 'runtime' => 141]);
        self::assertSame('Résumé maison', $item->getOverview());
        self::assertSame(141, $item->getRuntime());
        self::assertCount(1, $item->getCast(), 'entrées de distribution invalides écartées');
        self::assertSame('la môme', $item->getSortTitle());
    }

    public function testImagesAreSelectedByTypeAndLimited(): void
    {
        $backdrops = array_map(static fn (int $i): array => ['file_path' => '/backdrop'.str_pad((string) $i, 3, '0', \STR_PAD_LEFT).'.jpg', 'iso_639_1' => null], range(1, 40));
        $list = MediaImporter::imageList([
            'backdrops' => $backdrops,
            'posters' => [['file_path' => '/posterFR1.jpg', 'iso_639_1' => 'fr'], ['file_path' => '../../etc/passwd'], ['file_path' => '/vector01.svg']],
            'logos' => [['file_path' => '/logoEN01.png', 'iso_639_1' => 'en']],
        ]);

        self::assertCount(30 + 1 + 1, $list, '30 images de fond au plus, chemins non conformes écartés');
        self::assertSame(['type' => 'poster', 'path' => '/posterFR1.jpg', 'language' => 'fr'], $list[30]);
        self::assertSame(['type' => 'logo', 'path' => '/logoEN01.png', 'language' => 'en'], $list[31]);
    }

    public function testTheSameTmdbFileIsSelectedOnlyOnce(): void
    {
        $list = MediaImporter::imageList([
            'backdrops' => [['file_path' => '/same01.jpg'], ['file_path' => '/same01.jpg']],
            'posters' => [['file_path' => '/same01.jpg', 'iso_639_1' => 'fr'], ['file_path' => '/poster01.jpg']],
            'logos' => [['file_path' => '/poster01.jpg']],
        ]);

        self::assertSame(['/same01.jpg', '/poster01.jpg'], array_column($list, 'path'), 'contrainte unique (fiche, chemin TMDB)');
        self::assertSame(['backdrop', 'poster'], array_column($list, 'type'));
    }
}
