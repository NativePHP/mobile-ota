<?php

namespace Nativephp\MobileOta;

use Nativephp\MobileOta\Events\RolledBack;
use Nativephp\MobileOta\Events\UpdateApplied;
use Nativephp\MobileOta\Events\UpdateAvailable;
use Nativephp\MobileOta\Events\UpdateDownloaded;
use Nativephp\MobileOta\Events\UpdateFailed;
use Nativephp\MobileOta\Events\UpdatePromptAnswered;

class Ota
{
    /** The channels a release can be published to. Anything else is not an Arc. */
    private const ARCS = ['testing', 'staging', 'production'];

    /** Correlates the prompt's answer with the prompt, among the app's own alerts. */
    public const PROMPT_ID = 'nativephp-ota-update';

    /** The prompt's buttons, in order. The second one takes the update. */
    public const PROMPT_BUTTONS = ['Later', 'Update'];

    /**
     * Whether this runtime has already asked for the prompt. In the persistent
     * runtime PHP boots once per launch, so this is once per launch.
     */
    private static bool $prompted = false;

    /** Whether this runtime has already started the silent update. Once per launch, as above. */
    private static bool $updatingSilently = false;

    public function currentVersion(): int|string
    {
        $status = $this->status();

        $version = $status['current_version'] ?? $status['version'] ?? 0;

        if ($version === '' || $version === null) {
            return 0;
        }

        return $version;
    }

    public function status(): array
    {
        return $this->call('Ota.GetStatus') ?? [
            'version' => 0,
            'current_version' => '0',
            'hasPrevious' => false,
            'pending' => false,
            'queued' => false,
            'applyOnNextBoot' => false,
        ];
    }

    /**
     * The payload describes itself: a bundle that arrived over the air carries
     * ota.json, so after the first update the shell's own identity is whatever
     * it is running, not what it shipped with.
     *
     * @return array{release_uuid: ?string, project_uuid: ?string, arc: string, shell_fingerprint: ?string, fingerprint_algorithm: string}
     */
    public function identity(): array
    {
        $manifest = $this->manifest();

        // Configuration first: the builder stamps the shell's identity into the
        // app's environment, and a payload overwrites it with its own. The
        // manifest answers for payloads published before that, where ota.json
        // was the only thing describing them.
        return [
            'release_uuid' => config('nativephp-ota.release_uuid') ?: ($manifest['release_uuid'] ?? null),
            'project_uuid' => config('nativephp-ota.project_uuid') ?: ($manifest['app_id'] ?? null),
            'arc' => $this->arc($manifest),
            'shell_fingerprint' => config('nativephp-ota.shell_fingerprint') ?: ($manifest['shell_fingerprint'] ?? null),
            'fingerprint_algorithm' => (string) (config('nativephp-ota.fingerprint_algorithm')
                ?: ($manifest['fingerprint_algorithm'] ?? 1)),
        ];
    }

