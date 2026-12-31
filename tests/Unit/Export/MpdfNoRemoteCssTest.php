<?php

declare(strict_types=1);

use Mk\Director\Export\Pdf\MpdfGenerator;
use Mk\Director\Tests\MkLaravelTestCase;

uses(MkLaravelTestCase::class);

/**
 * mPDF 8.3 looked for `@import url(...)` in the whole HTML, cell text included, and requested
 * that address while building the PDF (GHSA-h3fj-fhg5-f7x3). Escaping the text did not stop it.
 *
 * The listener runs in another process and closes each connection at once: mPDF has no limit on
 * how long it waits for an answer, so a silent one would hang the test instead of failing it.
 */
it('does not request an address written in the text of a cell', function (string $text) {
    $server = proc_open([PHP_BINARY, '-r', <<<'PHP'
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($s, false), "\n";
        while ($c = @stream_socket_accept($s, 30)) { echo "hit\n"; fclose($c); }
        PHP], [1 => ['pipe', 'w']], $pipes);
    $url = 'http://'.trim((string) fgets($pipes[1])).'/x.css';

    try {
        $pdf = (new MpdfGenerator)->render(
            '<table><tr><td>'.e(str_replace('URL', $url, $text)).'</td></tr></table>'
        );
        stream_set_blocking($pipes[1], false);
        $hits = stream_get_contents($pipes[1]);
    } finally {
        proc_terminate($server);
        proc_close($server);
    }

    expect($pdf)->toStartWith('%PDF')
        ->and($hits)->toBe('');
})->with([
    'url()' => ['x @import url(URL); y'],
    'quoted' => ['x @import "URL"; y'],
    'media query' => ['x @import url(URL) print; y'],
]);
