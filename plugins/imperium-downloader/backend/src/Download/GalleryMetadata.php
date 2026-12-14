<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

/** Titre et auteur lus dans le info.json écrit par gallery-dl (au mieux : les champs varient selon la plateforme). */
final class GalleryMetadata
{
    /** @return array{title?: string, author?: string} */
    public static function read(string $dir): array
    {
        $file = $dir.'/info.json';
        if (!is_file($file) || filesize($file) > 2_000_000) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        @unlink($file);
        if (!\is_array($data)) {
            return [];
        }

        $info = [];
        foreach (['description', 'title', 'content', 'desc', 'message'] as $key) {
            if (\is_string($data[$key] ?? null) && '' !== trim($data[$key])) {
                $line = trim((string) strtok(trim($data[$key]), "\n"));
                $info['title'] = mb_strlen($line) > 120 ? mb_substr($line, 0, 119).'…' : $line;
                break;
            }
        }
        foreach (['username', 'fullname', 'owner', 'author', 'user'] as $key) {
            $value = $data[$key] ?? null;
            if (\is_array($value)) {
                $value = $value['name'] ?? $value['username'] ?? $value['uniqueId'] ?? null;
            }
            if (\is_string($value) && '' !== trim($value)) {
                $info['author'] = trim($value);
                break;
            }
        }

        return $info;
    }
}
