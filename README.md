# NativePHP Mobile OTA

Over-the-air updates for [NativePHP Mobile](https://nativephp.com) apps, powered by
[Bifrost](https://bifrost.nativephp.com). Send a new version of your app's PHP code, views and assets straight to the
phones it's installed on, without a store review.

> **This plugin only works with Bifrost.** Bifrost builds your app, publishes each update, and signs it. The app
> refuses any update that Bifrost didn't sign for that exact app, so you can't point the plugin at your own server.
> You need a Bifrost project with OTA enabled and a store build made by Bifrost.

This plugin is the part that runs in your app. It asks Bifrost for an update, downloads it, checks the signature, and
hands it to NativePHP to apply the next time the app starts. See
[OTA Updates](https://bifrost.nativephp.com/docs/mobile/builds/ota) in the Bifrost docs for sending them.

OTA is driven entirely from your app's PHP, through the `Ota` facade. There is no JavaScript or web API for it: a page
running in the app's web view can't check for, download, or apply an update. An OTA update replaces the code your app
runs, so the decision to fetch and install one deliberately stays in PHP, where you control it.

The plugin is free.

## What an update can change

An OTA update replaces your Laravel app: routes, controllers, Livewire components, Blade views, CSS, JavaScript and
images.

It can't change what's compiled into the app. Adding or updating a NativePHP plugin, updating `nativephp/mobile`, or
changing native settings in `config/nativephp.php` (app ID, permissions, deep links and so on) still needs a new store
build.

## Requirements

- A [Bifrost](https://bifrost.nativephp.com) project, with the store build made by Bifrost
- `nativephp/mobile` 4.6.1 or later
- iOS and Android

## Installation

```shell
composer require nativephp/mobile-ota
php artisan native:plugin:register nativephp/mobile-ota
```

Then ship a new store build from Bifrost. Bifrost writes everything the app needs to find its updates into the build:
the project, the [Arc](https://bifrost.nativephp.com/docs/mobile/builds/arcs) it was built on, and a fingerprint of its
native setup. You don't need to set any of it yourself.

An app only receives updates published to its own Arc, for the same native setup it was built with. A Staging build
gets Staging updates, and a Production build gets Production updates.

## Choosing when to update

Set `NATIVEPHP_OTA_MODE` in your `.env`:

| Mode | What happens |
|---|---|
| `manual` (default) | Nothing happens on its own. Your app decides when to check, using the methods below. |
| `prompt` | Once per launch, the app checks for an update in the background and, once it's on screen, asks **Later** or **Update**. **Update** downloads it behind a progress screen, then tells the user to close and reopen the app (you'll get `UpdateDownloaded` or `UpdateFailed`). The app is never restarted for them; the update is applied the next time it starts. **Later** asks again on the next launch. |
| `silent` | On launch, and when the app comes back to the foreground (at most once every 5 minutes), the app checks for an update in the background and downloads it, with nothing on screen. Starting the app never waits for it. You'll get `UpdateDownloaded` and `UpdateApplied`, or `UpdateFailed`. A downloaded update is applied the next time the app starts. If the app is closed before the download finishes, the next launch tries again. |

The mode is part of the app, so set it before you ship the store build that should use it. An update can change it
for the builds that install that update.

## Checking and applying updates yourself

In `manual` mode, use the `Ota` facade, for example from a "Check for updates" button in your settings screen:

```php
use Nativephp\MobileOta\Facades\Ota;

$update = Ota::check();

if ($update['available']) {
    Ota::downloadAndApply();
}
```

`Ota::check()` returns an array. `available` is `true` when there's a newer update for this app. When the phone is
offline or the check fails, `available` is `false` and `reason` says why.

`Ota::downloadAndApply()` checks again, downloads the update, verifies its checksum and size, and queues it. It never
restarts your app. The update is applied the next time the app starts, so you might tell the user to restart to
finish updating.

### Status

```php
Ota::status();         // ['pending' => true, 'hasPrevious' => true, ...]
Ota::currentRelease(); // The release this app is running, or null if it's still on the version it shipped with
```

`pending` is `true` when an update is downloaded and waiting for the next start.

## Events

Each step dispatches a Laravel event you can listen for:

| Event | When |
|---|---|
| `Nativephp\MobileOta\Events\UpdateAvailable` | A check found an update. |
| `Nativephp\MobileOta\Events\UpdateDownloaded` | An update was downloaded. |
| `Nativephp\MobileOta\Events\UpdateApplied` | An update was queued for the next start. |
| `Nativephp\MobileOta\Events\UpdateFailed` | A check, download, apply or rollback failed. `$stage` says which, and `$message` says why. |

In `silent` mode the work happens natively in the background, so these events arrive a little after launch rather
than during it. `UpdateAvailable` from a silent check carries the version only; its `$url` is `null`.

## Safety

- Every update is signed by Bifrost. The app checks the signature against a key built into its native code, and
  refuses an update that is unsigned, signed by anyone else, or signed for a different app, Arc or native setup.
- The app never installs an update older than the code it was built with, even if it's offered one.
- A download whose checksum or size doesn't match what Bifrost published is discarded.
- The phone checks it's online before asking for an update.

## Testing

The plugin adds OTA helpers to NativePHP's testing bridge, so your tests can fake updates:

```php
use Native\Mobile\Testing\Native;

it('queues an update when the user taps the button', function () {
    Native::fakeBridge()->withOtaUpdate();

    Native::test(Settings::class)
        ->tap('Check for updates')
        ->assertOtaChecked()
        ->assertOtaDownloaded()
        ->assertOtaQueued();
});

it('does nothing when the app is up to date', function () {
    Native::fakeBridge()->withOtaUpToDate();

    Native::test(Settings::class)
        ->tap('Check for updates')
        ->assertOtaChecked()
        ->assertNothingOtaDownloaded();
});
```

Scripting a check:

- `withOtaUpdate(string $version = '1.2.3', string $url = 'https://example.com/laravel_bundle.zip')`
- `withOtaUpToDate(string $version = '1.0.0')`
- `withOtaOffline()`
- `withOtaStatus(int|string $version = '1.0.0', bool $pending = false, bool $queued = false, bool $hasPrevious = false)`

Assertions:

- `assertOtaChecked()`
- `assertOtaDownloaded(?string $url = null)`
- `assertOtaQueued()`
- `assertOtaRolledBack()`
- `assertNothingOtaDownloaded()`

The helpers need a NativePHP core whose testing bridge is macroable. On older cores they aren't registered.

## License

MIT
