<?php

declare(strict_types=1);

// Prepended to every PHP process in the test container when COVERAGE=1 (see tests/docker/setup).
// Writes raw pcov data per process; tests/coverage/clover.php turns it into a Clover report.

\pcov\start();
register_shutdown_function(static function (): void {
    \pcov\stop();
    $data = [];
    foreach (\pcov\collect(\pcov\all) as $file => $lines) {
        // The test archive contains the same line numbers as the checkout.
        $path = preg_replace('#^phar://.+\.phar/src/#', '/mw-cli/src/', $file);
        if (preg_match('#^/mw-cli/(src/|bin/mw$)#', $path)) {
            $data[$path] = $lines;
        }
    }
    if ($data) {
        file_put_contents(
            '/mw-cli/build/coverage/' . uniqid('', true) . '.json',
            json_encode($data)
        );
    }
});
