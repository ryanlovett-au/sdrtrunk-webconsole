<?php

namespace App\Models;

use App\Enums\InstanceStatus;
use App\Sdrtrunk\ApiClient;
use Database\Factories\InstanceFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One sdrtrunk that the relay connects to.
 *
 * @property string $id
 * @property string $name
 * @property string|null $radio_system shared by the sdrtrunks that listen to the same radio system, at different sites
 * @property string $url
 * @property string $api_token
 * @property bool $enabled
 * @property InstanceStatus $status
 * @property string|null $status_detail
 * @property int $status_observed_at
 * @property Carbon|null $last_seen_at
 * @property string|null $sdrtrunk_version
 * @property Carbon|null $directory_synced_at
 * @property list<array{name: string, cards: list<array{list: string, name: string, protocol: string, number: int, talkgroup?: string}>}>|null $console_layout
 */
class Instance extends Model
{
    /** @use HasFactory<InstanceFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'radio_system', 'url', 'api_token', 'enabled'];

    /**
     * @var list<string>
     */
    protected $hidden = ['api_token'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['enabled' => true, 'status' => 'offline', 'status_observed_at' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_token' => 'encrypted',
            'enabled' => 'boolean',
            'status' => InstanceStatus::class,
            'last_seen_at' => 'datetime',
            'directory_synced_at' => 'datetime',
            'console_layout' => 'array',
        ];
    }

    /**
     * @return HasMany<Talkgroup, $this>
     */
    public function talkgroups(): HasMany
    {
        return $this->hasMany(Talkgroup::class);
    }

    /**
     * The same for every sdrtrunk of the radio system. One without a radio system is a system of its own.
     */
    public function systemKey(): string
    {
        return filled($this->radio_system) ? 'system:'.mb_strtolower(trim($this->radio_system)) : 'instance:'.$this->id;
    }

    /**
     * What the console calls the place a talkgroup is from: the radio system, or this sdrtrunk when it has none.
     */
    public function systemName(): string
    {
        return filled($this->radio_system) ? trim($this->radio_system) : $this->name;
    }

    public function client(): ApiClient
    {
        return new ApiClient($this->url, $this->api_token);
    }
}
