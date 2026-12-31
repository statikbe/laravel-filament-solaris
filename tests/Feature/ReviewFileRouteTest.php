<?php

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\File;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFiles;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Fixtures\AllowListStagedRunConfigurator;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;
use Statikbe\FilamentSolaris\Tests\Fixtures\ThrowingStagedRunConfigurator;

/*
 * Spec 69: a run's files are served to the people who may review it, and to
 * nobody else.
 */

beforeEach(function () {
    Sleep::fake();
    AllowListStagedRunConfigurator::reset();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    Schema::dropIfExists('users');
    foreach (glob(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_users_table.php') as $file) {
        (include $file)->up();
    }

    config()->set('auth.providers.users.model', NotifiableUser::class);
    config()->set('auth.guards.other', ['driver' => 'session', 'provider' => 'users']);

    AiGenerator::fake(['records' => [['name' => 'a']], 'failed' => []]);
    Storage::fake('app-files');
});

afterEach(function () {
    AiGeneratorFake::reset();
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

/** A JPEG header, so a disk that looks at the contents also says image/jpeg. */
const REVIEW_FILE_JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

function reviewFileUser(string $name = 'owner'): NotifiableUser
{
    return NotifiableUser::query()->firstOrCreate(['email' => "{$name}@x.test"], ['name' => $name, 'password' => 'x']);
}

/** @param  array<string, mixed>  $data */
function reviewFileOf(array $data): File
{
    return File::fromArray($data) ?? throw new RuntimeException('Unknown file type.');
}

function reviewFileUpload(string $mime = 'image/jpeg', string $name = 'page.jpg', string $contents = REVIEW_FILE_JPEG, string $type = 'base64-document'): File
{
    return reviewFileOf(['type' => $type, 'base64' => base64_encode($contents), 'mime' => $mime, 'name' => $name]);
}

/** A file the app keeps on its own disk. */
function reviewFileOnDisk(string $path, ?string $contents, string $type = 'stored-document', string $disk = 'app-files'): File
{
    if ($contents !== null) {
        Storage::disk($disk)->put($path, $contents);
    }

    return reviewFileOf(['type' => $type, 'path' => $path, 'disk' => $disk]);
}

/**
 * A run in review, staged by the owner.
 *
 * @param  array<int, File>|null  $files
 */
function reviewFileRun(?array $files = null, ?string $configurator = null): SolarisBatchRun
{
    $generator = AiGenerator::make()
        ->prompt('Read every word.')
        ->forUser(reviewFileUser())
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows(Rows::extract())
        ->resultsTo(Create::records())
        ->attachments($files ?? [reviewFileUpload(type: 'base64-image')]);

    if ($configurator !== null) {
        $generator->reviewUsing($configurator);
    }

    return $generator->stageInline()->refresh();
}

/**
 * Put files in the run's config as they are, like 0.5 did with uploads.
 *
 * @param  array<int, File>  $files
 */
function reviewFileRunHolding(array $files): SolarisBatchRun
{
    $run = reviewFileRun([]);
    $meta = $run->meta;
    $config = Crypt::decrypt($meta['review']['config']);
    $properties = [...get_object_vars($config), 'attachments' => array_map(fn (File $file): array => $file->toArray(), $files)];
    $meta['review']['config'] = Crypt::encrypt(new ($config::class)(...$properties));
    $run->update(['meta' => $meta]);

    return $run;
}

/** Make a disk fail on every call. */
function breakReviewFileDisk(string $disk): void
{
    $broken = Mockery::mock(Filesystem::class);
    $broken->shouldReceive('exists', 'mimeType', 'get')->andThrow(new RuntimeException('disk down'));
    Storage::set($disk, $broken);
}

// ── Kinds ────────────────────────────────────────────────────

it('decides how a file is shown from its type', function (string $mime, string $kind) {
    expect(ReviewFile::kindOf(reviewFileUpload($mime)))->toBe($kind);
})->with([
    ['image/jpeg', 'image'],
    ['image/png', 'image'],
    ['image/gif', 'image'],
    ['image/webp', 'image'],
    ['image/avif', 'image'],
    ['IMAGE/JPEG', 'image'],
    ['image/png; charset=binary', 'image'],
    ['application/pdf', 'pdf'],
    ['audio/mpeg', 'audio'],
    ['audio/x-wav', 'audio'],
    ['image/heic', 'download'],
    ['image/svg+xml', 'download'],
    ['text/html', 'download'],
    ['text/plain; charset=utf-8', 'download'],
    ['video/mp4', 'download'],
    ["audio/mpeg\r\nX-Evil: 1", 'download'],
    ['', 'download'],
]);

it('looks at the contents of a stored file', function (string $path, string $contents, string $kind) {
    expect(ReviewFile::kindOf(reviewFileOnDisk($path, $contents)))->toBe($kind);
})->with([
    ['a.jpg', REVIEW_FILE_JPEG, 'image'],
    ['a.pdf', "%PDF-1.4\n%%EOF", 'pdf'],
    'html named as an image' => ['a.jpg', '<!DOCTYPE html><html><script>alert(1)</script></html>', 'download'],
    'no recognisable type' => ['a', '', 'download'],
]);

it('links to remote files over http only', function (string $url, string $kind) {
    expect(ReviewFile::kindOf(reviewFileOf(['type' => 'remote-image', 'url' => $url])))->toBe($kind);
})->with([
    ['https://x.test/a.jpg', 'link'],
    ['HTTP://x.test/a.jpg', 'link'],
    ['javascript:alert(1)', 'name'],
    [' javascript:alert("https://x.test")', 'name'],
    ['ftp://x.test/a.jpg', 'name'],
]);

it('only names files held by a provider or on S3', function (array $data) {
    expect(ReviewFile::kindOf(reviewFileOf($data)))->toBe('name');
})->with([
    [['type' => 'provider-image', 'id' => 'file_1']],
    [['type' => 'provider-document', 'id' => 'file_1']],
    [['type' => 's3-document', 'url' => 's3://bucket/a.pdf']],
]);

it('says when a file is gone or its disk fails', function (Closure $file) {
    expect(ReviewFile::kindOf($file()))->toBe('missing');
})->with([
    'gone' => [fn (): File => reviewFileOnDisk('gone.jpg', null)],
    'unknown disk' => [fn (): File => reviewFileOf(['type' => 'stored-image', 'path' => 'a.jpg', 'disk' => 'no-such-disk'])],
    'throwing disk' => [function (): File {
        $file = reviewFileOnDisk('a.jpg', REVIEW_FILE_JPEG);
        breakReviewFileDisk('app-files');

        return $file;
    }],
]);

it('describes every file of a run', function () {
    $run = reviewFileRunHolding([
        reviewFileUpload(),
        reviewFileOf(['type' => 'remote-image', 'url' => 'https://x.test/b.jpg', 'name' => null]),
        reviewFileOf(['type' => 'provider-image', 'id' => 'file_1']),
        reviewFileOf(['type' => 'stored-image', 'path' => 'c.jpg', 'disk' => 'no-such-disk', 'name' => "c\xFF\n.jpg"]),
    ]);

    $files = ReviewFile::describe($run);

    expect($files)->toBe([
        ['index' => 0, 'name' => 'page.jpg', 'kind' => 'image', 'url' => null],
        ['index' => 1, 'name' => 'b.jpg', 'kind' => 'link', 'url' => 'https://x.test/b.jpg'],
        ['index' => 2, 'name' => 'file-3', 'kind' => 'name', 'url' => null],
        ['index' => 3, 'name' => 'c?.jpg', 'kind' => 'missing', 'url' => null],
    ])->and(json_encode($files))->toBeString();
});

it('describes nothing for a run whose config cannot be read', function () {
    $run = SolarisBatchRun::create(['action_name' => 'x', 'status' => BatchRunStatus::Staged, 'meta' => ['review' => ['config' => 'garbage']]]);

    expect(ReviewFile::describe($run))->toBe([]);
});

// ── Serving ──────────────────────────────────────────────────

it('serves the file to a reviewer', function () {
    $run = reviewFileRun();

    $response = $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toBe(REVIEW_FILE_JPEG)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline;')->toContain('page.jpg')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->headers->get('Content-Security-Policy'))->toContain('sandbox');
});

it('serves a PDF without a sandbox, which its viewer does not work in', function () {
    $run = reviewFileRun([reviewFileUpload('application/pdf', 'a.pdf', "%PDF-1.4\n%%EOF")]);

    $response = $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderMissing('Content-Security-Policy');

    expect($response->headers->get('Content-Disposition'))->toStartWith('inline;');
});

it('sends files that could run scripts as a download', function (string $mime, string $name, string $contents) {
    $run = reviewFileRun([reviewFileUpload($mime, $name, $contents)]);

    $response = $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/octet-stream');

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->and($response->headers->get('Content-Security-Policy'))->toContain('sandbox');
})->with([
    ['image/svg+xml', 'a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    ['text/html', 'a.html', '<!DOCTYPE html><html><script>alert(1)</script></html>'],
]);

it('downloads every kind it serves', function (string $mime) {
    $run = reviewFileRunHolding([reviewFileUpload($mime, contents: 'contents')]);

    $response = $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web', download: true))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->and($response->getContent())->toBe('contents');
})->with(['image/jpeg', 'application/pdf', 'audio/mpeg', 'text/html']);

it('serves a file with a difficult name', function (string $name, string $fallback, string $encoded) {
    $run = reviewFileRun([reviewFileUpload(name: $name)]);

    $response = $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toBe("inline; filename={$fallback}; filename*=utf-8''{$encoded}");
})->with([
    ["é \"x\"\n.jpg", '"e \"x\".jpg"', '%C3%A9%20%22x%22.jpg'],
    ['50%/a\\b.jpg', '50--a-b.jpg', '50%25-a-b.jpg'],
    ['½', 'file', '%C2%BD'],
]);

it('serves a run staged on 0.5, with the contents in its config', function () {
    $run = reviewFileRunHolding([reviewFileUpload(type: 'base64-image')]);

    expect($run->meta)->not->toHaveKey(ReviewFiles::META);

    $response = $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))->assertOk();

    expect($response->getContent())->toBe(REVIEW_FILE_JPEG);
});

// ── Refusing ─────────────────────────────────────────────────

it('is not found for anyone but a reviewer', function (Closure $signIn) {
    $url = ReviewFile::url(reviewFileRun(), 0, 'web');
    $signIn();

    $this->get($url)->assertNotFound();
})->with([
    'signed out' => [fn () => null],
    'another user' => [fn () => test()->actingAs(reviewFileUser('stranger'))],
    'signed in on another guard' => [fn () => test()->actingAs(reviewFileUser(), 'other')],
]);

it('is not found with a guard that does not exist', function () {
    $url = ReviewFile::url(reviewFileRun(), 0, 'gone');

    $this->actingAs(reviewFileUser())->get($url)->assertNotFound();
});

it('keeps a run without a user from signed-out visitors', function () {
    $run = reviewFileRun();
    $run->update(['user_id' => null]);

    $this->get(ReviewFile::url($run, 0, 'web'))->assertNotFound();
});

it('is not found once the run is no longer in review', function (BatchRunStatus $status) {
    $run = reviewFileRun();
    $run->update(['status' => $status]);

    $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))->assertNotFound();
})->with(array_filter(BatchRunStatus::cases(), fn (BatchRunStatus $status): bool => $status !== BatchRunStatus::Staged));

