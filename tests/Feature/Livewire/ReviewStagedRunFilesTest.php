<?php

use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\File;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentSolaris\Actions\AiGenerateAction;
use Statikbe\FilamentSolaris\Enums\BatchRunStatus;
use Statikbe\FilamentSolaris\Enums\ReviewOperation;
use Statikbe\FilamentSolaris\Filament\Pages\ReviewRun;
use Statikbe\FilamentSolaris\Generation\AiGenerator;
use Statikbe\FilamentSolaris\Generation\Create;
use Statikbe\FilamentSolaris\Generation\Rows;
use Statikbe\FilamentSolaris\Livewire\ReviewStagedRun;
use Statikbe\FilamentSolaris\Models\SolarisBatchRun;
use Statikbe\FilamentSolaris\Support\Batch\ReviewFile;
use Statikbe\FilamentSolaris\Testing\AiGenerateActionFake;
use Statikbe\FilamentSolaris\Testing\AiGeneratorFake;
use Statikbe\FilamentSolaris\Tests\Concerns\WithReviewsPanel;
use Statikbe\FilamentSolaris\Tests\Fixtures\NotifiableUser;
use Statikbe\FilamentSolaris\Tests\Fixtures\ReviewGenerateComponent;
use Statikbe\FilamentSolaris\Tests\Fixtures\SeedCategory;

/*
 * Spec 69: the review shows the files a run was generated from, beside its
 * rows and in the row window.
 */

uses(WithReviewsPanel::class);

