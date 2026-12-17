<?php

namespace Jovian\Media\AVKit\Media;

use NSURL;
use CMTime;
use AVPlayer;
use CFRunLoop;
use ValueError;
use AVPlayerItem;
use AVPlayerItemStatus;
use AVPlayerItemVideoOutput;
use AVPlayerTimeControlStatus;
use Surface\Contracts\Media\PlaysMedia;
use Surface\Contracts\Media\VideoFrame;
use Surface\Contracts\Media\MediaStatus;
use Surface\Contracts\Drawing\PixelMemory;

/**
 * Plays a source with an AVPlayer, which plays the sound itself. Its pictures are taken from a video
 * output as 32-bit BGRA, which is ARGB8888 in memory.
 *
 * AVFoundation does its work on the main run loop, so each turn runs that loop once without waiting.
 */
class AVKitPlayer implements PlaysMedia
{
    private readonly AVPlayer $player;

    private ?AVPlayerItem $item = null;

    private ?AVPlayerItemVideoOutput $output = null;

    private MediaStatus $status = MediaStatus::EMPTY;

    private ?string $error = null;

    private bool $loop = false;

    /** @var array{int, int}|null */
    private ?array $size = null;

    /** The first picture, taken to learn its size and not asked for yet. */
    private ?VideoFrame $first = null;

    /** @var array{float, float}|null the time last moved to, and when that was, until its picture comes */
    private ?array $sought = null;

    /** A picture that came after a seek and is not near the time moved to. */
    private ?VideoFrame $doubted = null;

    public function __construct()
    {
        $this->player = AVPlayer::playerWithPlayerItem(null);
    }

    public function open(string $source): bool
    {
        $this->error = null;
        $address = $this->address($source);

        if (!is_null($address)) {
            try {
                $this->item = AVPlayerItem::playerItemWithURL($address);
            } catch (ValueError) {
                $this->error = "[{$source}] is not an address AVFoundation can read.";
            }
        }

        if ($this->item) {
            $this->output = AVPlayerItemVideoOutput::initWithPixelBufferAttributes([
                kCVPixelBufferPixelFormatTypeKey => kCVPixelFormatType_32BGRA,
            ]);
            $this->item->addOutput($this->output);
            $this->player->replaceCurrentItemWithPlayerItem($this->item);
            $this->status = MediaStatus::OPENING;
        }

        return !is_null($this->item);
    }

    public function close(): void
    {
        $this->player->pause();

        if ($this->item) {
            $this->item->removeOutput($this->output);
            $this->player->replaceCurrentItemWithPlayerItem(null);
        }

        $this->item = null;
        $this->output = null;
        $this->first = null;
        $this->sought = null;
        $this->doubted = null;
        $this->size = null;
        $this->error = null;
        $this->status = MediaStatus::EMPTY;
    }

    public function play(): void
    {
        $this->player->play();
        $this->status = MediaStatus::PLAYING;
    }

    public function pause(): void
    {
        $this->player->pause();
        $this->status = MediaStatus::PAUSED;
    }

    public function seek(float $seconds): void
    {
        $exactly = CMTimeMake(0, 1);

        $this->first = null;
        $this->doubted = null;
        $this->sought = [$seconds, microtime(true)];
        $this->player->seekToTimeToleranceBeforeToleranceAfter(
            CMTimeMakeWithSeconds($seconds, 60_000),
            $exactly,
            $exactly,
        );

        if ($this->status === MediaStatus::ENDED) {
            $this->status = MediaStatus::PAUSED;
        }
    }

    public function setVolume(float $volume): void
    {
        $this->player->setVolume($volume);
    }

    public function setMuted(bool $muted): void
    {
        $this->player->setMuted($muted);
    }

    public function setLoop(bool $loop): void
    {
        $this->loop = $loop;
    }

