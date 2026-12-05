<?php

// Steps of a release job that are xe-deploy's own work (see src/Release.php):
//   php bin/step.php bump <project folder> <version>    writes the version into the project's version files

require __DIR__ . '/../vendor/autoload.php';

use XeDeploy\Recipe;

[$cmd, $root, $version] = array_pad(array_slice($argv, 1), 3, '');
if ($cmd !== 'bump' || !is_dir($root))
{
    fwrite(STDERR, "Usage: php bin/step.php bump <project folder> <version>\n");
    exit(2);
}
try
{
    $files = Recipe::Write($root, Recipe::For($root), $version);
    echo "$version in " . implode(', ', $files) . "\n";
}
catch (\Throwable $e)
{
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