beforeEach(function () {
    Sleep::fake();
    $this->freezeTime();

    foreach (solarisMigrationFiles() as $file) {
        $migration = include $file;
        $migration->down();
        $migration->up();
    }

    Schema::dropIfExists('users');
    foreach (glob(dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/migrations/*_create_users_table.php') as $file) {
        (include $file)->up();
    }

    Schema::dropIfExists('seed_categories');
    Schema::create('seed_categories', function ($table) {
        $table->id();
        $table->string('name');
        $table->text('description')->nullable();
        $table->timestamps();
    });

    config()->set('auth.providers.users.model', NotifiableUser::class);
    Storage::fake('app-files');
    $this->actingAs(NotifiableUser::create(['name' => 'Teacher', 'email' => 'teacher@x.test', 'password' => 'x']));
});

afterEach(function () {
    AiGeneratorFake::reset();
    AiGenerateActionFake::reset();
    FilamentView::spa(false);
    Schema::dropIfExists('users');
    Schema::dropIfExists('seed_categories');
    foreach (solarisMigrationFiles() as $file) {
        (include $file)->down();
    }
});

function shownUpload(string $name, string $mime, string $contents = 'x'): array
{
    return ['type' => 'base64-document', 'base64' => base64_encode($contents), 'mime' => $mime, 'name' => $name];
}

function shownPhoto(string $name = 'page.jpg'): array
{
    return shownUpload($name, 'image/jpeg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9");
}

/**
 * A run in review with one row, generated from these files (as arrays). They
 * are put in its config as they are, so a test decides each file's type.
 *
 * @param  array<int, array<string, mixed>>  $files
 */
function runShowing(array $files, bool $withSource = false): SolarisBatchRun
{
    AiGenerator::fake(['records' => [['_index' => 0, 'name' => 'mevrouw']], 'failed' => []]);

    $run = AiGenerator::make()
        ->prompt('Read every word.')
        ->forUser(auth()->user())
        ->forModel(SeedCategory::class)
        ->only(['name'])
        ->inputRows($withSource ? Rows::from([['line' => 'de mevrouw']]) : Rows::extract())
        ->resultsTo(Create::records())
        ->stageInline()
        ->refresh();

    AiGeneratorFake::reset();

    $meta = $run->meta;
    $config = Crypt::decrypt($meta['review']['config']);
    $attachments = array_map(fn (array $file): array => File::fromArray($file)->toArray(), $files);
    $meta['review']['config'] = Crypt::encrypt(new ($config::class)(...[...get_object_vars($config), 'attachments' => $attachments]));
    $run->update(['meta' => $meta]);

    return $run;
}

function reviewShowing(SolarisBatchRun $run): Testable
{
    return Livewire::test(ReviewStagedRun::class, ['runId' => $run->id]);
}

/** The link as it is in the page's HTML. */
function shownUrl(SolarisBatchRun $run, int $index = 0, bool $download = false): string
{
    return e(ReviewFile::url($run, $index, 'web', $download));
}

/** Each opening tag of this name on the page, to check attributes together. */
function shownTags(Testable $page, string $tag): array
{
    preg_match_all('/<'.$tag.'\b[^>]*>/s', $page->html(), $matches);

    return $matches[0];
}

/** The HTML of the open modal, as Filament's own modal assertions read it. */
function openModalHtml(Testable $page): string
{
    return $page->getMountedActionModalHtml();
}

// ── Each kind of file ────────────────────────────────────────────

it('shows an image, with a link to its full size and a download', function () {
    $run = runShowing([shownPhoto()]);

    $page = reviewShowing($run)->assertSee(['Files (1)', 'Open full size', 'Download']);
    $images = shownTags($page, 'img');

    expect($images)->toHaveCount(1)
        ->and($images[0])->toContain('alt="page.jpg"')
        ->toContain('src="'.shownUrl($run).'"')
        ->toContain('loading="lazy"');

    $page->assertSeeHtml('href="'.shownUrl($run).'"')
        ->assertSeeHtml('href="'.shownUrl($run, download: true).'"');
});

it('gives keyboards one link to an image: the photo itself is skipped', function () {
    $run = runShowing([shownPhoto()]);

    $page = reviewShowing($run);
    $panel = $page->html();
    $rowWindow = openModalHtml($page->mountTableAction('review', $run->stagedRecords()->sole()));

    foreach ([$panel, $rowWindow] as $html) {
        preg_match_all('/<a\b[^>]*href="'.preg_quote(shownUrl($run), '/').'"[^>]*>(\s*<img\b)?/s', $html, $links, PREG_SET_ORDER);

        expect($links)->toHaveCount(2)
            ->and($links[0][1] ?? '')->toContain('<img')
            ->and($links[0][0])->toContain('tabindex="-1"')
            ->and($links[1][0])->not->toContain('tabindex="-1"');
    }
});

it('shows a PDF in the browser\'s viewer', function () {
    $run = runShowing([shownUpload('scan.pdf', 'application/pdf')]);

    $page = reviewShowing($run)->assertSee(['Open full size', 'Download']);
    $frames = shownTags($page, 'iframe');

    expect($frames)->toHaveCount(1)
        ->and($frames[0])->toContain('title="scan.pdf"')
        ->toContain('src="'.shownUrl($run).'"')
        ->toContain('h-[60dvh]')
        ->toContain('loading="lazy"');
});

it('shows a player for audio, which loads nothing until it is played', function () {
    $run = runShowing([shownUpload('lesson.mp3', 'audio/mpeg')]);

    $page = reviewShowing($run)->assertSee(['lesson.mp3', 'Download'])->assertDontSee('Open full size');
    $players = shownTags($page, 'audio');

    expect($players)->toHaveCount(1)
        ->and($players[0])->toMatch('/\scontrols\b/')
        ->toContain('preload="none"')
        ->toContain('aria-label="lesson.mp3"')
        ->toContain('src="'.shownUrl($run).'"');
});

it('shows a name and a download for a file no browser shows safely', function () {
    $run = runShowing([shownUpload('drawing.svg', 'image/svg+xml')]);

    $page = reviewShowing($run)
        ->assertSee(['drawing.svg', 'Download'])
        ->assertDontSee('Open full size')
        ->assertSeeHtml('href="'.shownUrl($run, download: true).'"');

    expect(shownTags($page, 'img'))->toBe([]);
});

it('links to a file on another server without telling it where from', function () {
    $run = runShowing([['type' => 'remote-image', 'url' => 'https://x.test/a.jpg?a=1&b=2', 'name' => 'far.jpg']]);

    $page = reviewShowing($run)->assertSee('far.jpg')->assertDontSee(['Open full size', 'Download']);
    $links = array_values(array_filter(shownTags($page, 'a'), fn (string $tag): bool => str_contains($tag, 'https://x.test')));

    expect($links)->toHaveCount(1)
        ->and($links[0])->toContain('href="https://x.test/a.jpg?a=1&amp;b=2"')
        ->toContain('rel="noopener noreferrer"')
        ->toContain('target="_blank"')
        ->and(shownTags($page, 'img'))->toBe([]);
});

it('shows only the name of a file at the AI provider', function () {
    $run = runShowing([['type' => 'provider-document', 'id' => 'file_1', 'name' => 'known.pdf']]);

    reviewShowing($run)
        ->assertSee('known.pdf')
        ->assertDontSee(['Open full size', 'Download', 'No longer available'])
        ->assertDontSeeHtml('/review-files/');
});

it('says that a file is gone, and still lets the reviewer approve', function () {
    $run = runShowing([['type' => 'stored-image', 'path' => 'gone.jpg', 'disk' => 'app-files', 'name' => 'gone.jpg']]);

    reviewShowing($run)
        ->assertSee(['gone.jpg', 'No longer available'])
        ->assertDontSeeHtml('/review-files/')
        ->callAction('approve')
        ->assertDispatched(ReviewStagedRun::REQUESTED, runId: $run->id, operation: ReviewOperation::Commit->value);
});

it('escapes file names', function () {
    $name = '"><script>alert(1)</script>.jpg';

    $run = runShowing([
        shownPhoto($name),
        shownUpload($name, 'application/pdf'),
        shownUpload($name, 'audio/mpeg'),
        shownUpload($name, 'text/html'),
        ['type' => 'remote-image', 'url' => 'https://x.test/a.jpg', 'name' => $name],
    ]);

    reviewShowing($run)
        ->assertSeeHtml('alt="'.e($name).'"')
        ->assertSeeHtml('title="'.e($name).'"')
        ->assertDontSeeHtml('<script>alert(1)');
});

it('names the file in each link, for a screen reader', function () {
    $run = runShowing([shownPhoto(), shownUpload('scan.pdf', 'application/pdf')]);

    $text = preg_replace('/\s+/', ' ', strip_tags(reviewShowing($run)->html()));

    expect($text)->toContain('Open full size page.jpg')
        ->toContain('Download page.jpg')
        ->toContain('Open full size scan.pdf')
        ->toContain('Download scan.pdf');
});

it('never lets Livewire navigate to a file on a panel with ->spa()', function (bool $prefetching) {
    FilamentView::spa(hasPrefetching: $prefetching);

    $run = runShowing([
        shownPhoto(),
        shownUpload('scan.pdf', 'application/pdf'),
        shownUpload('lesson.mp3', 'audio/mpeg'),
        shownUpload('page.html', 'text/html'),
        // On the app's own domain, where Filament would navigate as well.
        ['type' => 'remote-document', 'url' => url('/storage/far.html'), 'name' => 'far.html'],
    ]);

    $page = reviewShowing($run);
    $panel = $page->html();
    $rowWindow = openModalHtml($page->mountTableAction('review', $run->stagedRecords()->sole()));

    foreach ([$panel, $rowWindow] as $html) {
        preg_match_all('/<a\b[^>]*(?:review-files|far\.html)[^>]*>/s', $html, $links);

        // Image: the photo itself, open and download. PDF: open and download. One each for the rest.
        expect($links[0])->toHaveCount(8)
            ->and(implode($links[0]))->not->toContain('navigate')
            ->and(array_filter($links[0], fn (string $link): bool => str_contains($link, ' download="')))->toHaveCount(4);
    }
})->with(['spa' => false, 'spa with prefetching' => true]);

// ── The panel ────────────────────────────────────────────────────

it('shows no panel for a run without files', function () {
    reviewShowing(runShowing([]))
        ->assertSee('mevrouw')
        ->assertSet('files', [])
        ->assertDontSeeHtml('fi-solaris-review-files')
        ->assertDontSeeHtml('filesOpen')
        ->assertDontSee(['Files (', 'Show files']);
});

it('has a toggle that names what it opens, and tells its state by its label only', function () {
    $run = runShowing([shownPhoto(), shownUpload('scan.pdf', 'application/pdf')]);
    $id = 'solaris-review-files-'.$run->id;

    $page = reviewShowing($run)->assertSee(['Files (2)', 'Show files', 'Hide files']);
    $toggles = array_values(array_filter(shownTags($page, 'button'), fn (string $tag): bool => str_contains($tag, 'aria-controls="'.$id.'"')));

    expect($toggles)->toHaveCount(1)
        ->and($toggles[0])->not->toContain('aria-expanded');

    $page->assertSeeHtml('id="'.$id.'"');
});

it('opens beside the table from the width where the styles put it there', function () {
    // `@5xl` is 64rem, so it moves with the root font size.
    reviewShowing(runShowing([shownPhoto()]))
        ->assertSeeHtml('64 * parseFloat(getComputedStyle(document.documentElement).fontSize)');
});

it('asks the disk for the files once, and keeps their links the same on the next click', function () {
    $run = runShowing([shownPhoto(), ['type' => 'stored-image', 'path' => 'kept.jpg', 'disk' => 'app-files', 'name' => 'kept.jpg']]);
    Storage::disk('app-files')->put('kept.jpg', base64_decode(shownPhoto()['base64']));

    $page = reviewShowing($run);
    $before = shownTags($page, 'img');

    // Were the disk asked again, this file would now be missing.
    Storage::disk('app-files')->delete('kept.jpg');
    $page->set('activeTab', 'ready');

    expect($before)->toHaveCount(2)
        ->and(shownTags($page, 'img'))->toBe($before);
});

it('does not let the browser change the files', function () {
    reviewShowing(runShowing([shownPhoto()]))->set('files', []);
})->throws(CannotUpdateLockedPropertyException::class);

it('does not let the browser ask for the links', function () {
    reviewShowing(runShowing([shownPhoto()]))->call('fileLinks')->assertForbidden();
});

it('makes no links once the review is closed', function () {
    $run = runShowing([shownPhoto()]);
    $page = reviewShowing($run);

    $run->update(['status' => BatchRunStatus::Completed]);
    $page->call('$refresh')->assertDontSeeHtml('/review-files/')->assertDontSee('page.jpg');

    expect($page->instance()->fileLinks())->toBe([]);
});

it('makes the links for the guard the reviewer is signed in on', function () {
    config()->set('auth.guards.other', ['driver' => 'session', 'provider' => 'users']);
    $run = runShowing([shownPhoto()]);

    $user = auth()->user();
    auth()->guard('web')->logout();
    $this->actingAs($user, 'other');

    reviewShowing($run)->assertSeeHtml(e(ReviewFile::url($run, 0, 'other')));
});

// ── The row window ───────────────────────────────────────────────

it('shows the files as the source of a row without a source row', function () {
    $run = runShowing([shownPhoto()]);

    $html = openModalHtml(reviewShowing($run)->mountTableAction('review', $run->stagedRecords()->sole()));

    expect($html)->toContain('alt="page.jpg"')
        ->toContain('src="'.shownUrl($run).'"')
        ->not->toContain('there is no source row');
});

it('shows the files below the values of a source row', function () {
    $run = runShowing([shownPhoto()], withSource: true);

    $html = openModalHtml(reviewShowing($run)->mountTableAction('review', $run->stagedRecords()->sole()));

    expect($html)->toContain('de mevrouw')
        ->toContain('Files (1)')
        ->and(strpos($html, 'alt="page.jpg"'))->toBeGreaterThan(strpos($html, 'de mevrouw'));
});

it('scrolls the files within half the height of the row window, but not beside the table', function (bool $withSource) {
    $run = runShowing([shownPhoto(), shownUpload('scan.pdf', 'application/pdf')], withSource: $withSource);

    $page = reviewShowing($run)->assertDontSeeHtml('max-h-[50dvh]');
    $html = openModalHtml($page->mountTableAction('review', $run->stagedRecords()->sole()));

    expect(preg_match_all('/<div\b[^>]*max-h-\[50dvh\][^>]*>(.*?)<\/ul>/s', $html, $regions))->toBe(1)
        ->and(strstr($regions[0][0], '>', true))->toContain('overflow-y-auto')
        ->toContain('tabindex="0"')
        ->toContain('role="region"')
        ->toContain('aria-label="Files (2)"')
        ->and($regions[1][0])->toContain('alt="page.jpg"')
        ->toContain('title="scan.pdf"');

    // The viewer is lower than that, so the file's name and links are in view with it.
    preg_match('/<iframe\b[^>]*>/s', $regions[1][0], $viewer);
    expect($viewer[0])->toContain('h-[40dvh]')->not->toContain('h-[60dvh]');
})->with(['without a source row' => false, 'with a source row' => true]);

it('says there is no source row when there are no files either', function () {
    $run = runShowing([]);

    expect(openModalHtml(reviewShowing($run)->mountTableAction('review', $run->stagedRecords()->sole())))
        ->toContain('there is no source row')
        ->not->toContain('fi-solaris-review-file');
});

// ── Where the review is shown ────────────────────────────────────

it('shows the files the same way in the overlay and on the review page', function () {
    AiGenerateAction::fakeEach([['records' => [['_index' => 0, 'name' => 'Acme'], ['_index' => 1, 'name' => 'Bolt']], 'failed' => []]]);

    $overlay = Livewire::test(ReviewGenerateComponent::class)->callAction('reviewFileImport', ['tone' => 'formal']);
    $inOverlay = SolarisBatchRun::sole();

    // The overlay's run is an action's, which the page can't host: it gets a run of its own.
    $onPage = runShowing([shownUpload('page.png', 'image/png')]);
    Filament::setCurrentPanel(Filament::getPanel('reviews'));
    $page = Livewire::test(ReviewRun::class, ['run' => $onPage->id])->assertOk();

    // The whole panel, without what differs per run: its id and the signature of its links.
    $panel = function (string $html, SolarisBatchRun $run): string {
        expect(preg_match('/<section[^>]*fi-solaris-review-files.*?<\/section>/s', $html, $match))->toBe(1);

        return (string) preg_replace('/signature=\w+/', 'signature', str_replace($run->id, 'RUN', $match[0]));
    };

    expect($panel(openModalHtml($overlay), $inOverlay))->toBe($panel($page->html(), $onPage))
        ->toContain('alt="page.png"')
        ->toContain('/review-files/RUN/0?');
});

// ── Texts ────────────────────────────────────────────────────────

it('has the texts in every language', function (string $locale, array $texts) {
    app()->setLocale($locale);
    $run = runShowing([shownPhoto(), ['type' => 'stored-image', 'path' => 'gone.jpg', 'disk' => 'app-files', 'name' => 'gone.jpg']]);

    reviewShowing($run)->assertSee($texts);
})->with([
    'en' => ['en', ['Files (2)', 'Show files', 'Hide files', 'Open full size', 'Download', 'No longer available']],
    'nl' => ['nl', ['Bestanden (2)', 'Bestanden tonen', 'Bestanden verbergen', 'Op volledige grootte openen', 'Downloaden', 'Niet meer beschikbaar']],
    'fr' => ['fr', ['Fichiers (2)', 'Afficher les fichiers', 'Masquer les fichiers', 'Ouvrir en taille réelle', 'Télécharger', 'N\'est plus disponible']],
]);