    public function turn(): void
    {
        CFRunLoop::runInMode('kCFRunLoopDefaultMode', 0.0, false);

        $opened = $this->item?->status();

        if ($opened === AVPlayerItemStatus::FAILED) {
            $this->status = MediaStatus::FAILED;
            $this->error = $this->item->error()['localizedDescription'] ?? null;
        } elseif ($opened === AVPlayerItemStatus::READY_TO_PLAY) {
            if ($this->status === MediaStatus::OPENING) {
                $this->status = MediaStatus::READY;
            } elseif ($this->status === MediaStatus::PLAYING) {
                $this->checkStopped();
            }

            if (is_null($this->size)) {
                $this->first = $this->arrived($this->take());
            }
        }
    }

    public function status(): MediaStatus
    {
        return $this->status;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function position(): float
    {
        return $this->seconds($this->player->currentTime()) ?? 0.0;
    }

    public function duration(): ?float
    {
        return $this->item ? $this->seconds($this->item->duration()) : null;
    }

    /**
     * Known from the first picture, which comes a moment after the source is ready.
     */
    public function size(): ?array
    {
        return $this->size;
    }

    public function frame(): ?VideoFrame
    {
        $results = $this->arrived($this->take()) ?? $this->first;
        $this->first = null;

        return $results;
    }

    /**
     * An AVPlayer pauses itself at the end of its item. One that stopped anywhere else was paused by
     * the system.
     */
    private function checkStopped(): void
    {
        if ($this->player->timeControlStatus() === AVPlayerTimeControlStatus::PAUSED) {
            $duration = $this->duration();

            if (is_null($duration) || ($this->position() < $duration - 0.05)) {
                $this->status = MediaStatus::PAUSED;
            } elseif ($this->loop) {
                $this->seek(0.0);
                $this->player->play();
            } else {
                $this->status = MediaStatus::ENDED;
            }
        }
    }

    /**
     * Takes the picture due now from the output. It stays locked, so its address holds, until the
     * frame is let go.
     */
    private function take(): ?VideoFrame
    {
        $results = null;
        $now = $this->player->currentTime();

        if ($this->output?->hasNewPixelBufferForItemTime($now)) {
            $shown = null;
            $buffer = $this->output->copyPixelBufferForItemTimeItemTimeForDisplay($now, $shown);

            if ($buffer && (CVPixelBufferLockBaseAddress($buffer, kCVPixelBufferLock_ReadOnly) === 0)) {
                $this->size = [CVPixelBufferGetWidth($buffer), CVPixelBufferGetHeight($buffer)];
                $results = new VideoFrame(
                    $this->size[0],
                    $this->size[1],
                    new PixelMemory(CVPixelBufferGetBaseAddress($buffer), CVPixelBufferGetBytesPerRow($buffer)),
                    $this->seconds($shown ?? $now) ?? 0.0,
                    static function () use ($buffer): void {
                        CVPixelBufferUnlockBaseAddress($buffer, kCVPixelBufferLock_ReadOnly);
                    },
                );
            }
        }

        return $results;
    }

    /**
     * After a seek the output can first answer a picture it had decoded for the old place. One that is
     * not near the new time is kept back, and answered only when no other has come a moment later, as
     * in a video whose pictures each last for seconds.
     */
    private function arrived(?VideoFrame $picture): ?VideoFrame
    {
        $results = $picture;

        if ($this->sought) {
            [$to, $at] = $this->sought;
            $since = microtime(true) - $at;
            $near = $picture && ($picture->time() > $to - 0.1) && ($picture->time() < $to + $since + 0.1);
            $this->doubted = $picture ?? $this->doubted;
            $results = ($near || ($since > 0.25)) ? $this->doubted : null;

            if ($results) {
                $this->sought = null;
                $this->doubted = null;
            }
        }

        return $results;
    }

    /**
     * The address AVFoundation opens: the source itself when it has a scheme, or its file's.
     */
    private function address(string $source): ?string
    {
        $results = null;

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $source) === 1) {
            $results = $source;
        } elseif (is_file($source)) {
            $results = NSURL::fileURLWithPath($source)->absoluteString();
        } else {
            $this->error = "There is no file [{$source}].";
        }

        return $results;
    }

    /**
     * Seconds, or null for a time that is unknown or has no end.
     */
    private function seconds(CMTime $time): ?float
    {
        $seconds = CMTimeGetSeconds($time);

        return is_finite($seconds) ? $seconds : null;
    }
}
