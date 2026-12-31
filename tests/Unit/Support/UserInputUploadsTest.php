<?php

use Illuminate\Http\UploadedFile;
use Statikbe\FilamentSolaris\Support\UserInputUploads;

it('drops an upload, and a list of only uploads, with their key', function () {
    expect(UserInputUploads::without([
        'cover' => UploadedFile::fake()->create('cover.pdf'),
        'documents' => ['uuid-1' => UploadedFile::fake()->create('a.pdf'), 'uuid-2' => UploadedFile::fake()->create('b.pdf')],
        'tone' => 'formal',
    ]))->toBe(['tone' => 'formal']);
});

it('drops nested uploads and every level that ends up empty because of it', function () {
    expect(UserInputUploads::without([
        'only_files' => ['invoice' => ['scan' => [UploadedFile::fake()->create('a.pdf')]]],
        'items' => [
            ['title' => 'First', 'photo' => UploadedFile::fake()->create('a.png')],
            ['photo' => UploadedFile::fake()->create('b.png')],
            ['title' => 'Third', 'photo' => null],
        ],
    ]))->toBe([
        'items' => [['title' => 'First'], ['title' => 'Third', 'photo' => null]],
    ]);
});

it('keeps the stored paths of a mixed list, as a list', function () {
    expect(UserInputUploads::without([
        'documents' => [UploadedFile::fake()->create('a.pdf'), 'documents/b.pdf'],
        'keyed' => ['uuid-1' => UploadedFile::fake()->create('a.pdf'), 'uuid-2' => 'documents/b.pdf'],
    ]))->toBe([
        'documents' => ['documents/b.pdf'],
        'keyed' => ['uuid-2' => 'documents/b.pdf'],
    ]);
});

it('leaves everything else exactly as it was', function () {
    $input = [
        'zero' => 0,
        'no' => false,
        'nothing' => null,
        'blank' => '',
        'empty' => [],
        'nested' => ['empty' => [], 'zero' => '0'],
        'gaps' => [2 => 'b', 5 => 'c'],
        'path' => 'documents/a.pdf',
        'date' => new DateTimeImmutable('2026-12-31'),
    ];

    expect(UserInputUploads::without($input))->toBe($input)
        ->and(UserInputUploads::without([]))->toBe([])
        ->and(UserInputUploads::forStorage($input))->toBe($input);
});

it('stores an empty array for each upload, so counts stay right', function () {
    expect(UserInputUploads::forStorage([
        'cover' => UploadedFile::fake()->create('cover.pdf'),
        'documents' => ['uuid-1' => UploadedFile::fake()->create('a.pdf'), 'uuid-2' => UploadedFile::fake()->create('b.pdf')],
        'items' => [['title' => 'First', 'photo' => UploadedFile::fake()->create('a.png')]],
        'mixed' => [UploadedFile::fake()->create('a.pdf'), 'documents/b.pdf'],
        'tone' => 'formal',
    ]))->toBe([
        'cover' => [],
        'documents' => ['uuid-1' => [], 'uuid-2' => []],
        'items' => [['title' => 'First', 'photo' => []]],
        'mixed' => [[], 'documents/b.pdf'],
        'tone' => 'formal',
    ]);
});

it('leaves out what holds nothing but empty arrays, as stored uploads do', function () {
    expect(UserInputUploads::without([
        'documents' => [[], []],
        'items' => [['scans' => [[], []]], ['title' => 'Second']],
        'values' => [0, false, ''],
    ]))->toBe([
        'items' => [['title' => 'Second']],
        'values' => [0, false, ''],
    ]);
});
