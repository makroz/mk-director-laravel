<?php

declare(strict_types=1);

use Mk\Director\Help\MkHelpContentException;
use Mk\Director\Help\MkHelpParser;
use Mk\Director\Tests\TestCase;

/**
 * The audiences (the top folders of the manuals) come from `mk_director.help.audiences`; without that key they are the
 * package's default three, so an app that never set it keeps working.
 */
uses(TestCase::class);

function audienceFile(string $relative, string $audience): array
{
    $root = sys_get_temp_dir().'/mk-help-audiences-'.bin2hex(random_bytes(4));
    $file = $root.'/'.$relative;
    mkdir(dirname($file), 0777, true);
    file_put_contents($file, "---\ntitle: X\naudience: {$audience}\n---\nx\n");

    return [$root, $file];
}

test('reads the audiences from the config', function () {
    config()->set('mk_director.help.audiences', ['platform', 'customer']);
    [$root, $file] = audienceFile('customer/x.md', 'customer');

    expect((new MkHelpParser)->parse($root, $file)->audience)->toBe('customer');
});

test('rejects an audience the config does not list', function () {
    config()->set('mk_director.help.audiences', ['platform', 'customer']);
    [$root, $file] = audienceFile('admin/x.md', 'admin');

    (new MkHelpParser)->parse($root, $file);
})->throws(MkHelpContentException::class, '`audience` tiene que ser una de platform, customer');

test('falls back to the default three without the key', function () {
    config()->set('mk_director.help', []);
    [$root, $file] = audienceFile('member/x.md', 'member');

    expect((new MkHelpParser)->parse($root, $file)->audience)->toBe('member');
});
