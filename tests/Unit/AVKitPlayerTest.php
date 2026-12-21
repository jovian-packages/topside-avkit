<?php

use Surface\Media\Media;
use Voyager\Config\Repository;
use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\Core\RenderedInstance;
use Voyager\IOPools\ResourceRegistry;
use Surface\Media\MediaServiceProvider;
use Surface\Contracts\Media\VideoFrame;
use Surface\Contracts\Media\MediaPlayer;
use Surface\Contracts\Media\MediaStatus;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Jovian\Media\AVKit\Providers\AVKitServiceProvider;

/*
 * The clip is one second: red for the first half and blue for the second, with a tone. Every player is
 * muted and no window is opened.
 */

beforeEach(function () {
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository(['media' => ['player' => 'avkit', 'sounds' => null]]));
    $registry = new ResourceRegistry();
    $app->registerInstance('event-loop', test()->loop = new EventLoop(
        $registry,
        new LoopWaiter($registry, new StreamSelectWaiterBackend(), 5_000_000),
        new GuzzlePromiseEngine(),
    ));
    (new MediaServiceProvider($app))->register();
    (new AVKitServiceProvider($app))->register();
    test()->clip = dirname(__DIR__).'/Fixtures/red-then-blue.mp4';
});

afterEach(fn () => Media::close());

/**
 * Turns the loop until the player is in a status, and answers the mail and the pictures on the way.
 *
 * @return array{list<string>, list<VideoFrame>}
 */
function playUntil(MediaPlayer $player, MediaStatus $status): array
{
    $mail = $pictures = [];
    $until = microtime(true) + 10.0;

    while (($player->status() !== $status) && (microtime(true) < $until)) {
        test()->loop->registry->tick();

        foreach (test()->loop->registry->mail() as $posted) {
            $mail[] = (new ReflectionClass($posted))->getShortName();
        }

        if ($picture = $player->frame()) {
            $pictures[] = $picture;
        }

        usleep(4_000);
    }

    expect($player->status())->toBe($status);

    return [$mail, $pictures];
}

/**
 * The picture's middle pixel, by name. Video is lossy, so a channel may be a step or two off.
 */
function middleColor(VideoFrame $picture): string
{
    $memory = $picture->memory();
    $copy = posi_mem_alloc(4);
    memcpy($copy, $memory->address + 24 * $memory->pitch + 32 * 4, 4);
    [$blue, $green, $red, $alpha] = array_map(
        fn (int $channel): string => match (true) { $channel > 250 => '1', $channel < 5 => '0', default => '?' },
        array_values(unpack('C4', posi_mem_read($copy, 4, 0))),
    );
    posi_mem_free($copy);

    return match ($red.$green.$blue.$alpha) {
        '1001' => 'red',
        '0011' => 'blue',
        default => "red {$red}, green {$green}, blue {$blue}, alpha {$alpha}",
    };
}

it('plays a video to its end, and its pictures have the colors it was made with', function () {
    $player = Media::player()->setMuted(true);

    expect($player->open(test()->clip))->toBeTrue();
    $player->play();
    [$mail, $pictures] = playUntil($player, MediaStatus::ENDED);

    expect($mail)->toBe(['MediaReady', 'MediaPlaying', 'MediaEnded'])
        ->and($player->size())->toBe([64, 48])
        ->and($player->duration())->toEqualWithDelta(1.0, 0.05);

    // Read the retained pictures after playback. Both halves must survive regardless of frame rate.
    $colors = [];
    foreach ($pictures as $picture) {
        $color = middleColor($picture);
        expect($color)->toBe($picture->time() < 0.49 ? 'red' : 'blue');
        $colors[$color] = true;
    }
    expect(array_keys($colors))->toBe(['red', 'blue']);
});

it('pauses, shows the picture it is moved to, and plays on to the end', function () {
    $player = Media::player()->setMuted(true);
    $player->open(test()->clip);
    $player->play();
    playUntil($player, MediaStatus::PLAYING);

    $player->pause()->seek(0.8);
    $picture = null;
    $until = microtime(true) + 5.0;

    while (is_null($picture) && (microtime(true) < $until)) {
        test()->loop->registry->tick();
        $picture = $player->frame();
        usleep(4_000);
    }

    expect($player->status())->toBe(MediaStatus::PAUSED)
        ->and($picture?->time())->toEqualWithDelta(0.8, 0.04)
        ->and(middleColor($picture))->toBe('blue');

    $player->play();
    playUntil($player, MediaStatus::ENDED);
});

it('starts again at the end when it loops', function () {
    $player = Media::player()->setMuted(true)->setLoop(true);
    $player->open(test()->clip);
    $player->play();

    $mail = [];
    $sawBlue = $restarted = false;
    $until = microtime(true) + 10.0;

    while (!$restarted && microtime(true) < $until) {
        test()->loop->registry->tick();
        foreach (test()->loop->registry->mail() as $posted) {
            $mail[] = (new ReflectionClass($posted))->getShortName();
        }

        if ($picture = $player->frame()) {
            $color = middleColor($picture);
            $restarted = $sawBlue && $color === 'red';
            $sawBlue = $sawBlue || $color === 'blue';
        }

        usleep(4_000);
    }

    expect($restarted)->toBeTrue()
        ->and($player->status())->toBe(MediaStatus::PLAYING)
        ->and($mail)->toBe(['MediaReady', 'MediaPlaying']);
});

it('says why a file cannot be played', function (string $file, ?string $error) {
    $player = Media::player();
    $player->open($file);
    $player->play();
    playUntil($player, MediaStatus::FAILED);

    // AVFoundation supplies a localized description for an unreadable media file.
    expect($player->error())->toBeString()->not->toBeEmpty();
    if (!is_null($error)) {
        expect($player->error())->toContain($error);
    }
})->with([
    'missing' => ['/nowhere/missing.mp4', 'There is no file'],
    'not media' => [__FILE__, null],
]);
