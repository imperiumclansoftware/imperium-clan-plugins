<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Download;

use App\I18n\Translator;

/**
 * Échec d'un outil : message source (français) pour le membre, détail technique pour les gestionnaires.
 * « final » : inutile d'essayer l'outil suivant (annulation, délai, fichier trop gros…).
 */
final readonly class ToolFailure
{
    public function __construct(
        public string $message,
        public ?string $detail = null,
        public bool $final = false,
        /** Plus la valeur est haute, plus l'échec renseigne le membre (connexion requise > lien non pris en charge > générique). */
        public int $weight = 0,
    ) {
    }

    /** Garde, entre deux outils essayés, l'échec le plus parlant. */
    public function mostUseful(self $other): self
    {
        return $other->weight > $this->weight ? $other : $this;
    }

    public static function fromOutput(string $output, bool $partial = false): self
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output)), static fn (string $l): bool => '' !== $l && !str_starts_with($l, CommandBuilder::PROGRESS_PREFIX)));
        $errors = array_values(array_filter($lines, static fn (string $l): bool => 1 === preg_match('/error|erreur|warning|\[\w+\]\[error\]/i', $l)));
        $detail = implode("\n", \array_slice([] === $errors ? $lines : $errors, -6));
        $detail = '' === $detail ? null : self::redact($detail);
        $text = strtolower($output);

        return match (true) {
            str_contains($text, 'larger than max-filesize') || str_contains($text, 'file size') && str_contains($text, 'exceed') => new self(Translator::mark('Fichier trop volumineux pour ce serveur.'), $detail, true),
            str_contains($text, 'does not pass filter') => new self(Translator::mark('Vidéo trop longue pour ce serveur.'), $detail, true),
            str_contains($text, 'drm') => new self(Translator::mark('Contenu protégé (DRM) : téléchargement impossible.'), $detail, true),
            str_contains($text, 'unsupported url') => new self(Translator::mark('Lien non pris en charge.'), $detail, weight: 1),
            1 === preg_match('/login|log in|sign in|redirect to (?:the )?home ?page|cookies|401|403|private|not available|unavailable|age.?restricted|confirm your age|rate.?limit|429/', $text) => new self(Translator::mark('Contenu privé, indisponible ou réservé aux comptes connectés. Si l’administrateur a renseigné les cookies de la plateforme, ils ont peut-être expiré.'), $detail, weight: 3),
            str_contains($text, 'no video') || str_contains($text, 'no media') => new self(Translator::mark('Aucun média trouvé dans cette publication.'), $detail, weight: 2),
            $partial => new self(Translator::mark('Téléchargement incomplet.'), $detail, weight: 1),
            default => new self(Translator::mark('Téléchargement impossible.'), $detail),
        };
    }

    /** Retire des sorties tout ce qui ressemble à un cookie ou à un jeton. */
    private static function redact(string $text): string
    {
        return preg_replace('/(sessionid|csrftoken|c_user|xs|sid|token|cookie)[=:]\s*\S+/i', '$1=[masqué]', $text) ?? '';
    }
}