it('is not found for an index the run does not have', function (int $index) {
    $url = ReviewFile::url(reviewFileRun(), $index, 'web');

    $this->actingAs(reviewFileUser())->get($url)->assertNotFound();
})->with([1, -1]);

it('is not found for a file it cannot serve', function (array $data) {
    $run = reviewFileRunHolding([reviewFileOf($data)]);

    $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))->assertNotFound();
    $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web', download: true))->assertNotFound();
})->with([
    'link' => [['type' => 'remote-image', 'url' => 'https://x.test/a.jpg']],
    'name' => [['type' => 'provider-image', 'id' => 'file_1']],
    'missing' => [['type' => 'stored-image', 'path' => 'gone.jpg', 'disk' => 'app-files']],
]);

it('refuses a changed link', function (Closure $change) {
    $url = $change(ReviewFile::url(reviewFileRun(), 0, 'web'));

    $this->actingAs(reviewFileUser())->actingAs(reviewFileUser(), 'other')->get($url)->assertForbidden();
})->with([
    'signature' => [fn (string $url): string => preg_replace('/signature=\w{4}/', 'signature=0000', $url)],
    'guard' => [fn (string $url): string => str_replace('guard=web', 'guard=other', $url)],
    'index' => [fn (string $url): string => str_replace('/0?', '/1?', $url)],
    'download added' => [fn (string $url): string => $url.'&download=1'],
]);

