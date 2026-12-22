<?php

namespace App\Actions\Instances;

use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Sdrtrunk\ApiClient;
use App\Sdrtrunk\ApiException;
use App\Sdrtrunk\ExportedPlaylist;

/**
 * Sets up a remote sdrtrunk with a configuration exported from another one.
 */
class ImportConfiguration
{
    private const array PLAYLIST_PERMISSIONS = ['playlist.read', 'playlist.write', 'playlist.activate'];

    private const array TUNER_PERMISSIONS = ['tuner.read', 'tuner.control'];

    /**
     * Settings that stay as they are on the radio machine. The first three can't be changed this way, the correction
     * belongs to the device, and bias-T puts power on the antenna connector, which can damage what is connected to it.
     */
    private const array KEPT_TUNER_SETTINGS = ['type', 'uniqueID', 'frequency', 'frequencyCorrection', 'biasT'];

    /**
     * @return list<string>
     */
    public static function permissions(bool $withTuners): array
    {
        return [...self::PLAYLIST_PERMISSIONS, ...($withTuners ? self::TUNER_PERMISSIONS : [])];
    }

    /**
     * Import a playlist under a new name and make it the active one.
     *
     * @param  ApiClient  $client  with a token that may change sdrtrunk
     * @param  list<array<string, mixed>>  $tuners  settings to apply, or empty to leave the tuners alone
     * @return list<array{status: 'done'|'skipped'|'failed', text: string}> what happened, once sdrtrunk has the playlist
     *
     * @throws ApiException when nothing was changed
     */
    public function import(Instance $instance, ApiClient $client, ExportedPlaylist $playlist, string $name, array $tuners, bool $withLayout): array
    {
        $missing = array_diff(self::permissions($tuners !== []), $client->permissions());

        if ($missing !== []) {
            throw new ApiException(__('The admin token is missing a permission: :permissions.', ['permissions' => implode(', ', $missing)]));
        }

        if (in_array($name, $client->playlistNames(), true)) {
            throw new ApiException(__('sdrtrunk already has a playlist named :name. Choose another name.', ['name' => $name]));
        }

        $client->importPlaylist($name, $playlist->xml);
        $steps = [$this->step('done', __('Added the playlist :name.', ['name' => $name]))];

        try {
            // A tuner's sample rate is locked while channels use it, so they start after the tuners are set
            $channels = $client->activatePlaylist($name, startChannels: $tuners === []);
            $steps[] = $this->step('done', __('Made :name the active playlist.', ['name' => $name]));

            if ($tuners !== []) {
                array_push($steps, ...$this->configureTuners($client, $tuners));
                $channels = $client->activatePlaylist($name);
            }
        } catch (ApiException $e) {
            $steps[] = $this->step('failed', __('The playlist was added, but could not be made active and started. Do that in sdrtrunk. :reason', ['reason' => $e->getMessage()]));

            return $steps;
        }

        array_push($steps, ...$this->channelSteps($channels));

        if ($withLayout) {
            $instance->forceFill(['console_layout' => $playlist->layout])->save();
            $steps[] = $this->step('done', __('Imported the console layout: :cards cards.', ['cards' => $playlist->cards()]));
        }

        SyncDirectory::dispatch($instance->id);

        return $steps;
    }

    /**
     * Apply each exported tuner's settings to the tuner of the same type, if there is no doubt which one that is.
     *
     * @param  list<array<string, mixed>>  $exported
     * @return list<array{status: 'done'|'skipped'|'failed', text: string}>
     */
    private function configureTuners(ApiClient $client, array $exported): array
    {
        try {
            $tuners = collect($client->tuners());
        } catch (ApiException $e) {
            return [$this->step('failed', __('The tuners could not be read. :reason', ['reason' => $e->getMessage()]))];
        }

        $steps = [];

        foreach (collect($exported)->groupBy('type') as $type => $settings) {
            $label = self::tunerLabel((string) $type);
            $matches = $tuners->filter(fn (array $tuner): bool => ($tuner['configuration']['type'] ?? null) === $type);

            if ($matches->isEmpty()) {
                $steps[] = $this->step('skipped', __('Left out the :type settings: sdrtrunk has no such tuner.', ['type' => $label]));
            } elseif ($matches->count() > 1 || $settings->count() > 1) {
                $steps[] = $this->step('skipped', __('Left out the :type settings: there are several, and no telling which is which.', ['type' => $label]));
            } else {
                $steps[] = $this->configureTuner($client, (string) $matches->keys()->first(), $matches->firstOrFail(), $settings->firstOrFail());
            }
        }

        return $steps;
    }

    /**
     * @param  array{name: string, configuration: array<string, mixed>, version: string}  $tuner
     * @param  array<string, mixed>  $settings
     * @return array{status: 'done'|'skipped'|'failed', text: string}
     */
    private function configureTuner(ApiClient $client, string $key, array $tuner, array $settings): array
    {
        $changes = array_diff_key(
            // Settings that this version of sdrtrunk doesn't know would make it refuse all of them
            array_intersect_key($settings, $tuner['configuration']),
            array_flip(self::KEPT_TUNER_SETTINGS),
        );
        // It goes by several names, such as biasTEnabled
        $changes = array_filter($changes, fn (string $setting): bool => stripos($setting, 'bias') === false, ARRAY_FILTER_USE_KEY);

        try {
            $client->configureTuner($key, [...$tuner['configuration'], ...$changes], $tuner['version']);
        } catch (ApiException $e) {
            return $this->step('failed', __('The settings of :tuner were not changed. :reason', ['tuner' => $tuner['name'], 'reason' => $e->getMessage()]));
        }

        return $this->step('done', __('Applied the tuner settings to :tuner.', ['tuner' => $tuner['name']]));
    }

    /**
     * @param  array{started: list<string>, failed: list<string>}  $channels
     * @return list<array{status: 'done'|'skipped'|'failed', text: string}>
     */
    private function channelSteps(array $channels): array
    {
        $steps = array_map(fn (string $failure): array => $this->step('failed', __('A channel did not start. :failure', ['failure' => $failure])), $channels['failed']);

        if ($channels['started'] !== []) {
            $steps[] = $this->step('done', __('Started :channels.', ['channels' => implode(', ', $channels['started'])]));
        } elseif ($steps === []) {
            $steps[] = $this->step('skipped', __('No channel starts automatically. Start one in sdrtrunk to hear calls.'));
        }

        return $steps;
    }

    /**
     * A readable name for a tuner type, for example "Airspy" for airspyTunerConfiguration.
     */
    public static function tunerLabel(string $type): string
    {
        return ucfirst((string) preg_replace('/TunerConfiguration$/', '', $type));
    }

    /**
     * @param  'done'|'skipped'|'failed'  $status
     * @return array{status: 'done'|'skipped'|'failed', text: string}
     */
    private function step(string $status, string $text): array
    {
        return ['status' => $status, 'text' => $text];
    }
}