    /**
     * The channel this shell follows.
     *
     * An Arc is the environment the shell was built for, so it reaches the app
     * as APP_ENV. An app built before Arcs carries "local" there, which names
     * no channel, and for those the payload's own manifest answers instead.
     *
     * Production is the last resort rather than staging: it is the only channel
     * whose releases are meant for everybody, so a shell that cannot say what
     * it is asks for the one thing it is certainly allowed to have.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function arc(array $manifest): string
    {
        foreach ([config('nativephp-ota.arc'), $manifest['arc'] ?? null] as $candidate) {
            $candidate = is_string($candidate) ? strtolower(trim($candidate)) : '';

            if (in_array($candidate, self::ARCS, true)) {
                return $candidate;
            }
        }

        return 'production';
    }

    /**
     * What the payload says about itself. Present only once an update has been
     * applied — the bundled app ships without one.
     *
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        $path = base_path('ota.json');

        if (! is_file($path)) {
            return [];
        }

        return json_decode((string) file_get_contents($path), true) ?: [];
    }

    public function currentRelease(): ?string
    {
        return $this->identity()['release_uuid'];
    }

    public function check(): array
    {
        $result = $this->call('Ota.Check', $this->lane());

        if (! $result) {
            UpdateFailed::dispatch('check', 'Native OTA check failed or is unavailable off-device.');

            return ['available' => false, 'version' => $this->currentVersion()];
        }

        if (! empty($result['available'])) {
            $remoteVersion = $result['current_version'] ?? $result['version'] ?? '0';
            UpdateAvailable::dispatch($remoteVersion, $result['download_url'] ?? $result['url'] ?? null);
        }

        return $result;
    }

    public function downloadAndApply(bool $silent = false): array
    {
        $check = $this->check();

        $url = $check['url'] ?? $check['download_url'] ?? null;

        if (empty($check['available']) || empty($url)) {
            return $check;
        }

        // Belt and braces for the same rule the server applies: never install a
        // release older than the code this shell was built with.
        if ($this->predatesShell($check['published_at'] ?? null)) {
            UpdateFailed::dispatch('download', 'That release is older than the installed app.');

            return [...$check, 'available' => false, 'reason' => 'older than the installed app'];
        }

        $version = $check['current_version'] ?? $check['version'] ?? '0';
        $identity = $this->identity();

        $downloaded = $this->call('Ota.Download', [
            'url' => $url,
            'version' => $version,
            // Checked against the bytes before they are queued for extraction,
            // then recorded beside them so the applied payload carries what the
            // server said about the release it is.
            'release' => $check['release'] ?? null,
            'sha256' => $check['sha256'] ?? null,
            'size' => $check['size'] ?? null,
            'commit' => $check['commit'] ?? null,
            'published_at' => $check['published_at'] ?? null,
            // The native side refuses the bytes unless Bifrost signed them for
            // this exact app, Arc and shell, so it needs who this shell is.
            'signature' => $check['signature'] ?? null,
            'key_id' => $check['key_id'] ?? null,
            'project' => $identity['project_uuid'],
            'arc' => $identity['arc'],
            'fingerprint' => $identity['shell_fingerprint'],
            'algorithm' => $identity['fingerprint_algorithm'],
        ]);

        if (! $downloaded || empty($downloaded['success'])) {
            UpdateFailed::dispatch('download', $downloaded['error'] ?? $downloaded['message'] ?? 'Download failed.');

            return [
                'available' => true,
                'success' => false,
                'stage' => 'download',
                'error' => $downloaded['error'] ?? $downloaded['message'] ?? 'Download failed.',
            ];
        }

        UpdateDownloaded::dispatch($version);

        // Apply queues the zip for core to extract on the next boot.
        return $this->install($silent, $version);
    }

    public function install(bool $silent = false, int|string|null $version = null): array
    {
        $params = ['silent' => $silent];
        if ($version !== null && $version !== '') {
            $params['version'] = $version;
        }

        $applied = $this->call('Ota.Apply', $params);

        if (! $applied || empty($applied['success'])) {
            UpdateFailed::dispatch('apply', $applied['error'] ?? 'Apply failed.');

            return ['success' => false, 'stage' => 'apply'];
        }

        UpdateApplied::dispatch($applied['version'] ?? $version ?? '0');

        return $applied;
    }

    /**
     * Install the downloaded update now and restart the app's PHP in place,
     * instead of waiting for the next launch. This returns before the restart:
     * native waits for PHP to finish handling the current event, then shuts
     * the runtime down, installs the payload, boots it again and re-renders the
     * current screen. Nothing held in memory survives, so call it only once
     * the person has agreed to restart.
     */
    public function applyNow(int|string|null $version = null): array
    {
        $params = [];
        if ($version !== null && $version !== '') {
            $params['version'] = $version;
        }

        $applied = $this->call('Ota.ApplyNow', $params);

        if (! $applied || empty($applied['success'])) {
            UpdateFailed::dispatch('apply', $applied['error'] ?? $applied['message'] ?? 'Apply failed.');

            return ['success' => false, 'stage' => 'apply'];
        }

        return $applied;
    }

    public function rollback(): bool
    {
        $result = $this->call('Ota.Rollback');

        if (! $result || empty($result['success'])) {
            UpdateFailed::dispatch('rollback', $result['error'] ?? 'Rollback failed.');

            return false;
        }

        RolledBack::dispatch($result['version'] ?? $result['current_version'] ?? '0');

        return true;
    }

