<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Browse;

/** Parcours impossible : message source (français, marqué) pour le membre, détail technique pour les gestionnaires. */
final class BrowseException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message);
    }
}
