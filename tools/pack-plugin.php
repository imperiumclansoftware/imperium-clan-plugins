<?php

declare(strict_types=1);

/*
 * Empaquette un plugin Imperium Clan Central au format attendu par le market (sans le signer :
 * c'est le market qui signe à la publication). PHP 8.4 + extension zip, aucune autre dépendance.
 *
 *   php pack-plugin.php <dossier du plugin> [build Angular du remote] [-o archive.zip] [--lock composer.lock] [--lock package-lock.json]
 *
 * --lock : fichiers de dépendances joints pour l'analyse CVE du market (OSV.dev) ; placés à la racine de
 * l'archive, ils sont retirés par le market avant diffusion. Sans eux, les dépendances ne sont pas vérifiées.
 *
 * Le dossier du plugin contient plugin.json, backend/ et éventuellement README.md, LICENSE, docs/*.md, i18n/*.json.
 * Le build Angular est le dossier de sortie du remote (ex. dist/mon-plugin/browser) : seuls les fichiers
 * du remote sont repris (pas d'index.html, de favicon, ni des scripts du mode autonome).
 */

$locks = [];
$argv = array_values($argv);
for ($i = 1; $i < count($argv); ++$i) {
    if ('--lock' === $argv[$i]) {
        $locks[] = $argv[$i + 1] ?? '';
        array_splice($argv, $i, 2);
        --$i;
    }
}
foreach ($locks as $lock) {
    if (!in_array(basename($lock), ['composer.lock', 'package-lock.json'], true) || !is_file($lock)) {
        fwrite(STDERR, "--lock : composer.lock ou package-lock.json existant attendu ($lock).\n");
        exit(1);
    }
}
$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => '-o' !== $a));
$outIndex = array_search('-o', $argv, true);
$out = false !== $outIndex ? ($argv[$outIndex + 1] ?? null) : null;
if (false !== $outIndex) {
    $args = array_values(array_diff($args, [$out]));
}
if ([] === $args) {
    fwrite(STDERR, "Usage : php pack-plugin.php <dossier du plugin> [build Angular du remote] [-o archive.zip]\n");
    exit(1);
}

$source = rtrim($args[0], '/');
$frontend = isset($args[1]) ? rtrim($args[1], '/') : null;
$manifest = json_decode((string) file_get_contents($source.'/plugin.json'), true, 16, JSON_THROW_ON_ERROR);
$out ??= $manifest['id'].'-'.$manifest['version'].'.zip';
if (file_exists($out)) {
    fwrite(STDERR, "$out existe déjà.\n");
    exit(1);
}

$zip = new ZipArchive();
$zip->open($out, ZipArchive::CREATE | ZipArchive::EXCL);
$add = static function (string $dir, string $prefix, callable $accept) use ($zip): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $relative = $prefix.str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
        if ($file->isFile() && !$file->isLink() && !preg_match('#(^|/)\.#', $relative) && $accept($relative)) {
            $zip->addFile($file->getPathname(), $relative);
        }
    }
};
foreach (['plugin.json', 'README.md', 'LICENSE'] as $root) {
    if (is_file($source.'/'.$root)) {
        $zip->addFile($source.'/'.$root, $root);
    }
}
if (is_dir($source.'/backend')) {
    $add($source.'/backend', 'backend/', static fn (string $p): bool => (bool) preg_match('#^backend/(src|migrations)/.+\.(php|yaml)$|^backend/[^/]+\.(yaml|json|md)$#', $p));
}
if (is_dir($source.'/docs')) {
    // Documentation technique (Markdown), affichée aux administrateurs de chaque instance.
    $add($source.'/docs', 'docs/', static fn (string $p): bool => (bool) preg_match('#^docs/[a-z0-9][a-z0-9-]*\.md$#', $p));
}
if (is_dir($source.'/i18n')) {
    // Chaînes traduisibles (sources.json, extraites par tools/i18n/extract.mjs) et traductions livrées.
    $add($source.'/i18n', 'i18n/', static fn (string $p): bool => (bool) preg_match('#^i18n/(sources|[a-z]{2,3}(-[A-Z]{2})?)\.json$#', $p));
}
if (null !== $frontend) {
    $add($frontend, 'frontend/', static fn (string $p): bool => (bool) preg_match('/\.(js|mjs|json|css|svg|png|webp|jpg|woff2|txt)$/', $p)
        && !preg_match('#^frontend/(main|polyfills)-[^/]+\.js$#', $p));
}
foreach ($locks as $lock) {
    $zip->addFile($lock, basename($lock));
}
$count = $zip->numFiles;
$zip->close();

printf("%s : %d fichiers, %d octets. Publication : bin/console market:publish %s\n", $out, $count, filesize($out), $out);