    /**
     * Ask before updating. The check and the dialog both happen natively and
     * in the background, so this returns straight away: the app is still
     * launching when PHP boots, and a dialog raised then is dropped, so the
     * native side waits until the app is on screen before asking. It asks at
     * most once per launch, however many times PHP boots.
     *
     * Update is downloaded natively, behind a progress screen, and queued for
     * the next launch. PHP hears about it as UpdatePromptAnswered, then
     * UpdateDownloaded or UpdateFailed.
     */
    public function prompt(): array
    {
        return $this->call('Ota.Prompt', [
            ...$this->lane(),
            'title' => 'Update available',
            'message' => 'A new version of this app is ready. Download it now? It will be used the next time the app starts.',
            'buttons' => self::PROMPT_BUTTONS,
            'id' => self::PROMPT_ID,
            'event' => UpdatePromptAnswered::class,
            'progress' => 'Downloading update…',
            'failed_title' => "Couldn't download the update",
            'ready_title' => 'Update ready',
            'ready_message' => 'Close and reopen the app to finish updating.',
            'downloaded_event' => UpdateDownloaded::class,
            'failed_event' => UpdateFailed::class,
        ]) ?? ['scheduled' => false];
    }

    /**
     * Whether an answer took the update on this plugin's own prompt. The
     * native side has already started the download by the time PHP hears it,
     * so this only says what was chosen; "Later" leaves the release for the
     * next launch to offer again.
     */
    public function answerPrompt(UpdatePromptAnswered $answer): array
    {
        return [
            'accepted' => $answer->id === self::PROMPT_ID
                && $answer->index === array_search('Update', self::PROMPT_BUTTONS, true),
        ];
    }

    /**
     * Check, download and queue a waiting release with nothing on screen.
     * All of it happens natively and in the background, so this returns
     * straight away: PHP boots before the first screen, and doing the work
     * here would hold the launch up for as long as the network takes. It
     * runs at most once per launch, however many times PHP boots.
     *
     * The download passes the same checks downloadAndApply() relies on: the
     * signature, checksum and size, and never a release older than the
     * shell. PHP hears how it went as UpdateAvailable, UpdateDownloaded and
     * UpdateApplied, or UpdateFailed.
     */
    public function updateSilently(): array
    {
        return $this->call('Ota.Silent', [
            ...$this->lane(),
            'available_event' => UpdateAvailable::class,
            'downloaded_event' => UpdateDownloaded::class,
            'applied_event' => UpdateApplied::class,
            'failed_event' => UpdateFailed::class,
        ]) ?? ['scheduled' => false];
    }

    public function onLaunch(): void
    {
        $mode = config('nativephp-ota.mode', 'manual');

        if ($mode === 'prompt') {
            $this->promptOnce();
        } elseif ($mode === 'silent') {
            $this->updateSilentlyOnce();
        }
    }

    /**
     * Once per runtime, which in the persistent runtime is once per launch.
     */
    private function promptOnce(): void
    {
        if (self::$prompted) {
            return;
        }

        self::$prompted = true;

        $this->prompt();
    }

    /**
     * Once per runtime, which in the persistent runtime is once per launch.
     */
    private function updateSilentlyOnce(): void
    {
        if (self::$updatingSilently) {
            return;
        }

        self::$updatingSilently = true;

        $this->updateSilently();
    }

    /**
     * Who is asking, which every request to the lane carries: the app, its
     * Arc, the shell it was built as and the release it already holds.
     *
     * @return array<string, mixed>
     */
    private function lane(): array
    {
        $identity = $this->identity();

        return [
            'endpoint' => config('nativephp-ota.endpoint'),
            'project' => $identity['project_uuid'],
            'token' => config('nativephp-ota.token'),
            'arc' => $identity['arc'],
            'fingerprint' => $identity['shell_fingerprint'],
            'algorithm' => $identity['fingerprint_algorithm'],
            'release' => $identity['release_uuid'],
            // What this shell shipped with: a release published before it is
            // already inside the app, and installing it would go backwards.
            'shell_built_at' => (string) config('nativephp-ota.shell_built_at'),
            'version' => $this->currentVersion(),
        ];
    }

    /**
     * A release published before this shell was built is already inside it, so
     * installing it would go backwards. The server applies the same rule; this
     * is the client refusing to be walked back regardless.
     */
    private function predatesShell(?string $publishedAt): bool
    {
        $builtAt = config('nativephp-ota.shell_built_at');

        if (! $builtAt || ! $publishedAt) {
            return false;
        }

        $published = strtotime($publishedAt);
        $built = strtotime((string) $builtAt);

        return $published !== false && $built !== false && $published <= $built;
    }

    protected function call(string $method, array $params = []): ?array
    {
        if (! function_exists('nativephp_call')) {
            return null;
        }

        $raw = nativephp_call($method, json_encode($params));

        if (! $raw) {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        if (array_key_exists('data', $decoded) && is_array($decoded['data'])) {
            return $decoded['data'];
        }

        return $decoded;
    }
}
