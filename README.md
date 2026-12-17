# jovian/topside-avkit

AVFoundation for Venusian Topside: a media player. It plays a file or an address, sound included, and hands a video's pictures over for any painter to draw.

## Requirements

- macOS, PHP 8.4.27+ or 8.5.12+
- ext-avkit 0.11.4 and ext-appkit 0.11.3

## Install

```bash
composer require jovian/topside-avkit
```

Name the driver in `config/media.php`, or in the environment:

```
MEDIA_PLAYER=avkit
```

## Use

```php
$this->player = Media::player();
$this->player->open(storage_path('media/launch.mp4'));
$this->player->play();

// where the application paints
$this->picture = $this->player->frame() ?? $this->picture;

if ($this->picture) {
    $buffer->drawImage($this->picture, $from, $onto);
}
```

- It plays whatever AVFoundation plays on that system, from a file path or an address with a scheme.
- A source's first picture arrives a moment after `MediaReady`, without playing. `size()` is null until then.
- Seeking goes to the exact time, not to the nearest key frame.
- A looping source pauses for about a tenth of a second where it starts again.
- No window and no `NSApplication` is needed. Inside an AppKit window it works the same.

## License

MIT. See [LICENSE](LICENSE).
