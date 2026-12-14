<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Browse;

use Plugin\Imperium\Downloader\Platform\MediaUrl;
use Plugin\Imperium\Downloader\Platform\Platform;

/**
 * Lit la sortie JSON des outils (yt-dlp --flat-playlist -J, gallery-dl -j) et la réduit à une liste de publications.
 * Seuls les champs utiles sont gardés ; le lien de chaque publication repasse par MediaUrl (sinon : non téléchargeable).
 *
 * @phpstan-type Post array{id: string, url: string, title: string|null, date: string|null, kind: 'video'|'image', count: int, duration: int|null, thumbnail: string|null, downloadable: bool}
 * @phpstan-type Listing array{title: string|null, posts: list<Post>, error: string|null}
 */
final class ListingParser
{
    private const int MAX_TITLE = 300;

    /** @return Listing */
    public static function ytDlp(string $json): array
    {
        $data = json_decode($json, true, 64);
        if (!\is_array($data)) {
            return ['title' => null, 'posts' => [], 'error' => null];
        }
        $posts = [];
        foreach (\is_array($data['entries'] ?? null) ? $data['entries'] : [] as $entry) {
            if (!\is_array($entry) || !\is_string($entry['url'] ?? null) || !\is_string($entry['id'] ?? null)) {
                continue;
            }
            $timestamp = $entry['timestamp'] ?? null;
            $duration = $entry['duration'] ?? null;
            $posts[] = self::post(
                $entry['id'],
                $entry['url'],
                self::text($entry['title'] ?? $entry['description'] ?? null),
                \is_int($timestamp) ? gmdate(\DATE_ATOM, $timestamp) : null,
                'video',
                1,
                \is_int($duration) || \is_float($duration) ? (int) round($duration) : null,
                self::thumbnail($entry['thumbnails'] ?? null),
            );
        }

        return ['title' => self::text($data['channel'] ?? $data['uploader'] ?? $data['title'] ?? null), 'posts' => $posts, 'error' => null];
    }

    /** @return Listing */
    public static function galleryDl(string $json, Platform $platform): array
    {
        $messages = json_decode($json, true, 64);
        if (!\is_array($messages)) {
            return ['title' => null, 'posts' => [], 'error' => null];
        }
        /** @var array<string, Post> $posts */
        $posts = [];
        $title = null;
        $error = null;
        foreach ($messages as $message) {
            if (!\is_array($message) || !\is_int($message[0] ?? null)) {
                continue;
            }
            $meta = end($message);
            $meta = \is_array($meta) ? $meta : [];
            if (-1 === $message[0]) {
                $error = self::text($meta['message'] ?? $meta['error'] ?? null);
                continue;
            }
            // 3 : fichier (lien, métadonnées).
            if (3 !== $message[0] || !\is_string($message[1] ?? null)) {
                continue;
            }
            $file = $message[1];
            $post = match ($platform) {
                Platform::Instagram => self::instagram($meta, $file),
                Platform::Facebook => self::facebook($meta, $file),
                default => null,
            };
            if (null === $post) {
                continue;
            }
            $title ??= self::text($meta['fullname'] ?? $meta['username'] ?? null);
            if (isset($posts[$post['id']])) {
                ++$posts[$post['id']]['count'];
                if ('video' === $post['kind']) {
                    $posts[$post['id']]['kind'] = 'video';
                }
                continue;
            }
            $posts[$post['id']] = $post;
        }

        return ['title' => $title, 'posts' => array_values($posts), 'error' => [] === $posts ? $error : null];
    }

    /**
     * Position de la publication suivante, ajoutée par le script de parcours d'Instagram ([-2, {cursor, skip}]).
     *
     * @return array{cursor: string|null, skip: int}|null
     */
    public static function nextPosition(string $json): ?array
    {
        $messages = json_decode($json, true, 64);
        foreach (\is_array($messages) ? $messages : [] as $message) {
            if (\is_array($message) && -2 === ($message[0] ?? null)) {
                return self::position($message[1] ?? null);
            }
        }

        return null;
    }

