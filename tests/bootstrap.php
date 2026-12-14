<?php

declare(strict_types=1);

// Tests des plugins : ils s'exécutent avec les dépendances du cœur d'Imperium Clan Central (classes App\…,
// Symfony, Doctrine), préparé par tools/core.sh --php dans .core/ ou désigné par ICC_CORE_DIR.
$core = getenv('ICC_CORE_DIR') ?: dirname(__DIR__).'/.core';
$autoload = $core.'/backend/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Cœur introuvable ($autoload) : lancez tools/core.sh --php (ou définissez ICC_CORE_DIR).\n");
    exit(1);
}
require $autoload;
