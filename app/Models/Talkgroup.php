<?php

namespace App\Models;

use Database\Factories\TalkgroupFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Directory entry: a copy of an sdrtrunk alias that has at least one talkgroup.
 *
 * @property string $id
 * @property string $instance_id
 * @property int $alias_id
 * @property string $alias_list
 * @property string $name
 * @property string|null $alias_group
 * @property string|null $color
 * @property string|null $icon
 * @property list<array<string, mixed>> $identifiers
 * @property string $numbers
 * @property bool $normally_encrypted
 * @property int $encrypted_streak
 * @property int $clear_streak
 * @property int $encryption_observed_at
 * @property Carbon|null $removed_at
 */
class Talkgroup extends Model
{
    /** @use HasFactory<TalkgroupFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = ['alias_id', 'alias_list', 'name', 'alias_group', 'color', 'icon', 'identifiers', 'numbers', 'removed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'alias_id' => 'integer',
            'identifiers' => 'array',
            'removed_at' => 'datetime',
            'normally_encrypted' => 'boolean',
            'encrypted_streak' => 'integer',
            'clear_streak' => 'integer',
            'encryption_observed_at' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Instance, $this>
     */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(Instance::class);
    }

    /**
     * What the console page shows on a card. An unavailable talkgroup keeps its place in saved layouts.
     *
     * The sdrtrunks of a radio system each have the talkgroups, and a call that one of them hears is for those of all of
     * them. So a talkgroup is the same as those with the same key, and the console shows one of them.
     *
     * @return array{id: string, name: string, numbers: string, color: string|null, available: bool, system: string, key: string}
     */
    public function forConsole(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'numbers' => $this->numbers,
            'color' => $this->color,
            'available' => $this->removed_at === null && $this->instance?->enabled === true,
            'system' => $this->instance?->systemName() ?? '',
            'key' => $this->sharedKey(),
        ];
    }

    /**
     * The same for the talkgroups of the sdrtrunks of a radio system that have the same talkgroups.
     */
    public function sharedKey(): string
    {
        $identifiers = array_map(function (array $identifier): array {
            ksort($identifier);

            return $identifier;
        }, $this->identifiers);
        $identifiers = array_map(fn (array $identifier): string => (string) json_encode($identifier), $identifiers);
        sort($identifiers);

        return hash('xxh128', ($this->instance?->systemKey() ?? "instance:{$this->instance_id}").'|'.implode(',', $identifiers));
    }

    /**
     * Talkgroups that sdrtrunk still has.
     *
     * @param  Builder<Talkgroup>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('removed_at');
    }
}
