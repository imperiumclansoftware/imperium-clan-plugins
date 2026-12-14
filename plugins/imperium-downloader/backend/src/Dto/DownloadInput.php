<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Dto;

use Plugin\Imperium\Downloader\Platform\Mode;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class DownloadInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 2048)]
        public string $url = '',
        #[Assert\Choice(callback: [self::class, 'modes'])]
        public string $mode = 'media',
    ) {
    }

    /** @return list<string> */
    public static function modes(): array
    {
        return array_map(static fn (Mode $m): string => $m->value, Mode::cases());
    }
}