it('refuses an expired link', function () {
    $url = ReviewFile::url(reviewFileRun(), 0, 'web');

    $this->travel(61)->minutes();

    $this->actingAs(reviewFileUser())->get($url)->assertForbidden();
});

it('serves a colleague the configurator allows', function () {
    $colleague = reviewFileUser('colleague');
    $url = ReviewFile::url(reviewFileRun(configurator: AllowListStagedRunConfigurator::class), 0, 'web');

    $this->actingAs($colleague)->get($url)->assertNotFound();

    AllowListStagedRunConfigurator::$allowed = [(string) $colleague->id];

    $this->actingAs($colleague)->get($url)->assertOk();
});

it('is not found when the configurator was tampered with', function () {
    $run = reviewFileRun(configurator: AllowListStagedRunConfigurator::class);
    AllowListStagedRunConfigurator::$allowed = [(string) reviewFileUser()->id];
    $meta = $run->meta;
    $meta['review']['configurator'] = ThrowingStagedRunConfigurator::class;
    $run->update(['meta' => $meta]);

    $this->actingAs(reviewFileUser())->get(ReviewFile::url($run, 0, 'web'))->assertNotFound();
});

it('keeps the same link within a half hour', function () {
    $run = reviewFileRun();
    $at = function (string $time) use ($run): string {
        $this->travelTo("2027-01-05 {$time}:00");

        return ReviewFile::url($run, 0, 'web');
    };

    $first = $at('10:01');
    $later = $at('10:29');

    expect($later)->toBe($first)
        ->and($at('10:31'))->not->toBe($first);

    $this->travelTo('2027-01-05 10:58:00');
    $this->actingAs(reviewFileUser())->get($later)->assertOk();
});