    /**
     * Curseur opaque de l'API (caractères sûrs, longueur bornée) et décalage dans la page qu'il ouvre.
     *
     * @return array{cursor: string|null, skip: int}|null
     */
    public static function position(mixed $value): ?array
    {
        if (!\is_array($value) || !\is_int($value['skip'] ?? null) || $value['skip'] < 0 || $value['skip'] > 1000) {
            return null;
        }
        $cursor = $value['cursor'] ?? null;
        if (null !== $cursor && (!\is_string($cursor) || 1 !== preg_match('/^[A-Za-z0-9_=:.|-]{1,1024}$/', $cursor))) {
            return null;
        }

        return ['cursor' => $cursor, 'skip' => $value['skip']];
    }

    /**
     * @param array<mixed> $meta
     *
     * @return Post|null
     */
    private static function instagram(array $meta, string $file): ?array
    {
        $code = $meta['post_shortcode'] ?? $meta['shortcode'] ?? null;
        if (!\is_string($code) || 1 !== preg_match('/^[A-Za-z0-9_-]{5,64}$/', $code)) {
            return null;
        }
        $video = \is_string($meta['video_url'] ?? null) || 'mp4' === ($meta['extension'] ?? null);
        $display = $meta['display_url'] ?? null;

        return self::post(
            $code,
            'https://www.instagram.com/p/'.$code.'/',
            self::text($meta['description'] ?? null),
            self::date($meta['post_date'] ?? $meta['date'] ?? null),
            $video ? 'video' : 'image',
            1,
            null,
            \is_string($display) ? $display : ($video ? null : $file),
        );
    }

    /**
     * @param array<mixed> $meta
     *
     * @return Post|null
     */
    private static function facebook(array $meta, string $file): ?array
    {
        $id = $meta['id'] ?? null;
        $id = \is_int($id) ? (string) $id : $id;
        if (!\is_string($id) || 1 !== preg_match('/^\d{1,25}$/', $id)) {
            return null;
        }

        return self::post(
            $id,
            'https://www.facebook.com/photo/?fbid='.$id,
            self::text($meta['caption'] ?? null),
            self::date($meta['date'] ?? null),
            'image',
            1,
            null,
            $file,
        );
    }

    /** @return Post */
    private static function post(string $id, string $url, ?string $title, ?string $date, string $kind, int $count, ?int $duration, ?string $thumbnail): array
    {
        try {
            $url = MediaUrl::parse($url)->url;
            $downloadable = true;
        } catch (\InvalidArgumentException) {
            $downloadable = false;
        }

        return [
            'id' => mb_substr($id, 0, 64),
            'url' => $url,
            'title' => $title,
            'date' => $date,
            'kind' => 'video' === $kind ? 'video' : 'image',
            'count' => $count,
            'duration' => $duration,
            'thumbnail' => null !== $thumbnail && ThumbnailSigner::allowed($thumbnail) ? $thumbnail : null,
            'downloadable' => $downloadable,
        ];
    }

    /** Vignette d'environ 720 px de large au plus (la dernière est souvent la plus grande). */
    private static function thumbnail(mixed $thumbnails): ?string
    {
        if (!\is_array($thumbnails)) {
            return null;
        }
        $best = null;
        $bestWidth = -1;
        foreach ($thumbnails as $thumbnail) {
            if (!\is_array($thumbnail) || !\is_string($thumbnail['url'] ?? null) || !ThumbnailSigner::allowed($thumbnail['url'])) {
                continue;
            }
            $width = \is_int($thumbnail['width'] ?? null) ? $thumbnail['width'] : 0;
            if (null === $best || ($width <= 720 && $width > $bestWidth) || ($bestWidth > 720 && $width < $bestWidth)) {
                $best = $thumbnail['url'];
                $bestWidth = $width;
            }
        }

        return $best;
    }

    private static function text(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return '' === $value ? null : mb_substr($value, 0, self::MAX_TITLE);
    }

    private static function date(mixed $value): ?string
    {
        if (!\is_string($value) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', str_replace('T', ' ', $value), new \DateTimeZone('UTC'));

        return false === $date ? null : $date->format(\DATE_ATOM);
    }
}
