<?php

declare(strict_types=1);

// Builds an executable build/mw.phar (or the path given as argv[1]) using PHP's built-in Phar.
// Run with: php -d phar.readonly=0 tools/build-phar.php [output.phar]

$root = dirname(__DIR__);
$output = $argv[1] ?? "$root/build/mw.phar";
$outDir = dirname($output);
if (!is_dir($outDir) && !mkdir($outDir, 0755, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Error: Can't create directory '$outDir'.\n");
    exit(1);
}
if (is_file($output)) {
    unlink($output);
}

$phar = new Phar($output, 0, 'mw.phar');
$phar->startBuffering();

$entry = (string) file_get_contents("$root/bin/mw");
// Strip the shebang line so requiring bin/mw from the stub does not echo it to STDOUT.
$entry = preg_replace('/^#![^\r\n]*\r?\n/', '', $entry) ?? $entry;
$phar->addFromString('bin/mw', $entry);

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator("$root/src", FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    /** @var SplFileInfo $file */
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $local = 'src/' . str_replace('\\', '/', substr($file->getPathname(), strlen("$root/src/")));
    $phar->addFile($file->getPathname(), $local);
}

$stub = "#!/usr/bin/env php\n<?php\n"
    . "Phar::mapPhar('mw.phar');\n"
    . "require 'phar://mw.phar/bin/mw';\n"
    . "__HALT_COMPILER();\n";
$phar->setStub($stub);
$phar->stopBuffering();
chmod($output, 0755);

echo "Built $output\n";
