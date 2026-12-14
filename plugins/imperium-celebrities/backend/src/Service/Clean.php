<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Service;

/** Nettoyage des valeurs reçues des sources externes ou des membres : texte borné, dates, URL, identifiants. */
final class Clean
{
    public const string DATE_PATTERN = '/^\d{4}(?:-\d{2}(?:-\d{2})?)?$/';
    public const string HANDLE_PATTERN = '/^[\p{L}\p{N}._@\-]{1,100}$/u';

    /** Texte borné, sans caractères de contrôle (sauf sauts de ligne si $multiline) ; null si vide. */
    public static function text(mixed $value, int $max, bool $multiline = false): ?string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = trim((string) preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $value));

        return '' === $value ? null : mb_substr($value, 0, $max);
    }

    /** Date complète (AAAA-MM-JJ) ou partielle (AAAA-MM, AAAA). */
    public static function date(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match(self::DATE_PATTERN, $value) ? $value : null;
    }

    /** URL http(s) sans identifiants ; null sinon. */
    public static function url(mixed $value, int $max = 300): ?string
    {
        if (!\is_string($value) || \strlen($value) > $max || false === filter_var($value, \FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($value);

        return \is_array($parts) && \in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && !isset($parts['user']) && !isset($parts['pass']) ? $value : null;
    }

    /**
     * Liste de textes bornée et dédoublonnée.
     *
     * @return list<string>
     */
    public static function list(mixed $values, int $count, int $max): array
    {
        $out = [];
        foreach (\is_array($values) ? $values : [] as $value) {
            $value = self::text($value, $max);
            if (null !== $value && !\in_array($value, $out, true)) {
                $out[] = $value;
            }
            if (\count($out) >= $count) {
                break;
            }
        }

        return $out;
    }
}
