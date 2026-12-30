<?php

use Illuminate\Support\ServiceProvider;

it('documents only publish tags and providers that exist', function () {
    $root = dirname(__DIR__, 2);
    $files = [$root.'/README.md', $root.'/UPGRADING.md', ...glob($root.'/documentation/*.md')];
    $docs = implode("\n", array_map(file_get_contents(...), $files));

    preg_match_all('/vendor:publish --tag="?([\w-]+)"?/', $docs, $tags);
    preg_match_all('/vendor:publish --provider="([^"]+)"/', $docs, $providers);

    expect($tags[1])->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($tags[1]), ServiceProvider::publishableGroups())))->toBe([])
        ->and($providers[1])->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($providers[1]), ServiceProvider::publishableProviders())))->toBe([]);
});
