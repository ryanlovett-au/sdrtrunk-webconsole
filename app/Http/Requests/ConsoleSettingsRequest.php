<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ConsoleSettingsRequest extends FormRequest
{
    private const int MAX_CARDS = 10000;

    private const array PANS = ['left', 'both', 'right'];

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'layout' => ['nullable', 'uuid'],
            'cards' => ['array', 'max:'.self::MAX_CARDS],
            'mutedGroups' => ['list', 'max:500'],
            'mutedGroups.*' => ['string', 'max:255'],
            'groupVolumes' => ['array', 'max:500'],
            'collapsed' => ['list', 'max:500'],
            'collapsed.*' => ['string', 'max:255'],
        ];
    }

    /**
     * The settings with the changes that were sent. Only changes are sent, so that two browsers of one operator don't
     * undo each other's. A card that is null goes back to the standard settings.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function mergeInto(array $settings): array
    {
        $cards = $settings['cards'] ?? [];

        foreach ($this->array('cards') as $id => $card) {
            unset($cards[$id]);

            if (is_array($card) && strlen((string) $id) <= 36 && count($cards) < self::MAX_CARDS) {
                $cards[$id] = [
                    'volume' => is_numeric($card['volume'] ?? null) ? max(0.0, min(1.0, (float) $card['volume'])) : 1.0,
                    'pan' => in_array($card['pan'] ?? null, self::PANS, true) ? $card['pan'] : 'both',
                    'muted' => ($card['muted'] ?? null) === true,
                ];
            }
        }

        $changes = ['cards' => $cards] + $this->safe(['layout', 'mutedGroups', 'collapsed']);

        if ($this->has('groupVolumes')) {
            $changes['groupVolumes'] = $this->groupVolumes();
        }

        return $changes + $settings;
    }

    /**
     * Of each group that isn't at full volume. Sent whole, like the muted groups.
     *
     * @return array<string, float>
     */
    private function groupVolumes(): array
    {
        $volumes = [];

        foreach ($this->array('groupVolumes') as $id => $volume) {
            if (is_numeric($volume) && $volume < 1 && strlen((string) $id) <= 255) {
                $volumes[$id] = max(0.0, (float) $volume);
            }
        }

        return $volumes;
    }
}
